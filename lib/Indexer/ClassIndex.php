<?php

namespace PHPNomad\Cli\Indexer;

use PHPNomad\Cli\Indexer\Models\ConstructorParam;
use PHPNomad\Cli\Indexer\Models\IndexedClass;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

class ClassIndex
{
    protected const NO_EXTENSION = '/^[^.]+$/';

    /** @var array<string, IndexedClass> */
    protected array $vendorCache = [];

    /** @var array<string, string[]> Names used by each trait of the project, keyed by FQCN */
    protected array $traitReferences = [];

    /** @var array<string, string[]> Names used by code that belongs to no class, keyed by file */
    protected array $looseReferences = [];

    /**
     * Scan PHP files in a directory and build a class index.
     *
     * @return array<string, IndexedClass> Keyed by FQCN
     */
    public function build(string $path, bool $includeVendor = false): array
    {
        $finder = new Finder();
        $finder->files()->name(['*.php', self::NO_EXTENSION])->in($path);

        if (!$includeVendor) {
            $finder->exclude(['vendor', 'tests', 'node_modules']);
        } else {
            $finder->exclude(['tests', 'node_modules']);
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $index = [];
        $this->traitReferences = [];
        $this->looseReferences = [];

        foreach ($finder as $file) {
            $code = $file->getContents();

            // Scripts such as bin/console often have no extension, and say what runs them.
            if ($file->getExtension() !== 'php' && preg_match('/^#!.*\bphp/', $code) !== 1) {
                continue;
            }

            $relativePath = $this->relativePath($path, $file->getRealPath());
            $results = $this->parseFile($parser, $code, $relativePath);

            foreach ($results as $class) {
                $index[$class->fqcn] = $class;
            }
        }

        return array_map(fn(IndexedClass $class) => $this->withTraitReferences($class), $index);
    }

    /**
     * Names used by scripts, functions, enums and interfaces in the last build.
     *
     * @return array<string, string[]> Keyed by file
     */
    public function looseReferences(): array
    {
        return $this->looseReferences;
    }

    /**
     * A trait's code runs as the code of the class that uses it, so the names
     * it uses are the class's too.
     */
    protected function withTraitReferences(IndexedClass $class): IndexedClass
    {
        $names = array_fill_keys($class->references, true);
        $queue = $class->traits;
        $seen = [];

        while (($trait = array_pop($queue)) !== null) {
            if (isset($seen[$trait]) || !isset($this->traitReferences[$trait])) {
                continue;
            }

            $seen[$trait] = true;

            foreach ($this->traitReferences[$trait] as $name) {
                $names[$name] = true;
                $queue[] = $name;
            }
        }

        unset($names[$class->fqcn]);

        return new IndexedClass(
            $class->fqcn,
            $class->file,
            $class->line,
            $class->implements,
            $class->traits,
            $class->constructorParams,
            $class->isAbstract,
            $class->parentClass,
            $class->description,
            array_keys($names)
        );
    }

    /**
     * Resolve a single class from vendor using Composer's autoload classmap or PSR-4 map.
     */
    public function resolveFromVendor(string $fqcn, string $basePath): ?IndexedClass
    {
        if (isset($this->vendorCache[$fqcn])) {
            return $this->vendorCache[$fqcn];
        }

        $basePath = rtrim($basePath, '/');
        $filePath = $this->resolveVendorFilePath($fqcn, $basePath);

        if ($filePath === null || !file_exists($filePath)) {
            return null;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $relativePath = $this->relativePath($basePath, $filePath);
        $code = file_get_contents($filePath);

        if ($code === false) {
            return null;
        }

        $results = $this->parseFile($parser, $code, $relativePath);

        foreach ($results as $class) {
            $this->vendorCache[$class->fqcn] = $class;

            if ($class->fqcn === $fqcn) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Try to find a file path for a class using classmap first, then PSR-4.
     */
    protected function resolveVendorFilePath(string $fqcn, string $basePath): ?string
    {
        // Try classmap first
        $classmapFile = $basePath . '/vendor/composer/autoload_classmap.php';

        if (file_exists($classmapFile)) {
            $classmap = require $classmapFile;

            if (isset($classmap[$fqcn])) {
                return $classmap[$fqcn];
            }
        }

        // Fall back to PSR-4
        $psr4File = $basePath . '/vendor/composer/autoload_psr4.php';

        if (!file_exists($psr4File)) {
            return null;
        }

        $psr4 = require $psr4File;

        foreach ($psr4 as $namespace => $dirs) {
            $namespace = rtrim($namespace, '\\');

            if (!str_starts_with($fqcn, $namespace . '\\')) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($fqcn, strlen($namespace) + 1)) . '.php';

            foreach ($dirs as $dir) {
                $file = rtrim($dir, '/') . '/' . $relative;

                if (file_exists($file)) {
                    return $file;
                }
            }
        }

        return null;
    }

    /**
     * Parse a PHP file and extract all class declarations.
     *
     * @return IndexedClass[]
     */
    protected function parseFile(Parser $parser, string $code, string $relativePath): array
    {
        try {
            $ast = $parser->parse($code);
        } catch (\Throwable $e) {
            return [];
        }

        if ($ast === null) {
            return [];
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());
        $ast = $traverser->traverse($ast);

        $nodeFinder = new NodeFinder();
        $classes = $nodeFinder->findInstanceOf($ast, Stmt\Class_::class);
        $results = [];

        foreach ($nodeFinder->findInstanceOf($ast, Stmt\Trait_::class) as $trait) {
            if ($trait->namespacedName !== null) {
                $name = $trait->namespacedName->toString();
                $this->traitReferences[$name] = $this->referencesIn($trait, $name);
            }
        }

        $loose = $this->namesOutsideClasses($ast);

        if ($loose !== []) {
            $this->looseReferences[$relativePath] = $loose;
        }

        foreach ($classes as $classNode) {
            $result = $this->indexClassNode($classNode, $relativePath);

            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    protected function indexClassNode(Stmt\Class_ $classNode, string $file): ?IndexedClass
    {
        if ($classNode->namespacedName === null) {
            return null;
        }

        $fqcn = $classNode->namespacedName->toString();

        $implements = [];
        foreach ($classNode->implements as $interface) {
            $implements[] = $interface->toString();
        }

        $traits = [];
        foreach ($classNode->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                $traits[] = $trait->toString();
            }
        }

        $constructorParams = [];
        $constructor = $classNode->getMethod('__construct');

        if ($constructor !== null) {
            foreach ($constructor->params as $param) {
                $type = null;
                $isBuiltin = true;

                if ($param->type !== null) {
                    if ($param->type instanceof Node\Name) {
                        $type = $param->type->toString();
                        $isBuiltin = false;
                    } elseif ($param->type instanceof Node\Identifier) {
                        $type = $param->type->name;
                        $isBuiltin = true;
                    }
                }

                if (!$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
                    continue;
                }

                $constructorParams[] = new ConstructorParam(
                    $param->var->name,
                    $type,
                    $isBuiltin
                );
            }
        }

        $parentClass = null;

        if ($classNode->extends !== null) {
            $parentClass = $classNode->extends->toString();
        }

        $description = $this->extractDescription($classNode);

        return new IndexedClass(
            $fqcn,
            $file,
            $classNode->getStartLine(),
            $implements,
            $traits,
            $constructorParams,
            $classNode->isAbstract(),
            $parentClass,
            $description,
            $this->referencesIn($classNode, $fqcn)
        );
    }

    /**
     * @param Node|Node[] $nodes
     * @return string[]
     */
    protected function namesIn(Node|array $nodes): array
    {
        return array_map(
            fn(Node\Name $name) => $name->toString(),
            (new NodeFinder())->findInstanceOf($nodes, Node\Name::class)
        );
    }

    /**
     * An import on its own is not a use, so `use` statements are left out.
     *
     * @param Node[] $statements
     * @return string[]
     */
    protected function namesOutsideClasses(array $statements): array
    {
        $names = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_) {
                $names = array_merge($names, $this->namesOutsideClasses($statement->stmts));
            } elseif (
                !$statement instanceof Stmt\Class_
                && !$statement instanceof Stmt\Trait_
                && !$statement instanceof Stmt\Use_
                && !$statement instanceof Stmt\GroupUse
            ) {
                $names = array_merge($names, $this->namesIn($statement));
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Every name the code of a class or trait uses, apart from its own. Function and
     * constant names come along, and match no class later.
     *
     * @return string[]
     */
    protected function referencesIn(Stmt\ClassLike $node, string $fqcn): array
    {
        $names = array_fill_keys($this->namesIn($node), true);

        unset($names[$fqcn], $names['self'], $names['static'], $names['parent']);

        return array_keys($names);
    }

    protected function extractDescription(Stmt\Class_ $classNode): ?string
    {
        $docComment = $classNode->getDocComment();

        if ($docComment === null) {
            return null;
        }

        $lines = explode("\n", $docComment->getText());

        foreach ($lines as $line) {
            $cleaned = trim(preg_replace('/^[\s\/*]+/', '', $line) ?? '');

            if ($cleaned !== '' && !str_starts_with($cleaned, '@')) {
                return $cleaned;
            }
        }

        return null;
    }

    protected function relativePath(string $basePath, string $absolutePath): string
    {
        $basePath = rtrim(realpath($basePath) ?: $basePath, '/') . '/';
        $absolutePath = realpath($absolutePath) ?: $absolutePath;

        if (str_starts_with($absolutePath, $basePath)) {
            return substr($absolutePath, strlen($basePath));
        }

        return $absolutePath;
    }
}
