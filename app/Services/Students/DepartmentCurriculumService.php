<?php

namespace App\Services\Students;

use App\Contracts\CmisApi;
use App\Services\AcademicCalendars\AcademicCalendarPeriodResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use RuntimeException;

/**
 * What the department dashboard can be filtered by: the curricula its students
 * follow (named by CMIS) and the current term of each academic calendar.
 */
class DepartmentCurriculumService
{
    public const CALENDARS = ['thai', 'international'];

    public function __construct(
        private readonly CmisApi $cmis,
        private readonly AcademicCalendarPeriodResolver $calendars,
    ) {}

    /**
     * The terms of each calendar with their dates, and the one that is current.
     *
     * @return list<array{key: string, current_term: array{academic_year: int, semester_order: int}|null, terms: list<array>}>
     */
    public function calendarTerms(): array
    {
        $today = $this->today();

        return array_map(function (string $key) use ($today): array {
            $term = $this->calendars->resolve($today, $key);

            return ['key' => $key, 'current_term' => $term['status'] === 'ready'
                ? ['academic_year' => (int) $term['academic_year'], 'semester_order' => (int) $term['study_semester']]
                : null, 'terms' => $this->calendars->terms($key)];
        }, self::CALENDARS);
    }

    /** The Thai calendar date, represented in the app's time zone for the resolver. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::today('Asia/Bangkok')->toDateString(), config('app.timezone'));
    }

    /**
     * A curriculum CMIS does not know keeps its code as name and counts as a
     * Thai one, so that its students never disappear from the page.
     *
     * @return list<array{id: int, name: string, revision_year: int|null, calendar: string}>
     */
    public function curricula(int $departmentId): array
    {
        $rows = DB::table('students')
            ->whereNull('deleted_at')
            ->where('system_department_id', $departmentId)
            ->whereNotNull('curriculum_id')
            ->groupBy('curriculum_id')
            ->orderBy('curriculum_id')
            ->selectRaw('curriculum_id, MAX(curriculum_code) AS curriculum_code')
            ->get();
        $known = $this->cmisCurricula();

        return $rows->map(function (object $row) use ($known): array {
            $info = $known[(int) $row->curriculum_id] ?? [];
            $levelKey = 'dashboard.curriculum_levels.'.($info['level'] ?? '');
            $level = Lang::has($levelKey) ? __($levelKey) : null;
            $name = trim((string) ($info['department_name_th'] ?? '')) ?: (string) $row->curriculum_code;

            return [
                'id' => (int) $row->curriculum_id,
                'name' => $level === null ? $name : "{$name} ({$level})",
                'revision_year' => isset($info['revision_year']) ? (int) $info['revision_year'] : null,
                'calendar' => empty($info['is_international']) ? 'thai' : 'international',
            ];
        })->all();
    }

    /**
     * The curricula whose students are shown, or null for all of them.
     *
     * @return list<int>|null
     */
    public function selectedIds(int $departmentId, ?string $calendar, ?int $curriculumId): ?array
    {
        if ($calendar === null) {
            return $curriculumId === null ? null : [$curriculumId];
        }

        return array_values(array_column(array_filter(
            $this->curricula($departmentId),
            fn (array $curriculum): bool => $curriculum['calendar'] === $calendar
                && ($curriculumId === null || $curriculum['id'] === $curriculumId),
        ), 'id'));
    }

    /** @return array<int, array> CMIS curricula by id; empty when CMIS cannot be reached, which is not cached. */
    protected function cmisCurricula(): array
    {
        $key = 'department-dashboard:curricula';
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known;
        }

        try {
            $known = array_column(array_filter($this->cmis->getCurriculums(), 'is_array'), null, 'id');
        } catch (RuntimeException $exception) {
            report($exception);

            return [];
        }
        Cache::put($key, $known, now()->addMinutes(5));

        return $known;
    }
}
