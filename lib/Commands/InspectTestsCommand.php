<?php

namespace PHPNomad\Cli\Commands;

use PHPNomad\Cli\Indexer\TestFinder;
use PHPNomad\Cli\Support\GitChanges;
use PHPNomad\Console\Interfaces\Command;
use PHPNomad\Console\Interfaces\Input;
use PHPNomad\Console\Interfaces\OutputStrategy;

class InspectTestsCommand implements Command
{
    public function __construct(
        protected OutputStrategy $output,
        protected TestFinder $tests,
        protected GitChanges $git
    ) {
    }

    public function getSignature(): string
    {
        return 'inspect:tests {--path=./:Target project path} {--since=:Use the files changed since this git ref, such as origin/main} {--files=:Use these files instead, separated by commas} {--format=list:Output format — list or json}';
    }

    public function getDescription(): string
    {
        return 'Name the test files that cover a change';
    }

    public function handle(Input $input): int
    {
        $path = realpath((string) $input->getParam('path'));
        $since = (string) $input->getParam('since');
        $files = array_values(array_filter(array_map('trim', explode(',', (string) $input->getParam('files')))));
        $format = (string) $input->getParam('format');

        if ($path === false || !is_dir($path)) {
            $this->output->error('Path does not exist: ' . $input->getParam('path'));
            return 1;
        }

        if (!in_array($format, ['list', 'json'], true)) {
            $this->output->error('Unsupported format: ' . $format . '. Expected list or json.');
            return 1;
        }

        if (($since === '') === ($files === [])) {
            $this->output->error('Pass --since=<git ref> or --files=<file,file>, and not both.');
            return 1;
        }

        if ($files === []) {
            $files = $this->git->since($path, $since);

            if ($files === null) {
                $this->output->error("Git could not compare $path with $since.");
                return 1;
            }
        }

        $changed = [];
        $missing = [];

        foreach ($files as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }

            $code = is_file("$path/$file") ? file_get_contents("$path/$file") : false;

            // A deleted class can still have tests, so read it as it was.
            if ($code === false && $since !== '') {
                $code = $this->git->contentsBefore($path, $since, $file) ?? false;
            }

            if ($code === false) {
                $missing[] = $file;
                continue;
            }

            $changed[$file] = $code;
        }

        if ($missing !== []) {
            $this->output->error('Could not read: ' . implode(', ', $missing));
            return 1;
        }

        $tests = $this->tests->find($path, $changed);

        if ($format === 'json') {
            $this->output->writeln((string) json_encode(['changed' => array_keys($changed), 'tests' => $tests], JSON_UNESCAPED_SLASHES));
            return 0;
        }

        foreach ($tests as $test) {
            $this->output->writeln($test);
        }

        return 0;
    }
}
