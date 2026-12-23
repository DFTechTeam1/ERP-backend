<?php

namespace App\Exceptions\Contracts;

use App\Enums\ErrorCode\ApiErrorCode;

/**
 * A domain exception that carries a stable API error code. errorResponse() reads this so a thrown
 * exception maps automatically to both its `error_code` string and its HTTP status.
 */
interface HasErrorCode
{
    public function errorCode(): ApiErrorCode;
}
