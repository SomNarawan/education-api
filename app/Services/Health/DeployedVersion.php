<?php

namespace App\Services\Health;

/**
 * Which code is running: the version set in config/app.php and the git commit.
 *
 * The commit is read from the .git files, so it is right after every
 * `git pull` without a build argument. Dockerfile.api copies only the files
 * needed for this (see .dockerignore).
 */
class DeployedVersion
{
    private const SHORT_HASH_LENGTH = 7;

    private readonly string $gitDirectory;

    public function __construct(?string $gitDirectory = null)
    {
        $this->gitDirectory = $gitDirectory ?? base_path('.git');
    }

    public function version(): string
    {
        return (string) config('app.version');
    }

    /** The short commit hash, or null when the code has no .git files. */
    public function commit(): ?string
    {
        $head = $this->read('HEAD');

        // A branch is checked out: HEAD names the ref that holds the hash.
        $hash = str_starts_with($head, 'ref: ')
            ? $this->refHash(substr($head, strlen('ref: ')))
            : $head;

        return preg_match('/^[0-9a-f]{40}/', $hash) === 1
            ? substr($hash, 0, self::SHORT_HASH_LENGTH)
            : null;
    }

    private function refHash(string $ref): string
    {
        $hash = $this->read($ref);

        if ($hash !== '') {
            return $hash;
        }

        // git moves refs that rarely change into this one file.
        $pattern = '/^([0-9a-f]{40}) '.preg_quote($ref, '/').'$/m';

        return preg_match($pattern, $this->read('packed-refs'), $match) === 1 ? $match[1] : '';
    }

    private function read(string $file): string
    {
        $path = "{$this->gitDirectory}/{$file}";

        return is_file($path) ? trim((string) file_get_contents($path)) : '';
    }
}
