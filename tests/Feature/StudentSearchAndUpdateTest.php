<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

class StudentSearchAndUpdateTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
        ]);

        $this->seedMasterData();
        $this->insertStudent([
            'id' => 1, 'student_code' => '6500000001', 'student_id_card' => '1100000000001',
            'first_name_th' => 'สมชาย', 'last_name_th' => 'ใจดี', 'phone' => '0812345678',
        ]);
        $this->insertStudent([
            'id' => 2, 'student_code' => '6500000002',
            'first_name_th' => 'สมชาย', 'last_name_th' => 'มีสุข',
        ]);

        $this->withToken(app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]));
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function searches(): array
    {
        return [
            'full name' => ['สมชาย ใจดี', [1]],
            'full name with extra spaces' => ['  สมชาย   ใจดี ', [1]],
            'part of each name' => ['สม สุข', [2]],
            'first name' => ['สมชาย', [1, 2]],
            'last name' => ['ใจดี', [1]],
            'student code' => ['0000002', [2]],
            'id card' => ['1100000000001', [1]],
            'names of two students' => ['ใจดี มีสุข', []],
            'percent sign is literal' => ['%', []],
            'underscore is literal' => ['_', []],
        ];
    }

    /**
     * @param  list<int>  $expectedIds
     */
    #[DataProvider('searches')]
    public function test_text_search(string $text, array $expectedIds): void
    {
        $response = $this->getJson('/api/students?'.http_build_query(['search_text' => $text]))->assertOk();

        $this->assertSame($expectedIds, array_column($response->json('data'), 'id'));
    }

    public function test_update_refuses_a_phone_that_is_not_a_number(): void
    {
        $this->patchJson('/api/students/1', ['phone' => 'abc', 'guardian_phone' => '08123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'guardian_phone']);

        $this->assertSame('0812345678', DB::table('students')->where('id', 1)->value('phone'));
    }

    public function test_update_accepts_mobile_landline_and_empty_phones(): void
    {
        foreach (['0899999999', '021234567', null] as $phone) {
            $this->patchJson('/api/students/1', ['phone' => $phone])->assertOk();
            $this->assertSame($phone, DB::table('students')->where('id', 1)->value('phone'));
        }
    }

    public function test_creating_with_a_deleted_students_code_says_they_can_be_restored(): void
    {
        $this->deleteJson('/api/students/1')->assertOk();

        $this->postJson('/api/students', ['student_code' => '6500000001', 'student_id_card' => '1100000000001'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STUDENT_DELETED')
            ->assertJsonPath('errors.student_code.0', 'รหัสนิสิต 6500000001 เป็นของ สมชาย ใจดี ซึ่งถูกลบไปแล้ว')
            ->assertJsonPath('errors.student_id_card.0', 'เลขประจำตัวประชาชนนี้เป็นของ สมชาย ใจดี รหัสนิสิต 6500000001 ซึ่งถูกลบไปแล้ว');
    }

    public function test_creating_with_the_code_of_a_listed_student_is_a_plain_duplicate(): void
    {
        $this->postJson('/api/students', ['student_code' => '6500000001'])
            ->assertUnprocessable()
            ->assertJsonMissingPath('code')
            ->assertJsonPath('errors.student_code.0', 'รหัสนิสิตนี้มีอยู่ในระบบแล้ว');
    }

    public function test_a_deleted_student_is_restored_with_their_notes(): void
    {
        DB::table('notes')->insert([
            'id' => 1, 'student_id' => 1, 'note_type_id' => 1, 'created_by' => 'author', 'created_at' => now(),
        ]);
        $this->deleteJson('/api/students/1')->assertOk();

        $this->postJson('/api/students/restore', ['student_code' => '6500000001'])
            ->assertOk()
            ->assertJsonPath('data.id', 1)
            ->assertJsonPath('data.phone', '0812345678');

        $this->getJson('/api/students/1')->assertOk();
        $this->getJson('/api/notes?student_id=1')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_only_a_deleted_student_can_be_restored(): void
    {
        foreach (['6500000001', '9999999999'] as $code) {
            $this->postJson('/api/students/restore', ['student_code' => $code])->assertNotFound();
        }
    }

    public function test_update_refuses_an_empty_department(): void
    {
        $this->patchJson('/api/students/1', ['system_department_id' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['system_department_id']);
    }
}
