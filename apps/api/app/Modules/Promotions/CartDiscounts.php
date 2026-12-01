<?php

namespace App\Modules\Promotions;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CartDiscounts
{
    /**
     * Quote eligible merchandise only. The owning checkout must reprice and hold quota on confirmation.
     *
     * @param  array<int,array{product_id:int,category_ids:list<int>,subtotal_amount:int}>  $lines  Server-side catalog/price snapshots by cart line ID.
     * @return array<int,array{promotion_id:int|null,discount_amount:int,coupon_id:int|null}>
     */
    public function quote(int $customerId, array $lines, DateTimeImmutable $at, ?string $code = null): array
    {
        $coupon = $code === null ? null : DB::table('coupons')->where('code', $code)->where('active', true)->first(['id', 'promotion_id']);
        $stamp = $at->format('Y-m-d H:i:s.uP');
        $rules = DB::table('promotions')->where('active', true)->where('starts_at', '<=', $stamp)->where('ends_at', '>', $stamp)
            ->where(function ($q) use ($coupon) {
                $q->where('automatic', true);
                if ($coupon !== null) {
                    $q->orWhere('id', $coupon->promotion_id);
                }
            })->cursor();
        $candidates = [];
        $couponSources = [];
        foreach ($rules as $row) {
            $rule = $row->rule === null ? null : json_decode($row->rule, true, flags: JSON_THROW_ON_ERROR);
            if ($row->rule !== null && $rule === null) {
                throw new InvalidArgumentException('Invalid stored promotion scope.');
            }
            $scope = PromotionScope::fromRule($rule);
            $eligible = [];
            $spend = 0;
            foreach ($lines as $lineId => $line) {
                if ($scope->matches($customerId, $line['product_id'], $line['category_ids'])) {
                    $eligible[] = $lineId;
                    $spend += $line['subtotal_amount'];
                }
            }
            $offer = new PromotionOffer($row->id, $row->priority, $row->active, new DateTimeImmutable($row->starts_at),
                new DateTimeImmutable($row->ends_at), $row->min_spend_amount, $row->fixed_amount, $row->percent_bps, $row->max_discount_amount);
            foreach ($eligible as $lineId) {
                $candidates[$lineId][] = ['offer' => $offer, 'eligible_spend' => $spend];
            }
            if (! $row->automatic && $coupon !== null) {
                $couponSources[$row->id] = $coupon->id;
            }
        }
        $result = [];
        foreach ($lines as $lineId => $line) {
            $price = LinePromotion::price($line['subtotal_amount'], $at, $candidates[$lineId] ?? []);
            $result[$lineId] = $price + ['coupon_id' => $price['discount_amount'] > 0 ? ($couponSources[$price['promotion_id']] ?? null) : null];
        }

        return $result;
    }
}
