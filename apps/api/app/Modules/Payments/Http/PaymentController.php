<?php

namespace App\Modules\Payments\Http;

use App\Modules\Administration\PaymentMode;
use App\Modules\Administration\ProviderModes;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Payments\BankAccounts;
use App\Modules\Payments\KomercePayments;
use App\Modules\Payments\PaymentData;
use App\Modules\Payments\PaymentFlow;
use App\Modules\Payments\Settlement;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use App\Support\Providers\KomerceFailure;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PaymentController
{
    #[Response(200, 'Payments', type: PaymentData::PAGE)]
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([...ApiInput::PAGE, 'order' => 'sometimes|required|string|max:40', 'q' => 'sometimes|required|string|max:120', 'customer_id' => 'sometimes|required|integer|min:1', 'status' => 'sometimes|required|string|in:UNPAID,WAITING_CONFIRMATION,UNDER_REVIEW,EXPIRED,CANCELLED,REJECTED,PAID,PARTIALLY_REFUNDED,REFUNDED',
            'from' => 'sometimes|required|date_format:Y-m-d', 'to' => 'sometimes|required|date_format:Y-m-d']);
        ApiInput::fields($request, $filters);
        $actor = $request->user();
        $staff = $request->routeIs('payments.staff.*');
        $query = PaymentData::rows($staff ? null : $actor->id)->when($filters['order'] ?? null, fn ($q, $s) => $q->whereIn('p.id', DB::table('payment_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->join('orders as o', 'o.id', '=', 'i.order_id')->where('o.number', $s)->select('a.payment_id')))
            ->when($filters['q'] ?? null, function ($q, $s) {
                $term = '%'.addcslashes($s, '\\%_').'%';
                $q->where(fn ($q) => $q->whereLike('p.number', $term)->orWhereLike('cp.display_name', $term)
                    ->orWhereExists(fn ($exists) => $exists->select(DB::raw(1))->from('payment_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->join('orders as o', 'o.id', '=', 'i.order_id')->whereColumn('a.payment_id', 'p.id')->whereLike('o.number', $term)));
            })
            ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('p.user_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('p.status', $s))->orderByDesc('p.id');
        if ($from = $request->date('from', tz: 'Asia/Jakarta')) {
            $query->where('p.created_at', '>=', $from->startOfDay()->toISOString());
        }
        if ($to = $request->date('to', tz: 'Asia/Jakarta')) {
            $query->where('p.created_at', '<', $to->startOfDay()->addDay()->toISOString());
        }

        return PaymentData::page($query, $filters, fn ($p) => PaymentData::present($p, $actor->id, false, false));
    }

    #[Response(200, type: 'array{success:bool,message:string,data:list<array<string,mixed>>,meta:array{request_id:string}}')]
    public function methods(Request $request, ProviderModes $modes, KomercePayments $gateway): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|integer|min:1']);
        if ($modes->payment() === PaymentMode::Manual) {
            return ApiResponse::success(DB::table('bank_accounts')->select(BankAccounts::FIELDS)->where('active', true)->orderBy('code')->get());
        }

        try {
            return ApiResponse::success($gateway->methods((int) $data['amount']));
        } catch (KomerceFailure $exception) {
            $status = $exception->upstreamStatus;
            throw new ApiProblem($status !== null && $status >= 400 ? $status : 502, 'PAYMENT_PROVIDER_UNAVAILABLE', $exception->getMessage());
        }
    }

    #[Response(200, 'Payment', type: PaymentData::ONE)]
    public function show(Request $request, string $number): JsonResponse
    {
        return PaymentData::detail($number, $request);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Payment instructions', type: PaymentData::ONE)]
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'invoice_numbers' => 'required|array|list|min:1|max:50', 'invoice_numbers.*' => 'required|string|max:40|distinct',
            'bank_account_code' => 'sometimes|required|string|max:32', 'payment_type' => 'sometimes|required|string|in:va,qris',
            'channel_code' => 'required_if:payment_type,va|string|max:24',
        ]);
        $mode = app(ProviderModes::class)->payment();
        if ($mode === PaymentMode::Manual) {
            if (! isset($data['bank_account_code'])) {
                throw new ApiProblem(422, 'INVALID_PAYMENT_METHOD', 'Pilih rekening transfer.');
            }

            return PaymentData::mutate($request, $data, [], fn () => PaymentData::detail(PaymentFlow::create($request->user()->id, $data['invoice_numbers'], $data['bank_account_code']), $request));
        }
        if (! isset($data['payment_type'])) {
            throw new ApiProblem(409, 'PROVIDER_MODE_INACTIVE', 'Pembayaran transfer manual tidak aktif pada mode pembayaran saat ini.');
        }

        return $this->createGateway($request, $data, app(KomercePayments::class));
    }

    /** @param array<string,mixed> $data */
    private function createGateway(Request $request, array $data, KomercePayments $gateway): JsonResponse
    {
        $authorize = fn () => 'user:'.$request->user()->id;

        return app(IdempotentMutation::class)->runPrepared($request, $authorize, function () use ($request, $data, $gateway) {
            $rows = DB::table('invoices as i')->join('orders as o', 'o.id', '=', 'i.order_id')
                ->where('o.user_id', $request->user()->id)->whereIn('i.number', $data['invoice_numbers'])
                ->select('i.number', 'i.total_amount', 'i.order_id')->get();
            abort_unless($rows->count() === count($data['invoice_numbers']), 404);
            $amount = $rows->sum('total_amount');
            $channel = $data['payment_type'] === 'va' ? $data['channel_code'] : 'QRIS';
            try {
                $available = $gateway->methods($amount);
            } catch (KomerceFailure $exception) {
                $status = $exception->upstreamStatus;
                throw new ApiProblem($status !== null && $status >= 400 ? $status : 502, 'PAYMENT_PROVIDER_UNAVAILABLE', $exception->getMessage());
            }
            $method = collect($available)->first(fn ($method) => $method['payment_type'] === $data['payment_type']
                && ($data['payment_type'] === 'qris' || $method['bank_code'] === $channel));
            if ($method === null) {
                throw new ApiProblem(409, 'INVALID_PAYMENT_METHOD', 'Metode tidak tersedia untuk nominal invoice ini.');
            }
            $number = DB::transaction(fn () => PaymentFlow::reserveGateway($request->user()->id, $data['invoice_numbers'], $channel, $data['payment_type']));
            $user = DB::table('users')->where('id', $request->user()->id)->first(['email']) ?? abort(404);
            $address = DB::table('order_addresses')->whereIn('order_id', $rows->pluck('order_id'))->orderBy('order_id')->first(['recipient', 'phone']) ?? abort(404);
            $body = [
                'order_id' => $number,
                'payment_type' => $data['payment_type'] === 'va' ? 'bank_transfer' : 'qris',
                'amount' => $amount,
                'customer' => ['name' => $address->recipient, 'email' => $user->email, 'phone' => $address->phone],
                'items' => $rows->map(fn ($row) => ['name' => 'Invoice '.$row->number, 'quantity' => 1, 'price' => $row->total_amount])->all(),
            ];
            if ($data['payment_type'] === 'va') {
                $body['channel_code'] = $channel;
                $deadline = DB::table('payments')->where('number', $number)->value('expires_at');
                $body['expiry_duration'] = max(3600, strtotime($deadline) - now()->timestamp);
            }
            $callbackKey = config('services.komerce.callback_key');
            if (filled($callbackKey)) {
                $body['callback_url'] = url('/api/v1/webhooks/komerce/payments');
                $body['callback_api_key'] = $callbackKey;
            }
            try {
                $created = $gateway->create($body);
            } catch (KomerceFailure $exception) {
                DB::transaction(fn () => PaymentFlow::gatewayFailed($number));

                return fn () => ApiResponse::error('PAYMENT_PROVIDER_FAILED', $exception->getMessage(), 502);
            }

            return function () use ($number, $created, $request) {
                PaymentFlow::gatewayCreated($number, $created);

                return PaymentData::detail($number, $request);
            };
        }, cacheServerErrors: true);
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Proof submitted', type: PaymentData::ONE)]
    #[Response(409, 'Payment provider, state or idempotency conflict', type: ApiResponse::ERROR_SCHEMA)]
    public function proof(Request $request, string $number): JsonResponse
    {
        $data = $request->validate(['file_id' => 'required|string|ulid']);
        $provider = DB::table('payments')->where('number', $number)->where('user_id', $request->user()->id)->value('provider') ?? abort(404);
        PaymentFlow::assertManualProvider((string) $provider);

        return PaymentData::mutate($request, $data, [], function () use ($request, $number, $data) {
            PaymentFlow::submit($number, $request->user()->id, $data['file_id']);

            return PaymentData::detail($number, $request);
        });
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Cancelled intent', type: PaymentData::ONE)]
    public function cancel(Request $request, string $number): JsonResponse
    {
        return PaymentData::mutate($request, [], [], function () use ($request, $number) {
            PaymentFlow::finish($number, $request->user()->id, null);

            return PaymentData::detail($number, $request);
        });
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Review lease changed', type: PaymentData::ONE)]
    public function claim(Request $request, string $number): JsonResponse
    {
        $data = $request->validate(['action' => 'required|string|in:CLAIM,RELEASE']);

        return PaymentData::mutate($request, $data, ['payments.payment.view', 'payments.payment.review'], function () use ($request, $number, $data) {
            PaymentFlow::claim($number, $request->user()->id, $data['action']);

            return PaymentData::detail($number, $request);
        });
    }

    #[HeaderParameter('Idempotency-Key', required: true, type: 'string')]
    #[HeaderParameter('X-XSRF-TOKEN', required: true, type: 'string')]
    #[Response(200, 'Finance decision', type: PaymentData::ONE)]
    public function decide(Request $request, string $number): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|string|in:APPROVE,REJECT', 'reason_code' => 'required_if:decision,REJECT|string|max:48', 'bank_tx_ref' => 'required_if:decision,APPROVE|string|max:160', 'received_amount' => 'required_if:decision,APPROVE|integer|min:1']);

        return PaymentData::mutate($request, $data, ['payments.payment.view', 'payments.payment.verify'], function () use ($request, $number, $data) {
            if ($data['decision'] === 'APPROVE') {
                Settlement::capture($number, $request->user()->id, $data['bank_tx_ref'], (int) $data['received_amount']);
            } else {
                PaymentFlow::finish($number, $request->user()->id, $data['reason_code']);
            }

            return PaymentData::detail($number, $request);
        });
    }
}
