<?php

namespace App\Modules\Payments;

use App\Modules\Foundation\Audit\Journal;
use App\Modules\Foundation\Audit\Subject;
use App\Modules\Foundation\Files\StoredFiles;
use App\Modules\Foundation\Outbox\Outbox;
use App\Support\Providers\KomerceFailure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Reconciliations
{
    public static function rows(int $actor): Builder
    {
        return DB::table('payment_reconciliations as r')->join('payments as p', 'p.id', '=', 'r.payment_id')->join('reason_codes as c', 'c.id', '=', 'r.reason_id')
            ->join('orders as o', 'o.id', '=', 'r.order_id')->leftJoin('customer_profiles as cp', 'cp.user_id', '=', 'o.user_id')
            ->leftJoin('stored_files as proof', 'proof.id', '=', 'r.proof_file_id')
            ->select('r.id', 'p.number as payment_number', 'o.number as order_number', 'cp.display_name as customer_name', 'r.amount', 'r.status', 'r.bank_tx_ref', 'r.provider', 'r.provider_ref', 'c.code as reason_code', 'c.label as reason_label', 'r.refund_transfer_ref', 'proof.public_id as proof_file_id', 'r.review_note', 'r.decision_note', 'r.created_at')
            ->selectRaw('p.amount as expected_amount, r.amount - p.amount as difference_amount')
            ->selectRaw('(SELECT json_agg(i.number ORDER BY i.number) FROM payment_allocations a JOIN invoices i ON i.id=a.invoice_id WHERE a.payment_id=p.id) AS invoice_numbers')
            ->selectRaw("(SELECT json_agg(json_build_object('from_status',h.from_status,'to_status',h.to_status,'occurred_at',h.occurred_at,'actor_name',COALESCE(u.staff_display_name,u.email)) ORDER BY h.id)
                FROM status_histories h LEFT JOIN users u ON u.id=h.actor_id WHERE h.subject_type='payment_reconciliation' AND h.subject_id=r.id) AS history")
            ->selectRaw('r.handled_by = ? as opened_by_me,coalesce(r.reviewed_by = ?,false) as reviewed_by_me', [$actor, $actor]);
    }

    private static function reason(string $code): int
    {
        return DB::table('reason_codes')->where(['domain' => 'payments', 'code' => $code, 'active' => true])->sharedLock()->value('id') ?? throw PaymentFlow::invalid();
    }

    /** @param array<string,mixed> $input */
    public static function open(string $number, int $actor, array $input): int
    {
        [$p,$orders] = PaymentFlow::lock($number, null);
        if ($p->provider === 'KOMERCE') {
            if (! in_array($p->status, ['EXPIRED', 'CANCELLED'], true) || blank($p->external_ref)
                || DB::table('payment_reconciliations')->where(['provider' => 'KOMERCE', 'provider_ref' => $p->external_ref])->where('status', '!=', 'REJECTED')->exists()) {
                throw Settlement::conflict();
            }
            try {
                $status = app(KomercePayments::class)->status($p->external_ref);
            } catch (KomerceFailure) {
                throw Settlement::conflict();
            }
            $amount = $status['paid_amount'] ?? $status['amount'] ?? null;
            $providerReference = $status['payment_id'] ?? $status['transaction_id'] ?? null;
            if ($status['status'] !== 'PAID' || (is_string($providerReference) && $providerReference !== $p->external_ref)
                || ! is_numeric($amount) || (int) $amount < 1) {
                throw Settlement::conflict();
            }
            $id = DB::table('payment_reconciliations')->insertGetId([
                'payment_id' => $p->id,
                'order_id' => $orders->firstOrFail()->id,
                'bank_account_id' => null,
                'bank_tx_ref' => 'KOMERCE:'.$p->external_ref,
                'handled_by' => $actor,
                'amount' => (int) $amount,
                'provider' => 'KOMERCE',
                'provider_ref' => $p->external_ref,
                'reason_id' => self::reason($input['reason_code']),
            ]);
            self::record($id, null, 'OPEN', $actor, 'PaymentReconciliationOpened');

            return $id;
        }
        DB::table('bank_accounts')->where('id', $p->bank_account_id)->lockForUpdate()->firstOrFail();
        $ref = ['bank_account_id' => $p->bank_account_id, 'bank_tx_ref' => mb_strtoupper(trim($input['bank_tx_ref']))];
        Settlement::guardReceipt($p, $ref['bank_tx_ref']);
        $id = DB::table('payment_reconciliations')->insertGetId($ref + ['payment_id' => $p->id, 'order_id' => $orders->firstOrFail()->id, 'handled_by' => $actor, 'amount' => $input['received_amount'], 'reason_id' => self::reason($input['reason_code'])]);
        self::record($id, null, 'OPEN', $actor, 'PaymentReconciliationOpened');

        return $id;
    }

    public static function openGateway(object $payment, string $reference, int $amount): void
    {
        if ($amount < 1 || self::reason('AMOUNT_MISMATCH') < 1
            || DB::table('payment_reconciliations')->where(['provider' => 'KOMERCE', 'provider_ref' => $reference])->exists()) {
            return;
        }
        $orderId = DB::table('payment_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.payment_id', $payment->id)->value('i.order_id');
        if (! $orderId) {
            return;
        }
        $inserted = DB::table('payment_reconciliations')->insertOrIgnore([
            'payment_id' => $payment->id, 'order_id' => $orderId, 'bank_account_id' => null,
            'bank_tx_ref' => 'KOMERCE:'.$reference, 'amount' => $amount, 'provider' => 'KOMERCE',
            'provider_ref' => $reference, 'handled_by' => null, 'reason_id' => self::reason('AMOUNT_MISMATCH'),
        ]);
        if ($inserted > 0) {
            $id = (int) DB::table('payment_reconciliations')->where(['provider' => 'KOMERCE', 'provider_ref' => $reference])->value('id');
            self::record($id, null, 'OPEN', null, 'PaymentGatewayAmountMismatch');
        }
    }

    /** @param array<string,mixed> $input */
    public static function act(int $id, int $actor, array $input): void
    {
        $r = DB::table('payment_reconciliations')->where('id', $id)->lockForUpdate()->first() ?? abort(404);
        $action = $input['decision'];
        if (in_array($action, ['APPROVE', 'REJECT'], true)) {
            abort_if($actor === $r->handled_by, 403);
            if ($r->status !== 'OPEN') {
                throw PaymentFlow::invalid();
            }
            $status = $action === 'APPROVE' ? 'APPROVED' : 'REJECTED';
            $columns = ['reviewed_by' => $actor, 'review_note' => $input['note'], 'review_reason_id' => isset($input['reason_code']) ? self::reason($input['reason_code']) : null];
            $event = 'ReconciliationReviewed';
        } else {
            abort_if($actor === $r->reviewed_by, 403);
            if ($r->status !== 'APPROVED') {
                throw PaymentFlow::invalid();
            }
            $columns = ['finalized_by' => $actor, 'decision_note' => $input['note']];
            if ($action === 'APPLY') {
                if ($r->provider === 'KOMERCE') {
                    $payment = DB::table('payments')->where('id', $r->payment_id)->firstOrFail();
                    if ($r->amount !== $payment->amount) {
                        throw Settlement::conflict();
                    }
                    Settlement::capture($payment->number, $actor, $r->provider_ref, $r->amount, $r, gateway: true);
                } else {
                    Settlement::capture(DB::table('payments')->where('id', $r->payment_id)->value('number'), $actor, $r->bank_tx_ref, $r->amount, $r);
                }
                $status = 'APPLIED';
                $event = 'ReconciliationApplied';
            } else {
                $proof = app(StoredFiles::class)->requireReady($input['proof_file_id'], 'payment_reconciliation', $id, 'reconciliation_proof');
                if ($proof->visibility !== 'PRIVATE' || $proof->uploaded_by !== $actor) {
                    throw PaymentFlow::invalid();
                }
                $ref = mb_strtoupper(trim($input['refund_transfer_ref']));
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ["return:$ref"]);
                if (DB::table('refund_transfers')->where('transfer_ref', $ref)->exists() || DB::table('payment_reconciliations')->where('refund_transfer_ref', $ref)->exists()) {
                    throw Settlement::conflict();
                }
                $columns += ['refund_transfer_ref' => $ref, 'proof_file_id' => $proof->id];
                $status = 'RETURNED';
                $event = 'ReconciliationReturned';
            }
        }
        DB::table('payment_reconciliations')->where('id', $id)->update($columns + ['status' => $status]);
        self::record($id, $r->status, $status, $actor, $event);
    }

    private static function record(int $id, ?string $from, string $to, ?int $actor, string $event): void
    {
        app(Journal::class)->transition(Subject::Reconciliation, $id, 'status', $from, $to, (string) Str::ulid(), $actor);
        app(Journal::class)->audit($event, Subject::Reconciliation, $id, $actor, $from ? ['status' => $from] : null, ['status' => $to]);
        app(Outbox::class)->record($event, 'payment_reconciliation', $id, ['status' => $to]);
    }
}
