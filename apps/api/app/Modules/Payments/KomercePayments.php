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
        $data = $response['data'] ?? null;
        if (! is_array($data) || ! is_string($data['payment_id'] ?? null) || trim($data['payment_id']) === '') {
            throw new KomerceFailure(200, null, 'Layanan Komerce tidak mengembalikan referensi pembayaran.');
        }

        return $data;
    }

    /** @return array<string,mixed> */
    public function status(string $paymentId): array
    {
        $response = $this->client->request('payment', 'GET', 'api/v1/user/payment/status/'.rawurlencode($paymentId));
        $data = $response['data'] ?? null;
        if (! is_array($data) || ! in_array($data['status'] ?? null, ['PENDING', 'PAID', 'EXPIRED'], true)) {
            throw new KomerceFailure(200, null, 'Layanan Komerce mengembalikan status pembayaran yang tidak valid.');
        }

        return $data;
    }
}
