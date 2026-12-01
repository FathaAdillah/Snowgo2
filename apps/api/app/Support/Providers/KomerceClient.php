<?php

namespace App\Support\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;

final class KomerceClient
{
    /**
     * @param  array<string,string|int|float>  $query
     * @param  array<string,mixed>|null  $body
     * @return array<string,mixed>
     */
    public function request(string $service, string $method, string $path, array $query = [], ?array $body = null): array
    {
        $key = config('services.komerce.'.$service.'_key');
        if (! in_array($service, ['delivery', 'payment'], true) || blank($key)) {
            throw new KomerceFailure(null, null, 'Kunci layanan Komerce belum dikonfigurasi.');
        }

        $base = config('services.komerce.'.$service.'_base_url');
        $url = rtrim((string) $base, '/').'/'.ltrim($path, '/');
        foreach ([0, 1] as $attempt) {
            try {
                $request = Http::acceptJson()->withUserAgent('Snowgo2 Komerce')
                    ->withHeaders(['x-api-key' => $key])->withoutRedirecting()
                    ->connectTimeout(2)->timeout((int) config('services.komerce.timeout', 10));
                $response = $request->send(strtoupper($method), $url, [
                    'query' => $query,
                    ...($body === null ? [] : ['json' => $body]),
                ]);
                break;
            } catch (ConnectionException $exception) {
                if ($attempt === 1) {
                    throw new KomerceFailure(null, null, 'Layanan Komerce tidak dapat dijangkau.');
                }
            }
        }

        if (! $response->successful()) {
            $retryAfter = $response->status() === 429 ? filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT) : false;
            throw new KomerceFailure(
                $response->status(),
                $retryAfter === false ? null : max(0, $retryAfter),
                $response->status() === 429 ? 'Layanan Komerce sedang membatasi permintaan.' : 'Layanan Komerce menolak permintaan.',
            );
        }

        try {
            $data = $response->json();
        } catch (JsonException) {
            $data = null;
        }
        if (! is_array($data)) {
            throw new KomerceFailure($response->status(), null, 'Layanan Komerce mengembalikan respons yang tidak valid.');
        }

        return $data;
    }
}
