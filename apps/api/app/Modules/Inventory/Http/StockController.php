<?php

namespace App\Modules\Inventory\Http;

use App\Modules\Inventory\InventoryData as Data;
use App\Modules\Inventory\StockLedger;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\IgnoreResponse;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StockController
{
    #[Response(200, 'Goods physically held for procurement orders (not sellable RTS)', type: 'array{success:bool,message:string,data:list<array{id:string,order_number:string,name:string|null,sku:string|null,variant:string|null,thumbnail_url:string|null,warehouse_name:string,received_qty:int,shipped_qty:int,on_hand:int}>,meta:'.Data::META.'}')]
    public function procurement(Request $request): JsonResponse
    {
        $d = $request->validate([...ApiInput::PAGE, 'q' => 'sometimes|required|string|max:120']);
        ApiInput::fields($request, $d);
        $received = DB::table('procurement_receipt_lines as r')->join('procurement_batch_items as bi', 'bi.id', '=', 'r.batch_item_id')
            ->where('r.received_qty', '>', 0)->groupBy('bi.order_item_id')->select('bi.order_item_id')
            ->selectRaw('min(r.warehouse_id) as warehouse_id, sum(r.received_qty)::int as received_qty');
        $rows = DB::table('order_items as i')->joinSub($received, 'r', 'r.order_item_id', '=', 'i.id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')->leftJoin('warehouses as w', 'w.id', '=', 'r.warehouse_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->whereColumn('r.received_qty', '>', 'i.shipped_qty')
            ->select('i.public_id as id', 'o.number as order_number', 'i.product_snapshot as name', 'i.sku_snapshot as sku', 'r.received_qty', 'i.shipped_qty', 'i.variant_snapshot as variant')
            ->selectSub(DB::table('product_media as m')->select('m.published_key')->whereColumn('m.product_id', 'v.product_id')
                ->where(fn ($q) => $q->whereColumn('m.variant_id', 'v.id')->orWhereNull('m.variant_id'))
                ->where('m.active', true)->whereNotNull('m.published_key')->orderByRaw('m.variant_id IS NULL')->orderBy('m.position')->orderBy('m.id')->limit(1), 'thumbnail_url')
            ->selectRaw("coalesce(w.name, 'Belum tercatat') as warehouse_name, r.received_qty - i.shipped_qty as on_hand");
        if (isset($d['q'])) {
            $term = '%'.addcslashes($d['q'], '\\%_').'%';
            $rows->where(fn ($q) => $q->whereLike('o.number', $term)->orWhereLike('i.sku_snapshot', $term)->orWhereLike('i.product_snapshot', $term));
        }

        return Data::page($rows, 'i.id', $request, Data::withThumbnail(...));
    }

    private const LEVEL = 'array{success:bool,message:string,data:'.Data::LEVEL.',meta:array{request_id:string}}';

    private const ADJUSTMENT = 'array{success:bool,message:string,data:'.Data::ADJUSTMENT.',meta:array{request_id:string}}';

    #[Response(200, 'Stock levels', type: 'array{success:bool,message:string,data:list<'.Data::LEVEL.'>,meta:'.Data::META.'}')]
    public function levels(Request $request): JsonResponse
    {
        $data = $request->validate([...ApiInput::PAGE, 'warehouse' => 'sometimes|required|string|max:32|'.Data::CODE,
            'sku' => 'sometimes|required|string|max:80|'.Data::CODE, 'q' => 'sometimes|required|string|max:120', 'low_stock' => Data::BOOL_FILTER]);
        ApiInput::fields($request, $data);
        $q = Data::levels();
        if (isset($data['warehouse'])) {
            $q->where('w.code', $data['warehouse']);
        }
        if (isset($data['sku'])) {
            $q->where('v.sku', $data['sku']);
        }
        if (isset($data['q'])) {
            Data::searchProducts($q, $data['q']);
        }
        if (isset($data['low_stock'])) {
            $q->whereColumn('l.available', $request->boolean('low_stock') ? '<=' : '>', 'l.reorder_point');
        }

        return Data::page($q, 'l.id', $request, Data::withThumbnail(...));
    }

    #[Response(200, 'Stock level', type: self::LEVEL)]
    #[Response(404, 'Not found', type: ApiResponse::ERROR_SCHEMA)]
    public function level(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return Data::detail(Data::levels(), 'l.id', $id, map: Data::withThumbnail(...));
    }

    #[Response(200, 'Movement ledger', type: 'array{success:bool,message:string,data:list<'.Data::MOVEMENT.'>,meta:array{request_id:string,next_cursor:string|null}}')]
    public function movements(Request $request): JsonResponse
    {
        $data = $request->validate(['per_page' => ApiInput::PAGE['per_page'], 'cursor' => 'sometimes|required|string|max:128', 'q' => 'sometimes|required|string|max:120',
            'level_id' => 'sometimes|required|'.Data::ID, 'type' => 'sometimes|required|string|in:INITIAL,PURCHASE,ADJUSTMENT_IN,ADJUSTMENT_OUT,RESERVATION,RESERVATION_RELEASE,COMMIT,COMMIT_RELEASE,SALE,RETURN,REPLACEMENT', ...Data::DATES]);
        ApiInput::fields($request, $data);
        $q = Data::movements();
        foreach (['level_id', 'type'] as $field) {
            if (isset($data[$field])) {
                $q->where("m.$field", $data[$field]);
            }
        }
        if (isset($data['q'])) {
            Data::searchProducts($q, $data['q']);
        }
        Data::dates($q, 'm.occurred_at', $request);
        if (isset($data['cursor'])) {
            $cursor = base64_decode($data['cursor'], true);
            if (! is_string($cursor) || (int) $cursor <= 0 || (string) (int) $cursor !== $cursor) {
                throw ValidationException::withMessages(['cursor' => 'Invalid ledger cursor.']);
            }
            $q->where('m.id', '<', (int) $cursor);
        }
        $limit = (int) ($data['per_page'] ?? 20);
        $rows = $q->orderByDesc('m.id')->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return ApiResponse::success($page->all(), meta: ['next_cursor' => $rows->count() > $limit ? base64_encode((string) $page->last()->id) : null])->header('Cache-Control', 'private, no-store');
    }

    #[Response(200, 'Stock movement', type: 'array{success:bool,message:string,data:'.Data::MOVEMENT.',meta:array{request_id:string}}')]
    #[Response(404, 'Not found', type: ApiResponse::ERROR_SCHEMA)]
    public function movement(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return Data::detail(Data::movements(), 'm.id', $id);
    }

    #[Response(200, 'Applied adjustments', type: 'array{success:bool,message:string,data:list<'.Data::ADJUSTMENT.'>,meta:'.Data::META.'}')]
    public function adjustments(Request $request): JsonResponse
    {
        $data = $request->validate([...ApiInput::PAGE, 'status' => 'sometimes|required|string|in:APPLIED', ...Data::DATES]);
        ApiInput::fields($request, $data);
        $q = Data::adjustments();
        Data::dates($q, 'a.created_at', $request);

        return Data::page($q, 'a.id', $request);
    }

    #[Response(200, 'Applied adjustment', type: self::ADJUSTMENT)]
    #[Response(404, 'Not found', type: ApiResponse::ERROR_SCHEMA)]
    public function adjustment(Request $request, int $id): JsonResponse
    {
        ApiInput::fields($request, []);

        return Data::detail(Data::adjustments(), 'a.id', $id);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Stock received', type: self::LEVEL)]
    #[Response(403, 'Permission denied', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(404, 'Warehouse or SKU not active', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Duplicate operation or quantity conflict', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF token mismatch', type: ApiResponse::ERROR_SCHEMA)]
    public function receive(Request $request, StockLedger $ledger): JsonResponse
    {
        $data = $request->validate(['warehouse_id' => 'required|'.Data::ID, 'sku' => 'required|string|max:80|'.Data::CODE,
            'qty' => 'required|integer|min:1|max:10000', 'type' => 'required|string|in:INITIAL,PURCHASE',
            'reason_code' => 'required|string|max:48|'.Data::CODE, 'note' => 'sometimes|nullable|string|max:1000']);

        return InventoryMutation::run($request, $data, 'inventory.receipt.create', fn (int $actor, string $key) => Data::detail(Data::levels(), 'l.id', $ledger->receive($data, $actor, $key)));
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[IgnoreResponse(200)]
    #[Response(201, 'Adjustment created and applied', type: self::ADJUSTMENT)]
    #[Response(403, 'Permission denied', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(404, 'Active stock level not found', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Duplicate operation or quantity conflict', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(419, 'CSRF token mismatch', type: ApiResponse::ERROR_SCHEMA)]
    public function adjust(Request $request, StockLedger $ledger): JsonResponse
    {
        $data = $request->validate(['level_id' => 'required|'.Data::ID, 'delta' => 'required|integer|not_in:0|min:-2147483647|max:2147483647',
            'reason_code' => 'required|string|max:48|'.Data::CODE, 'note' => 'sometimes|nullable|string|max:1000']);

        return InventoryMutation::run($request, $data, 'inventory.adjustment.create', fn (int $actor, string $key) => Data::detail(Data::adjustments(), 'a.id', $ledger->adjust($data, $actor, $key), 201));
    }
}
