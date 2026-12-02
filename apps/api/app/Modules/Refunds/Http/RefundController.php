<?php

namespace App\Modules\Refunds\Http;

use App\Modules\Foundation\Http\CaseResponses;
use App\Modules\Refunds\RefundExecution;
use App\Modules\Refunds\Refunds;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RefundController
{
    private const ROW = 'array{number:string,order_number:string,customer_name:string|null,payment_numbers:list<string>,status:string,kind:string,reason_code:string,reason_label:string|null,requested_amount:int,approved_amount:int|null,cancel_order:bool,requested_by_me:bool,reviewed_by_me:bool,executor_is_me:bool,evidence:list<array{id:string,status:string}>,items:list<array{order_item_id:string,name:string|null,variant:string|null,sku:string|null,qty:int,requested_amount:int,approved_amount:int|null}>,history:list<array{from_status:string|null,to_status:string,occurred_at:string,actor_name:string|null}>,completed_at:string|null,created_at:string}';

    private const ONE = 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}';

    private function rows(Request $request): Builder
    {
        return DB::table('refunds as c')->join('orders as o', 'o.id', '=', 'c.order_id')->join('reason_codes as rc', 'rc.id', '=', 'c.reason_id')
            ->leftJoin('customer_profiles as cp', 'cp.user_id', '=', 'o.user_id')
            ->when(! $request->routeIs('refunds.staff.*'), fn ($q) => $q->where('o.user_id', $request->user()->id))
            ->select('c.number', 'o.number as order_number', 'cp.display_name as customer_name', 'c.status', 'c.kind', 'rc.code as reason_code', 'rc.label as reason_label', 'c.requested_amount', 'c.approved_amount', 'c.cancel_order', 'c.completed_at', 'c.created_at')
            ->selectRaw('c.requested_by=? as requested_by_me, coalesce(c.reviewed_by=?,false) as reviewed_by_me, coalesce(c.executor_id=?,false) as executor_is_me', array_fill(0, 3, $request->user()->id))
            ->selectRaw('(SELECT json_agg(DISTINCT p.number ORDER BY p.number) FROM payments p JOIN payment_allocations a ON a.payment_id=p.id JOIN invoices i ON i.id=a.invoice_id WHERE i.order_id=o.id) AS payment_numbers')
            ->selectRaw("(SELECT json_agg(json_build_object('id',f.public_id,'status',f.status) ORDER BY f.id) FROM stored_files f WHERE f.owner_type='refund' AND f.collection='refund_evidence' AND f.owner_id=c.id AND f.status!='DELETED') AS evidence")
            ->selectRaw("(SELECT json_agg(json_build_object('order_item_id',i.public_id,'name',i.product_snapshot,'variant',i.variant_snapshot,'sku',i.sku_snapshot,'qty',r.qty,'requested_amount',r.requested_amount,'approved_amount',r.approved_amount) ORDER BY r.id)
                FROM refund_items r JOIN order_items i ON i.id=r.order_item_id WHERE r.refund_id=c.id) AS items")
            ->selectRaw("(SELECT json_agg(json_build_object('from_status',h.from_status,'to_status',h.to_status,'occurred_at',h.occurred_at,'actor_name',COALESCE(u.staff_display_name,u.email)) ORDER BY h.id)
                FROM status_histories h LEFT JOIN users u ON u.id=h.actor_id WHERE h.subject_type='refund' AND h.subject_id=c.id) AS history");
    }

    /** @return array<string,mixed> */
    private function present(object $r): array
    {
        foreach (['evidence', 'items', 'payment_numbers', 'history'] as $field) {
            $r->$field = json_decode($r->$field ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }
        foreach ($r->history as &$event) {
            $event['occurred_at'] = Carbon::parse($event['occurred_at'])->toISOString();
        }
        $r->completed_at = $r->completed_at ? Carbon::parse($r->completed_at)->toISOString() : null;
        $r->created_at = Carbon::parse($r->created_at)->toISOString();

        return (array) $r;
    }

    /** @return array<string,mixed> */
    private function detail(Request $request, string $number): array
    {
        return $this->present($this->rows($request)->where('c.number', $number)->first() ?? abort(404));
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<'.self::ROW.'>,meta:array{request_id:string,page:int,per_page:int,last_page:int,total:int}}')]
    public function index(Request $request): JsonResponse
    {
        return CaseResponses::page($request, $this->rows($request), $this->present(...));
    }

    #[Response(200, type: self::ONE)]
    public function show(Request $request, string $number): JsonResponse
    {
        ApiInput::fields($request, []);

        return ApiResponse::success($this->detail($request, $number))->header('Cache-Control', 'private, no-store');
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(201, type: self::ONE)]
    public function create(Request $request): JsonResponse
    {
        $d = $request->validate(['order_number' => 'required|string|max:40', 'kind' => 'required|string|in:FULL,PARTIAL,ITEM', 'requested_amount' => 'required|integer|between:1,999999999999', 'reason_code' => 'required|string|max:48', 'cancel_order' => 'sometimes|boolean', 'note' => 'sometimes|string|max:1000', 'items' => 'required_if:kind,ITEM|array|list|min:1|max:100', 'items.*' => 'required|array:order_item_id,qty,requested_amount', 'items.*.order_item_id' => 'required|string|ulid|distinct', 'items.*.qty' => 'required|integer|between:1,100000', 'items.*.requested_amount' => 'required|integer|between:1,999999999999']);

        return CaseResponses::write($request, $d, function () use ($request, $d) {
            $number = Refunds::request($request->user()->id, $d, $request->routeIs('refunds.staff.*') ? null : $request->user()->id);

            return $this->detail($request, $number);
        }, 201);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function review(Request $request, string $number): JsonResponse
    {
        $d = $request->validate(['decision' => 'required|string|in:START,APPROVE,REJECT', 'approved_amount' => 'required_if:decision,APPROVE|integer|between:1,999999999999', 'reason_code' => 'required_if:decision,REJECT|string|max:48', 'note' => 'required|string|max:1000', 'items' => 'sometimes|array|list|max:100', 'items.*' => 'required|array:order_item_id,approved_amount', 'items.*.order_item_id' => 'required|string|ulid|distinct', 'items.*.approved_amount' => 'required|integer|between:0,999999999999']);

        return CaseResponses::write($request, $d, function () use ($request, $d, $number) {
            Refunds::review(Refunds::locked($number), $request->user()->id, $d);

            return $this->detail($request, $number);
        }, 200);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function attempt(Request $request, string $number): JsonResponse
    {
        $d = $request->validate(['action' => 'required|string|in:START,FAIL,RETRY', 'bank_checked' => 'required_unless:action,FAIL|boolean', 'reason_code' => 'required_if:action,FAIL|string|max:48']);

        return CaseResponses::write($request, $d, function () use ($request, $d, $number) {
            RefundExecution::attempt(Refunds::locked($number), $request->user()->id, $d);

            return $this->detail($request, $number);
        }, 200);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function transfer(Request $request, string $number): JsonResponse
    {
        $d = $request->validate(['transfer_ref' => 'required|string|max:160', 'proof_file_id' => 'required|string|ulid', 'transferred_at' => 'required|date|before_or_equal:now', 'allocations' => 'required|array|list|min:1|max:100', 'allocations.*' => 'required|array:payment_number,invoice_number,amount', 'allocations.*.payment_number' => 'required|string|max:40', 'allocations.*.invoice_number' => 'required|string|max:40|distinct', 'allocations.*.amount' => 'required|integer|between:1,999999999999']);

        return CaseResponses::write($request, $d, function () use ($request, $d, $number) {
            RefundExecution::transfer(Refunds::locked($number), $request->user()->id, $d);

            return $this->detail($request, $number);
        }, 200);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function cancel(Request $request, string $number): JsonResponse
    {
        $d = $request->validate(['reason_code' => 'required|string|max:48', 'note' => 'required|string|max:1000', 'bank_checked' => 'sometimes|boolean']);

        return CaseResponses::write($request, $d, function () use ($request, $d, $number) {
            RefundExecution::cancel(Refunds::locked($number), $request->user()->id, $d);

            return $this->detail($request, $number);
        }, 200);
    }
}
