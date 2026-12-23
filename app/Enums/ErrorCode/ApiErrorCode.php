<?php

namespace App\Enums\ErrorCode;

/**
 * Stable, machine-readable error codes returned to API clients as `error_code`.
 *
 * These are decoupled from the HTTP status: the HTTP status is transport-level, while the
 * `error_code` string is the contract the frontend/other services branch on. Each code also
 * declares its default HTTP status via httpStatus(), so callers no longer pass 400/422 by hand.
 *
 * Conventions (treat these as a public contract):
 *  - SCREAMING_SNAKE_CASE, grouped by a domain prefix (DATA_*, TASK_*, LEAD_*, DEAL_*, ...).
 *  - Describe the condition, not the fix (e.g. TASK_ALREADY_COMPLETED).
 *  - Only ever ADD codes; never rename or repurpose an existing one.
 */
enum ApiErrorCode: string
{
    // --- basic / generic ---
    case VALIDATION_ERROR = 'VALIDATION_ERROR';
    case DATA_INVALID = 'DATA_INVALID';
    case DATA_NOT_FOUND = 'DATA_NOT_FOUND';
    case UNAUTHENTICATED = 'UNAUTHENTICATED';
    case FORBIDDEN = 'FORBIDDEN';
    case SERVER_ERROR = 'SERVER_ERROR';

    case FORBIDDEN_TASK_ACTIVE = 'FORBID_TASK_ACTIVE';

    // --- domain-specific codes are added here incrementally, e.g. ---
    // case TASK_ALREADY_COMPLETED = 'TASK_ALREADY_COMPLETED';
    // case LEAD_ALREADY_CANCELLED = 'LEAD_ALREADY_CANCELLED';

    /**
     * The default HTTP status an endpoint returns alongside this error code.
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::VALIDATION_ERROR => 422,
            self::DATA_INVALID => 400,
            self::DATA_NOT_FOUND => 404,
            self::UNAUTHENTICATED => 401,
            self::FORBIDDEN => 403,
            self::SERVER_ERROR => 500,

            self::FORBIDDEN_TASK_ACTIVE => 400
        };
    }
}
