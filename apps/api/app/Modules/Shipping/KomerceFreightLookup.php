<?php

namespace App\Modules\Shipping;

final class KomerceFreightLookup extends \RuntimeException
{
    public function __construct(
        public readonly int $origin,
        public readonly int $destination,
        public readonly int $grams,
        public readonly int $itemValue,
        public readonly string $receiver,
    ) {
        parent::__construct('Komerce freight lookup required.');
    }
}
