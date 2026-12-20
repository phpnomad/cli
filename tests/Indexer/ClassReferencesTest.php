<?php

namespace PHPNomad\Cli\Tests\Indexer;

use PHPNomad\Cli\Indexer\Models\GraphEdge;
use PHPNomad\Cli\Indexer\Models\OrphanEntry;
use PHPNomad\Cli\Indexer\Models\ProjectIndex;
use PHPNomad\Cli\Tests\Support\ProjectFixture;
use PHPUnit\Framework\TestCase;

/**
 * Classes used only inside a method body, with no wiring between the two.
 */
class ClassReferencesTest extends TestCase
{
    private ProjectFixture $project;

    protected function setUp(): void
    {
        $this->project = (new ProjectFixture())
            ->write('lib/Shop.php', '<?php namespace App; class Shop { function open(): ?Receipt { Prices::load(); return (new Till())->ring(strlen("a")); } }')
            ->write('lib/Till.php', '<?php namespace App; class Till { function ring(int $n) { return self::class; } }')
            ->write('lib/Prices.php', '<?php namespace App; class Prices { static function load() {} }')
            ->write('lib/Receipt.php', '<?php namespace App; class Receipt {}')
            ->write('lib/Forgotten.php', '<?php namespace App; class Forgotten { function f() { return new Till(); } }')
            ->write('lib/Counts.php', '<?php namespace App; trait Counts { use Adds; }')
            ->write('lib/Adds.php', '<?php namespace App; trait Adds { function add() { return new Tally(); } }')
            ->write('lib/Tally.php', '<?php namespace App; class Tally {}')
            ->write('lib/Stockroom.php', '<?php namespace App; class Stockroom { use Counts; }');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testAUseInsideAMethodIsAnEdgeInBothDirections(): void
    {
        $index = $this->project->index();

        $this->assertSame(
            ['App\Prices', 'App\Receipt', 'App\Till'],
            $this->targets($index->dependencyMap, 'App\Shop', 'references')
        );
        $this->assertSame(['App\Forgotten', 'App\Shop'], $this->targets($index->dependentsMap, 'App\Till', 'referenced-by'));
    }

    public function testATraitsCodeCountsForTheClassThatUsesTheTrait(): void
    {
        $this->assertSame(
            ['App\Stockroom'],
            $this->targets($this->project->index()->dependentsMap, 'App\Tally', 'referenced-by')
        );
    }

    public function testCodeOutsideAnyClassGoesByItsFile(): void
    {
        $this->project
            ->write('public/index.php', '<?php use App\Shop; use App\Forgotten; (new Shop())->open();')
            ->write('bin/stock', "#!/usr/bin/env php\n<?php \\App\\Prices::load();")
            ->write('Makefile', 'stock: ; php bin/stock')
            ->write('lib/Size.php', '<?php namespace App; enum Size { case Small; function till(): Till { return new Till(); } }');
        $index = $this->project->index();

        $this->assertSame(['public/index.php'], $this->targets($index->dependentsMap, 'App\Shop', 'referenced-by'));
        $this->assertContains('bin/stock', $this->targets($index->dependentsMap, 'App\Prices', 'referenced-by'));
        $this->assertContains('lib/Size.php', $this->targets($index->dependentsMap, 'App\Till', 'referenced-by'));
        // An import with no use leaves the class unused.
        $this->assertSame(['App\Forgotten'], $this->orphans($index));
    }

    public function testOnlyAClassThatNothingUsesIsAnOrphan(): void
    {
        $this->assertSame(['App\Forgotten', 'App\Shop'], $this->orphans($this->project->index()));
    }

    /**
     * @param array<string, \PHPNomad\Cli\Indexer\Models\GraphNode> $map
     * @return string[]
     */
    private function targets(array $map, string $class, string $type): array
    {
        $edges = array_filter($map[$class]->edges ?? [], fn(GraphEdge $edge) => $edge->type === $type);
        $names = array_map(fn(GraphEdge $edge) => $edge->fqcn, $edges);
        sort($names);

        return $names;
    }

    /**
     * @return string[]
     */
    private function orphans(ProjectIndex $index): array
    {
        $names = array_map(fn(OrphanEntry $orphan) => $orphan->fqcn, $index->orphans);
        sort($names);

        return $names;
    }
}
