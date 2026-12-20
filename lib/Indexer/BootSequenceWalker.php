<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\BootstrapperCall;
use PHPNomad\Cli\Indexer\Models\IndexedApplication;
use PHPNomad\Cli\Indexer\Models\IndexedBinding;
use PHPNomad\Cli\Indexer\Models\IndexedClass;
use PHPNomad\Cli\Indexer\Models\InitializerReference;
use PHPNomad\Cli\Indexer\Models\ListItem;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

class BootSequenceWalker
{
    protected const BOOTSTRAPPER_FQCN = 'PHPNomad\\Loader\\Bootstrapper';
    protected const NESTING_TRAIT = 'PHPNomad\\Loader\\Traits\\CanLoadInitializers';

    /**
     * What a class must declare to add anything to a project. A class that is
     * only Loadable runs code at boot and registers nothing the index holds.
     */
    protected const CONTRIBUTES = [
        'PHPNomad\\Loader\\Interfaces\\HasClassDefinitions',
        'PHPNomad\\Rest\\Interfaces\\HasControllers',
        'PHPNomad\\Events\\Interfaces\\HasListeners',
        'PHPNomad\\Events\\Interfaces\\HasEventBindings',
        'PHPNomad\\Console\\Interfaces\\HasCommands',
        'PHPNomad\\Mutator\\Interfaces\\HasMutations',
        'PHPNomad\\Tasks\\Interfaces\\HasTaskHandlers',
        'PHPNomad\\GraphQL\\Interfaces\\HasTypeDefinitions',
        'PHPNomad\\Update\\Interfaces\\HasUpdates',
        'PHPNomad\\Facade\\Interfaces\\HasFacades',
    ];

    public function __construct(
        protected ListResolver $lists
    ) {
    }

    /**
     * Find all Application classes and reconstruct their boot sequences.
     *
     * @param string $path Project root
     * @param array<string, IndexedClass> $classIndex
     * @return IndexedApplication[]
     */
    public function walk(string $path, array $classIndex, ClassSource $source): array
    {
        $applications = [];

        foreach ($classIndex as $class) {
            $file = rtrim($path, '/') . '/' . $class->file;
            $code = is_file($file) ? file_get_contents($file) : false;

            // Every class is read once already. Only a file that names the
            // Bootstrapper is worth parsing a second time.
            if ($code === false || !str_contains($code, 'Bootstrapper')) {
                continue;
            }

            $application = $this->analyzeClass($class, $source);

            if ($application !== null) {
                $applications[] = $application;
            }
        }

        return $applications;
    }

    protected function analyzeClass(IndexedClass $class, ClassSource $source): ?IndexedApplication
    {
        $bootstrapperCalls = [];
        $preBindings = [];
        $postBindings = [];

        foreach ($source->node($class->fqcn)?->getMethods() ?? [] as $method) {
            $seenBootstrapper = false;

            foreach ($this->lists->findInScope($method->stmts ?? [], Node::class) as $step) {
                if ($step instanceof Expr\New_ && $this->isBootstrapper($step)) {
                    $seenBootstrapper = true;
                    $bootstrapperCalls[] = new BootstrapperCall(
                        $method->name->name,
                        $step->getStartLine(),
                        $this->extractInitializerRefs($step, $class->fqcn, $method, $source)
                    );
                    continue;
                }

                $binding = $this->extractContainerBinding($step, $class);

                if ($binding === null) {
                    continue;
                }

                // A binding made before the method's first Bootstrapper can be
                // replaced by an initializer. One made after it has the last word.
                if ($seenBootstrapper) {
                    $postBindings[] = $binding;
                } else {
                    $preBindings[] = $binding;
                }
            }
        }

        if ($bootstrapperCalls === []) {
            return null;
        }

        return new IndexedApplication($class->fqcn, $class->file, $preBindings, $bootstrapperCalls, $postBindings);
    }

    protected function isBootstrapper(Expr\New_ $new): bool
    {
        return $new->class instanceof Node\Name && $new->class->toString() === self::BOOTSTRAPPER_FQCN;
    }

    /**
     * Extract the ordered list of InitializerReferences from a new Bootstrapper(...) call.
     *
     * @return InitializerReference[]
     */
    protected function extractInitializerRefs(Expr\New_ $newExpr, string $class, Stmt\ClassMethod $method, ClassSource $source): array
    {
        $items = [];

        // The first argument is the container.
        foreach (array_slice($newExpr->getArgs(), 1) as $arg) {
            array_push($items, ...$this->lists->resolve($arg->value, $class, $method, $source));
        }

        $refs = [];
        $this->addReferences($items, $source, $refs);

        return array_values($refs);
    }

    /**
     * Turn list items into references, each followed by the initializers it
     * loads itself. An initializer already in the list keeps its first place.
     *
     * @param ListItem[] $items
     * @param array<int|string, InitializerReference> $refs
     */
    protected function addReferences(array $items, ClassSource $source, array &$refs): void
    {
        foreach ($items as $item) {
            $names = $this->constructedBy($item, $source);

            if ($names !== []) {
                foreach ($names as $fqcn) {
                    $this->addReference($fqcn, $item->source, $source, $refs);
                }
                continue;
            }

            $provided = $this->providedBy($item, $source);

            foreach ($provided as $fqcn => $provider) {
                $this->addReference($fqcn, 'via ' . $provider, $source, $refs);
            }

            if ($provided === []) {
                $refs[] = new InitializerReference(null, $item->source, true);
            }
        }
    }

    /**
     * @param array<int|string, InitializerReference> $refs
     */
    protected function addReference(string $fqcn, string $label, ClassSource $source, array &$refs): void
    {
        if (isset($refs[$fqcn])) {
            return;
        }

        $refs[$fqcn] = new InitializerReference($fqcn, $label, false);

        if (in_array(self::NESTING_TRAIT, $source->traits($fqcn), true)) {
            $this->addReferences($this->lists->propertyEntries($fqcn, 'initializers', $source) ?? [], $source, $refs);
        }
    }

    /**
     * The classes an item constructs, when its own expression says so.
     *
     * @return string[]
     */
    protected function constructedBy(ListItem $item, ClassSource $source): array
    {
        if ($item->value instanceof Expr\New_) {
            return $this->constructedNames($item->value, $item, $source);
        }

        if (!$item->isResolved) {
            return [];
        }

        // An entry can be a variable or a choice: `[$first, $on ? new A() : new B()]`.
        $names = [];

        foreach ($this->lists->resolve($item->value, $item->class, $item->scope, $source, $item->source) as $part) {
            if ($part->value instanceof Expr\New_) {
                array_push($names, ...$this->constructedNames($part->value, $part, $source));
            }
        }

        return $names;
    }

    /**
     * The class a `new` expression names. `new $class()` inside a loop over
     * class names gives every name in the loop's list.
     *
     * @return string[]
     */
    protected function constructedNames(Expr\New_ $new, ListItem $item, ClassSource $source): array
    {
        if ($new->class instanceof Node\Name) {
            return [$new->class->toString()];
        }

        if (!$new->class instanceof Expr\Variable || $item->scope === null) {
            return [];
        }

        $names = [];

        foreach ($this->lists->findInScope($item->scope->stmts ?? [], Stmt\Foreach_::class) as $loop) {
            if (!$loop->valueVar instanceof Expr\Variable || $loop->valueVar->name !== $new->class->name) {
                continue;
            }

            foreach ($this->lists->resolve($loop->expr, $item->class, $item->scope, $source) as $entry) {
                $name = $this->resolveClassConstFetch($entry->value);

                if ($name !== null) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * Initializers reached through the objects an unreadable expression is
     * made from, each with the class that constructs it.
     *
     * A project may keep its initializers in objects of its own, such as
     * `$this->packages()->forDomain('orders')`. The call can't be read without
     * running it, but the classes behind it say which initializers they
     * construct. This takes all of them, so it can include one that the call
     * would leave out. It never follows a class outside the project.
     *
     * @return array<string, string> Initializer FQCN => FQCN of the class that constructs it
     */
    protected function providedBy(ListItem $item, ClassSource $source): array
    {
        $pending = $this->constructedInside($item->value, $item->class, $item->scope, $source);
        $seen = [];
        $provided = [];

        while ($pending !== []) {
            $fqcn = array_shift($pending);

            if (isset($seen[$fqcn]) || !$source->isProjectClass($fqcn)) {
                continue;
            }

            $seen[$fqcn] = true;
            $node = $source->node($fqcn);

            if ($node === null) {
                continue;
            }

            foreach ((new NodeFinder())->findInstanceOf($node->stmts, Expr\New_::class) as $new) {
                if (!$new->class instanceof Node\Name || $new->class->isSpecialClassName()) {
                    continue;
                }

                $name = $new->class->toString();

                if (array_intersect(self::CONTRIBUTES, $source->interfaces($name)) !== []) {
                    $provided[$name] ??= $fqcn;
                } else {
                    $pending[] = $name;
                }
            }
        }

        return $provided;
    }

    /**
     * The classes constructed in an expression, in the class's own methods it
     * calls, and in the variables and properties it uses.
     *
     * @param array<string, true> $seen
     * @return string[]
     */
    protected function constructedInside(Node $node, string $class, ?Stmt\ClassMethod $scope, ClassSource $source, array &$seen = []): array
    {
        $names = [];

        foreach ($this->lists->findInScope([$node], Expr::class) as $expr) {
            if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
                $names[] = $expr->class->toString();
                continue;
            }

            $reads = null;
            $key = null;

            if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier && $this->lists->methodOwner($expr, $class, $source) === $class) {
                $key = $expr->name->name . '()';
                $reads = fn() => $this->lists->returnsOf($class, $expr->name->name, $source);
            } elseif ($expr instanceof Expr\Variable && is_string($expr->name) && $expr->name !== 'this' && $scope !== null) {
                $key = '$' . $expr->name . '@' . $scope->name->name;
                $reads = fn() => $this->lists->resolve($expr, $class, $scope, $source);
            } elseif ($expr instanceof Expr\PropertyFetch && $this->lists->ownProperty($expr) !== null) {
                $key = '$this->' . $this->lists->ownProperty($expr);
                $reads = fn() => $this->lists->resolve($expr, $class, $scope, $source);
            }

            if ($reads === null || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            foreach ($reads() ?? [] as $item) {
                array_push($names, ...$this->constructedInside($item->value, $item->class, $item->scope, $source, $seen));
            }
        }

        return $names;
    }

    /**
     * Try to extract a container bind/bindFactory call.
     */
    protected function extractContainerBinding(Node $stmt, IndexedClass $class): ?IndexedBinding
    {
        if (!($stmt instanceof Stmt\Expression)) {
            return null;
        }

        $expr = $stmt->expr;

        // $this->container->bind(...) or $this->container->bindFactory(...)
        if (!($expr instanceof Expr\MethodCall)) {
            return null;
        }

        if (!($expr->name instanceof Node\Identifier)) {
            return null;
        }

        $methodName = $expr->name->name;

        if ($methodName !== 'bind' && $methodName !== 'bindFactory') {
            return null;
        }

        // Verify it's called on $this->container
        if (!$this->isContainerAccess($expr->var)) {
            return null;
        }

        if ($methodName === 'bind') {
            return $this->extractBindCall($expr, $class);
        }

        return $this->extractBindFactoryCall($expr, $class);
    }

    protected function isContainerAccess(Expr $expr): bool
    {
        // $this->container
        if ($expr instanceof Expr\PropertyFetch
            && $expr->var instanceof Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
            && $expr->name->name === 'container'
        ) {
            return true;
        }

        // $this->getContainer()
        return $expr instanceof Expr\MethodCall
            && $expr->var instanceof Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
            && $expr->name->name === 'getContainer';
    }

    /**
     * Extract from: $this->container->bind(Concrete::class, Abstract::class, ...moreAbstracts)
     */
    protected function extractBindCall(Expr\MethodCall $call, IndexedClass $class): ?IndexedBinding
    {
        $args = $call->args;

        if (count($args) < 2) {
            return null;
        }

        if (!$args[0] instanceof Node\Arg) {
            return null;
        }

        $concrete = $this->resolveClassConstFetch($args[0]->value);

        if ($concrete === null) {
            return null;
        }

        $abstracts = [];

        for ($i = 1; $i < count($args); $i++) {
            if (!$args[$i] instanceof Node\Arg) {
                continue;
            }

            $abstract = $this->resolveClassConstFetch($args[$i]->value);

            if ($abstract !== null) {
                $abstracts[] = $abstract;
            }
        }

        if (empty($abstracts)) {
            return null;
        }

        return new IndexedBinding($concrete, $abstracts, $class->fqcn, $class->file, 'imperative');
    }

    /**
     * Extract from: $this->container->bindFactory(Abstract::class, fn() => ...)
     */
    protected function extractBindFactoryCall(Expr\MethodCall $call, IndexedClass $class): ?IndexedBinding
    {
        $args = $call->args;

        if (count($args) < 1) {
            return null;
        }

        if (!$args[0] instanceof Node\Arg) {
            return null;
        }

        $abstract = $this->resolveClassConstFetch($args[0]->value);

        if ($abstract === null) {
            return null;
        }

        return new IndexedBinding($abstract, [$abstract], $class->fqcn, $class->file, 'imperative');
    }

    protected function resolveClassConstFetch(Expr $expr): ?string
    {
        if ($expr instanceof Expr\ClassConstFetch
            && $expr->name instanceof Node\Identifier
            && $expr->name->name === 'class'
            && $expr->class instanceof Node\Name
        ) {
            return $expr->class->toString();
        }

        return null;
    }
}
