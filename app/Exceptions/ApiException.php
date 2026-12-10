<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A refusal the customer API reports with a stable code the agency's app can
 * match on, in the API's one error shape:
 *
 *     {"error": {"code": "account_inactive", "message": "…"}}
 *
 * Extra keys go inside `error`, beside the code. An HTTP exception, so a
 * refusal is never reported as an error. Validation errors keep Laravel's 422
 * shape (`message` and `errors`).
 */
class ApiException extends HttpException
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(int $status, public readonly string $errorCode, string $message, public readonly array $extra = [])
    {
        parent::__construct($status, $message);
    }

    /**
     * The API's error body for a code and a message.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function respond(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message, ...$extra]], $status);
    }

    /**
     * Render the exception as an HTTP response.
     */
    public function render(): JsonResponse
    {
        return self::respond($this->getStatusCode(), $this->errorCode, $this->getMessage(), $this->extra);
    }
}
