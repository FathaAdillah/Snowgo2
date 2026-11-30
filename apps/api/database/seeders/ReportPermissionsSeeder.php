<?php

namespace Database\Seeders;

final class ReportPermissionsSeeder extends FeaturePermissions
{
    protected const ACTIONS = ['reporting.transaction.view', 'reporting.finance.view'];

    /** @return list<string> */
    public static function initialGrants(string $role): array
    {
        return match ($role) {
            'finance' => self::ACTIONS,
            'admin' => ['reporting.transaction.view'],
            default => [],
        };
    }
}
