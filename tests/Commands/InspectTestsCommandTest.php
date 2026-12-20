<?php

namespace PHPNomad\Cli\Tests\Commands;

use PHPNomad\Cli\Commands\InspectTestsCommand;
use PHPNomad\Cli\Indexer\TestFinder;
use PHPNomad\Cli\Support\GitChanges;
use PHPNomad\Cli\Tests\Support\FakeInput;
use PHPNomad\Cli\Tests\Support\FakeOutput;
use PHPNomad\Cli\Tests\Support\ProjectFixture;
use PHPUnit\Framework\TestCase;

class InspectTestsCommandTest extends TestCase
{
    private ProjectFixture $project;

    protected function setUp(): void
    {
        $this->project = (new ProjectFixture())
            ->write('lib/Orders/Ledger.php', '<?php namespace Shop\Orders; class Ledger {}')
            ->write('lib/Stock/Ledger.php', '<?php namespace Shop\Stock; class Ledger {}')
            ->write('lib/Orders/Priced.php', '<?php namespace Shop\Orders; interface Priced {}')
            ->write('tests/Orders/LedgerTest.php', '<?php namespace Shop\Tests; use Shop\Orders\Ledger; class LedgerTest { function test() { new Ledger(); } }')
            ->write('tests/Stock/LedgerTest.php', '<?php namespace Shop\Tests; use Shop\Stock\Ledger; class StockLedgerTest { function test() { new Ledger(); } }')
            ->write('tests/Orders/SameNamespaceTest.php', '<?php namespace Shop\Orders; class SameNamespaceTest { function test() { new Ledger(); } }')
            ->write('tests/Orders/GroupedImportTest.php', '<?php namespace Shop\Tests; use Shop\Orders\{Ledger, Priced}; class GroupedImportTest { function test() { new Ledger(); } }')
            ->write('tests/Orders/QuotedTest.php', '<?php namespace Shop\Tests; class QuotedTest { const NAME = "Shop\\\\Orders\\\\Ledger"; }')
            ->write('tests/Traits/WithLedger.php', '<?php namespace Shop\Tests\Traits; trait WithLedger { function ledger() { return new \Shop\Orders\Ledger(); } }')
            ->write('tests/Traits/WithShop.php', '<?php namespace Shop\Tests\Traits; trait WithShop { use WithLedger; }')
            ->write('tests/FlowTest.php', '<?php namespace Shop\Tests; class FlowTest { use Traits\WithShop; }')
            ->write('tests/UnrelatedTest.php', '<?php namespace Shop\Tests; class UnrelatedTest { const WORD = "Ledger"; }');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testItNamesEveryTestThatMentionsTheChangedClass(): void
    {
        $this->assertSame([
            'tests/FlowTest.php',
            'tests/Orders/GroupedImportTest.php',
            'tests/Orders/LedgerTest.php',
            'tests/Orders/QuotedTest.php',
            'tests/Orders/SameNamespaceTest.php',
        ], $this->named(['files' => 'lib/Orders/Ledger.php']));
    }

    public function testTheClosestTestsComeFirst(): void
    {
        $this->project->write(
            'tests/Orders/ABusyTest.php',
            '<?php namespace Shop\Tests; use Shop\Orders\Ledger; class ABusyTest { function test() { new Ledger(); new Ledger(); Ledger::class; } }'
        );
        $named = $this->runInOrder(['files' => 'lib/Orders/Ledger.php']);

        // Named after the class, then the most mentions, and through a helper last.
        $this->assertSame(['tests/Orders/LedgerTest.php', 'tests/Orders/ABusyTest.php'], array_slice($named, 0, 2));
        $this->assertSame('tests/FlowTest.php', end($named));
    }

    public function testAnInterfaceCountsAndAChangedTestNamesItself(): void
    {
        $this->assertSame(
            ['tests/Orders/GroupedImportTest.php', 'tests/UnrelatedTest.php'],
            $this->named(['files' => 'lib/Orders/Priced.php, tests/UnrelatedTest.php, README.md'])
        );
    }

    public function testSinceReadsCommittedUncommittedNewAndDeletedFiles(): void
    {
        $this->git('init -q -b main');
        $this->git('add .');
        $this->commit();
        $this->git('checkout -q -b change');

        unlink($this->project->path . '/lib/Orders/Priced.php');
        $this->git('add -A');
        $this->commit();
        $this->project
            ->write('lib/Stock/Ledger.php', '<?php namespace Shop\Stock; class Ledger { public int $count = 0; }')
            ->write('lib/Mail/Outbox.php', '<?php namespace Shop\Mail; class Outbox {}')
            ->write('tests/OutboxTest.php', '<?php namespace Shop\Tests; use Shop\Mail\Outbox; class OutboxTest {}');

        $this->assertSame(
            ['tests/Orders/GroupedImportTest.php', 'tests/OutboxTest.php', 'tests/Stock/LedgerTest.php'],
            $this->named(['since' => 'main'])
        );
    }

    public function testItFailsRatherThanNamingNothing(): void
    {
        foreach ([
            [],
            ['since' => 'main', 'files' => 'lib/Orders/Ledger.php'],
            ['since' => 'no-such-branch'],
            ['since' => '--output=/tmp/x'],
            ['files' => 'lib/Orders/Missing.php'],
        ] as $params) {
            $this->assertSame(1, $this->runWith($params)[0], json_encode($params));
        }
    }

    /**
     * @param array<string, string> $params
     * @return string[]
     */
    private function named(array $params): array
    {
        $tests = $this->runInOrder($params);
        sort($tests);

        return $tests;
    }

    /**
     * @param array<string, string> $params
     * @return string[]
     */
    private function runInOrder(array $params): array
    {
        [$code, $output] = $this->runWith($params + ['format' => 'json']);
        $this->assertSame(0, $code, $output);

        return json_decode($output, true)['tests'];
    }

    /**
     * @param array<string, string> $params
     * @return array{int, string}
     */
    private function runWith(array $params): array
    {
        $output = new FakeOutput();
        $command = new InspectTestsCommand($output, new TestFinder(), new GitChanges());
        $code = $command->handle(new FakeInput($params + ['path' => $this->project->path, 'since' => '', 'files' => '', 'format' => 'list']));

        return [$code, trim($output->text())];
    }

    private function commit(): void
    {
        $this->git('-c user.name=Test -c user.email=test@example.com -c commit.gpgsign=false commit -q -m change');
    }

    private function git(string $command): void
    {
        exec('git -C ' . escapeshellarg($this->project->path) . ' ' . $command . ' 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
    }
}
