<?php

namespace PHPNomad\Cli\Tests\Commands;

use PHPNomad\Cli\Commands\InspectChangesCommand;
use PHPNomad\Cli\Indexer\ChangeFacts;
use PHPNomad\Cli\Support\GitChanges;
use PHPNomad\Cli\Tests\Support\FakeInput;
use PHPNomad\Cli\Tests\Support\FakeOutput;
use PHPNomad\Cli\Tests\Support\ProjectFixture;
use PHPUnit\Framework\TestCase;

class InspectChangesCommandTest extends TestCase
{
    private ProjectFixture $project;

    protected function setUp(): void
    {
        $this->project = (new ProjectFixture())
            ->application('(new Bootstrapper($this->container, new \Shop\Orders\Initializer()))->load();')
            ->initializer('Orders')
            ->write('lib/Orders/Initializer.php', $this->initializerBinding('FileLedger'))
            ->write('lib/Orders/Ledger.php', '<?php namespace Shop\Orders; interface Ledger {}')
            ->write('lib/Orders/FileLedger.php', '<?php namespace Shop\Orders; class FileLedger implements Ledger { function __construct(private Clock $clock) {} }')
            ->write('lib/Orders/QuickLedger.php', '<?php namespace Shop\Orders; class QuickLedger implements Ledger {}')
            ->write('lib/Orders/Clock.php', '<?php namespace Shop\Orders; class Clock {}')
            ->write('lib/Orders/Placed.php', $this->event('public readonly int $orderId'))
            ->write('vendor/kept.txt', 'kept');
        $this->git('init -q -b main');
        $this->git('add . ":!vendor"');
        $this->git('-c user.name=Test -c user.email=test@example.com -c commit.gpgsign=false commit -q -m start');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testNothingChanged(): void
    {
        $this->project->write('README.md', 'words');

        $this->assertSame([], $this->facts());
    }

    public function testItSaysWhatChanged(): void
    {
        $this->project
            ->write('lib/Orders/Initializer.php', $this->initializerBinding('QuickLedger'))
            ->write('lib/Orders/ListOrders.php', '<?php namespace Shop\Orders; use PHPNomad\Rest\Interfaces\Controller; class ListOrders implements Controller { public function getEndpoint(): string { return "/orders"; } public function getMethod(): string { return "POST"; } }')
            ->write('lib/Orders/FileLedger.php', '<?php namespace Shop\Orders; class FileLedger implements Ledger { function __construct(private string $file) {} }')
            ->write('lib/Orders/Placed.php', $this->event('public readonly int $orderId, public readonly string $note'))
            ->write('lib/Orders/Cancel.php', '<?php namespace Shop\Orders; use PHPNomad\Rest\Interfaces\Controller; class Cancel implements Controller { public function getEndpoint(): string { return "/cancel"; } public function getMethod(): string { return "POST"; } }');

        $this->assertEqualsCanonicalizing([
            'route changed: Shop\Orders\ListOrders: GET /Orders is now POST /orders',
            'event payload changed: Shop\Orders\Placed: placed',
            'binding changed: Shop\Orders\Ledger: Shop\Orders\FileLedger is now Shop\Orders\QuickLedger',
            'constructor changed: Shop\Orders\FileLedger: gained string $file, lost Shop\Orders\Clock $clock. Classes that use it: 0',
            'new class nothing uses: Shop\Orders\Cancel: ',
            'class nothing uses any more: Shop\Orders\FileLedger: used before by Shop\Orders\Ledger, Shop\Orders\Initializer',
            'class nothing uses any more: Shop\Orders\Clock: used before by Shop\Orders\FileLedger',
        ], $this->facts());
    }

    public function testItLeavesNothingBehindAndKeepsTheRealVendorFolder(): void
    {
        $before = glob(sys_get_temp_dir() . '/phpnomad-before-*');
        $this->facts();

        $this->assertSame($before, glob(sys_get_temp_dir() . '/phpnomad-before-*'));
        $this->assertFileExists($this->project->path . '/vendor/kept.txt');
    }

    public function testARefGitCannotReadFails(): void
    {
        foreach (['', 'no-such-branch', '--output=/tmp/x'] as $since) {
            $this->assertSame(1, $this->handle($since)[0], $since);
        }
    }

    /**
     * @return string[]
     */
    private function facts(): array
    {
        [$code, $output] = $this->handle('main');
        $this->assertSame(0, $code, $output);

        return array_map(
            fn(array $fact) => "{$fact['kind']}: {$fact['subject']}: {$fact['detail']}",
            json_decode($output, true)
        );
    }

    /**
     * @return array{int, string}
     */
    private function handle(string $since): array
    {
        $output = new FakeOutput();
        $command = new InspectChangesCommand($output, $this->project->indexer(), new ChangeFacts(), new GitChanges());
        $code = $command->handle(new FakeInput(['path' => $this->project->path, 'since' => $since, 'format' => 'json']));

        return [$code, $output->text()];
    }

    private function initializerBinding(string $ledger): string
    {
        return '<?php namespace Shop\Orders; use PHPNomad\Rest\Interfaces\HasControllers; use PHPNomad\Loader\Interfaces\HasClassDefinitions; '
            . 'class Initializer implements HasControllers, HasClassDefinitions { '
            . 'public function getControllers(): array { return [ListOrders::class]; } '
            . "public function getClassDefinitions(): array { return [$ledger::class => Ledger::class]; } }";
    }

    private function event(string $params): string
    {
        return '<?php namespace Shop\Orders; use PHPNomad\Events\Interfaces\Event; class Placed implements Event { function __construct(' . $params . ') {} public static function getId(): string { return "placed"; } }';
    }

    private function git(string $command): void
    {
        exec('git -C ' . escapeshellarg($this->project->path) . ' ' . $command . ' 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
    }
}
