<?php

namespace App\Modules\Payments;

use App\Support\Providers\KomerceClient;
use App\Support\Providers\KomerceFailure;
use Illuminate\Support\Facades\Cache;

final class KomercePayments
{
    public function __construct(private readonly KomerceClient $client) {}

    /** @return list<array{payment_type:string,display_name:string,bank_code:string,logo_url:string,min_amount:int,max_amount:int,currency:string}> */
    public function methods(int $amount): array
    {
        $response = Cache::remember('komerce.payment.methods', 3600, fn () => $this->client->request('payment', 'GET', 'api/v1/user/methods'));
        $methods = $response['data'] ?? null;
        if (! is_array($methods)) {
            throw new KomerceFailure(200, null, 'Layanan Komerce mengembalikan daftar metode yang tidak valid.');
        }

        return array_values(array_filter(array_map(static function ($method): ?array {
            if (! is_array($method) || ! in_array($method['payment_type'] ?? null, ['va', 'qris'], true)
                || ! is_string($method['display_name'] ?? null) || ! is_string($method['bank_code'] ?? null)
                || ! is_string($method['logo_url'] ?? null) || ! is_numeric($method['min_amount'] ?? null)
                || ! is_numeric($method['max_amount'] ?? null) || ! is_string($method['currency'] ?? null)) {
                return null;
            }

            return [
                'payment_type' => $method['payment_type'],
                'display_name' => $method['display_name'],
                'bank_code' => $method['bank_code'],
                'logo_url' => $method['logo_url'],
                'min_amount' => (int) $method['min_amount'],
                'max_amount' => (int) $method['max_amount'],
                'currency' => $method['currency'],
            ];
        }, $methods), static fn (?array $method): bool => $method !== null && $method['currency'] === 'IDR'
            && $amount >= $method['min_amount'] && $amount <= $method['max_amount']));
    }

    /** @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function create(array $body): array
    {
        $response = $this->client->request('payment', 'POST', 'api/v1/user/payment/create', body: $body);
        $data = $this->payload($response);
        $reference = $data['payment_id'] ?? $data['transaction_id'] ?? $data['id'] ?? null;
        if (! is_string($reference) || trim($reference) === '') {
            throw new KomerceFailure(200, null, 'Layanan Komerce tidak mengembalikan referensi pembayaran.');
        }

        return ['payment_id' => $reference] + $data;
    }

    /** @return array<string,mixed> */
    public function status(string $paymentId): array
    {
        $response = $this->client->request('payment', 'GET', 'api/v1/user/payment/status/'.rawurlencode($paymentId));
        $data = $this->payload($response);
        $status = $data['status'] ?? $data['payment_status'] ?? $data['transaction_status'] ?? null;
        if (! is_string($status) || ! in_array($normalized = mb_strtoupper(trim($status)), [
            'PENDING', 'PAID', 'EXPIRED', 'FAILED', 'CANCELLED', 'CANCELED', 'REJECTED', 'VOID', 'VOIDED',
        ], true)) {
            throw new KomerceFailure(200, null, 'Layanan Komerce mengembalikan status pembayaran yang tidak valid.');
        }

        return ['status' => $normalized] + $data;
    }

    /** @param array<string,mixed> $response
     * @return array<string,mixed>
     */
    private function payload(array $response): array
    {
        $data = $response['data'] ?? null;
        if (! is_array($data)) {
            return [];
        }
        foreach (['payment', 'transaction', 'result'] as $key) {
            if (is_array($data[$key] ?? null)) {
                return $data[$key] + $data;
            }
        }

        return $data;
    }
}
