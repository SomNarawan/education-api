<?php

namespace App\Services\ListOfValues;

use App\Constants\Status;
use App\Constants\StudySemester;
use App\Contracts\CmisApi;
use App\Enums\ListOfValueType;
use App\Models\AdmissionChannel;
use App\Models\District;
use App\Models\HighSchool;
use App\Models\ImportType;
use App\Models\NoteType;
use App\Models\Province;
use App\Models\Relationship;
use App\Models\Student;
use App\Models\StudentStatus;
use App\Models\StudentSubStatus;
use App\Models\Subdistrict;
use App\Models\SystemDepartment;
use App\Models\SystemFaculty;
use App\Models\Title;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ListOfValueService
{
    public function __construct(
        private readonly CmisApi $cmisApi,
    ) {}

    public function get(ListOfValueType $type, array $filters = []): Collection
    {
        $includeIds = array_map('intval', $filters['include_ids'] ?? []);

        return match ($type) {
            ListOfValueType::Titles => $this->options(
                Title::query()->where('status', Status::ACTIVE),
                'title_name_th',
                'title_name_en',
                $includeIds,
            ),
            ListOfValueType::AdmissionChannels => $this->options(
                AdmissionChannel::query()->where('status', Status::ACTIVE),
                'channel_name',
                null,
                $includeIds,
            ),
            ListOfValueType::Relationships => $this->options(
                Relationship::query()->where('status', Status::ACTIVE),
                'relationship_name',
                null,
                $includeIds,
            ),
            ListOfValueType::StudentStatuses => $this->options(
                StudentStatus::query(),
                'status_name',
                null,
                $includeIds,
            ),
            ListOfValueType::StudySemesters => collect(StudySemester::options()),
            ListOfValueType::NoteTypes => $this->options(
                NoteType::query()->where('status', Status::ACTIVE),
                'note',
                null,
                $includeIds,
            ),
            ListOfValueType::ImportTypes => $this->options(
                ImportType::query()->where('status', Status::ACTIVE),
                'type',
                null,
                $includeIds,
            ),
            ListOfValueType::HighSchools => $this->options(
                HighSchool::query()->where('status', Status::ACTIVE),
                'school_name',
                null,
                $includeIds,
            ),
            ListOfValueType::Provinces => $this->options(
                Province::query(),
                'province_name',
                null,
                $includeIds,
            ),
            ListOfValueType::Districts => $this->options(
                District::query()->where('province_id', $filters['province_id']),
                'district_name',
                null,
                $includeIds,
            ),
            ListOfValueType::Subdistricts => $this->options(
                Subdistrict::query()->where('district_id', $filters['district_id']),
                'subdistrict_name',
                null,
                $includeIds,
            ),
            ListOfValueType::SystemDepartments => $this->options(
                SystemDepartment::query(),
                'th_name',
                'en_name',
                $includeIds,
            ),
            ListOfValueType::SystemFaculties => $this->options(
                SystemFaculty::query(),
                'th_name',
                'en_name',
                $includeIds,
            ),
            ListOfValueType::Curriculums => $this->curriculumOptions(),
            ListOfValueType::StudyPlans => $this->studyPlanOptions(
                (int) $filters['curriculum_id'],
            ),
            ListOfValueType::CurriculumPersonnel => $this->curriculumPersonnelOptions(
                (int) $filters['curriculum_id'],
            ),
            ListOfValueType::Students => $this->studentOptions(),
        };
    }

    /** @return array<string, Collection> */
    public function studentCreateFormOptions(): array
    {
        return [
            'titles' => $this->get(ListOfValueType::Titles),
            'curriculums' => $this->get(ListOfValueType::Curriculums),
            'system_departments' => $this->get(ListOfValueType::SystemDepartments),
            'student_statuses' => $this->get(ListOfValueType::StudentStatuses),
            'student_sub_statuses' => $this->studentSubStatusOptions(),
            'admission_channels' => $this->get(ListOfValueType::AdmissionChannels),
            'high_schools' => $this->get(ListOfValueType::HighSchools),
            'guardian_relationships' => $this->get(ListOfValueType::Relationships),
        ];
    }

    public function studentSubStatusOptions(): Collection
    {
        return StudentSubStatus::query()
            ->where('status', Status::ACTIVE)
            ->orderBy('sub_status_name')
            ->orderBy('id')
            ->get()
            ->map(fn (StudentSubStatus $item): array => [
                'id' => (int) $item->getKey(),
                'name_th' => $item->sub_status_name,
                'name_en' => null,
                'student_status_id' => $item->student_status_id,
            ]);
    }

    private function studentOptions(): Collection
    {
        return Student::query()
            ->studying()
            ->orderBy('student_code')
            ->get([
                'id',
                'student_code',
                'first_name_th',
                'last_name_th',
            ])
            ->map(fn (Student $student): array => [
                'id' => (int) $student->getKey(),
                'name_th' => trim(
                    $student->student_code.' - '
                    .$student->first_name_th.' '
                    .$student->last_name_th
                ),
                'name_en' => null,
            ])
            ->values();
    }

    private function studyPlanOptions(int $curriculumId): Collection
    {
        return collect($this->cmisApi->getCurriculumPlans($curriculumId))
            ->filter(fn (mixed $studyPlan): bool => is_array($studyPlan))
            ->filter(fn (array $studyPlan): bool => ($studyPlan['status'] ?? null) === 'activate')
            ->map(fn (array $studyPlan): array => [
                'id' => (int) ($studyPlan['id'] ?? 0),
                'name_th' => $studyPlan['name_th'] ?? null,
                'name_en' => $studyPlan['name_en'] ?? null,
            ])
            ->filter(fn (array $studyPlan): bool => $studyPlan['id'] > 0)
            ->values();
    }

    private function curriculumOptions(): Collection
    {
        return collect($this->cmisApi->getCurriculums())
            ->filter(fn (mixed $curriculum): bool => is_array($curriculum)
                && in_array($curriculum['status'] ?? null, ['published', 'archived'], true)
                && (int) ($curriculum['id'] ?? 0) > 0
                && is_string($curriculum['code'] ?? null)
                && trim($curriculum['code']) !== '')
            ->map(fn (array $curriculum): array => [
                'id' => (int) ($curriculum['id'] ?? 0),
                'name_th' => $curriculum['code'] ?? null,
                'name_en' => $curriculum['code'] ?? null,
                'is_international' => (bool) ($curriculum['is_international'] ?? false),
            ])
            ->values();
    }

    private function curriculumPersonnelOptions(int $curriculumId): Collection
    {
        return collect($this->cmisApi->getCurriculumPersonnel($curriculumId))
            ->filter($this->isCurriculumInstructor(...))
            ->map($this->personnelOption(...))
            ->filter()
            ->values();
    }

    private function isCurriculumInstructor(mixed $person): bool
    {
        return is_array($person)
            && is_array($person['roles'] ?? null)
            && in_array('curriculum_instructor', $person['roles'], true);
    }

    private function personnelOption(array $person): ?array
    {
        $id = $person['external_id'] ?? null;
        $nameTh = $person['full_name'] ?? $person['full_name_th'] ?? null;

        if (! is_scalar($id) || trim((string) $id) === ''
            || ! is_scalar($nameTh) || trim((string) $nameTh) === '') {
            return null;
        }

        return [
            'id' => trim((string) $id),
            'name_th' => trim((string) $nameTh),
            'name_en' => isset($person['full_name_en']) && is_scalar($person['full_name_en'])
                ? trim((string) $person['full_name_en'])
                : null,
        ];
    }

    private function options(
        Builder $query,
        string $nameThField,
        ?string $nameEnField = null,
        array $includeIds = [],
    ): Collection {
        $columns = ['id', $nameThField];

        if ($nameEnField !== null) {
            $columns[] = $nameEnField;
        }

        $items = $query
            ->orderBy($nameThField)
            ->orderBy('id')
            ->get($columns);

        if ($includeIds !== []) {
            $items = $items->merge(
                $query->getModel()::query()
                    ->whereKey($includeIds)
                    ->get($columns)
            )->unique(fn (Model $item): mixed => $item->getKey());
        }

        return $items
            ->sortBy([
                [$nameThField, 'asc'],
                ['id', 'asc'],
            ])
            ->map(fn (Model $item): array => [
                'id' => (int) $item->getKey(),
                'name_th' => $item->getAttribute($nameThField),
                'name_en' => $nameEnField === null
                    ? null
                    : $item->getAttribute($nameEnField),
            ])
            ->values();
    }
}
