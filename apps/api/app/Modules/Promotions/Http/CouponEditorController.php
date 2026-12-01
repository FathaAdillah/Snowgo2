<?php

namespace App\Modules\Promotions\Http;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\IgnoreResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CouponEditorController
{
    private const ONE = 'array{success:bool,message:string,data:'.PromotionDirectoryController::COUPON.',meta:array{request_id:string}}';

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[IgnoreResponse(200)]
    #[Response(201, 'Inactive coupon created', type: self::ONE)]
    #[Response(409, 'Duplicate code or request in progress', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF mismatch', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, 'Invalid input or key', type: ApiResponse::ERROR_SCHEMA)]
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'promotion_id' => 'required|integer|min:1', 'code' => 'required|string|max:80|alpha_dash:ascii',
            'quota' => 'required|integer|between:0,2147483647', 'per_user_limit' => 'required|integer|between:1,2147483647',
        ]);

        return $this->save($request, $data, null);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Coupon updated', type: self::ONE)]
    #[Response(404, 'Coupon not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Quota already allocated or request in progress', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF mismatch', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, 'Invalid input or key', type: ApiResponse::ERROR_SCHEMA)]
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'quota' => 'sometimes|required|integer|between:0,2147483647', 'per_user_limit' => 'sometimes|required|integer|between:1,2147483647',
            'active' => 'sometimes|required|boolean',
        ]);

        return $this->save($request, $data, $id);
    }

    /** @param array<string,mixed> $data */
    private function save(Request $request, array $data, ?int $id): JsonResponse
    {
        ApiInput::fields($request, $data);
        $actor = $request->user();
        $authorize = function () use ($actor, $data, $id) {
            $grants = ['promotions.coupon.view', 'promotions.coupon.manage', 'promotions.coupon.'.($id === null ? 'create' : 'update')];
            if (array_key_exists('active', $data)) {
                $grants[] = 'promotions.coupon.archive';
            }
            abort_unless($actor->fresh()?->can($grants), 403);

            return 'user:'.$actor->id;
        };

        return app(IdempotentMutation::class)->run($request, $authorize, function () use ($authorize, $actor, $data, $id) {
            $authorize();
            $old = null;
            if ($id === null) {
                if (! DB::table('promotions')->where('id', $data['promotion_id'])->exists()) {
                    throw ValidationException::withMessages(['promotion_id' => 'Promotion not found.']);
                }
                try {
                    $id = DB::table('coupons')->insertGetId($data + ['active' => false]);
                } catch (UniqueConstraintViolationException) {
                    throw new ApiProblem(409, 'DUPLICATE_RESOURCE', 'Coupon code already exists.');
                }
            } else {
                $coupon = DB::table('coupons')->where('id', $id);
                $old = (clone $coupon)->lockForUpdate()->first();
                abort_if($old === null, 404);
                if (isset($data['quota']) && $data['quota'] < $old->held_qty + $old->used_qty) {
                    throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Quota is below allocated uses.');
                }
                if (isset($data['per_user_limit']) && $data['per_user_limit'] < $old->per_user_limit &&
                    DB::table('coupon_usages')->select('user_id')->where('coupon_id', $id)->whereIn('status', ['HELD', 'USED'])
                        ->groupBy('user_id')->havingRaw('count(*) > ?', [$data['per_user_limit']])->exists()) {
                    throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Customer limit is below allocated uses.');
                }
                $coupon->update($data);
            }
            $response = app(PromotionDirectoryController::class)->coupon($id);
            app(Journal::class)->audit('CouponChanged', Subject::Coupon, $id, $actor->id, $old === null ? null : (array) $old, $response->getData(true)['data']);
            app(Outbox::class)->record('CouponChanged', 'coupon', $id, []);

            return $response->setStatusCode($old === null ? 201 : 200);
        })->header('Cache-Control', 'private, no-store');
    }
}
