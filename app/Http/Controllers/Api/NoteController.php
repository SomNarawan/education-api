<?php

namespace App\Http\Controllers\Api;

use App\Auth\AuthContext;
use App\Auth\StudentAccess;
use App\Constants\HttpStatus;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Note\ListNotesRequest;
use App\Http\Requests\Note\StoreNoteRequest;
use App\Http\Responses\NoteListResponse;
use App\Models\Note;
use App\Models\NoteType;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NoteController extends Controller
{
    public function __construct(private readonly StudentAccess $access) {}

    private function authorizeStudent(int $studentId): void
    {
        $this->access->authorizeView(
            Student::query()->findOrFail($studentId)
        );
    }

    /**
     * API: GET /api/notes?student_id={id}
     */
    public function index(ListNotesRequest $request): JsonResponse
    {
        $this->authorizeStudent((int) $request->validated('student_id'));

        $notes = Note::withTrashed()
            ->with('noteType')
            ->where('student_id', $request->validated('student_id'))
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(
            NoteListResponse::collection($notes),
            __('success.note.list_loaded')
        );
    }

    /**
     * API: POST /api/notes
     */
    public function store(StoreNoteRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->authorizeStudent((int) $validated['student_id']);

        $isOther = NoteType::query()
            ->whereKey($validated['note_type_id'])
            ->where('note', 'อื่นๆ')
            ->exists();
        $createdBy = $this->actorFromJwt($request);

        if ($createdBy === null) {
            return ApiResponse::error(
                __('errors.common.actor_missing'),
                HttpStatus::UNPROCESSABLE_ENTITY['code']
            );
        }

        $note = Note::query()->create([
            'student_id' => $validated['student_id'],
            'note_type_id' => $validated['note_type_id'],
            'remark' => $isOther ? trim($validated['remark']) : null,
            'created_by' => $createdBy,
        ]);
        $note->load('noteType');

        return ApiResponse::success(
            new NoteListResponse($note),
            __('success.note.created'),
            HttpStatus::CREATED['code']
        );
    }

    /**
     * API: DELETE /api/notes/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $note = Note::query()->find($id);

        if ($note === null) {
            return ApiResponse::error(__('errors.note.not_found'), HttpStatus::NOT_FOUND['code']);
        }

        $deletedBy = $this->actorFromJwt($request);

        if ($deletedBy === null) {
            return ApiResponse::error(
                __('errors.common.actor_missing'),
                HttpStatus::UNPROCESSABLE_ENTITY['code']
            );
        }

        if (! AuthContext::fromRequest($request)->isAdmin() && $note->created_by !== $deletedBy) {
            return ApiResponse::error(__('errors.note.delete_forbidden'), HttpStatus::FORBIDDEN['code']);
        }

        $note->forceFill(['deleted_by' => $deletedBy])->save();
        $note->delete();

        return ApiResponse::success(null, __('success.note.deleted'));
    }
}
