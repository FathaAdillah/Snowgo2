<?php

namespace App\Modules\Promotions\Http;

use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PromotionDirectoryController
{
    private const PROMOTION = 'array{id:int,name:string,kind:string,fixed_amount:int|null,percent_bps:int|null,min_spend_amount:int,max_discount_amount:int|null,priority:int,starts_at:string,ends_at:string,active:bool,automatic:bool}';

    private const COUPON = 'array{id:int,promotion_id:int,code:string,quota:int,held_qty:int,used_qty:int,per_user_limit:int,active:bool}';

    private const META = 'array{request_id:string,page:int,per_page:int,last_page:int,total:int}';

    public const FILTERS = [...ApiInput::PAGE, 'q' => 'sometimes|required|string|max:120', 'active' => 'sometimes|required|string|in:0,1,true,false'];

    private function promotions(): Builder
    {
        return DB::table('promotions')->select('id', 'name', 'kind', 'fixed_amount', 'percent_bps', 'min_spend_amount',
            'max_discount_amount', 'priority', 'active', 'automatic')
            ->selectRaw(<<<'SQL'
                to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') as starts_at,
                to_char(ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') as ends_at
                SQL);
    }

    private function coupons(): Builder
    {
        return DB::table('coupons')->select('id', 'promotion_id', 'code', 'quota', 'held_qty', 'used_qty', 'per_user_limit', 'active');
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<'.self::PROMOTION.'>,meta:'.self::META.'}')]
    public function promotionList(Request $request): JsonResponse
    {
        return $this->page($request, $this->promotions(), 'name', $request->validate(self::FILTERS));
    }

    #[Response(200, type: 'array{success:bool,message:string,data:'.self::PROMOTION.',meta:array{request_id:string}}')]
    #[Response(404, 'Promotion not found', type: ApiResponse::ERROR_SCHEMA)]
    public function promotion(int $id): JsonResponse
    {
        return $this->one($this->promotions(), $id);
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<'.self::COUPON.'>,meta:'.self::META.'}')]
    public function couponList(Request $request): JsonResponse
    {
        return $this->page($request, $this->coupons(), 'code', $request->validate(self::FILTERS));
    }

    #[Response(200, type: 'array{success:bool,message:string,data:'.self::COUPON.',meta:array{request_id:string}}')]
    #[Response(404, 'Coupon not found', type: ApiResponse::ERROR_SCHEMA)]
    public function coupon(int $id): JsonResponse
    {
        return $this->one($this->coupons(), $id);
    }

    private function one(Builder $query, int $id): JsonResponse
    {
        $record = $query->where('id', $id)->first();
        abort_if($record === null, 404);

        return ApiResponse::success($record)->header('Cache-Control', 'private, no-store');
    }

    /** @param array<string,mixed> $filters */
    private function page(Request $request, Builder $query, string $field, array $filters): JsonResponse
    {
        ApiInput::fields($request, $filters);
        if (isset($filters['q'])) {
            $query->whereLike($field, '%'.addcslashes($filters['q'], '\\%_').'%');
        }
        if (isset($filters['active'])) {
            $query->where('active', filter_var($filters['active'], FILTER_VALIDATE_BOOL));
        }
        $page = $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::success($page->items(), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(), 'total' => $page->total()])->header('Cache-Control', 'private, no-store');
    }
}
