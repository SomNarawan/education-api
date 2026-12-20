<?php

namespace Tests\Unit\Services\Health;

use App\Services\Health\DeployedVersion;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DeployedVersionTest extends TestCase
{
    private const HASH = 'fa82648b5b6ec33c28ff4363da55a70e42300000';

    private string $gitDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gitDirectory = sys_get_temp_dir().'/deployed-version-'.uniqid();
        File::makeDirectory("{$this->gitDirectory}/refs/heads", recursive: true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->gitDirectory);

        parent::tearDown();
    }

    public function test_the_commit_comes_from_the_checked_out_branch(): void
    {
        $this->writeGitFile('HEAD', "ref: refs/heads/main\n");
        $this->writeGitFile('refs/heads/main', self::HASH."\n");

        $this->assertSame('fa82648', $this->commit());
    }

    public function test_the_commit_comes_from_packed_refs(): void
    {
        $this->writeGitFile('HEAD', "ref: refs/heads/main\n");
        $this->writeGitFile('packed-refs', "# pack-refs with: peeled\n"
            .str_repeat('1', 40)." refs/heads/main-old\n"
            .self::HASH." refs/heads/main\n");

        $this->assertSame('fa82648', $this->commit());
    }

    public function test_a_checked_out_commit_is_used_as_is(): void
    {
        $this->writeGitFile('HEAD', self::HASH."\n");

        $this->assertSame('fa82648', $this->commit());
    }

    public function test_there_is_no_commit_without_git_files(): void
    {
        $this->assertNull($this->commit());
    }

    private function commit(): ?string
    {
        return (new DeployedVersion($this->gitDirectory))->commit();
    }

    private function writeGitFile(string $file, string $content): void
    {
        File::put("{$this->gitDirectory}/{$file}", $content);
    }
}
