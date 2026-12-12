<?php

namespace App\OpenApi\Paths;

use App\OpenApi\ApiOperation;
use OpenApi\Spec as OA;

#[ApiOperation(method: OA\HttpMethod::Get, path: '/api/students/advisor-summary/history', operationId: 'getAdvisorSummaryHistory', summary: 'Get the advisor dashboard history: GPA by study year and plan status counts per term', tags: ['Students'], parameters: [new OA\Parameter\Query(name: 'teacher_id', schema: new OA\Schema(type: OA\Type::String, maxLength: 50))], errors: [401, 403, 422])]
#[ApiOperation(method: OA\HttpMethod::Get, path: '/api/students/advisor-summary/history/{academicYear}/{semester}', operationId: 'getAdvisorSummaryTermStudents', summary: 'List the students of one term of the advisor dashboard history', tags: ['Students'], parameters: [new OA\Parameter\Query(name: 'teacher_id', schema: new OA\Schema(type: OA\Type::String, maxLength: 50))], errors: [401, 403, 422])]
#[ApiOperation(method: OA\HttpMethod::Get, path: '/api/students/advisor-summary/gpax/{range}', operationId: 'getAdvisorSummaryGpaxStudents', summary: 'List the studying students of the advisor in one GPAX range', tags: ['Students'], parameters: [new OA\Parameter\Query(name: 'teacher_id', schema: new OA\Schema(type: OA\Type::String, maxLength: 50))], errors: [401, 403, 422])]
#[ApiOperation(method: OA\HttpMethod::Get, path: '/api/students/advisor-dashboard/v2/course-backlog', operationId: 'getAdvisorDashboardCourseBacklog', summary: 'Get the course backlog of the advisor dashboard from the reporting database', tags: ['Students'], parameters: [new OA\Parameter\Query(name: 'scope', schema: new OA\Schema(type: OA\Type::String, enum: ['advisor', 'department']))], errors: [401, 403, 422, 503])]
#[ApiOperation(method: OA\HttpMethod::Get, path: '/api/students/advisor-dashboard/source-status/{source}', operationId: 'getAdvisorDashboardSourceStatus', summary: 'Check whether a data source of the advisor dashboard (cmis or warehouse) is reachable', tags: ['Students'], errors: [401, 403, 404])]
#[ApiOperation(method: OA\HttpMethod::Post, path: '/api/students/advisor-dashboard/prerequisites', operationId: 'getAdvisorDashboardPrerequisites', summary: 'Get the prerequisites of up to 100 subjects from CMIS', tags: ['Students'], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(type: OA\Type::Object, required: ['subject_ids'], properties: [new OA\Property(property: 'subject_ids', schema: new OA\Schema(type: OA\Type::Array, items: new OA\Schema(type: OA\Type::Integer, minimum: 1), minItems: 1, maxItems: 100))]))), errors: [401, 403, 422, 503])]
final class AdvisorSummaryPaths {}
