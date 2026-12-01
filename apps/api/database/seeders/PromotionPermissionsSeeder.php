<?php

namespace Database\Seeders;

final class PromotionPermissionsSeeder extends FeaturePermissions
{
    protected const ACTIONS = ['promotions.promotion.view', 'promotions.coupon.view', 'promotions.promotion.manage', 'promotions.promotion.target',
        'promotions.promotion.create', 'promotions.promotion.update', 'promotions.promotion.archive',
        'promotions.coupon.manage', 'promotions.coupon.create', 'promotions.coupon.update', 'promotions.coupon.archive'];

    /** @return list<string> */
    public static function initialGrants(string $role): array
    {
        return in_array($role, ['admin', 'content_manager'], true) ? self::ACTIONS : [];
    }
}
