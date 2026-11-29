<?php

namespace App\Http\Controllers\Api;

use App\Auth\AuthContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\DownloadStudentImportTemplateRequest;
use App\Http\Requests\Student\ImportStudentsRequest;
use App\Services\Students\StudentImportService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StudentImportController extends Controller
{
    private const TEMPLATE_FILE_NAME = 'Import Student Template.xlsx';

    private const XLSX_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __invoke(
        ImportStudentsRequest $request,
        StudentImportService $studentImport,
        AuthContext $auth,
    ): BinaryFileResponse {
        $validated = $request->validated();
        $result = $studentImport->import(
            $request->file('file'),
            (int) $validated['system_department_id'],
            (int) $validated['curriculum_id'],
            $validated['curriculum_code'],
            (int) $validated['study_plan_id'],
            $validated['study_plan_name_th'],
            (bool) $validated['is_international'],
            $auth->actorOr('unknown'),
        );

        return response()->download(
            $result['absolute_path'],
            $result['download_name'],
            [
                'Content-Type' => self::XLSX_CONTENT_TYPE,
                'X-Import-Id' => (string) $result['import']->id,
                'X-Import-Total' => (string) $result['import']->total_count,
                'X-Import-Success' => (string) $result['import']->success_count,
                'X-Import-Failed' => (string) $result['import']->failed_count,
            ],
        );
    }

    public function downloadTemplate(
        DownloadStudentImportTemplateRequest $request,
        StudentImportService $studentImport,
    ): BinaryFileResponse {
        $templatePath = $studentImport->createTemplate(
            (int) $request->validated('curriculum_id'),
        );

        return response()->download(
            $templatePath,
            self::TEMPLATE_FILE_NAME,
            ['Content-Type' => self::XLSX_CONTENT_TYPE],
        )->deleteFileAfterSend();
    }
}
