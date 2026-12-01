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
        if (! $payment || $payment->status !== 'UNPAID') {
            return;
        }
        $status = $this->gateway->status($providerReference);
        if ($status['status'] === 'EXPIRED') {
            PaymentFlow::gatewayExpired($payment->number);
        } elseif ($status['status'] === 'PAID') {
            $amount = $status['paid_amount'] ?? $status['amount'] ?? null;
            if (is_numeric($amount)) {
                Settlement::captureGateway($payment->number, $providerReference, (int) $amount);
            }
        } elseif (in_array($status['status'], ['FAILED', 'CANCELLED', 'CANCELED', 'REJECTED', 'VOID', 'VOIDED'], true)) {
            PaymentFlow::gatewayFailed($payment->number);
        }
    }

    public function poll(): void
    {
        foreach (DB::table('payments')->where('provider', 'KOMERCE')->whereIn('status', PaymentFlow::LIVE)
            ->whereNotNull('external_ref')->whereRaw("created_at <= clock_timestamp() - interval '2 minutes'")
            ->orderBy('id')->limit(20)->get(['external_ref']) as $payment) {
            try {
                $this->confirm($payment->external_ref);
            } catch (KomerceFailure) {
                continue;
            }
        }
    }
}
