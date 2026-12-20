<?php

namespace PHPNomad\Cli\Indexer;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/**
 * Names the test files that mention what a set of files declares.
 *
 * A test counts when it names one of the classes, in code, in a string or in a
 * doc comment, or when it uses a test helper that does. A test that reaches a
 * class only through other code isn't found.
 */
class TestFinder
{
    protected const TEST_SUFFIX = 'Test.php';

    /** @var array<string, array<string, true>> Names used in each test file read so far */
    protected array $used = [];

    /**
     * @param array<string, string> $changed Source of each changed file, keyed by its path under $path
     * @return string[] Test files under $path, the closest to the change first
     */
    public function find(string $path, array $changed): array
    {
        $path = rtrim($path, '/');
        $this->used = [];
        /** @var array<string, int[]> $tests */
        $tests = [];
        $names = [];

        foreach ($changed as $file => $code) {
            if (str_ends_with($file, self::TEST_SUFFIX)) {
                if (is_file($path . '/' . $file)) {
                    $tests[$file] = [-1];
                }
                continue;
            }

            foreach ($this->declaredIn($code) as $name) {
                $names[$name] = true;
            }
        }

        if ($names === []) {
            return $this->closestFirst($tests);
        }

        $sources = $this->testSources($path);
        $shortNames = array_unique(array_map(fn(string $name) => $this->shortName($name), array_keys($names)));
        $distance = 0;

        // A helper that names a changed class stands for it, and one helper
        // can use another, so each round looks only for what the last one added.
        for ($round = array_keys($names); $round !== []; $round = array_keys($added)) {
            $added = [];
            $distance++;

            foreach ($sources as $file => $code) {
                if (isset($tests[$file]) || !$this->mentions($file, $code, $round)) {
                    continue;
                }

                $tests[$file] = $this->rank($file, $code, $distance, $shortNames);

                if (!str_ends_with($file, self::TEST_SUFFIX)) {
                    foreach ($this->declaredIn($code) as $name) {
                        $added[$name] = true;
                    }
                }
            }
        }

        return $this->closestFirst(array_filter(
            $tests,
            fn(string $file) => str_ends_with($file, self::TEST_SUFFIX),
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * Lower is closer. A test that mentions a changed class comes before one
     * that only uses a helper that does. Then comes the test named after the
     * class, and then the one that names changed classes most often.
     *
     * @param string[] $shortNames
     * @return int[]
     */
    protected function rank(string $file, string $code, int $distance, array $shortNames): array
    {
        $test = basename($file, self::TEST_SUFFIX);
        $namedAfter = array_filter($shortNames, fn(string $name) => str_starts_with($test, $name));
        $mentions = array_sum(array_map(fn(string $name) => substr_count($code, $name), $shortNames));

        return [$distance, $namedAfter === [] ? 1 : 0, -$mentions];
    }

    protected function shortName(string $name): string
    {
        return substr((string) strrchr('\\' . $name, '\\'), 1);
    }

    /**
     * @return array<string, string> Source of every PHP file in a tests folder, keyed by path
     */
    protected function testSources(string $path): array
    {
        $sources = [];
        $finder = (new Finder())->files()->name('*.php')->in($path)->exclude(['vendor', 'node_modules'])->path('#(^|/)[Tt]ests?/#');

        foreach ($finder as $file) {
            $sources[$file->getRelativePathname()] = $file->getContents();
        }

        return $sources;
    }

    /**
     * Every class, interface, trait and enum a file declares.
     *
     * @return string[]
     */
    protected function declaredIn(string $code): array
    {
        $names = [];

        foreach ((new NodeFinder())->findInstanceOf($this->parse($code), Node\Stmt\ClassLike::class) as $declared) {
            if ($declared->namespacedName !== null) {
                $names[] = $declared->namespacedName->toString();
            }
        }

        return $names;
    }

    /**
     * @param string[] $names
     */
    protected function mentions(string $file, string $code, array $names): bool
    {
        $named = false;

        foreach ($names as $name) {
            $short = $this->shortName($name);

            if (!str_contains($code, $short)) {
                continue;
            }

            $named = true;

            // The full name, as in `use`, a string or a doc comment. Inside a
            // double-quoted string each backslash may be written twice.
            foreach ([$name, str_replace('\\', '\\\\', $name)] as $written) {
                if (str_contains($code, $written) && preg_match('/(?<!\w)' . preg_quote($written, '/') . '(?![\w\\\\])/', $code) === 1) {
                    return true;
                }
            }
        }

        // What is left is a short name that the file's namespace or an import completes.
        return $named && array_intersect_key(array_flip($names), $this->namesUsedIn($file, $code)) !== [];
    }

    /**
     * Every name a test file uses in code, resolved. Kept, as a helper found
     * later sends the search back through the same files.
     *
     * @return array<string, true>
     */
    protected function namesUsedIn(string $file, string $code): array
    {
        if (!isset($this->used[$file])) {
            $this->used[$file] = [];

            $ast = $this->parse($code);

            foreach ((new NodeFinder())->findInstanceOf($ast, Node\Name::class) as $name) {
                $this->used[$file][$name->toString()] = true;
            }

            // `use Shop\{Order, Item}` writes neither full name out.
            foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\GroupUse::class) as $group) {
                foreach ($group->uses as $import) {
                    $this->used[$file][$group->prefix->toString() . '\\' . $import->name->toString()] = true;
                }
            }
        }

        return $this->used[$file];
    }

    /**
     * @return Node[]
     */
    protected function parse(string $code): array
    {
        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);
        } catch (\Throwable $e) {
            return [];
        }

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new NameResolver());

        return $ast === null ? [] : $traverser->traverse($ast);
    }

    /**
     * @param array<string, int[]> $tests Ranks keyed by file
     * @return string[]
     */
    protected function closestFirst(array $tests): array
    {
        uksort($tests, fn(string $a, string $b) => [$tests[$a], $a] <=> [$tests[$b], $b]);

        return array_keys($tests);
    }
}
