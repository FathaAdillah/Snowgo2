<?php

namespace App\Modules\Promotions\Http;

use App\Models\User;
use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Foundation\Outbox\Outbox;
use App\Modules\Promotions\PromotionScope;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class PromotionTargetController
{
    public const GRANTS = ['promotions.promotion.view', 'promotions.promotion.manage', 'promotions.promotion.update',
        'promotions.promotion.target', 'customers.customer.view', 'catalog.product.view', 'catalog.category.view'];

    private const ONE = 'array{success:bool,message:string,data:array{rule:array{version:int,product_ids?:list<int>,category_ids?:list<int>,customer_ids?:list<int>}|null,revision:string},meta:array{request_id:string}}';

    #[Response(200, type: self::ONE)]
    #[Response(404, 'Promotion not found', type: ApiResponse::ERROR_SCHEMA)]
    public function show(int $id): JsonResponse
    {
        $row = DB::table('promotions')->select('rule')->where('id', $id)->first() ?? abort(404);

        return ApiResponse::success(['rule' => $row->rule === null ? null : json_decode($row->rule, flags: JSON_THROW_ON_ERROR),
            'revision' => $this->revision($row->rule)])->header('Cache-Control', 'private, no-store');
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[BodyParameter('rule', required: true, type: 'array{version:1,product_ids?:list<int>,category_ids?:list<int>,customer_ids?:list<int>}|null', infer: false)]
    #[Response(200, type: self::ONE)]
    #[Response(404, 'Promotion not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Promotion active, revision changed or request in progress', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF mismatch', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, 'Invalid targets or key', type: ApiResponse::ERROR_SCHEMA)]
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'revision' => 'required|string|size:64',
            'audience' => 'required|string|in:ALL,SELECTED',
            'rule' => 'present|nullable|array:version,product_ids,category_ids,customer_ids',
            'rule.version' => 'required_with:rule|integer|between:1,1',
            'rule.product_ids' => 'sometimes|required|array|list|min:1|max:100', 'rule.product_ids.*' => 'integer|min:1|distinct',
            'rule.category_ids' => 'sometimes|required|array|list|min:1|max:100', 'rule.category_ids.*' => 'integer|min:1|distinct',
            'rule.customer_ids' => 'sometimes|required|array|list|min:1|max:100', 'rule.customer_ids.*' => 'integer|min:1|distinct',
        ]);
        ApiInput::fields($request, $data);
        $rule = $data['rule'];
        if (($rule === null) !== ($data['audience'] === 'ALL')) {
            throw ValidationException::withMessages(['audience' => 'ALL requires no rule; SELECTED requires explicit targets.']);
        }
        try {
            PromotionScope::fromRule($rule);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['rule' => 'Select at least one valid target, or explicitly clear the rule.']);
        }
        $actor = $request->user();
        $authorize = function () use ($actor) {
            abort_unless($actor->fresh()?->can(self::GRANTS), 403);

            return 'user:'.$actor->id;
        };

        return app(IdempotentMutation::class)->run($request, $authorize, function () use ($id, $data, $rule, $actor, $authorize) {
            $authorize();
            $promo = DB::table('promotions')->where('id', $id);
            $old = (clone $promo)->lockForUpdate()->first() ?? abort(404);
            if (! hash_equals($this->revision($old->rule), $data['revision'])) {
                throw new ApiProblem(409, 'VERSION_CONFLICT', 'Reload the targets before editing.');
            }
            if ($old->active) {
                throw new ApiProblem(409, 'INVALID_STATE_TRANSITION', 'Archive the promotion before replacing its targets.');
            }
            foreach (['product_ids' => 'products', 'category_ids' => 'categories', 'customer_ids' => 'users'] as $key => $table) {
                if (! isset($rule[$key])) {
                    continue;
                }
                $matches = DB::table($table)->whereIn('id', $rule[$key]);
                match ($key) {
                    'product_ids' => $matches->whereNull('deleted_at'),
                    'category_ids' => $matches->where('active', true)->whereNull('deleted_at'),
                    'customer_ids' => $matches->where('account_type', User::CUSTOMER)->whereNull('disabled_at'),
                };
                if ($matches->count() !== count($rule[$key])) {
                    throw ValidationException::withMessages([$key => 'One or more targets are unavailable.']);
                }
            }
            $promo->update(['rule' => $rule === null ? null : json_encode($rule, JSON_THROW_ON_ERROR)]);
            $response = $this->show($id);
            app(Journal::class)->audit('PromotionTargetsChanged', Subject::Promotion, $id, $actor->id,
                ['scope_revision' => $data['revision']], ['scope_revision' => $response->getData(true)['data']['revision']]);
            app(Outbox::class)->record('PromotionChanged', 'promotion', $id, []);

            return $response;
        })->header('Cache-Control', 'private, no-store');
    }

    private function revision(?string $rule): string
    {
        return hash_hmac('sha256', $rule ?? 'unrestricted', config('app.key'));
    }
}
