<?php

namespace App\Exceptions;

use App\Enums\ErrorCode\ApiErrorCode;
use App\Exceptions\Contracts\HasErrorCode;
use Exception;
use Throwable;

class DataNotFound extends Exception implements HasErrorCode
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::DATA_NOT_FOUND;
    }
}
