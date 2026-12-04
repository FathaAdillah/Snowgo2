<?php

namespace App\Modules\Procurement\Http;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Foundation\Outbox\Outbox;
use App\Modules\Procurement\BatchLifecycle;
use App\Modules\Procurement\BatchSources;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VendorShipmentController
{
    private const ROW = 'array{id:int,batch_number:string,supplier_name:string|null,courier_name:string,tracking_number:string,status:string,shipped_on:string,eta_date:string|null,note:string|null,version:int}';

    private const STATUSES = 'SHIPPED,IN_TRANSIT,ARRIVED_IN_INDONESIA,AT_WAREHOUSE,PROBLEM';

    #[Response(200, 'Private archive for one vendor parcel', type: 'array{success:bool,message:string,data:list<array{id:string,label:string,mime:string,status:string}>,meta:array{request_id:string}}')]
    public function archive(int $id): JsonResponse
    {
        abort_unless(DB::table('procurement_vendor_shipments')->where('id', $id)->exists(), 404);
        $files = DB::table('stored_files')->where(['owner_type' => 'vendor_shipment', 'owner_id' => $id, 'collection' => 'vendor_receipt'])
            ->where('status', '<>', 'DELETED')->orderByDesc('id')->get(['public_id as id', 'original_name as label', 'mime', 'status']);

        return ApiResponse::success($files)->header('Cache-Control', 'private, no-store');
    }

    private function select(): Builder
    {
        return DB::table('procurement_vendor_shipments as s')->join('procurement_batches as b', 'b.id', '=', 's.batch_id')
            ->leftJoin('suppliers as v', 'v.id', '=', 'b.supplier_id')
            ->select('s.id', 'b.number as batch_number', 'v.name as supplier_name', 's.courier_name', 's.tracking_number',
                's.status', 's.shipped_on', 's.eta_date', 's.note', 's.version', 's.batch_id');
    }

    /** @return array<string, mixed> */
    private function data(object $row): array
    {
        return collect((array) $row)->except('batch_id')->all();
    }

    #[Response(200, 'Vendor shipment recap', type: 'array{success:bool,message:string,data:list<'.self::ROW.'>,meta:array{request_id:string,page:int,per_page:int,last_page:int,total:int}}')]
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([...ApiInput::PAGE, 'supplier_id' => 'sometimes|required|integer|min:1',
            'status' => 'sometimes|required|string|in:'.self::STATUSES, 'q' => 'sometimes|required|string|max:120',
            'batch' => 'sometimes|required|string|max:40']);
        ApiInput::fields($request, $d);
        $q = $this->select()
            ->when(isset($d['supplier_id']), fn ($q) => $q->where('b.supplier_id', (int) $d['supplier_id']))
            ->when(isset($d['status']), fn ($q) => $q->where('s.status', $d['status']))
            ->when(isset($d['batch']), fn ($q) => $q->where('b.number', $d['batch']))
            ->when(isset($d['q']), fn ($q) => $q->where(fn ($q) => $q->where('s.tracking_number', 'ilike', '%'.$d['q'].'%')->orWhere('b.number', 'ilike', '%'.$d['q'].'%')));
        $p = $q->orderByDesc('s.id')->paginate((int) ($d['per_page'] ?? 20), page: (int) ($d['page'] ?? 1));

        return ApiResponse::success(array_map(fn ($row) => $this->data($row), $p->items()), meta: ['page' => $p->currentPage(), 'total' => $p->total(), 'per_page' => $p->perPage(), 'last_page' => $p->lastPage()]);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(201, 'Vendor shipment recorded', type: 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}')]
    #[Response(404, 'Unknown batch', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Duplicate tracking number', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, type: BatchController::INVALID)]
    public function create(Request $request, string $number): JsonResponse
    {
        $d = $request->validate(['order_item_ids' => 'sometimes|required|array|min:1|max:200', 'order_item_ids.*' => 'required|string|distinct|max:64', 'courier_name' => 'required|string|max:80', 'tracking_number' => 'required|string|max:120',
            'status' => 'required|string|in:'.self::STATUSES, 'shipped_on' => 'required|date_format:Y-m-d',
            'eta_date' => 'sometimes|nullable|date_format:Y-m-d', 'note' => 'sometimes|nullable|string|max:1000']);
        ApiInput::fields($request, $d);
        $actor = $request->user();

        return app(IdempotentMutation::class)->run($request, fn () => 'user:'.$actor->id, function () use ($actor, $number, $d) {
            $batch = BatchSources::lockBatch($number);
            if (isset($d['order_item_ids'])) {
                $count = DB::table('procurement_batch_items as bi')->join('order_items as i', 'i.id', '=', 'bi.order_item_id')
                    ->where('bi.batch_id', $batch->id)->whereIn('i.public_id', $d['order_item_ids'])->count();
                abort_unless($count === count($d['order_item_ids']), 422, 'Pilih item dari batch ini.');
                $d['order_item_ids'] = json_encode(array_values($d['order_item_ids']), JSON_THROW_ON_ERROR);
            }
            if ($batch->stage === 'PENDING_PURCHASE') {
                abort_unless($actor->can('procurement.batch.stage'), 403);
                app(BatchLifecycle::class)->stage($batch, ['stage' => 'PURCHASED', 'note' => 'Pembelian dikonfirmasi melalui resi vendor.'], $actor->id);
            }
            try {
                $id = DB::table('procurement_vendor_shipments')->insertGetId($d + ['batch_id' => $batch->id, 'created_by' => $actor->id]);
            } catch (UniqueConstraintViolationException) {
                throw new ApiProblem(409, 'DUPLICATE_RESOURCE', 'Nomor resi sudah tercatat pada batch ini.');
            }
            $row = $this->select()->where('s.id', $id)->firstOrFail();
            app(Journal::class)->audit('VendorShipmentCreated', Subject::VendorShipment, $id, $actor->id, null, (array) $row);
            app(Outbox::class)->record('VendorShipmentCreated', 'procurement_vendor_shipment', $id, ['batch_number' => $batch->number]);

            return ApiResponse::success($this->data($row), status: 201);
        })->header('Cache-Control', 'private, no-store');
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Vendor shipment updated', type: 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}')]
    #[Response(404, 'Unknown vendor shipment', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(409, 'Stale version', type: ApiResponse::ERROR_SCHEMA)]
    #[Response(422, type: BatchController::INVALID)]
    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['status' => 'sometimes|required|string|in:'.self::STATUSES,
            'eta_date' => 'sometimes|nullable|date_format:Y-m-d', 'note' => 'sometimes|nullable|string|max:1000',
            'courier_name' => 'sometimes|required|string|max:80', 'tracking_number' => 'sometimes|required|string|max:120',
            'shipped_on' => 'sometimes|required|date_format:Y-m-d',
            'version' => 'required|integer|min:1']);
        ApiInput::fields($request, $d);
        $actor = $request->user();

        return app(IdempotentMutation::class)->run($request, fn () => 'user:'.$actor->id, function () use ($actor, $id, $d) {
            $prev = DB::table('procurement_vendor_shipments')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
            if ($prev->version !== $d['version']) {
                throw new ApiProblem(409, 'STALE_VERSION', 'Muat ulang resi sebelum mengubah.');
            }
            $d['version'] = $prev->version + 1;
            $d['updated_at'] = now();
            try {
                DB::table('procurement_vendor_shipments')->where('id', $id)->update($d);
            } catch (UniqueConstraintViolationException) {
                throw new ApiProblem(409, 'DUPLICATE_RESOURCE', 'Nomor resi sudah tercatat pada batch ini.');
            }
            $row = $this->select()->where('s.id', $id)->firstOrFail();
            app(Journal::class)->audit('VendorShipmentChanged', Subject::VendorShipment, $id, $actor->id, (array) $prev, (array) $row);
            app(Outbox::class)->record('VendorShipmentChanged', 'procurement_vendor_shipment', $id, ['batch_number' => $row->batch_number]);

            return ApiResponse::success($this->data($row));
        })->header('Cache-Control', 'private, no-store');
    }
}
