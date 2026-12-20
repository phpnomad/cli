<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\IndexedBinding;
use PHPNomad\Cli\Indexer\Models\IndexedClass;
use PHPNomad\Cli\Indexer\Models\IndexedInitializer;
use PHPNomad\Cli\Indexer\Models\ListItem;
use PhpParser\Node;
use PhpParser\Node\Expr;

class InitializerAnalyzer
{
    protected const INTERFACE_MAP = [
        'PHPNomad\\Loader\\Interfaces\\HasClassDefinitions' => 'getClassDefinitions',
        'PHPNomad\\Rest\\Interfaces\\HasControllers' => 'getControllers',
        'PHPNomad\\Events\\Interfaces\\HasListeners' => 'getListeners',
        'PHPNomad\\Events\\Interfaces\\HasEventBindings' => 'getEventBindings',
        'PHPNomad\\Console\\Interfaces\\HasCommands' => 'getCommands',
        'PHPNomad\\Mutator\\Interfaces\\HasMutations' => 'getMutations',
        'PHPNomad\\Tasks\\Interfaces\\HasTaskHandlers' => 'getTaskHandlers',
        'PHPNomad\\GraphQL\\Interfaces\\HasTypeDefinitions' => 'getTypeDefinitions',
        'PHPNomad\\Update\\Interfaces\\HasUpdates' => 'getRoutines',
        'PHPNomad\\Facade\\Interfaces\\HasFacades' => 'getFacades',
    ];

    public function __construct(
        protected ListResolver $lists
    ) {
    }

    /**
     * Analyze an Initializer class and extract everything it contributes,
     * with what it takes from its parents.
     */
    public function analyze(IndexedClass $class, ClassSource $source): IndexedInitializer
    {
        if ($source->node($class->fqcn) === null) {
            return $this->emptyInitializer($class);
        }

        $implements = $source->interfaces($class->fqcn);

        $classDefinitions = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Loader\\Interfaces\\HasClassDefinitions')) {
            $classDefinitions = $this->extractClassDefinitions($class, $source);
        }

        $controllers = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Rest\\Interfaces\\HasControllers')) {
            $controllers = $this->extractClassRefs($class, $source, 'getControllers');
        }

        $listeners = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Events\\Interfaces\\HasListeners')) {
            $listeners = $this->extractMappedClassRefs($class, $source, 'getListeners');
        }

        $eventBindings = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Events\\Interfaces\\HasEventBindings')) {
            $eventBindings = $this->extractMappedClassRefs($class, $source, 'getEventBindings');
        }

        $commands = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Console\\Interfaces\\HasCommands')) {
            $commands = $this->extractClassRefs($class, $source, 'getCommands');
        }

        $mutations = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Mutator\\Interfaces\\HasMutations')) {
            $mutations = $this->extractMappedClassRefs($class, $source, 'getMutations');
        }

        $taskHandlers = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Tasks\\Interfaces\\HasTaskHandlers')) {
            $taskHandlers = $this->extractMappedClassRefs($class, $source, 'getTaskHandlers');
        }

        $typeDefinitions = [];
        if ($this->hasInterface($implements, 'PHPNomad\\GraphQL\\Interfaces\\HasTypeDefinitions')) {
            $typeDefinitions = $this->extractClassRefs($class, $source, 'getTypeDefinitions');
        }

        $updates = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Update\\Interfaces\\HasUpdates')) {
            $updates = $this->extractClassRefs($class, $source, 'getRoutines');
        }

        $facades = [];
        if ($this->hasInterface($implements, 'PHPNomad\\Facade\\Interfaces\\HasFacades')) {
            $facades = $this->extractClassRefs($class, $source, 'getFacades');
        }

        $hasLoadCondition = $this->hasInterface($implements, 'PHPNomad\\Loader\\Interfaces\\HasLoadCondition');
        $isLoadable = $this->hasInterface($implements, 'PHPNomad\\Loader\\Interfaces\\Loadable');
        $isVendor = str_contains($class->file, 'vendor/');

        return new IndexedInitializer(
            $class->fqcn,
            $class->file,
            $isVendor,
            $implements,
            $classDefinitions,
            $controllers,
            $listeners,
            $eventBindings,
            $commands,
            $mutations,
            $taskHandlers,
            $typeDefinitions,
            $updates,
            $facades,
            $hasLoadCondition,
            $isLoadable
        );
    }

    /**
     * Extract getClassDefinitions() return: concrete => abstract(s) bindings.
     *
     * @return IndexedBinding[]
     */
    protected function extractClassDefinitions(IndexedClass $class, ClassSource $source): array
    {
        $bindings = [];

        foreach ($this->lists->returnsOf($class->fqcn, 'getClassDefinitions', $source) ?? [] as $item) {
            $concrete = $item->key === null ? null : $this->resolveClassConstFetch($item->key);

            if ($concrete === null) {
                continue;
            }

            $abstracts = $this->classNames($item, $source);

            if ($abstracts !== []) {
                $bindings[] = new IndexedBinding(
                    $concrete,
                    $abstracts,
                    $class->fqcn,
                    $class->file,
                    'declarative'
                );
            }
        }

        return $bindings;
    }

    /**
     * Extract a flat array of class references from a method like getControllers().
     *
     * @return string[]
     */
    protected function extractClassRefs(IndexedClass $class, ClassSource $source, string $methodName): array
    {
        $refs = [];

        foreach ($this->lists->returnsOf($class->fqcn, $methodName, $source) ?? [] as $item) {
            $names = $this->classNames($item, $source);

            if ($names === []) {
                $called = $this->resolveStaticCall($item->value);
                $names = $called === null ? [] : [$called];
            }

            array_push($refs, ...$names);
        }

        return array_values(array_unique($refs));
    }

    /**
     * Extract a mapped array: event => handler(s) from methods like getListeners().
     *
     * @return array<string, string[]>
     */
    protected function extractMappedClassRefs(IndexedClass $class, ClassSource $source, string $methodName): array
    {
        $map = [];

        foreach ($this->lists->returnsOf($class->fqcn, $methodName, $source) ?? [] as $item) {
            $key = match (true) {
                $item->key === null => null,
                $item->key instanceof Node\Scalar\String_ => $item->key->value,
                default => $this->resolveClassConstFetch($item->key),
            };

            $values = $key === null ? [] : $this->classNames($item, $source);

            if ($values !== []) {
                // Two parts of the list can name the same event.
                $map[$key] = array_values(array_unique(array_merge($map[$key] ?? [], $values)));
            }
        }

        return $map;
    }

    /**
     * The classes an entry names: one `Foo::class`, or a list of them.
     *
     * @return string[]
     */
    protected function classNames(ListItem $item, ClassSource $source): array
    {
        $name = $this->resolveClassConstFetch($item->value);

        if ($name !== null) {
            return [$name];
        }

        $names = [];

        foreach ($this->lists->resolve($item->value, $item->class, $item->scope, $source) as $part) {
            $name = $this->resolveClassConstFetch($part->value);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Resolve a Foo::class expression to a FQCN string.
     */
    protected function resolveClassConstFetch(Node\Expr $expr): ?string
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

    /**
     * Resolve a Foo::instance() or Foo::create() expression to a FQCN string.
     */
    protected function resolveStaticCall(Node\Expr $expr): ?string
    {
        if ($expr instanceof Expr\StaticCall
            && $expr->class instanceof Node\Name
        ) {
            return $expr->class->toString();
        }

        return null;
    }

    /**
     * @param string[] $implements
     */
    protected function hasInterface(array $implements, string $fqcn): bool
    {
        return in_array($fqcn, $implements, true);
    }

    protected function emptyInitializer(IndexedClass $class): IndexedInitializer
    {
        return new IndexedInitializer(
            $class->fqcn,
            $class->file,
            str_contains($class->file, 'vendor/'),
            $class->implements,
            [], [], [], [], [], [], [], [], [], [],
            false,
            false
        );
    }
}
