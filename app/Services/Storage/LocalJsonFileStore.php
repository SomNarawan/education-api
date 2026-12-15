<?php

namespace App\Services\Storage;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;

/**
 * Reads and writes the JSON data files (study plans, calendars, generated
 * student data) on the disk named by filesystems.json_data_disk.
 */
class LocalJsonFileStore
{
    public function read(string $path): ?array
    {
        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        $payload = json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR);

        return is_array($payload) ? $payload : [];
    }

    /**
     * Replaces the file in one step on a local disk, so a reader never sees
     * a half-written file while a grade import rewrites it.
     */
    public function write(string $path, array $payload): void
    {
        $json = json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
        $disk = $this->disk();
        $disk->makeDirectory(dirname($path));

        if ($this->isLocal($disk)) {
            $target = $disk->path($path);
            $temporary = $target.'.'.bin2hex(random_bytes(6)).'.tmp';

            if (file_put_contents($temporary, $json, LOCK_EX) === false || ! rename($temporary, $target)) {
                @unlink($temporary);

                throw new RuntimeException("Unable to write {$path}");
            }

            return;
        }

        if (! $disk->put($path, $json)) {
            throw new RuntimeException("Unable to write {$path}");
        }
    }

    public function exists(string $path): bool
    {
        return $this->disk()->exists($path);
    }

    /**
     * The numbered files $path($from), $path($from + 1), … up to the first
     * that does not exist. Checks only those paths, unlike files(), whose
     * cost grows with everything else stored in the directory.
     *
     * @param  Closure(int): string  $path
     * @return list<string>
     */
    public function numberedFiles(Closure $path, int $from = 1): array
    {
        $disk = $this->disk();
        $paths = [];

        for ($number = $from; $disk->exists($path($number)); $number++) {
            $paths[] = $path($number);
        }

        return $paths;
    }

    /**
     * @return list<string>
     */
    public function files(string $directory): array
    {
        return array_values(array_filter(
            $this->disk()->files($directory),
            fn (string $path) => ! str_ends_with($path, '.tmp'),
        ));
    }

    /**
     * @return list<string>
     */
    public function allFiles(string $directory): array
    {
        return array_values(array_filter(
            $this->disk()->allFiles($directory),
            fn (string $path) => ! str_ends_with($path, '.tmp'),
        ));
    }

    /**
     * @param  string|list<string>  $paths
     */
    public function delete(string|array $paths): void
    {
        $this->disk()->delete($paths);
    }

    public function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.json_data_disk', 'local'));
    }

    private function isLocal(Filesystem $disk): bool
    {
        return $disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter;
    }
}
