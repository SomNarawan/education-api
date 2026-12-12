<?php

namespace App\Http\Controllers\Api;

use App\Auth\AuthContext;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;

class MeController extends Controller
{
    /**
     * API: GET /api/me
     */
    public function show(AuthContext $auth)
    {
        $claims = $auth->claims;

        return ApiResponse::success([
            'nontri_id' => $claims['nontri_id'] ?? null,
            'name' => $claims['name'] ?? ($claims['given_name'] ?? null),
            'role' => $auth->roles,
            'current_role' => $auth->currentRole,
            'department_id' => $claims['department_id'] ?? null,
            'faculty_id' => $claims['faculty_id'] ?? null,
            'study_plan_id' => $claims['study_plan_id'] ?? null,
            'student_id' => $auth->studentId,
            'iat' => isset($claims['iat']) ? (int) $claims['iat'] : null,
            'exp' => isset($claims['exp']) ? (int) $claims['exp'] : null,
        ], __('success.user.loaded'), Response::HTTP_OK);
    }
}
