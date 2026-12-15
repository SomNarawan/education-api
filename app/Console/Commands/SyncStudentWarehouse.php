<?php

namespace App\Console\Commands;

use App\Services\Students\StudentWarehouseSync;
use Illuminate\Console\Command;
use Throwable;

/**
 * Run by hand (or by a scheduler later). Writes into student_dw with the
 * ADVISOR_DW_SYNC_* account; the dashboards only read it with ADVISOR_DW_USERNAME.
 */
class SyncStudentWarehouse extends Command
{
    protected $signature = 'warehouse:sync {--dry-run : Count what would be written without writing it}';

    protected $description = 'Copy the students, grades and plan status of Education into student_dw';

    public function handle(StudentWarehouseSync $sync): int
    {
        $connection = config('database.connections.advisor_dw_sync');
        if (empty($connection['host']) || ($connection['driver'] === 'mysql' && empty($connection['username']))) {
            $this->error('student_dw is not configured: set ADVISOR_DW_HOST, ADVISOR_DW_SYNC_USERNAME and ADVISOR_DW_SYNC_PASSWORD.');

            return self::FAILURE;
        }

        try {
            $stats = $sync->run((bool) $this->option('dry-run'));
        } catch (Throwable $exception) {
            // The message names tables and columns, never student data.
            $this->error('The sync stopped and nothing was written: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info($this->option('dry-run') ? 'Dry run, nothing was written:' : 'Written to student_dw:');
        $unmatched = $stats['unmatched_curricula'];
        unset($stats['unmatched_curricula']);
        foreach ($stats as $name => $count) {
            $this->line(sprintf('  %-24s %d', $name, $count));
        }
        if ($unmatched !== []) {
            $this->warn('These curricula of Education could not be placed in student_dw (CMIS gives no department and year for them, or student_dw has several of the same department and year): '.implode(', ', $unmatched).'. Add the pair to ADVISOR_DW_CURRICULUM_MAP.');
        }

        return self::SUCCESS;
    }
}
