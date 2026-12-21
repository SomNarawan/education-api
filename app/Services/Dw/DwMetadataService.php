<?php

namespace App\Services\Dw;

use App\Constants\Status;
use App\Models\DataImport;
use App\Models\ImportType;
use App\Models\Student;
use App\Models\StudentAcademicPeriodSync;
use App\Models\Sync;
use App\Models\SyncType;
use Carbon\CarbonInterface;

class DwMetadataService
{
    public function summary(): array
    {
        $totalActive = Student::query()->count();
        $totalTrashed = Student::onlyTrashed()->count();
        $latestUpdatedAt = Student::withTrashed()->max('updated_at');
        $latestDeletedAt = Student::onlyTrashed()->max('deleted_at');

        $latestImports = ImportType::query()
            ->orderBy('id')
            ->get()
            ->map(function (ImportType $importType): array {
                $latest = DataImport::query()
                    ->where('import_type_id', $importType->id)
                    ->whereIn('status', [Status::COMPLETED, Status::COMPLETED_WITH_ERRORS])
                    ->orderByDesc('completed_at')
                    ->orderByDesc('id')
                    ->first();

                return [
                    'import_type_id' => (int) $importType->id,
                    'type' => $importType->type,
                    'latest_import_id' => $latest?->id,
                    'status' => $latest?->status,
                    'total_count' => $latest?->total_count,
                    'success_count' => $latest?->success_count,
                    'failed_count' => $latest?->failed_count,
                    'completed_at' => $this->iso($latest?->completed_at),
                ];
            })
            ->values()
            ->all();

        $latestSyncs = SyncType::query()
            ->orderBy('id')
            ->get()
            ->map(function (SyncType $syncType): array {
                $latest = Sync::query()
                    ->where('sync_type', $syncType->id)
                    ->whereIn('status', [Status::SUCCESS, Status::PARTIAL_SUCCESS])
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->first();

                return [
                    'sync_type_id' => (int) $syncType->id,
                    'sync_type' => $syncType->sync_type,
                    'latest_sync_id' => $latest?->id,
                    'status' => $latest?->status,
                    'updated_at' => $this->iso($latest?->updated_at),
                ];
            })
            ->values()
            ->all();

        $latestAcademicPeriodSync = StudentAcademicPeriodSync::query()
            ->whereIn('status', [Status::SUCCESS, Status::PARTIAL_SUCCESS])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        return [
            'exported_at' => now()->toIso8601String(),
            'students' => [
                'total_active' => $totalActive,
                'total_deleted' => $totalTrashed,
                'latest_updated_at' => $this->iso($latestUpdatedAt),
                'latest_deleted_at' => $this->iso($latestDeletedAt),
            ],
            'latest_imports' => $latestImports,
            'latest_syncs' => $latestSyncs,
            'latest_academic_period_sync' => $latestAcademicPeriodSync === null ? null : [
                'id' => (int) $latestAcademicPeriodSync->id,
                'reference_date' => $latestAcademicPeriodSync->reference_date?->toDateString(),
                'is_international' => (bool) $latestAcademicPeriodSync->is_international,
                'academic_year' => $latestAcademicPeriodSync->academic_year,
                'term_code' => $latestAcademicPeriodSync->term_code,
                'status' => $latestAcademicPeriodSync->status,
                'updated_at' => $this->iso($latestAcademicPeriodSync->updated_at),
            ],
        ];
    }

    private function iso(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if (is_string($value) && trim($value) !== '') {
            return now()->parse($value)->toIso8601String();
        }

        return null;
    }
}
