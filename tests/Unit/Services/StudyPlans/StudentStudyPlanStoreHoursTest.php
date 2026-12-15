<?php

namespace Tests\Unit\Services\StudyPlans;

use App\Services\Students\AdvisorSummaryService;
use App\Services\StudyPlans\StudentStudyPlanStore;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentStudyPlanStoreHoursTest extends TestCase
{
    public function test_it_lists_the_nodes_counted_in_hours_from_the_stored_categories(): void
    {
        Storage::fake('local');
        $store = app(StudentStudyPlanStore::class);

        $this->assertSame([], $store->hourRequirementNodeIds(3));

        Storage::disk('local')->put('data/study_plans/3/categories.json', json_encode(['data' => [
            ['id' => 1, 'requirement_unit' => 'credits', 'children' => [
                ['id' => 2, 'requirement_unit' => 'hours', 'children' => []],
            ]],
            ['id' => 3, 'requirement_unit' => 'hours', 'children' => []],
        ]]));

        $this->assertSame([2, 3], $store->hourRequirementNodeIds(3));
    }

    public function test_pending_credits_leave_out_hours_and_audit_rows(): void
    {
        $this->assertSame(5.0, AdvisorSummaryService::pendingCredits([
            ['enrollment_type' => 'credit', 'credit' => 3, 'credit_unit' => 'credits'],
            ['enrollment_type' => 'credit', 'credit' => 2],
            ['enrollment_type' => 'credit', 'credit' => 240, 'credit_unit' => 'hours'],
            ['enrollment_type' => 'audit', 'credit' => 3, 'credit_unit' => 'credits'],
        ]));
    }
}
