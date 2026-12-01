<?php

namespace App\Modules\Payments;

use App\Support\Providers\KomerceFailure;
use Illuminate\Support\Facades\DB;

final class KomercePaymentLifecycle
{
    public function __construct(private readonly KomercePayments $gateway) {}

    public function confirm(string $providerReference): void
    {
        $payment = DB::table('payments')->where(['provider' => 'KOMERCE', 'external_ref' => $providerReference])->first();
        if (! $payment || ! in_array($payment->status, ['UNPAID', 'EXPIRED', 'CANCELLED'], true)) {
            return;
        }
        if (DB::table('payment_reconciliations')->where(['provider' => 'KOMERCE', 'provider_ref' => $providerReference])->exists()) {
            return;
        }
        $status = $this->gateway->status($providerReference);
        if ($status['status'] === 'EXPIRED') {
            if ($payment->status === 'UNPAID') {
                PaymentFlow::gatewayExpired($payment->number);
            }
        } elseif ($status['status'] === 'PAID') {
            $amount = $status['paid_amount'] ?? $status['amount'] ?? null;
            if (is_numeric($amount)) {
                if (in_array($payment->status, ['EXPIRED', 'CANCELLED'], true)) {
                    DB::transaction(fn () => Reconciliations::openGateway($payment, $providerReference, (int) $amount));
                } else {
                    Settlement::captureGateway($payment->number, $providerReference, (int) $amount);
                }
            }
        } elseif (in_array($status['status'], ['FAILED', 'CANCELLED', 'CANCELED', 'REJECTED', 'VOID', 'VOIDED'], true)) {
            if ($payment->status === 'UNPAID') {
                PaymentFlow::gatewayFailed($payment->number);
            }
        }
    }

    public function poll(): void
    {
        foreach (DB::table('payments')->where('provider', 'KOMERCE')->whereNotNull('external_ref')
            ->where(fn ($query) => $query->where(fn ($live) => $live->whereIn('status', PaymentFlow::LIVE)
                ->whereRaw("created_at <= clock_timestamp() - interval '2 minutes'")
            )->orWhere(fn ($expired) => $expired->whereIn('status', ['EXPIRED', 'CANCELLED'])
                ->whereBetween('expires_at', [now()->subHours(25), now()])))
            ->orderByRaw('provider_checked_at NULLS FIRST')->orderBy('id')->limit(20)->get(['id', 'external_ref']) as $payment) {
            try {
                $this->confirm($payment->external_ref);
            } catch (KomerceFailure) {
            } finally {
                DB::table('payments')->where('id', $payment->id)->update(['provider_checked_at' => now()]);
            }
        }
    }
}
