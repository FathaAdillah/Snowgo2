<?php

namespace App\Support\Http;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A domain error rendered with a contract error code (docs/05-API-CONTRACT.md).
 */
final class ApiProblem extends HttpException
{
    /** @param array<string,mixed> $meta
     * @param  array<string,string>  $headers
     */
    public function __construct(
        int $status,
        public readonly string $errorCode,
        string $message,
        private readonly array $meta = [],
        private readonly array $headers = [],
    ) {
        parent::__construct($status, $message);
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->errorCode, $this->getMessage(), $this->getStatusCode(), null, $this->meta, $this->headers);
    }
}
