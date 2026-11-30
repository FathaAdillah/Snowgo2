<?php

namespace App\Modules\Promotions\Http;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use DateTimeImmutable;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\IgnoreResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PromotionEditorController
{
    public const OPTIONAL = [
        'fixed_amount' => 'sometimes|nullable|integer|min:1|max:1000000000000',
        'percent_bps' => 'sometimes|nullable|integer|min:1|max:10000',
        'min_spend_amount' => 'sometimes|required|integer|min:0|max:1000000000000',
        'max_discount_amount' => 'sometimes|nullable|integer|min:0|max:1000000000000',
        'priority' => 'sometimes|required|integer|between:-2147483648,2147483647',
        'active' => 'sometimes|required|boolean', 'automatic' => 'sometimes|required|boolean',
    ];

    public const DATETIME = 'regex:/\A(?!0000)\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))\z/D';

    private const ONE = 'array{success:bool,message:string,data:'.PromotionDirectoryController::PROMOTION.',meta:array{request_id:string}}';

    private const INVALID = "array{success:false,message:string,code:'VALIDATION_FAILED'|'IDEMPOTENCY_KEY_REUSED',errors?:array<string,list<string>>,meta:array{request_id:string}}";

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[IgnoreResponse(200)]
    #[Response(201, 'Promotion created', type: self::ONE)]
    #[Response(409, 'Request in progress', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF mismatch', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, 'Invalid input or key', type: self::INVALID)]
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([...self::OPTIONAL, 'name' => 'required|string|max:160', 'kind' => 'required|string|in:FIXED,PERCENT',
            'starts_at' => ['required', 'string', 'date', self::DATETIME], 'ends_at' => ['required', 'string', 'date', self::DATETIME]]);

        return $this->save($request, $data, null);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Promotion updated', type: self::ONE)]
    #[Response(404, 'Promotion not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Request in progress', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF mismatch', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, 'Invalid input or key', type: self::INVALID)]
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([...self::OPTIONAL, 'name' => 'sometimes|required|string|max:160', 'kind' => 'sometimes|required|string|in:FIXED,PERCENT',
            'starts_at' => ['sometimes', 'required', 'string', 'date', self::DATETIME], 'ends_at' => ['sometimes', 'required', 'string', 'date', self::DATETIME]]);

        return $this->save($request, $data, $id);
    }

    /** @param array<string,mixed> $data */
    private function save(Request $request, array $data, ?int $id): JsonResponse
    {
        ApiInput::fields($request, $data);
        $actor = $request->user();
        $authorize = function () use ($actor, $data, $id) {
            $grants = ['promotions.promotion.view', 'promotions.promotion.manage', 'promotions.promotion.'.($id === null ? 'create' : 'update')];
            if (array_key_exists('active', $data) && ($id !== null || (bool) $data['active'])) {
                $grants[] = 'promotions.promotion.archive';
            }
            abort_unless($actor->fresh()?->can($grants), 403);

            return 'user:'.$actor->id;
        };

        return app(IdempotentMutation::class)->run($request, $authorize, function () use ($authorize, $data, $actor, $id) {
            $authorize();
            $old = $id === null ? null : DB::table('promotions')->where('id', $id)->lockForUpdate()->first();
            abort_if($id !== null && $old === null, 404);
            $merged = $data + (array) $old;
            if ((isset($merged['fixed_amount']) !== ($merged['kind'] === 'FIXED')) || (isset($merged['percent_bps']) !== ($merged['kind'] === 'PERCENT'))) {
                throw ValidationException::withMessages(['kind' => 'Supply exactly one discount value matching its kind.']);
            }
            if (new DateTimeImmutable($merged['starts_at']) >= new DateTimeImmutable($merged['ends_at'])) {
                throw ValidationException::withMessages(['ends_at' => 'End must be after start.']);
            }
            if ($id === null) {
                $id = DB::table('promotions')->insertGetId($data);
            } else {
                DB::table('promotions')->where('id', $id)->update($data);
            }
            $response = app(PromotionDirectoryController::class)->promotion($id);
            app(Journal::class)->audit('PromotionChanged', Subject::Promotion, $id, $actor->id, $old === null ? null : (array) $old, $response->getData(true)['data']);
            app(Outbox::class)->record('PromotionChanged', 'promotion', $id, []);

            return $response->setStatusCode($old === null ? 201 : 200);
        })->header('Cache-Control', 'private, no-store');
    }
}
