<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\ListItem;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Reads the entries of a list from the code that builds it.
 *
 * It follows array literals, spreads, array_merge(), local variables,
 * properties, and calls to the class's own methods. Where the code chooses
 * between two lists, it returns the entries of both: the index says what a
 * project can load, and only a running project knows which branch it took.
 *
 * What it can't follow comes back as an unresolved item, so a caller can tell
 * a short list from a list that was only partly read.
 */
class ListResolver
{
    /** Functions whose result holds the entries of every argument. */
    protected const MERGES_ALL = ['array_merge', 'array_merge_recursive', 'array_replace'];

    /** Functions whose result holds entries of the first argument only. */
    protected const KEEPS_FIRST = ['array_values', 'array_filter', 'array_unique', 'array_reverse', 'array_slice'];

    /** @var array<string, true> What is being read now, so a list built from itself ends */
    protected array $reading = [];

    /**
     * @return ListItem[]
     */
    public function resolve(Expr $expr, string $class, ?Stmt\ClassMethod $scope, ClassSource $source, string $label = 'inline'): array
    {
        $again = fn(Expr $next, ?string $name = null) => $this->resolve($next, $class, $scope, $source, $name ?? $label);

        if ($expr instanceof Expr\Array_) {
            $items = [];

            foreach ($expr->items as $item) {
                if ($item === null) {
                    continue;
                }

                array_push($items, ...($item->unpack
                    ? $again($item->value)
                    : [new ListItem($item->key, $item->value, $label, true, $class, $scope)]));
            }

            return $items;
        }

        if ($expr instanceof Expr\New_) {
            return [new ListItem(null, $expr, $label, true, $class, $scope)];
        }

        if ($expr instanceof Expr\Ternary) {
            return array_merge($again($expr->if ?? $expr->cond), $again($expr->else));
        }

        if ($expr instanceof Expr\BinaryOp\Coalesce || $expr instanceof Expr\BinaryOp\Plus) {
            return array_merge($again($expr->left), $again($expr->right));
        }

        if ($expr instanceof Expr\Match_) {
            return array_merge([], ...array_map(fn(Node\MatchArm $arm) => $again($arm->body), $expr->arms));
        }

        if ($expr instanceof Expr\Assign) {
            return $again($expr->expr);
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && !$expr->isFirstClassCallable()) {
            $function = strtolower($expr->name->toString());
            $args = $expr->getArgs();

            if (in_array($function, self::MERGES_ALL, true)) {
                return array_merge([], ...array_map(fn(Node\Arg $arg) => $again($arg->value), $args));
            }

            if (in_array($function, self::KEEPS_FIRST, true) && $args !== []) {
                return $again($args[0]->value);
            }
        }

        $owner = $this->methodOwner($expr, $class, $source);

        if ($owner !== null && ($expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall) && $expr->name instanceof Node\Identifier) {
            return $this->returnsOf($owner, $expr->name->name, $source)
                ?? [$this->unresolved($expr, $expr->name->name . '()', $class, $scope)];
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name) && $scope !== null) {
            return $this->once('$' . $expr->name . '@' . spl_object_id($scope), fn() => $this->entriesPutIn(
                fn(Expr $target) => $target instanceof Expr\Variable && $target->name === $expr->name,
                [$scope],
                $class,
                $source,
                '$' . $expr->name
            )) ?? [$this->unresolved($expr, '$' . $expr->name, $class, $scope)];
        }

        $property = $this->ownProperty($expr);

        if ($property !== null) {
            return $this->propertyEntries($class, $property, $source)
                ?? [$this->unresolved($expr, '$this->' . $property, $class, $scope)];
        }

        return [$this->unresolved($expr, $label, $class, $scope)];
    }

    /**
     * The entries a method returns, from every return it has. Null when the
     * method isn't there to read.
     *
     * @return ?ListItem[]
     */
    public function returnsOf(string $class, string $methodName, ClassSource $source): ?array
    {
        $method = $source->method($class, $methodName);

        if ($method === null || $method->stmts === null) {
            return null;
        }

        return $this->once('method@' . spl_object_id($method), function () use ($method, $class, $methodName, $source) {
            $items = [];
            $returns = $this->findInScope($method->stmts ?? [], Stmt\Return_::class);

            foreach ($returns as $return) {
                if ($return->expr !== null) {
                    array_push($items, ...$this->resolve($return->expr, $class, $method, $source, $methodName));
                }
            }

            // An empty list is an answer. A method with no return statement isn't one.
            return $returns === [] ? null : $items;
        });
    }

    /**
     * The entries a class puts in one of its properties: the default, and
     * every assignment in its own methods and its parents'.
     *
     * @return ?ListItem[]
     */
    public function propertyEntries(string $class, string $property, ClassSource $source): ?array
    {
        return $this->once('property@' . $class . '::' . $property, function () use ($class, $property, $source) {
            $items = [];
            $found = false;

            foreach ($source->lineage($class) as $indexed) {
                $node = $source->node($indexed->fqcn);

                if ($node === null) {
                    continue;
                }

                foreach ($node->getProperties() as $declared) {
                    foreach ($declared->props as $prop) {
                        if ($prop->name->name === $property && $prop->default !== null) {
                            $found = true;
                            array_push($items, ...$this->resolve($prop->default, $class, null, $source, '$this->' . $property));
                        }
                    }
                }

                $put = $this->entriesPutIn(
                    fn(Expr $target) => $this->ownProperty($target) === $property,
                    $node->getMethods(),
                    $class,
                    $source,
                    '$this->' . $property
                );

                if ($put !== null) {
                    $found = true;
                    array_push($items, ...$put);
                }
            }

            return $found ? $items : null;
        });
    }

    /**
     * The nodes of one type, in source order, without entering a nested
     * function or class.
     *
     * @template T of Node
     * @param Node[] $nodes
     * @param class-string<T> $type
     * @return T[]
     */
    public function findInScope(array $nodes, string $type): array
    {
        $found = [];

        foreach ($nodes as $node) {
            if ($node instanceof $type) {
                $found[] = $node;
            }

            if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }

            foreach ($node->getSubNodeNames() as $name) {
                $children = array_filter(
                    is_array($node->$name) ? $node->$name : [$node->$name],
                    fn($child) => $child instanceof Node
                );
                array_push($found, ...$this->findInScope($children, $type));
            }
        }

        return $found;
    }

    /**
     * The property name in a `$this->property` expression, or null.
     */
    public function ownProperty(Expr $expr): ?string
    {
        return $expr instanceof Expr\PropertyFetch
            && $expr->var instanceof Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
                ? $expr->name->name
                : null;
    }

    /**
     * The class whose method a call runs: this class for `$this->` and
     * `self::`, its parent for `parent::`, the named class for another static
     * call. Null for any other call.
     */
    public function methodOwner(Expr $expr, string $class, ClassSource $source): ?string
    {
        if ($expr instanceof Expr\MethodCall) {
            return $expr->var instanceof Expr\Variable && $expr->var->name === 'this' ? $class : null;
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name) {
            return match ($expr->class->toLowerString()) {
                'self', 'static' => $class,
                'parent' => $source->find($class)?->parentClass,
                default => $expr->class->toString(),
            };
        }

        return null;
    }

    /**
     * Everything assigned to, appended to or pushed onto a variable or
     * property. Null when nothing is.
     *
     * @param callable(Expr): bool $isTarget
     * @param Stmt\ClassMethod[] $methods
     * @return ?ListItem[]
     */
    protected function entriesPutIn(callable $isTarget, array $methods, string $class, ClassSource $source, string $label): ?array
    {
        $items = [];
        $found = false;

        foreach ($methods as $method) {
            foreach ($this->findInScope($method->stmts ?? [], Expr::class) as $write) {
                if ($write instanceof Expr\Assign && $isTarget($write->var)) {
                    $found = true;
                    array_push($items, ...$this->resolve($write->expr, $class, $method, $source, $label));
                } elseif ($write instanceof Expr\Assign && $write->var instanceof Expr\ArrayDimFetch && $isTarget($write->var->var)) {
                    $found = true;
                    $items[] = new ListItem($write->var->dim, $write->expr, $label, true, $class, $method);
                } elseif ($write instanceof Expr\FuncCall
                    && $write->name instanceof Node\Name
                    && $write->name->toLowerString() === 'array_push'
                    && !$write->isFirstClassCallable()
                ) {
                    $args = $write->getArgs();

                    if ($args === [] || !$isTarget($args[0]->value)) {
                        continue;
                    }

                    $found = true;

                    foreach (array_slice($args, 1) as $arg) {
                        array_push($items, ...($arg->unpack
                            ? $this->resolve($arg->value, $class, $method, $source, $label)
                            : [new ListItem(null, $arg->value, $label, true, $class, $method)]));
                    }
                }
            }
        }

        return $found ? $items : null;
    }

    /**
     * Reads something once. A list that is built from itself, such as
     * `$list = array_merge($list, ...)`, adds nothing the second time.
     *
     * @param callable(): ?ListItem[] $read
     * @return ?ListItem[]
     */
    protected function once(string $key, callable $read): ?array
    {
        if (isset($this->reading[$key])) {
            return [];
        }

        $this->reading[$key] = true;

        try {
            return $read();
        } finally {
            unset($this->reading[$key]);
        }
    }

    protected function unresolved(Expr $expr, string $label, string $class, ?Stmt\ClassMethod $scope): ListItem
    {
        return new ListItem(null, $expr, $label, false, $class, $scope);
    }
}
