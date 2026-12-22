<?php

namespace Tests\Feature;

use App\Models\Sync;
use App\Services\AcademicCalendars\AcademicCalendarProviderService;
use App\Services\Auth\JwtIssuer;
use App\Services\External\PersonnelApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Each sync run says what it updated, what it did not and why, and stays
 * readable in the history.
 */
class SyncResultHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const UP_TO_DATE = 'ไม่ได้ update เนื่องจากข้อมูลเป็นปัจจุบันแล้ว';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);

        foreach ([1 => 'คณะ', 2 => 'ภาควิชา', 3 => 'ปฏิทินการศึกษา', 4 => 'แผนการเรียน'] as $id => $name) {
            DB::table('sync_types')->insertOrIgnore(['id' => $id, 'sync_type' => $name]);
        }
    }

    public function test_a_repeated_faculty_sync_says_the_data_was_already_current(): void
    {
        $this->fakeFaculties([$this->faculty(1), $this->faculty(2)]);

        $this->post('/api/system-faculties/sync')
            ->assertOk()
            ->assertJsonPath('data.result.outcome', 'updated')
            ->assertJsonPath('data.result.updated', ['เพิ่ม 2 รายการ'])
            ->assertJsonPath('data.result.not_updated', []);

        $this->post('/api/system-faculties/sync')
            ->assertOk()
            ->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.result.outcome', 'up_to_date')
            ->assertJsonPath('data.result.updated', [])
            ->assertJsonPath('data.result.not_updated', ['2 รายการ: '.self::UP_TO_DATE]);
    }

    public function test_items_skipped_for_another_reason_give_that_reason(): void
    {
        $this->fakeFaculties([$this->faculty(1), ['id' => 9]]);

        $this->post('/api/system-faculties/sync')
            ->assertOk()
            ->assertJsonPath('data.result.outcome', 'partial')
            ->assertJsonPath('data.result.updated', ['เพิ่ม 1 รายการ'])
            ->assertJsonPath('data.result.not_updated', [
                '1 รายการ: ไม่ได้ update เนื่องจากข้อมูลจากระบบต้นทางไม่ครบหรือไม่ถูกต้อง',
            ]);

        // Nothing is written this time, but not only because it was current.
        $this->post('/api/system-faculties/sync')
            ->assertOk()
            ->assertJsonPath('data.result.outcome', 'not_updated')
            ->assertJsonCount(2, 'data.result.not_updated');
    }

    public function test_calendar_years_are_told_apart(): void
    {
        $this->mock(AcademicCalendarProviderService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('getAcademicCalendar')
            ->andReturnUsing(fn (int $year): array => ['terms' => $year === 2027 ? [] : [['code' => '1']]]));
        $url = '/api/academic-calendars/sync';

        $this->post($url, ['academic_years' => [2025]])
            ->assertOk()
            ->assertJsonPath('data.result.outcome', 'updated')
            ->assertJsonPath('data.result.updated', ['เพิ่มปีการศึกษา 2568']);

        $this->post($url, ['academic_years' => [2025]])
            ->assertJsonPath('data.result.outcome', 'up_to_date');

        $this->post($url, ['academic_years' => [2025, 2026, 2027]])
            ->assertJsonPath('data.result.outcome', 'partial')
            ->assertJsonPath('data.result.updated', ['เพิ่มปีการศึกษา 2569'])
            ->assertJsonPath('data.result.not_updated', [
                'ปีการศึกษา 2568: '.self::UP_TO_DATE,
                'ปีการศึกษา 2570: ไม่ได้ update เนื่องจากไม่พบข้อมูลจากระบบต้นทาง',
            ]);

        $this->post($url, ['academic_years' => [2027]])
            ->assertJsonPath('data.result.outcome', 'failed');
    }

    public function test_the_history_keeps_every_run_with_who_and_when(): void
    {
        $this->fakeFaculties([$this->faculty(1)]);
        $this->post('/api/system-faculties/sync')->assertOk();
        $this->post('/api/system-faculties/sync')->assertOk();
        $this->mock(PersonnelApiService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('getFaculties')->andThrow(new RuntimeException('Personnel API is down')));
        $this->post('/api/system-faculties/sync')->assertStatus(500);

        $response = $this->get('/api/syncs/history')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.items.0.result.failed', [__('errors.sync.unexpected')])
            ->assertJsonPath('data.items.0.sync_type_name', 'คณะ')
            ->assertJsonPath('data.items.0.created_by', 'admin');

        $this->assertSame(
            ['failed', 'up_to_date', 'updated'],
            array_column(array_column($response->json('data.items'), 'result'), 'outcome'),
        );
        $this->assertStringEndsWith('Z', $response->json('data.items.0.created_at'));
    }

    public function test_a_source_that_cannot_be_reached_is_explained_in_thai(): void
    {
        config([
            'services.office_ku.url' => 'https://office.test',
            'services.personnel_api.base_path' => 'api',
            'services.personnel_api.endpoints.all_faculty' => 'faculties',
        ]);
        Http::fakeSequence()
            ->push(null, 502)
            ->pushFailedConnection('cURL error 28: timed out for https://office.test');

        $this->post('/api/system-faculties/sync')->assertStatus(500);
        $this->post('/api/system-faculties/sync')->assertStatus(500);

        $this->get('/api/syncs/history')
            ->assertJsonPath('data.items.0.result.failed', ['เชื่อมต่อระบบบุคลากรไม่ได้ กรุณาลองใหม่อีกครั้ง'])
            ->assertJsonPath('data.items.1.result.failed', ['ระบบบุคลากรตอบกลับว่าไม่สำเร็จ (HTTP 502) กรุณาลองใหม่อีกครั้ง']);
    }

    public function test_a_technical_error_stored_by_an_old_run_is_not_shown(): void
    {
        Sync::start(1, 'admin')->markAsFailed('cURL error 28: timed out', 'admin');

        $this->get('/api/syncs/history')
            ->assertJsonPath('data.items.0.result.failed', [__('errors.sync.unexpected')]);
    }

    public function test_the_history_is_filtered_and_paged(): void
    {
        foreach ([1, 2, 1, 1] as $type) {
            Sync::start($type, 'admin')->markAsCompleted(1, 0, 0, 0, 'admin');
        }

        $this->get('/api/syncs/history?sync_type=1&per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.sync_type', 1)
            ->assertJsonPath('data.pagination', ['current_page' => 2, 'last_page' => 2, 'per_page' => 2, 'total' => 3]);
    }

    public function test_a_type_never_synced_has_no_result(): void
    {
        $this->get('/api/syncs')->assertOk()->assertJsonPath('data.0.result', null);
    }

    private function faculty(int $id): array
    {
        return ['id' => $id, 'th_name' => "คณะ {$id}"];
    }

    private function fakeFaculties(array $faculties): void
    {
        $this->mock(PersonnelApiService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('getFaculties')->andReturn($faculties));
    }

    public function get($uri, array $headers = [])
    {
        return $this->withToken($this->adminToken())->getJson($uri, $headers);
    }

    public function post($uri, array $data = [], array $headers = [])
    {
        return $this->withToken($this->adminToken())->postJson($uri, $data, $headers);
    }

    private function adminToken(): string
    {
        return app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
