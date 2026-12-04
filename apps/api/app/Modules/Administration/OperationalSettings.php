<?php

namespace App\Modules\Administration;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class OperationalSettings
{
    public static function value(string $key): int
    {
        return (int) DB::table('settings')->where('key', $key)->soleValue('value');
    }

    /** Kept separate from the hold hours so an older release still reads a bounded hold. */
    public const UNLIMITED_UNTIL = '9999-12-31T00:00:00Z';

    public static function verificationDeadline(Carbon $from): string
    {
        return self::value('payment.verification_unlimited') === 1
            ? self::UNLIMITED_UNTIL
            : $from->copy()->addHours(self::value('payment.verification_hold_hours'))->toISOString();
    }

    /** Days after expiry in which a late payment may still be recovered; zero means no limit. */
    public static function lateReviewClosed(string $expiresAt): bool
    {
        $days = self::value('payment.late_review_days');

        return $days > 0 && DB::scalar('SELECT ?::timestamptz + make_interval(days => ?) <= clock_timestamp()', [$expiresAt, $days]);
    }
}
