<?php

namespace App\Auth;

use Illuminate\Http\Request;

/**
 * Who is calling the API, read once from the verified JWT claims.
 *
 * AuthenticateJwt builds it after it has resolved current_role (the role the
 * user acts as, always one of the roles they hold) and stores it on the
 * request. Controllers, policies and middleware take it from the container
 * instead of reading the raw claims themselves.
 */
final class AuthContext
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_TEACHER = 'teacher';

    public const ROLE_STUDENT = 'student';

    /**
     * @param  list<string>  $roles
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public readonly array $roles,
        public readonly ?string $currentRole,
        public readonly ?string $nontriId,
        public readonly ?string $actor,
        public readonly ?int $departmentId,
        public readonly ?int $facultyId,
        public readonly ?int $studentId,
        public readonly array $claims = [],
    ) {}

    /**
     * @param  array<string, mixed>  $claims
     */
    public static function fromClaims(array $claims): self
    {
        $roles = $claims['role'] ?? [];
        $roles = array_values(array_filter(
            is_array($roles) ? $roles : [$roles],
            fn ($role) => is_string($role) && $role !== '',
        ));

        $currentRole = $claims['current_role'] ?? null;

        return new self(
            roles: $roles,
            currentRole: is_string($currentRole) && in_array($currentRole, $roles, true) ? $currentRole : null,
            nontriId: self::string($claims['nontri_id'] ?? null),
            actor: self::firstString($claims, ['nontri_id', 'sub', 'name', 'given_name']),
            departmentId: self::int($claims['department_id'] ?? null),
            facultyId: self::int($claims['faculty_id'] ?? null),
            studentId: self::int($claims['student_id'] ?? null),
            claims: $claims,
        );
    }

    /**
     * The context AuthenticateJwt stored on the request, or an anonymous one
     * for routes outside that middleware.
     */
    public static function fromRequest(Request $request): self
    {
        $context = $request->attributes->get(self::class);

        return $context instanceof self
            ? $context
            : self::fromClaims($request->attributes->get('jwt_claims', []));
    }

    public function isAdmin(): bool
    {
        return $this->currentRole === self::ROLE_ADMIN;
    }

    public function isTeacher(): bool
    {
        return $this->currentRole === self::ROLE_TEACHER;
    }

    public function isStudent(): bool
    {
        return $this->currentRole === self::ROLE_STUDENT;
    }

    /**
     * @param  list<string>  $roles
     */
    public function actsAs(array $roles): bool
    {
        return $this->currentRole !== null && in_array($this->currentRole, $roles, true);
    }

    /**
     * A student's nontri_id is their student code. Null for any other role.
     */
    public function studentCode(): ?string
    {
        return $this->isStudent() ? $this->nontriId : null;
    }

    /**
     * The actor written to created_by/imported_by style columns.
     */
    public function actorOr(string $fallback, int $maxLength = 150): string
    {
        return mb_substr($this->actor ?? $fallback, 0, $maxLength);
    }

    private static function string(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  list<string>  $keys
     */
    private static function firstString(array $claims, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = self::string($claims[$key] ?? null);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
