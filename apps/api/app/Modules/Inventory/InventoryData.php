<?php

namespace App\Modules\Inventory;

use App\Modules\Orders\StockOwner;
use App\Support\Http\ApiResponse;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class InventoryData
{
    public const ID = 'integer|min:1|max:2147483647';

    public const CODE = 'regex:/\A[A-Za-z0-9_.-]+\z/D';

    public const BOOL_FILTER = 'sometimes|required|string|in:0,1,true,false';

    public const DATES = ['from' => 'sometimes|required|date', 'to' => 'sometimes|required|date'];

    public const META = 'array{request_id:string,page:int,per_page:int,total:int,last_page:int}';

    public const WAREHOUSE = 'array{id:int,code:string,name:string,district_id:int,district_name:string,district_code:string,address:string,sender_phone:string|null,sender_email:string|null,latitude:float|null,longitude:float|null,komerce_destination_label:string|null,is_default:bool,active:bool}';

    public const LEVEL = 'array{id:int,warehouse_id:int,sku:string,on_hand:int,reserved:int,committed:int,available:int,reorder_point:int,warehouse_code:string,warehouse_name:string,variant_name:string,product_name:string,thumbnail_url:string|null}';

    public const MOVEMENT = 'array{id:int,level_id:int,type:string,source_key:string,on_hand_delta:int,reserved_delta:int,committed_delta:int,reason_code:string|null,occurred_at:string,sku:string,variant_name:string,product_name:string,warehouse_name:string,order_number:string|null}';

    public const RESERVATION = 'array{id:int,order_number:string,sku:string,qty:int,status:string,expires_at:string,shipped_qty:int,released_qty:int,warehouse_name:string,variant_name:string,product_name:string}';

    public const RESERVATION_DETAIL = 'array{id:int,order_number:string,sku:string,qty:int,status:string,expires_at:string,shipped_qty:int,released_qty:int,warehouse_name:string,variant_name:string,product_name:string,events:list<array{id:int,type:string,on_hand_delta:int,reserved_delta:int,committed_delta:int,occurred_at:string}>}';

    public const ADJUSTMENT = 'array{id:int,level_id:int,delta:int,reason_code:string,created_at:string,sku:string,variant_name:string,product_name:string,warehouse_name:string}';

    public static function reservations(): Builder
    {
        return DB::table('stock_reservations as r')->joinSub(StockOwner::lines(), 'line', 'line.id', '=', 'r.order_item_id')
            ->join('inventory_levels as l', 'l.id', '=', 'r.level_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->join('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->select('r.id', 'line.number as order_number', 'line.sku_snapshot as sku', 'r.qty', 'r.status', 'r.expires_at', 'r.shipped_qty', 'r.released_qty',
                'w.name as warehouse_name', 'v.name as variant_name', 'p.name as product_name');
    }

    public static function warehouses(): Builder
    {
        return DB::table('warehouses as w')->join('regions as d', 'd.id', '=', 'w.district_id')
            ->leftJoin('komerce_destinations as kd', 'kd.region_id', '=', 'd.id')
            ->select('w.id', 'w.code', 'w.name', 'd.id as district_id', 'd.name as district_name', 'd.code as district_code',
                'w.address', 'w.sender_phone', 'w.sender_email', 'w.latitude', 'w.longitude', 'kd.label as komerce_destination_label', 'w.is_default', 'w.active');
    }

    public static function levels(): Builder
    {
        $thumb = DB::table('product_media')->selectRaw('DISTINCT ON (product_id) product_id, published_key')
            ->where('active', true)->whereNotNull('published_key')->orderBy('product_id')->orderBy('position')->orderBy('id');

        return DB::table('inventory_levels as l')->join('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoinSub($thumb, 'pm', 'pm.product_id', '=', 'p.id')
            ->select('l.id', 'l.warehouse_id', 'v.sku', 'l.on_hand', 'l.reserved', 'l.committed', 'l.available', 'l.reorder_point',
                'w.code as warehouse_code', 'w.name as warehouse_name', 'v.name as variant_name', 'p.name as product_name', 'pm.published_key as thumbnail_url');
    }

    public static function movements(): Builder
    {
        return DB::table('inventory_movements as m')
            ->join('inventory_levels as l', 'l.id', '=', 'm.level_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->join('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('stock_reservations as r', 'r.id', '=', 'm.reservation_id')
            ->leftJoinSub(StockOwner::lines(), 'line', 'line.id', '=', 'r.order_item_id')
            ->select('m.id', 'm.level_id', 'm.type', 'm.source_key', 'm.on_hand_delta', 'm.reserved_delta', 'm.committed_delta', 'm.reason_code', 'm.occurred_at',
                'v.sku', 'v.name as variant_name', 'p.name as product_name', 'w.name as warehouse_name', 'line.number as order_number');
    }

    public static function adjustments(): Builder
    {
        return DB::table('stock_adjustments as a')->join('inventory_movements as m', 'm.id', '=', 'a.movement_id')
            ->join('inventory_levels as l', 'l.id', '=', 'a.level_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->join('product_variants as v', 'v.id', '=', 'l.variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->select('a.id', 'a.level_id', 'a.delta', 'm.reason_code', 'a.created_at',
                'v.sku', 'v.name as variant_name', 'p.name as product_name', 'w.name as warehouse_name');
    }

    /** @return array<int, object> Ledger rows generated against one hold. */
    public static function reservationEvents(int $id): array
    {
        return DB::table('inventory_movements')->where('reservation_id', $id)->orderBy('id')
            ->get(['id', 'type', 'on_hand_delta', 'reserved_delta', 'committed_delta', 'occurred_at'])
            ->map(fn ($e) => tap($e, fn ($e) => $e->occurred_at = Carbon::parse($e->occurred_at)->toISOString()))->all();
    }

    /** Match SKU or product/variant name for staff pickers and list search. */
    public static function searchProducts(Builder $query, string $term): void
    {
        $like = '%'.addcslashes($term, '\\%_').'%';
        $query->where(fn (Builder $q) => $q->whereLike('v.sku', $like)->orWhereLike('v.name', $like)->orWhereLike('p.name', $like));
    }

    /** Convert the stored media key to the public thumbnail URL used by catalog lists. */
    public static function withThumbnail(object $row): object
    {
        $row->thumbnail_url = $row->thumbnail_url ? Storage::disk('catalog')->url($row->thumbnail_url) : null;

        return $row;
    }

    /** @param  null|callable(object):object  $map */
    public static function detail(Builder $query, string $idColumn, int $id, int $status = 200, ?callable $map = null): JsonResponse
    {
        $row = $query->where($idColumn, $id)->first() ?? abort(404);

        return ApiResponse::success($map ? $map($row) : $row, status: $status)->header('Cache-Control', 'private, no-store');
    }

    /** @param  null|callable(object):object  $map */
    public static function page(Builder $query, string $idColumn, Request $request, ?callable $map = null): JsonResponse
    {
        $page = $query->orderByDesc($idColumn)->paginate($request->integer('per_page', 20));
        $items = $map ? array_map($map, $page->items()) : $page->items();

        return ApiResponse::success($items, meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    public static function dates(Builder $query, string $column, Request $request): void
    {
        $from = $request->date('from');
        $to = $request->date('to');
        if ($to && strlen($request->input('to')) === 10) {
            $to->endOfDay();
        }
        if ($from && $to && $from->gt($to)) {
            throw ValidationException::withMessages(['to' => 'Must not precede from.']);
        }
        $query->when($from, fn ($q) => $q->where($column, '>=', $from?->toISOString()))
            ->when($to, fn ($q) => $q->where($column, '<=', $to?->toISOString()));
    }
}
