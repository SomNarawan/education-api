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
        $path = StudentDataPaths::enrollments(1);

        $store->write($path, ['first']);
        $store->write($path, ['second' => 'ข้อมูล']);

        $this->assertSame(['second' => 'ข้อมูล'], $store->read($path));
        $this->assertSame([$path], Storage::disk('local')->files('data/enrollments'));
    }

    public function test_listing_skips_temporary_files(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data/graph/by_group/1_1.json', '[]');
        Storage::disk('local')->put('data/graph/by_group/1_1.json.abc.tmp', '[');

        $this->assertSame(
            ['data/graph/by_group/1_1.json'],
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

    public function test_group_graph_files_are_only_their_students_in_number_order(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $store = new LocalJsonFileStore;

        foreach (['1_1', '1_2', '1_3', '1_10', '11_1', '11_2'] as $name) {
            $disk->put("data/graph/by_group/{$name}.json", '[]');
        }

        $this->assertSame('data/graph/by_group/1_2.json', StudentDataPaths::graphByGroup(1, 2));
        // 1_10 follows a gap: the files are written 1, 2, … so it is not one of them.
        $this->assertSame(
            ['data/graph/by_group/1_1.json', 'data/graph/by_group/1_2.json', 'data/graph/by_group/1_3.json'],
            StudentDataPaths::graphByGroupFiles($store, 1),
        );
        $this->assertSame(['data/graph/by_group/1_3.json'], StudentDataPaths::graphByGroupFiles($store, 1, 3));
        $this->assertSame([], StudentDataPaths::graphByGroupFiles($store, 1, 4));
        $this->assertSame([], StudentDataPaths::graphByGroupFiles($store, 2));
    }
}
