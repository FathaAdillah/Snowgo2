<?php

use App\Modules\Promotions\LinePromotion;
use App\Modules\Promotions\PromotionOffer;

function pricingOffer(array $changes = []): PromotionOffer
{
    return new PromotionOffer(...array_replace(['id' => 1, 'priority' => 0, 'active' => true,
        'startsAt' => new DateTimeImmutable('2026-11-01T00:00:00+07:00'), 'endsAt' => new DateTimeImmutable('2026-12-01T00:00:00+07:00'),
        'fixedAmount' => 300], $changes));
}

it('chooses a single eligible offer by descending priority then ascending ID independent of input order', function () {
    $at = new DateTimeImmutable('2026-11-01T00:00:00+07:00');
    $rules = [
        ['offer' => pricingOffer(['id' => 8, 'priority' => 5]), 'eligible_spend' => 499],
        ['offer' => pricingOffer(['id' => 3, 'priority' => 5, 'fixedAmount' => 7, 'minSpendAmount' => 500]), 'eligible_spend' => 500],
        ['offer' => pricingOffer(['id' => 2, 'priority' => 6, 'minSpendAmount' => 500]), 'eligible_spend' => 499],
        ['offer' => pricingOffer(['id' => 4, 'priority' => 8, 'active' => false]), 'eligible_spend' => 500],
    ];
    foreach ([$rules, array_reverse($rules)] as $candidates) {
        expect(LinePromotion::price(400, $at, $candidates))->toBe(['promotion_id' => 3, 'discount_amount' => 7]);
    }
    foreach (['2026-10-31T16:59:59Z', '2026-11-30T17:00:00Z'] as $time) {
        expect(LinePromotion::price(400, new DateTimeImmutable($time), $rules))->toBe(['promotion_id' => null, 'discount_amount' => 0]);
    }
});

it('rounds once per full merchandise line in whole IDR, never above the line or configured cap', function () {
    $half = pricingOffer(['fixedAmount' => null, 'percentBps' => 5000]);
    expect($half->discount(3))->toBe(2)
        ->and($half->discount(PHP_INT_MAX))->toBe(intdiv(PHP_INT_MAX, 2) + 1)
        ->and(pricingOffer(['fixedAmount' => null, 'percentBps' => 4999])->discount(1))->toBe(0)
        ->and(pricingOffer(['fixedAmount' => null, 'percentBps' => 9999, 'maxDiscountAmount' => 30])->discount(100))->toBe(30)
        ->and(pricingOffer()->discount(20))->toBe(20)->and(pricingOffer()->discount(0))->toBe(0);
});

it('rejects ambiguous or invalid pricing rules', function (array $changes) {
    expect(fn () => pricingOffer($changes))->toThrow(InvalidArgumentException::class);
})->with([
    [['fixedAmount' => null]], [['percentBps' => 100]], [['fixedAmount' => -1]],
    [['fixedAmount' => null, 'percentBps' => 10001]], [['maxDiscountAmount' => -1]],
    [['minSpendAmount' => -1]], [['endsAt' => new DateTimeImmutable('2026-11-01T00:00:00+07:00')]],
]);
