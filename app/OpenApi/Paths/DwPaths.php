<?php

namespace App\OpenApi\Paths;

use App\OpenApi\ApiOperation;
use OpenApi\Spec as OA;

#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/sync-metadata',
    operationId: 'dwSyncMetadata',
    summary: 'Get latest sync, import, and student change watermarks for DW ETL',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/departments',
    operationId: 'dwExportDepartments',
    summary: 'Export system departments and faculties (including inactive) for dim_department',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/curriculums',
    operationId: 'dwExportCurriculums',
    summary: 'Export curriculums and study plan mappings for dim_curriculum and map_source_course',
    tags: ['Data Warehouse'],
    parameters: [
        new OA\Parameter\Query(name: 'include_cmis', schema: new OA\Schema(type: OA\Type::Boolean, default: true)),
    ],
    errors: [401, 422],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/academic-terms',
    operationId: 'dwExportAcademicTerms',
    summary: 'Export academic terms from calendars, entry years, and grade attempts for dim_academic_term',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/schools',
    operationId: 'dwExportSchools',
    summary: 'Export high schools with subdistrict, district, and province for dim_school_geo',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/admission-channels',
    operationId: 'dwExportAdmissionChannels',
    summary: 'Export admission channels for dim_tcas_channel',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/advisors',
    operationId: 'dwExportAdvisors',
    summary: 'Export current student advisors (optionally merged with CMIS personnel) for dim_advisor',
    tags: ['Data Warehouse'],
    parameters: [
        new OA\Parameter\Query(name: 'include_cmis', schema: new OA\Schema(type: OA\Type::Boolean, default: false)),
    ],
    errors: [401, 422],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/subjects',
    operationId: 'dwExportSubjects',
    summary: 'Export deduplicated subjects from stored CMIS study plans for dim_subject',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/plan-slots',
    operationId: 'dwExportPlanSlots',
    summary: 'Export curriculum study plan slots (compulsory, elective, free elective, and hours) for dim_plan_slot',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/grades',
    operationId: 'dwExportGrades',
    summary: 'Export static grade reference definitions for dim_grade',
    tags: ['Data Warehouse'],
    errors: [401],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/students',
    operationId: 'dwExportStudents',
    summary: 'Export cursor-paginated student records for dim_student and fact_student_admissions',
    tags: ['Data Warehouse'],
    parameters: [
        new OA\Parameter\Query(name: 'after_id', schema: new OA\Schema(type: OA\Type::Integer, minimum: 0, default: 0)),
        new OA\Parameter\Query(name: 'per_page', schema: new OA\Schema(type: OA\Type::Integer, minimum: 1, maximum: 500, default: 200)),
        new OA\Parameter\Query(name: 'updated_since', schema: new OA\Schema(type: OA\Type::String, format: 'date-time')),
        new OA\Parameter\Query(name: 'include_deleted', schema: new OA\Schema(type: OA\Type::Boolean, default: true)),
    ],
    errors: [401, 422],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/student-courses',
    operationId: 'dwExportStudentCourses',
    summary: 'Export cursor-paginated course enrollment attempts for fact_student_course',
    tags: ['Data Warehouse'],
    parameters: [
        new OA\Parameter\Query(name: 'after_id', schema: new OA\Schema(type: OA\Type::Integer, minimum: 0, default: 0)),
        new OA\Parameter\Query(name: 'per_page', schema: new OA\Schema(type: OA\Type::Integer, minimum: 1, maximum: 500, default: 200)),
        new OA\Parameter\Query(name: 'updated_since', schema: new OA\Schema(type: OA\Type::String, format: 'date-time')),
        new OA\Parameter\Query(name: 'include_deleted', schema: new OA\Schema(type: OA\Type::Boolean, default: true)),
    ],
    errors: [401, 422],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/student-term-snapshots',
    operationId: 'dwExportStudentTermSnapshots',
    summary: 'Export cursor-paginated per-term academic snapshots for fact_student_term_snapshot',
    tags: ['Data Warehouse'],
    parameters: [
        new OA\Parameter\Query(name: 'after_id', schema: new OA\Schema(type: OA\Type::Integer, minimum: 0, default: 0)),
        new OA\Parameter\Query(name: 'per_page', schema: new OA\Schema(type: OA\Type::Integer, minimum: 1, maximum: 500, default: 200)),
        new OA\Parameter\Query(name: 'updated_since', schema: new OA\Schema(type: OA\Type::String, format: 'date-time')),
        new OA\Parameter\Query(name: 'include_deleted', schema: new OA\Schema(type: OA\Type::Boolean, default: true)),
    ],
    errors: [401, 422],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
#[ApiOperation(
    method: OA\HttpMethod::Get,
    path: '/api/dw/v1/student-plan-fulfillments',
    operationId: 'dwExportStudentPlanFulfillments',
    summary: 'Export cursor-paginated study plan fulfillment rows (compulsory, elective, free elective, and graded hours slots) for fact_student_plan',
    tags: ['Data Warehouse'],
    parameters: [
        new OA\Parameter\Query(name: 'after_id', schema: new OA\Schema(type: OA\Type::Integer, minimum: 0, default: 0)),
        new OA\Parameter\Query(name: 'per_page', schema: new OA\Schema(type: OA\Type::Integer, minimum: 1, maximum: 500, default: 200)),
        new OA\Parameter\Query(name: 'updated_since', schema: new OA\Schema(type: OA\Type::String, format: 'date-time')),
        new OA\Parameter\Query(name: 'include_deleted', schema: new OA\Schema(type: OA\Type::Boolean, default: true)),
    ],
    errors: [401, 422],
    security: [new OA\Security\Requirement(scheme: 'dwApiKey')],
)]
final class DwPaths {}
