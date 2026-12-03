<?php

namespace App\Modules\Shipping\Http;

use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

final class CourierSyncController
{
    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: 'array{success:bool,message:string,data:array{count:int},meta:array{request_id:string}}')]
    #[Response(503, 'Provider error', type: 'array{is_success:false,message:string}')]
    public function __invoke(): JsonResponse
    {
        abort(410);
    }
}
