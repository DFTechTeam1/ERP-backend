<?php

use App\Enums\ErrorCode\ApiErrorCode;
use App\Exceptions\DataNotFound;

/**
 * The error-code foundation: a stable string `error_code` in the response envelope, decoupled from
 * (but able to drive) the HTTP status. Adding error codes is additive and backward compatible.
 */
it('maps each error code to its default HTTP status', function () {
    expect(ApiErrorCode::VALIDATION_ERROR->httpStatus())->toBe(422)
        ->and(ApiErrorCode::DATA_INVALID->httpStatus())->toBe(400)
        ->and(ApiErrorCode::DATA_NOT_FOUND->httpStatus())->toBe(404)
        ->and(ApiErrorCode::UNAUTHENTICATED->httpStatus())->toBe(401)
        ->and(ApiErrorCode::FORBIDDEN->httpStatus())->toBe(403)
        ->and(ApiErrorCode::SERVER_ERROR->httpStatus())->toBe(500);
});

it('derives the error_code string and HTTP status from an explicit ApiErrorCode', function () {
    $payload = errorResponse('Invalid payload', errorCode: ApiErrorCode::VALIDATION_ERROR);

    expect($payload['error'])->toBeTrue()
        ->and($payload['error_code'])->toBe('VALIDATION_ERROR')
        ->and($payload['code'])->toBe(422);
});

it('lets an explicit HTTP status win over the code default', function () {
    $payload = errorResponse('Conflict', code: 409, errorCode: ApiErrorCode::DATA_INVALID);

    expect($payload['error_code'])->toBe('DATA_INVALID')
        ->and($payload['code'])->toBe(409);
});

it('reads the error_code from a thrown domain exception without changing its legacy status', function () {
    $payload = errorResponse(new DataNotFound('Lead not found'));

    // The string code comes from the exception, but the HTTP status stays the legacy 400 default
    // (attaching codes to existing exceptions must not silently flip their status).
    expect($payload['error'])->toBeTrue()
        ->and($payload['error_code'])->toBe('DATA_NOT_FOUND')
        ->and($payload['code'])->toBe(400);
});

it('stays backward compatible when no error code is involved', function () {
    $payload = errorResponse('Something went wrong');

    expect($payload['code'])->toBe(400)
        ->and($payload['error_code'])->toBeNull();
});

it('emits error_code in the JSON body only when present', function () {
    // present -> included, alongside data
    $withCode = apiResponse(errorResponse('nope', errorCode: ApiErrorCode::DATA_NOT_FOUND));
    expect($withCode->getStatusCode())->toBe(404)
        ->and($withCode->getData(true))->toMatchArray(['error_code' => 'DATA_NOT_FOUND'])
        ->and($withCode->getData(true))->toHaveKey('data');

    // 422 -> included, alongside errors
    $validation = apiResponse(errorResponse('bad', data: ['name' => ['required']], errorCode: ApiErrorCode::VALIDATION_ERROR));
    expect($validation->getStatusCode())->toBe(422)
        ->and($validation->getData(true))->toMatchArray(['error_code' => 'VALIDATION_ERROR'])
        ->and($validation->getData(true))->toHaveKey('errors');

    // absent -> omitted (success response)
    $success = apiResponse(generalResponse('ok', false, ['id' => 1]));
    expect($success->getData(true))->not->toHaveKey('error_code')
        ->and($success->getData(true))->toHaveKey('data');
});
