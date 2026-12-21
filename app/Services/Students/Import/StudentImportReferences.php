<?php

namespace App\Services\Students\Import;

use App\Enums\ListOfValueType;
use App\Services\ListOfValues\ListOfValueService;

/**
 * Turns the names typed in the import file (titles, statuses, advisors...)
 * into ids. Names match in Thai or English, ignoring case and extra spaces;
 * an advisor also matches by account id.
 */
class StudentImportReferences
{
    private const MASTER_DATA_TYPES = [
        'titles' => ListOfValueType::Titles,
        'admission_channels' => ListOfValueType::AdmissionChannels,
        'high_schools' => ListOfValueType::HighSchools,
        'relationships' => ListOfValueType::Relationships,
        'student_statuses' => ListOfValueType::StudentStatuses,
    ];

    private const OPTION_NAME_FIELDS = ['name_th', 'name_en'];

    public function __construct(private readonly ListOfValueService $listOfValueService) {}

    /**
     * Lookups by normalized name for each master data type and the advisors
     * of the curriculum.
     *
     * @return array<string, array>
     */
    public function load(int $curriculumId): array
    {
        $masterData = [];

        foreach (self::MASTER_DATA_TYPES as $key => $type) {
            $masterData[$key] = $this->masterDataLookup($type);
        }

        $masterData['advisors'] = $this->advisorLookup($curriculumId);

        return $masterData;
    }

    /**
     * @param  array<string, string>  $errors  receives a message under $field when the value does not resolve
     * @return array{0: ?string, 1: ?string} teacher id and full name
     */
    public function resolveAdvisor(string $value, array $lookup, array &$errors, string $field): array
    {
        $key = $this->normalizedKey($value);

        if ($key === '') {
            return [null, null];
        }

        $matches = array_values($lookup[$key] ?? []);

        if ($matches === []) {
            $errors[$field] = __('student_import.advisor_not_found', ['value' => $value]);

            return [null, null];
        }

        if (count($matches) > 1) {
            $errors[$field] = __('student_import.advisor_ambiguous', ['value' => $value]);

            return [null, null];
        }

        return [$matches[0]['id'], $matches[0]['name']];
    }

    /**
     * @param  array<string, string>  $errors  receives a message under $field when the value is missing or unknown
     */
    public function resolveId(
        string $value,
        array $lookup,
        bool $required,
        array &$errors,
        string $field,
    ): ?int {
        $key = $this->normalizedKey($value);
        $label = __("student_import.references.{$field}");

        if ($key === '') {
            if ($required) {
                $errors[$field] = __('student_import.reference_required', ['label' => $label]);
            }

            return null;
        }

        if (! isset($lookup[$key])) {
            $errors[$field] = __('errors.import.student_reference_missing', [
                'label' => $label,
                'value' => $value,
            ]);

            return null;
        }

        return $lookup[$key];
    }

    private function advisorLookup(int $curriculumId): array
    {
        $lookup = [];

        $advisors = $this->listOfValueService->get(
            ListOfValueType::CurriculumPersonnel,
            ['curriculum_id' => $curriculumId],
        );

        foreach ($advisors as $option) {
            if (! is_array($option)) {
                continue;
            }

            $teacherId = $this->stringOptionId($option);
            $names = $this->optionNames($option);

            if ($teacherId === null || $names === []) {
                continue;
            }

            $advisor = [
                'id' => $teacherId,
                'name' => mb_substr($names[0], 0, 255),
            ];

            foreach ([$teacherId, ...$names] as $value) {
                $key = $this->normalizedKey($value);

                if ($key !== '') {
                    $lookup[$key][$teacherId] = $advisor;
                }
            }
        }

        return $lookup;
    }

    private function masterDataLookup(ListOfValueType $type): array
    {
        $lookup = [];

        foreach ($this->listOfValueService->get($type) as $option) {
            if (! is_array($option)) {
                continue;
            }

            $id = $this->integerOptionId($option);

            if ($id === null) {
                continue;
            }

            foreach ($this->optionNames($option) as $name) {
                $key = $this->normalizedKey($name);

                if ($key !== '') {
                    $lookup[$key] ??= $id;
                }
            }
        }

        return $lookup;
    }

    private function optionNames(array $option): array
    {
        return collect(self::OPTION_NAME_FIELDS)
            ->map(fn (string $field): mixed => $option[$field] ?? null)
            ->filter(fn (mixed $name): bool => is_scalar($name) && trim((string) $name) !== '')
            ->map(fn (mixed $name): string => trim((string) $name))
            ->unique()
            ->values()
            ->all();
    }

    private function integerOptionId(array $option): ?int
    {
        $id = filter_var(
            $option['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        return $id === false ? null : $id;
    }

    private function stringOptionId(array $option): ?string
    {
        $id = $option['id'] ?? null;

        if (! is_scalar($id) || trim((string) $id) === '') {
            return null;
        }

        return mb_substr(trim((string) $id), 0, 50);
    }

    private function normalizedKey(mixed $value): string
    {
        $value = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? trim((string) $value);

        return mb_strtolower($value);
    }
}
