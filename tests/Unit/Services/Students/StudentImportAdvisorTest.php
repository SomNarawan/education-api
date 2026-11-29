<?php

namespace Tests\Unit\Services\Students;

use App\Actions\Students\SaveStudent;
use App\Constants\Status;
use App\Enums\ListOfValueType;
use App\Models\Student;
use App\Services\ListOfValues\ListOfValueService;
use App\Services\Students\StudentImportService;
use App\Services\StudyPlans\StudentStudyPlanService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Shuchkin\SimpleXLSX;
use Shuchkin\SimpleXLSXGen;
use Tests\TestCase;

class StudentImportAdvisorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createImportTables();
        $this->seedMasterData();
        Storage::fake('local');
    }

    public function test_blank_advisor_maps_to_null_and_passes_validation(): void
    {
        $capturedAttributes = null;
        $saveStudent = $this->mock(SaveStudent::class);
        $saveStudent->shouldReceive('createFromImport')
            ->once()
            ->andReturnUsing(function (array $attributes, array $studyPlan) use (&$capturedAttributes): Student {
                $capturedAttributes = $attributes;

                return new Student;
            });
        $this->mock(StudentStudyPlanService::class)
            ->shouldReceive('fetch')
            ->once()
            ->with(99)
            ->andReturn([]);
        $service = $this->service();
        $source = $this->sourceWorkbook($service, [
            '6612345678',
            '',
            'นาย',
            'สมชาย',
            'ใจดี',
            '',
            '',
            '',
            '',
            '2566',
            '',
            'TCAS',
            '',
            '',
            '',
            '',
            '',
            '',
            'กำลังศึกษา',
        ]);

        $result = $service->import(
            $source,
            10,
            123,
            'CUR-123',
            99,
            'แผนปกติ',
            false,
            'tester',
        );

        $this->assertSame(1, $result['import']->success_count);
        $this->assertSame(0, $result['import']->failed_count);
        $this->assertIsArray($capturedAttributes);
        $this->assertNull($capturedAttributes['teacher_id']);
        $this->assertNull($capturedAttributes['teacher_full_name']);
    }

    public function test_template_does_not_mark_advisor_as_required(): void
    {
        $this->mock(SaveStudent::class);
        $this->mock(StudentStudyPlanService::class);
        $path = $this->service()->createTemplate(123);
        $xlsx = SimpleXLSX::parse($path);

        $this->assertInstanceOf(SimpleXLSX::class, $xlsx);
        $this->assertSame('อาจารย์ที่ปรึกษา', $xlsx->rows(0)[1][10]);
    }

    /**
     * Pins the result workbook and import record for a file mixing new,
     * updated, invalid and blank rows. Recorded before the service was split;
     * rerun with UPDATE_STUDENT_IMPORT_SNAPSHOT=1 to record again on purpose.
     */
    public function test_mixed_file_result_matches_the_recorded_snapshot(): void
    {
        $this->travelTo('2026-11-29 12:00:00');
        DB::table('students')->insert(['id' => 7, 'student_code' => '6600000002', 'created_at' => now(), 'updated_at' => now()]);
        $saved = [];
        $saveStudent = $this->mock(SaveStudent::class);
        $saveStudent->shouldReceive('createFromImport')
            ->andReturnUsing(function (array $attributes) use (&$saved): Student {
                $saved[] = ['create', $attributes];

                return new Student;
            });
        $saveStudent->shouldReceive('updateFromImport')
            ->andReturnUsing(function (Student $student, array $attributes, string $by) use (&$saved): Student {
                $saved[] = ['update', $student->id, $attributes, $by];

                return $student;
            });
        $this->mock(StudentStudyPlanService::class)->shouldReceive('fetch')->with(99)->andReturn([]);
        $service = $this->service();
        $row = fn (array $overrides) => array_replace([
            '6600000001', '', 'นาย', 'สมชาย', 'ใจดี', 'Somchai', 'Jaidee', '0812345678',
            'somchai@ku.th', '2566', '', 'TCAS', '', 'Mr.', 'สมศักดิ์', 'ใจดี', '', '0899999999', 'กำลังศึกษา',
        ], $overrides);
        $source = $this->sourceWorkbookRows($service, [
            $row([]),
            $row([0 => '6600000002', 2 => 'mr.', 3 => '  สมหญิง  ', 9 => '2023']),
            array_fill(0, 19, ''),
            $row([0 => '66000X', 2 => 'ด.ช.', 3 => '', 7 => '12345', 8 => 'not-an-email', 10 => 'ไม่มีชื่อ']),
            $row([0 => '6600000003', 9 => '', 11 => 'Quota', 18 => '']),
        ]);

        $result = $service->import($source, 10, 123, ' CUR-123 ', 99, 'แผนปกติ', true, 'tester');

        $workbook = SimpleXLSX::parse($result['absolute_path']);
        $actual = json_encode([
            'import' => collect($result['import']->toArray())->except(['id'])->all(),
            'download_name' => $result['download_name'],
            'success_sheet' => $workbook->rows(0),
            'fail_sheet' => $workbook->rows(1),
            'saved' => $saved,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $snapshotPath = __DIR__.'/../../../Fixtures/student_import/mixed_file_snapshot.json';

        if (getenv('UPDATE_STUDENT_IMPORT_SNAPSHOT') === '1' || ! is_file($snapshotPath)) {
            @mkdir(dirname($snapshotPath), 0777, true);
            file_put_contents($snapshotPath, $actual);
            $this->markTestIncomplete('Snapshot recorded; run the test again to compare.');
        }

        $this->assertSame(file_get_contents($snapshotPath), $actual);
    }

    private function sourceWorkbookRows(StudentImportService $service, array $dataRows): UploadedFile
    {
        $template = SimpleXLSX::parse($service->createTemplate(123));
        $headers = array_slice($template->rows(0), 0, 2);
        $path = Storage::disk('local')->path('student-import-mixed.xlsx');
        $workbook = SimpleXLSXGen::fromArray([
            ...$headers,
            ...array_map(
                fn (array $row) => array_map(fn (mixed $value): string => SimpleXLSXGen::raw((string) $value), $row),
                $dataRows,
            ),
        ], 'Sheet1');
        $this->assertTrue($workbook->saveAs($path));

        return new UploadedFile($path, 'student-import-mixed.xlsx', null, null, true);
    }

    private function service(): StudentImportService
    {
        $listOfValues = $this->mock(ListOfValueService::class);
        $listOfValues->shouldReceive('get')
            ->andReturnUsing(fn (ListOfValueType $type, array $filters = []) => match ($type) {
                ListOfValueType::Titles => collect([
                    ['id' => 1, 'name_th' => 'นาย', 'name_en' => 'Mr.'],
                ]),
                ListOfValueType::CurriculumPersonnel => collect([]),
                ListOfValueType::AdmissionChannels => collect([
                    ['id' => 2, 'name_th' => 'TCAS', 'name_en' => null],
                ]),
                ListOfValueType::HighSchools => collect([]),
                ListOfValueType::Relationships => collect([]),
                ListOfValueType::StudentStatuses => collect([
                    ['id' => 5, 'name_th' => 'กำลังศึกษา', 'name_en' => null],
                ]),
                default => collect([]),
            });

        return app(StudentImportService::class);
    }

    private function sourceWorkbook(StudentImportService $service, array $dataRow): UploadedFile
    {
        $template = SimpleXLSX::parse($service->createTemplate(123));
        $this->assertInstanceOf(SimpleXLSX::class, $template);
        $headers = array_slice($template->rows(0), 0, 2);
        $path = Storage::disk('local')->path('student-import-source.xlsx');
        $workbook = SimpleXLSXGen::fromArray([
            ...$headers,
            array_map(fn (mixed $value): string => SimpleXLSXGen::raw((string) $value), $dataRow),
        ], 'Sheet1');
        $this->assertTrue($workbook->saveAs($path));

        return new UploadedFile(
            $path,
            'student-import-source.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true,
        );
    }

    private function createImportTables(): void
    {
        Schema::create('import_types', function (Blueprint $table): void {
            $table->id();
            $table->string('type');
            $table->string('status');
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('imports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('import_type_id');
            $table->unsignedBigInteger('curriculum_id')->nullable();
            $table->string('curriculum_code')->nullable();
            $table->unsignedBigInteger('curriculum_plan_id')->nullable();
            $table->string('curriculum_plan_name_th')->nullable();
            $table->string('file_name');
            $table->string('file_result_path')->nullable();
            $table->unsignedInteger('total_count')->nullable();
            $table->unsignedInteger('success_count')->nullable();
            $table->unsignedInteger('failed_count')->nullable();
            $table->string('status');
            $table->text('error_message')->nullable();
            $table->string('imported_by')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
        });
        Schema::create('students', function (Blueprint $table): void {
            $table->id();
            $table->string('student_code')->unique();
            $table->string('student_id_card')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('system_departments', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
        });

        foreach (['titles', 'admission_channels', 'high_schools', 'relationships', 'student_statuses'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
            });
        }
    }

    private function seedMasterData(): void
    {
        DB::table('import_types')->insert([
            'id' => 1,
            'type' => 'student',
            'status' => Status::ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('system_departments')->insert([
            'id' => 10,
            'status' => Status::ACTIVE,
        ]);
        DB::table('titles')->insert(['id' => 1]);
        DB::table('admission_channels')->insert(['id' => 2]);
        DB::table('student_statuses')->insert(['id' => 5]);
    }
}
