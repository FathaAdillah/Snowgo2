<?php

namespace App\Modules\Shipping;

final class CourierApi
{
    public static function enabled(): bool
    {
        return false;
    }

    /** @param array<string,string|int|float> $query
     * @return array<mixed> */
    public static function get(string $path, array $query = []): array
    {
        throw new CourierFailure(null, 'Integrasi lama dinonaktifkan.');
    }
}
