# Project Instructions

Laravel 12 API (PHP 8.2+) for the education/student information system. The web
app is the separate `education-web` repository. Read `README.md` for the
architecture, setup, endpoints and runtime files; this file only covers how to
change the code.

## Where code goes

- `app/Http/Controllers/Api/`: thin endpoints that call a service or action
- `app/Http/Requests/`: validation, one Form Request per operation
- `app/Services/<domain>/`, `app/Actions/`: business logic
- `app/OpenApi/`: the API contract (see `docs/openapi.md`)
- `lang/th/`: every message a user can see

## Conventions

- Answer with `ApiResponse::success()` and `ApiResponse::error()`. The
  `/api/portal-main-student/*` endpoints are the exception and keep Laravel's
  own error shape.
- Take user-facing messages from `lang/th/success.php`, `errors.php`,
  `student_import.php` and `validation.php`. Give a new request field a Thai
  name under `attributes` in `validation.php`.
- Never store or return a raw exception message. Pass the exception through
  `UserMessage` (`app/Helpers/UserMessage.php`) and log the original.
- Enforce roles with the `role:` middleware in `routes/api.php`. For student
  data a teacher or student may see, also check `StudentAccess`.
- Per-student JSON files are named by `students.id`. Get their paths from
  `StudentDataPaths` and read and write them through `LocalJsonFileStore`.
- Change a student's grades only through `StudentGradeJsonGenerator`. It locks
  the student and keeps the JSON files and the totals on the student row in
  step.
- Keep payload field names in snake_case and existing responses compatible:
  the web app depends on them.
- Never log or commit tokens, secrets or student data, including anything
  under `storage/app/private/`.

## Changing an endpoint

Update these together:

1. The route, its role middleware and the Form Request.
2. `app/OpenApi/Paths/` and `app/OpenApi/Schemas/`. A missing route fails
   `OpenApiGenerationTest`; an outdated request schema does not, so check it.
3. Tests for the behavior, and `RoleAuthorizationTest` when access is limited.
4. The endpoint table and feature list in `README.md`.
5. The service and types in `education-web` when it uses the endpoint. Deploy
   the API before the web app when the web app needs the change.

## Changing the schema

- Edit the table's original create migration, and add a new migration that
  brings already-migrated databases to the same schema. It must do nothing when
  the schema already matches.
  `2026_12_20_000001_add_student_sub_status_and_trim_student_statuses.php` is
  an example.
- Try it on a database with the old schema and on an empty one.
- Never clear master data in a migration.

## Self-check before handoff

Do this for every code change, without being asked:

1. Reread the whole `git diff` and fix what does not read cleanly: repeated
   logic, nested ternaries, long parameter lists, unclear names, outdated
   comments or messages and leftover debug code.
2. Run `git diff --check` and confirm with `git diff --stat` that every
   intended edit is in the files.
3. Run `vendor/bin/pint --dirty --test` and `php artisan test`. Tests use an
   in-memory SQLite database.
4. When trying a change against the local database, back up what it alters and
   restore it afterwards.
5. Report what was checked and what was not.

Inspect `git status` before editing and preserve unrelated changes.
