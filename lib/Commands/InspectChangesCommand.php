<?php

namespace PHPNomad\Cli\Commands;

use PHPNomad\Cli\Indexer\ChangeFacts;
use PHPNomad\Cli\Indexer\ProjectIndexer;
use PHPNomad\Cli\Support\GitChanges;
use PHPNomad\Cli\Support\NullOutputStrategy;
use PHPNomad\Console\Interfaces\Command;
use PHPNomad\Console\Interfaces\Input;
use PHPNomad\Console\Interfaces\OutputStrategy;

class InspectChangesCommand implements Command
{
    public function __construct(
        protected OutputStrategy $output,
        protected ProjectIndexer $indexer,
        protected ChangeFacts $facts,
        protected GitChanges $git
    ) {
    }

    public function getSignature(): string
    {
        return 'inspect:changes '
            . '{--path=./:Target project path} '
            . '{--since=:A git ref to compare the working copy with} '
            . '{--format=list:Output format — list or json}';
    }

    public function getDescription(): string
    {
        return 'Say what a change did to routes, tables, events, bindings and constructors';
    }

    public function handle(Input $input): int
    {
        $path = realpath((string) $input->getParam('path'));
        $since = (string) $input->getParam('since');
        $format = (string) $input->getParam('format');

        if ($path === false || !is_dir($path)) {
            $this->output->error('Path does not exist: ' . $input->getParam('path'));
            return 1;
        }

        if (!in_array($format, ['list', 'json'], true)) {
            $this->output->error('Unsupported format: ' . $format . '. Expected list or json.');
            return 1;
        }

        $before = sys_get_temp_dir() . '/phpnomad-before-' . uniqid('', true);
        mkdir($before, 0700);

        try {
            if (!$this->git->checkoutBefore($path, $since, $before)) {
                $this->output->error("Git could not read $path as it was at --since=$since.");
                return 1;
            }

            // Both sides are read against the dependencies installed now.
            if (is_dir("$path/vendor") && !file_exists("$before/vendor")) {
                symlink("$path/vendor", "$before/vendor");
            }

            $quiet = new NullOutputStrategy();
            $facts = $this->facts->between($this->indexer->index($before, $quiet), $this->indexer->index($path, $quiet));
        } finally {
            $this->remove($before);
        }

        if ($format === 'json') {
            $this->output->writeln((string) json_encode($facts, JSON_UNESCAPED_SLASHES));
            return 0;
        }

        if ($facts === []) {
            $this->output->writeln('No change to routes, tables, events, bindings or constructors, and no class left unused.');
            return 0;
        }

        foreach ($facts as $fact) {
            $this->output->writeln(
                $fact['kind'] . ': ' . $fact['subject']
                . ($fact['detail'] === '' ? '' : ', ' . $fact['detail'])
                . ($fact['file'] === null ? '' : ' (' . $fact['file'] . ')')
            );
        }

        return 0;
    }

    protected function remove(string $path): void
    {
        // A link is removed as a link. What it points to is the real project's.
        if (is_link($path) || !is_dir($path)) {
            unlink($path);
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->remove("$path/$entry");
        }

        rmdir($path);
    }
}
