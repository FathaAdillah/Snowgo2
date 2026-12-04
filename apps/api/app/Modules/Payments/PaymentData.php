<?php

namespace App\Modules\Payments;

use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Idempotency\IdempotentMutation;
use App\Modules\Identity\Staff\StaffAccess;
use App\Support\Http\ApiInput;
use App\Support\Http\ApiProblem;
use App\Support\Http\ApiResponse;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PaymentData
{
    public const FIELDS = 'number:string,status:string,amount:int,currency:string,provider:string,channel:string|null,external_ref:string|null,invoice_numbers:list<string>,order_numbers:list<string>,customer_name:string|null,created_at:string,expires_at:string,submitted_at:string|null,verified_at:string|null,claim_until:string|null,claimed_by_me:bool,reason_code:string|null,proof_ids:list<string>,pending_proof?:array{id:string,name:string|null,status:string},latest_reconciliation_status?:string|null,history?:list<array{from_status:string|null,to_status:string,occurred_at:string,actor_name:string|null,reason_code:string|null}>,bank_code?:string,holder_name?:string,account_number?:string,payment_id?:string,qr_string?:string,payment_url?:string,provider_expires_at?:string|null';

    public const ONE = 'array{success:bool,message:string,data:array{'.self::FIELDS.'},meta:array{request_id:string}}';

    public const PAGE = 'array{success:bool,message:string,data:list<array{'.self::FIELDS.'}>,meta:array{request_id:string,page:int,last_page:int,per_page:int,total:int}}';

    public static function rows(?int $owner): Builder
    {
        return DB::table('payments as p')->leftJoin('reason_codes as r', 'r.id', '=', 'p.rejection_reason_id')
            ->leftJoin('customer_profiles as cp', 'cp.user_id', '=', 'p.user_id')
            ->select('p.*', 'r.code as reason_code', 'cp.display_name as customer_name')
            ->selectRaw('(SELECT json_agg(i.number ORDER BY i.number) FROM payment_allocations a JOIN invoices i ON i.id=a.invoice_id WHERE a.payment_id=p.id) AS invoice_numbers')
            ->selectRaw('(SELECT json_agg(o.number ORDER BY o.number) FROM payment_allocations a JOIN invoices i ON i.id=a.invoice_id JOIN orders o ON o.id=i.order_id WHERE a.payment_id=p.id) AS order_numbers')
            ->selectRaw('(SELECT json_agg(f.public_id ORDER BY pf.id) FROM payment_proofs pf JOIN stored_files f ON f.id=pf.file_id WHERE pf.payment_id=p.id) AS proof_ids')
            ->when($owner !== null, fn ($q) => $q->where('p.user_id', $owner));
    }

    /** @return array<string,mixed> */
    public static function present(object $p, int $actor, bool $instruction, bool $proof): array
    {
        $data = ['number' => $p->number, 'status' => $p->status, 'amount' => $p->amount, 'currency' => $p->currency,
            'provider' => $p->provider, 'channel' => $p->channel === null ? null : mb_strtoupper($p->channel), 'external_ref' => $p->external_ref, 'reason_code' => $p->reason_code,
            'claimed_by_me' => $p->claim_by === $actor, 'invoice_numbers' => json_decode($p->invoice_numbers, true, flags: JSON_THROW_ON_ERROR),
            'order_numbers' => json_decode($p->order_numbers ?? '[]', true, flags: JSON_THROW_ON_ERROR), 'customer_name' => $p->customer_name,
            'proof_ids' => $proof ? json_decode($p->proof_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR) : []];
        foreach (['created_at', 'expires_at', 'submitted_at', 'verified_at', 'claim_until'] as $field) {
            $data[$field] = $p->$field ? Carbon::parse($p->$field)->toISOString() : null;
        }

        return $instruction && $p->user_id === $actor && $p->status === 'UNPAID' && now()->lt($p->expires_at) ? $data + json_decode(Crypt::decryptString($p->instruction_snapshot_ciphertext), true, flags: JSON_THROW_ON_ERROR) : $data;
    }

    public static function detail(string $number, Request $request): JsonResponse
    {
        $actor = $request->user();
        $staff = $request->routeIs('payments.staff.*');
        $p = self::rows($staff ? null : $actor->id)->where('p.number', $number)->first() ?? abort(404);

        $data = self::present($p, $actor->id, ! $staff, ! $staff || $actor->can('payments.proof.view'));
        if (! $staff && $p->provider === 'MANUAL' && in_array($p->status, ['UNPAID', 'WAITING_CONFIRMATION'], true)) {
            $pending = DB::table('stored_files')->where(['owner_type' => 'payment', 'owner_id' => $p->id,
                'collection' => 'payment_proof', 'uploaded_by' => $actor->id])
                ->whereIn('status', ['QUARANTINED', 'SCANNING', 'READY'])
                ->whereNotIn('id', DB::table('payment_proofs')->where('payment_id', $p->id)->select('file_id'))
                ->orderByDesc('id')->first(['public_id as id', 'original_name as name', 'status']);
            if ($pending) {
                $data['pending_proof'] = $pending;
            }
        }
        if ($staff && $p->provider === 'KOMERCE' && $actor->can('payments.reconciliation.view')) {
            $data['latest_reconciliation_status'] = DB::table('payment_reconciliations')->where('payment_id', $p->id)->orderByDesc('id')->value('status');
        }
        if ($staff) {
            $data['history'] = DB::table('status_histories as h')
                ->leftJoin('users as u', 'u.id', '=', 'h.actor_id')
                ->leftJoin('reason_codes as rc', 'rc.id', '=', 'h.reason_id')
                ->where(['h.subject_type' => Subject::Payment->value, 'h.subject_id' => $p->id])
                ->orderBy('h.id')
                ->get(['h.from_status', 'h.to_status', 'h.occurred_at', DB::raw('COALESCE(u.staff_display_name, u.email) as actor_name'), 'rc.code as reason_code'])
                ->map(fn ($row) => ['from_status' => $row->from_status, 'to_status' => $row->to_status,
                    'occurred_at' => Carbon::parse($row->occurred_at)->toISOString(), 'actor_name' => $row->actor_name,
                    'reason_code' => $row->reason_code])->all();
        }

        return ApiResponse::success($data)->header('Cache-Control', 'private, no-store');
    }

    /** @param array<string,mixed> $data
     * @param  list<string>  $abilities
     * @param  Closure():JsonResponse  $action
     */
    public static function mutate(Request $request, array $data, array $abilities, Closure $action): JsonResponse
    {
        ApiInput::fields($request, $data);
        $authorize = function () use ($request, $abilities) {
            $actor = $request->user();
            if ($abilities) {
                if (array_intersect(['payments.bank.manage', 'payments.payment.recover', 'payments.reconciliation.review'], $abilities)
                    && $request->session()->get('staff.step_up', 0) <= now()->subMinutes(10)->timestamp) {
                    throw new ApiProblem(403, 'STEP_UP_REQUIRED', 'Confirm password and a fresh TOTP code');
                }
                abort_unless(! $request->session()->has(StaffAccess::PASSWORD_ONLY_VERSION) && $actor->fresh()?->can($abilities), 403);
            }

            return 'user:'.$actor->id;
        };

        $response = app(IdempotentMutation::class)->run($request, $authorize, function () use ($action, $authorize) {
            $authorize();

            return $action();
        });
        if ($response->isSuccessful() && $request->routeIs('payments.staff.claim', 'payments.staff.decision', 'payments.customer.create', 'payments.customer.proof', 'payments.customer.cancel')) {
            $body = $response->getData();
            if ($request->routeIs('payments.staff.*') && ! $request->user()->fresh()?->can('payments.proof.view')) {
                $body->data->proof_ids = [];
            }
            if (isset($body->data->account_number) && ! DB::table('payments')->where(['number' => $body->data->number, 'user_id' => $request->user()->id, 'status' => 'UNPAID'])->whereRaw('expires_at>clock_timestamp()')->exists()) {
                unset($body->data->bank_code, $body->data->holder_name, $body->data->account_number);
            }
            $response->setData($body);
        }

        return $response->header('Cache-Control', 'private, no-store');
    }

    /** @param array<string,mixed> $filters */
    public static function page(Builder $query, array $filters, ?Closure $map = null): JsonResponse
    {
        $page = $query->paginate((int) ($filters['per_page'] ?? 20), page: (int) ($filters['page'] ?? 1));

        return ApiResponse::success($map ? array_map($map, $page->items()) : $page->items(), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()])->header('Cache-Control', 'private, no-store');
    }
}
