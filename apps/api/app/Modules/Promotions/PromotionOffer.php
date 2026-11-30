<?php

namespace App\Modules\Promotions;

use Brick\Math\RoundingMode;
use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class PromotionOffer
{
    public function __construct(
        public int $id,
        public int $priority,
        public bool $active,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public int $minSpendAmount = 0,
        public ?int $fixedAmount = null,
        public ?int $percentBps = null,
        public ?int $maxDiscountAmount = null,
    ) {
        if ($id < 1 || $startsAt >= $endsAt || $minSpendAmount < 0 || ($maxDiscountAmount !== null && $maxDiscountAmount < 0)
            || (($fixedAmount === null) === ($percentBps === null)) || ($fixedAmount !== null && $fixedAmount < 1)
            || ($percentBps !== null && ($percentBps < 1 || $percentBps > 10000))) {
            throw new InvalidArgumentException('Invalid promotion rule.');
        }
    }

    public function qualifies(DateTimeImmutable $at, int $eligibleSpend): bool
    {
        return $this->active && $this->startsAt <= $at && $at < $this->endsAt && $eligibleSpend >= $this->minSpendAmount;
    }

    public function discount(int $lineSubtotal): int
    {
        if ($lineSubtotal < 0) {
            throw new InvalidArgumentException('Negative merchandise subtotal.');
        }
        $amount = $this->fixedAmount ?? Money::of($lineSubtotal, 'IDR', new CustomContext(scale: 0))
            ->multipliedBy($this->percentBps ?? throw new InvalidArgumentException('Missing rate.'))
            ->dividedBy(10000, RoundingMode::HalfUp)->getAmount()->toInt();

        return min($lineSubtotal, $amount, $this->maxDiscountAmount ?? $lineSubtotal);
    }
}
