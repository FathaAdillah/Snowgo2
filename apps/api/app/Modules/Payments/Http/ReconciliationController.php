<?php

namespace App\Modules\Payments\Http;

use App\Modules\Payments\PaymentData;
use App\Modules\Payments\Reconciliations;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiResponse;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ReconciliationController
{
    /**
     * Create a new class instance.
     */
    public const ROW = 'array{id:int,payment_number:string,order_number:string,customer_name:string|null,invoice_numbers:list<string>,status:string,bank_tx_ref:string,provider:string,provider_ref:string|null,amount:int,expected_amount:int,difference_amount:int,reason_code:string,reason_label:string|null,refund_transfer_ref:string|null,proof_file_id:string|null,opened_by_me:bool,reviewed_by_me:bool,review_note:string|null,decision_note:string|null,created_at:string,history:list<array{from_status:string|null,to_status:string,occurred_at:string,actor_name:string|null}>}';

    public const ONE = 'array{success:bool,message:string,data:'.self::ROW.',meta:array{request_id:string}}';

    /** @return array<string,mixed> */
    private static function present(object $row): array
    {
        $data = (array) $row;
        foreach (['invoice_numbers', 'history'] as $field) {
            $data[$field] = json_decode($data[$field] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }
        $data['created_at'] = Carbon::parse($data['created_at'])->toISOString();
        foreach ($data['history'] as &$event) {
            $event['occurred_at'] = Carbon::parse($event['occurred_at'])->toISOString();
        }

        return $data;
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<'.self::ROW.'>,meta:array{request_id:string,page:int,last_page:int,per_page:int,total:int}}')]
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([...ApiInput::PAGE, 'status' => 'sometimes|string|in:OPEN,APPROVED,REJECTED,APPLIED,RETURNED', 'from' => 'sometimes|date', 'to' => 'sometimes|date']);
        ApiInput::fields($request, $filters);
        $rows = Reconciliations::rows($request->user()->id)->when($filters['status'] ?? null, fn ($q, $s) => $q->where('r.status', $s))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('r.created_at', '>=', $d))->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('r.created_at', '<=', $d));

        return PaymentData::page($rows->orderByDesc('r.id'), $filters, self::present(...));
    }

    #[Response(200, type: self::ONE)]
    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success(self::present(Reconciliations::rows($request->user()->id)->where('r.id', $id)->first() ?? abort(404)))->header('Cache-Control', 'private, no-store');
    }

    #[BodyParameter('bank_tx_ref', description: 'Required for MANUAL payments and prohibited for KOMERCE payments.', required: false, type: 'string', infer: false)]
    #[BodyParameter('received_amount', description: 'Required for MANUAL payments and prohibited for KOMERCE payments.', required: false, type: 'integer', infer: false)]
    #[BodyParameter('reason_code', required: true, type: 'string', infer: false)]
    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function open(Request $request, string $number): JsonResponse
    {
        $provider = DB::table('payments')->where('number', $number)->value('provider') ?? abort(404);
        $data = $request->validate([
            'bank_tx_ref' => [Rule::requiredIf($provider === 'MANUAL'), Rule::prohibitedIf($provider === 'KOMERCE'), 'string', 'max:160'],
            'received_amount' => [Rule::requiredIf($provider === 'MANUAL'), Rule::prohibitedIf($provider === 'KOMERCE'), 'integer', 'min:1'],
            'reason_code' => ['required', 'string', 'max:48'],
        ]);

        return PaymentData::mutate($request, $data, ['payments.reconciliation.view', 'payments.payment.recover'], fn () => $this->show($request, Reconciliations::open($number, $request->user()->id, $data)));
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function review(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|string|in:APPROVE,REJECT', 'reason_code' => 'required_if:decision,REJECT|string|max:48', 'note' => 'required|string|max:1000']);

        return PaymentData::mutate($request, $data, ['payments.reconciliation.view', 'payments.reconciliation.review'], function () use ($request, $id, $data) {
            Reconciliations::act($id, $request->user()->id, $data);

            return $this->show($request, $id);
        });
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, type: self::ONE)]
    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|string|in:APPLY,RETURN', 'proof_file_id' => 'required_if:decision,RETURN|string|ulid', 'refund_transfer_ref' => 'required_if:decision,RETURN|string|max:160', 'note' => 'required|string|max:1000']);

        return PaymentData::mutate($request, $data, ['payments.reconciliation.view', 'payments.payment.recover'], function () use ($request, $id, $data) {
            Reconciliations::act($id, $request->user()->id, $data);

            return $this->show($request, $id);
        });
    }
}
