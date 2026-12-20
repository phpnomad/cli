<?php

namespace PHPNomad\Cli\Tests\Support;

use PHPNomad\Cli\Application;
use PHPNomad\Cli\Indexer\Models\ProjectIndex;
use PHPNomad\Cli\Indexer\ProjectIndexer;
use PHPNomad\Cli\Support\NullOutputStrategy;

/**
 * A throwaway project on disk, indexed the way the CLI indexes a real one.
 */
final class ProjectFixture
{
    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir() . '/phpnomad-project-' . uniqid('', true);
        mkdir($this->path, 0755, true);
    }

    public function write(string $file, string $contents): self
    {
        $target = $this->path . '/' . $file;

        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }

        file_put_contents($target, $contents);

        return $this;
    }

    /**
     * An initializer that registers one controller, named after it.
     */
    public function initializer(string $name, string $extra = ''): self
    {
        return $this->write("lib/$name/Initializer.php", <<<PHP
            <?php
            namespace Shop\\$name;
            use PHPNomad\\Rest\\Interfaces\\HasControllers;
            class Initializer implements HasControllers {
                public function getControllers(): array { return [List$name::class]; }
                $extra
            }
            PHP)->write("lib/$name/List$name.php", <<<PHP
            <?php
            namespace Shop\\$name;
            use PHPNomad\\Rest\\Interfaces\\Controller;
            class List$name implements Controller {
                public function getEndpoint(): string { return '/$name'; }
                public function getMethod(): string { return 'GET'; }
            }
            PHP);
    }

    /**
     * An application whose boot() holds the given statements.
     */
    public function application(string $boot, string $members = ''): self
    {
        return $this->write('lib/Application.php', <<<PHP
            <?php
            namespace Shop;
            use PHPNomad\\Loader\\Bootstrapper;
            class Application {
                public function boot(array \$extra = []): void { $boot }
                $members
            }
            PHP);
    }

    public function index(): ProjectIndex
    {
        return $this->indexer()->index($this->path, new NullOutputStrategy());
    }

    public function indexer(): ProjectIndexer
    {
        $application = new Application();
        $application->boot();

        return $application->getContainer()->get(ProjectIndexer::class);
    }

    public function remove(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->path);
    }
}
