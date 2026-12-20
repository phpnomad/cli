<?php

namespace PHPNomad\Cli\Support;

/**
 * Reads what a working copy changed since a commit, through git.
 */
class GitChanges
{
    /**
     * Files changed since the point where HEAD left $ref: committed, not yet
     * committed, and new files git doesn't track yet. Deleted files are
     * included, and a rename counts as a delete and an add.
     *
     * @return ?string[] Paths relative to $path, or null when git can't answer
     */
    public function since(string $path, string $ref): ?array
    {
        $base = $this->base($path, $ref);

        if ($base === null) {
            return null;
        }

        $changed = $this->git($path, ['diff', '--name-only', '--no-renames', '--relative', $base]);
        $untracked = $this->git($path, ['ls-files', '--others', '--exclude-standard']);

        return $changed === null || $untracked === null
            ? null
            : array_values(array_unique(array_merge($changed, $untracked)));
    }

    /**
     * A file as it was where HEAD left $ref. Null when it wasn't there.
     */
    public function contentsBefore(string $path, string $ref, string $file): ?string
    {
        $base = $this->base($path, $ref);
        $lines = $base === null ? null : $this->git($path, ['show', $base . ':./' . $file]);

        return $lines === null ? null : implode("\n", $lines);
    }

    /**
     * Write the whole project as it was where HEAD left $ref into an empty directory.
     */
    public function checkoutBefore(string $path, string $ref, string $directory): bool
    {
        $base = $this->base($path, $ref);

        if ($base === null) {
            return false;
        }

        $command = 'set -o pipefail; git -C ' . escapeshellarg($path) . ' archive ' . escapeshellarg($base)
            . ' | tar -x -C ' . escapeshellarg($directory);
        exec('bash -c ' . escapeshellarg($command) . ' 2>/dev/null', $output, $code);

        return $code === 0;
    }

    protected function base(string $path, string $ref): ?string
    {
        // A value that starts with a dash would reach git as an option.
        if ($ref === '' || str_starts_with($ref, '-')) {
            return null;
        }

        return $this->git($path, ['merge-base', $ref, 'HEAD'])[0] ?? null;
    }

    /**
     * @param string[] $args
     * @return ?string[] Output lines, or null when git fails
     */
    protected function git(string $path, array $args): ?array
    {
        $command = implode(' ', array_map('escapeshellarg', ['git', '-C', $path, '-c', 'core.quotePath=false', ...$args]));
        exec($command . ' 2>/dev/null', $output, $code);

        return $code === 0 ? $output : null;
    }
}
