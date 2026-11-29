<?php

namespace Tests\Unit\Services\Storage;

use App\Services\Storage\LocalJsonFileStore;
use App\Services\Storage\StudentDataPaths;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LocalJsonFileStoreTest extends TestCase
{
    public function test_write_replaces_the_file_and_leaves_no_temporary_file(): void
    {
        Storage::fake('local');
        $store = new LocalJsonFileStore;
        $path = StudentDataPaths::enrollments('6500000001');

        $store->write($path, ['first']);
        $store->write($path, ['second' => 'ข้อมูล']);

        $this->assertSame(['second' => 'ข้อมูล'], $store->read($path));
        $this->assertSame([$path], Storage::disk('local')->files('data/enrollments'));
    }

    public function test_listing_skips_temporary_files(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data/graph/by_group/6500000001_1.json', '[]');
        Storage::disk('local')->put('data/graph/by_group/6500000001_1.json.abc.tmp', '[');

        $this->assertSame(
            ['data/graph/by_group/6500000001_1.json'],
            (new LocalJsonFileStore)->files(StudentDataPaths::GRAPH_BY_GROUP_DIRECTORY),
        );
    }

    public function test_uses_the_configured_disk(): void
    {
        Storage::fake('local');
        Storage::fake('shared');
        config(['filesystems.json_data_disk' => 'shared']);

        (new LocalJsonFileStore)->write('data/x.json', [1]);

        Storage::disk('shared')->assertExists('data/x.json');
        Storage::disk('local')->assertMissing('data/x.json');
    }

    public function test_group_graph_paths_match_only_their_student(): void
    {
        $path = StudentDataPaths::graphByGroup('6500000001', 2);

        $this->assertSame('data/graph/by_group/6500000001_2.json', $path);
        $this->assertTrue(StudentDataPaths::isGraphByGroupOf($path, '6500000001'));
        $this->assertFalse(StudentDataPaths::isGraphByGroupOf($path, '500000001'));
    }
}
