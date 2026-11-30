<?php

namespace App\Modules\Promotions;

use DateTimeImmutable;
use InvalidArgumentException;

final class LinePromotion
{
    /**
     * Candidates must already match the customer/product scope and automatic or validated coupon source.
     *
     * @param  iterable<array{offer:PromotionOffer,eligible_spend:int}>  $candidates
     * @return array{promotion_id:int|null,discount_amount:int}
     */
    public static function price(int $lineSubtotal, DateTimeImmutable $at, iterable $candidates): array
    {
        if ($lineSubtotal < 0) {
            throw new InvalidArgumentException('Negative merchandise subtotal.');
        }
        $best = null;
        foreach ($candidates as ['offer' => $offer, 'eligible_spend' => $spend]) {
            if ($spend < $lineSubtotal) {
                throw new InvalidArgumentException('Eligible merchandise spend cannot be less than the eligible line.');
            }
            if (! $offer->qualifies($at, $spend)) {
                continue;
            }
            if ($best === null || $offer->priority > $best->priority || ($offer->priority === $best->priority && $offer->id < $best->id)) {
                $best = $offer;
            }
        }

        return ['promotion_id' => $best?->id, 'discount_amount' => $best?->discount($lineSubtotal) ?? 0];
    }
}
