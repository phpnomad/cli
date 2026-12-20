<?php

namespace PHPNomad\Cli\Tests\Indexer;

use PHPNomad\Cli\Indexer\Models\InitializerReference;
use PHPNomad\Cli\Indexer\Models\ProjectIndex;
use PHPNomad\Cli\Tests\Support\ProjectFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An initializer the boot walk misses makes everything it registers look
 * unregistered, so these pin the ways a project can build its list.
 */
class BootListTest extends TestCase
{
    private ProjectFixture $project;

    protected function setUp(): void
    {
        $this->project = new ProjectFixture();

        foreach (['Orders', 'Stock', 'Mail'] as $name) {
            $this->project->initializer($name);
        }
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function listShapes(): array
    {
        $load = '(new Bootstrapper($this->container, ...$list))->load();';

        return [
            'array_merge of literals and a method' => [
                '$list = array_merge([new Orders\Initializer()], $this->rest()); ' . $load,
                'private function rest(): array { return [new Stock\Initializer(), new Mail\Initializer()]; }',
            ],
            'spread inside a returned array' => [
                '$list = $this->all(); ' . $load,
                'private function all(): array { return [new Orders\Initializer(), ...$this->rest()]; }
                 private function rest(): array { return [new Stock\Initializer(), new Mail\Initializer()]; }',
            ],
            'a choice between two lists' => [
                '$list = [new Orders\Initializer(), ...($this->live() ? [new Stock\Initializer()] : [new Mail\Initializer()])]; ' . $load,
                '',
            ],
            'a method with an early return' => [
                '$list = [new Orders\Initializer(), ...$this->queue()]; ' . $load,
                'private function queue(): array { if (!$this->live()) { return [new Stock\Initializer()]; } return [new Mail\Initializer()]; }',
            ],
            'entries added to a variable' => [
                '$list = [new Orders\Initializer()]; $list[] = new Stock\Initializer(); if ($this->live()) { array_push($list, new Mail\Initializer()); } ' . $load,
                '',
            ],
            'a list built from itself' => [
                '$list = [new Orders\Initializer()]; $list = array_merge($list, [new Stock\Initializer(), new Mail\Initializer()]); ' . $load,
                '',
            ],
            'a property filled in the constructor' => [
                '$list = $this->initializers; ' . $load,
                'private array $initializers = []; public function __construct() { $this->initializers = [new Orders\Initializer(), new Stock\Initializer()]; $this->initializers[] = new Mail\Initializer(); }',
            ],
            'class names constructed in a loop' => [
                '$list = []; foreach ([Orders\Initializer::class, Stock\Initializer::class, Mail\Initializer::class] as $class) { $list[] = new $class(); } ' . $load,
                '',
            ],
            'a bootstrapper inside a condition' => [
                '$list = [new Orders\Initializer(), new Stock\Initializer(), new Mail\Initializer()]; if ($this->live()) { ' . $load . ' }',
                '',
            ],
        ];
    }

    #[DataProvider('listShapes')]
    public function testEveryInitializerInTheListIsReached(string $boot, string $members): void
    {
        $index = $this->project->application($boot, $members)->index();

        $this->assertEqualsCanonicalizing(
            ['Shop\Orders\Initializer', 'Shop\Stock\Initializer', 'Shop\Mail\Initializer'],
            array_keys($index->initializers)
        );
        $this->assertCount(3, $index->resolvedControllers);
        $this->assertSame([], $this->unresolved($index));
    }

    public function testInitializersHeldInObjectsAreReachedThroughTheClassesThatConstructThem(): void
    {
        $this->project
            ->write('lib/Catalog.php', '<?php namespace Shop; class Catalog { public function __construct(private Edition $edition) {} public function forDomain(string $domain): array { return $this->edition->find($domain); } }')
            ->write('lib/Edition.php', '<?php namespace Shop; class Edition { public function modules(): array { return [new Orders\Module(), new Stock\Module()]; } }')
            ->write('lib/Orders/Module.php', '<?php namespace Shop\Orders; class Module { public function initializers(): array { return [new Initializer()]; } }')
            ->write('lib/Stock/Module.php', '<?php namespace Shop\Stock; class Module { public function initializers(): array { return [new Initializer()]; } }');

        $index = $this->project->application(
            '(new Bootstrapper($this->container, new Mail\Initializer(), ...$this->catalog()->forDomain("orders")))->load();',
            'private function catalog(): Catalog { return new Catalog(new Edition()); }'
        )->index();

        $sources = [];

        foreach ($index->applications[0]->getAllInitializerReferences() as $reference) {
            $sources[$reference->fqcn] = $reference->source;
        }

        $this->assertSame([
            'Shop\Mail\Initializer' => 'inline',
            'Shop\Orders\Initializer' => 'via Shop\Orders\Module',
            'Shop\Stock\Initializer' => 'via Shop\Stock\Module',
        ], $sources);
    }

    public function testAnInitializerThatLoadsOthersBringsThemIn(): void
    {
        $this->project->write('lib/Loader.php', '<?php namespace Shop; use PHPNomad\Loader\Interfaces\Loadable; use PHPNomad\Loader\Traits\CanLoadInitializers;
            class Loader implements Loadable { use CanLoadInitializers;
                public function __construct() { $this->initializers = [new Orders\Initializer(), new Stock\Initializer()]; }
                public function load(): void { $this->loadInitializers(); } }');

        $index = $this->project->application('(new Bootstrapper($this->container, new Loader(), new Mail\Initializer()))->load();')->index();

        $this->assertSame(
            ['Shop\Loader', 'Shop\Orders\Initializer', 'Shop\Stock\Initializer', 'Shop\Mail\Initializer'],
            array_keys($index->initializers)
        );
    }

    public function testAListThatOnlyTheCallerKnowsIsReportedAsUnresolved(): void
    {
        $index = $this->project->application('(new Bootstrapper($this->container, new Orders\Initializer(), ...$extra))->load();')->index();

        $this->assertSame(['Shop\Orders\Initializer'], array_keys($index->initializers));
        $this->assertSame(['$extra'], $this->unresolved($index));
    }

    public function testAListMethodMayMergeAndChooseToo(): void
    {
        $this->project->write('lib/Events/Initializer.php', '<?php namespace Shop\Events;
            use PHPNomad\Events\Interfaces\HasListeners;
            class Initializer implements HasListeners {
                public function getListeners(): array {
                    return array_merge([OrderPlaced::class => Receipt::class], $this->live() ? [OrderPlaced::class => [Ledger::class]] : []);
                } }');

        $index = $this->project->application('(new Bootstrapper($this->container, new Events\Initializer()))->load();')->index();

        $this->assertSame(
            ['Shop\Events\OrderPlaced' => ['Shop\Events\Receipt', 'Shop\Events\Ledger']],
            $index->initializers['Shop\Events\Initializer']->listeners
        );
    }

    public function testAnInitializerKeepsWhatItsParentRegisters(): void
    {
        $this->project->write('lib/Orders/ProInitializer.php', '<?php namespace Shop\Orders; class ProInitializer extends Initializer {}');

        $index = $this->project->application('(new Bootstrapper($this->container, new Orders\ProInitializer()))->load();')->index();

        $this->assertSame(['Shop\Orders\ListOrders'], array_keys($index->resolvedControllers));
    }

    public function testAControllerTakesItsRouteAndMiddlewareFromItsParent(): void
    {
        $this->project
            ->write('lib/Orders/ManagesOrder.php', '<?php namespace Shop\Orders; use PHPNomad\Rest\Interfaces\Controller; use PHPNomad\Rest\Interfaces\HasMiddleware;
                abstract class ManagesOrder implements Controller, HasMiddleware {
                    protected const BASE = "/orders";
                    public function getEndpoint(): string { return self::BASE . "/{id}"; } }')
            ->write('lib/Orders/ListOrders.php', '<?php namespace Shop\Orders; use PHPNomad\Http\Enums\Method;
                class ListOrders extends ManagesOrder { public function getMethod(): string { return Method::Delete; } }');

        $index = $this->project->application('(new Bootstrapper($this->container, new Orders\Initializer()))->load();')->index();
        $route = $index->resolvedControllers['Shop\Orders\ListOrders'];

        $this->assertSame('/orders/{id}', $route->endpoint);
        $this->assertSame('DELETE', $route->method);
        $this->assertTrue($route->hasMiddleware);
    }

    /**
     * @return string[]
     */
    private function unresolved(ProjectIndex $index): array
    {
        return array_values(array_map(
            fn(InitializerReference $reference) => $reference->source,
            array_filter($index->applications[0]->getAllInitializerReferences(), fn(InitializerReference $reference) => $reference->isDynamic)
        ));
    }
}
