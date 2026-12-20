<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\IndexedClass;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Reads the source of one project's classes, with their parents.
 *
 * A class often takes an interface, a trait or a method from its parent. The
 * analyzers ask here, so they see what the running class would have.
 */
class ClassSource
{
    /** @var array<string, ?Stmt\Class_> */
    protected array $nodes = [];

    /**
     * @param array<string, IndexedClass> $classes The project's own classes, keyed by FQCN
     */
    public function __construct(
        protected ClassIndex $classIndex,
        protected array $classes,
        protected string $basePath
    ) {
    }

    public function isProjectClass(string $fqcn): bool
    {
        return isset($this->classes[$fqcn]);
    }

    public function find(string $fqcn): ?IndexedClass
    {
        return $this->classes[$fqcn] ?? $this->classIndex->resolveFromVendor($fqcn, $this->basePath);
    }

    /**
     * The parsed class, with every name resolved. Null when its file is
     * missing or does not parse.
     */
    public function node(string $fqcn): ?Stmt\Class_
    {
        if (!array_key_exists($fqcn, $this->nodes)) {
            $class = $this->find($fqcn);
            $this->nodes[$fqcn] = $class === null ? null : $this->parse($class);
        }

        return $this->nodes[$fqcn];
    }

    /**
     * The class and its parents, nearest first, as far as their source can be found.
     *
     * @return IndexedClass[]
     */
    public function lineage(string $fqcn): array
    {
        $lineage = [];
        $next = $fqcn;

        while ($next !== null && !isset($lineage[$next])) {
            $class = $this->find($next);

            if ($class === null) {
                break;
            }

            $lineage[$next] = $class;
            $next = $class->parentClass;
        }

        return array_values($lineage);
    }

    /**
     * @return string[] Interfaces the class or any parent names
     */
    public function interfaces(string $fqcn): array
    {
        return array_values(array_unique(array_merge(
            [],
            ...array_map(fn(IndexedClass $class) => $class->implements, $this->lineage($fqcn))
        )));
    }

    /**
     * @return string[] Traits the class or any parent uses
     */
    public function traits(string $fqcn): array
    {
        return array_values(array_unique(array_merge(
            [],
            ...array_map(fn(IndexedClass $class) => $class->traits, $this->lineage($fqcn))
        )));
    }

    /**
     * The method the class would run: its own, or the nearest parent's.
     */
    public function method(string $fqcn, string $name): ?Stmt\ClassMethod
    {
        foreach ($this->lineage($fqcn) as $class) {
            $method = $this->node($class->fqcn)?->getMethod($name);

            if ($method !== null) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The expression a class constant holds, in the class or its nearest parent.
     */
    public function constant(string $fqcn, string $name): ?Expr
    {
        foreach ($this->lineage($fqcn) as $class) {
            foreach ($this->node($class->fqcn)?->getConstants() ?? [] as $group) {
                foreach ($group->consts as $constant) {
                    if ($constant->name->name === $name) {
                        return $constant->value;
                    }
                }
            }
        }

        return null;
    }

    protected function parse(IndexedClass $class): ?Stmt\Class_
    {
        // A class found through Composer's maps carries an absolute path when it lives outside the project.
        $file = str_starts_with($class->file, '/') ? $class->file : rtrim($this->basePath, '/') . '/' . $class->file;
        $code = is_file($file) ? file_get_contents($file) : false;

        if ($code === false) {
            return null;
        }

        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);
        } catch (\Throwable $e) {
            return null;
        }

        if ($ast === null) {
            return null;
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        foreach ((new NodeFinder())->findInstanceOf($traverser->traverse($ast), Stmt\Class_::class) as $node) {
            if ($node->namespacedName !== null && $node->namespacedName->toString() === $class->fqcn) {
                return $node;
            }
        }

        return null;
    }
}
