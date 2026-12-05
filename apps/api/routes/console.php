<?php

use App\Modules\Foundation\Files\ScanQueue;
use App\Modules\Foundation\Outbox\Relay;
use App\Modules\Identity\Staff\StaffAccess;
use App\Modules\Identity\Staff\StaffInvitations;
use App\Modules\Inventory\StockExpiry;
use App\Modules\Inventory\StockReservations;
use App\Modules\Invoicing\InvoiceDocuments;
use App\Modules\Notifications\DispatchNotifications;
use App\Modules\Orders\ChargeConsents;
use App\Modules\Orders\CompleteDeliveredOrders;
use App\Modules\Orders\OrderExpiry;
use App\Modules\Payments\KomercePaymentLifecycle;
use App\Modules\Payments\PaymentFlow;
use App\Modules\Payments\Settlement;
use App\Modules\Preorders\AllocationLifecycle;
use App\Modules\Preorders\CampaignWindow;
use App\Modules\Promotions\CheckoutCoupon;
use App\Modules\RequestOrders\QuotationLifecycle;
use App\Modules\Shipping\KomerceTracking;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReasonCodesSeeder;
use Database\Seeders\TrialDataSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('release:database', function (StaffInvitations $invitations) {
    $scheme = config('release.migration_scheme');
    $profile = config('release.seed_profile');
    $email = trim((string) config('release.super_admin_email'));
    $fresh = $scheme === 'fresh:seeder';
    $seed = $scheme !== 'migration';

    if (! in_array($scheme, ['migration', 'seeder', 'fresh:seeder'], true)) {
        $this->error('MIGRATION_SCHEME must be migration, seeder, or fresh:seeder.');

        return 1;
    }
    if ($seed && ! in_array($profile, ['master', 'tester'], true)) {
        $this->error('SEED_PROFILE must be master or tester.');

        return 1;
    }
    if ($seed && $profile === 'tester') {
        TrialDataSeeder::guard();
    }
    if ($seed && $email !== '' && Validator::make(
        ['email' => $email], ['email' => 'required|email|max:254'],
    )->fails()) {
        $this->error('BOOTSTRAP_SUPER_ADMIN_EMAIL must be a valid email address.');

        return 1;
    }
    if ($fresh) {
        $database = DB::connection()->getDatabaseName();
        if ($database === '' || config('release.fresh_database_confirmation') !== $database) {
            $this->error('Fresh migration drops all tables. Set FRESH_DATABASE_CONFIRMATION to the target database name.');

            return 1;
        }
    }

    $flags = ['--force' => true, '--no-interaction' => true];
    $exit = $this->call($fresh ? 'migrate:fresh' : 'migrate', $flags);
    if ($exit !== 0 || ! $seed) {
        return $exit;
    }

    $exit = $this->call('db:seed', $flags + [
        '--class' => $profile === 'tester' ? TrialDataSeeder::class : PermissionSeeder::class,
    ]);
    if ($exit !== 0) {
        return $exit;
    }

    if ($profile === 'master' && ($exit = $this->call('db:seed', $flags + ['--class' => ReasonCodesSeeder::class])) !== 0) {
        return $exit;
    }

    if ($email !== '' && $invitations->inviteIfMissing(strtolower($email), StaffAccess::SUPER) !== null) {
        $this->info('Super admin activation email queued.');
    }

    return 0;
})->purpose('Apply the configured database migration and seed profile');

Artisan::command('staff:invite {email} {--role=admin}', function (StaffInvitations $invitations) {
    $this->callSilent('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
    $data = Validator::make(['email' => $this->argument('email'), 'role' => $this->option('role')], [
        'email' => 'required|email|max:254', 'role' => ['required', Rule::exists('roles', 'name')->where('guard_name', 'web')],
    ])->validate();
    $invitations->invite($data['email'], $data['role']);
    $this->info('Activation email queued. Open the inbox to set a password and enroll MFA.');
})->purpose('Invite a new staff member or reissue a pending invitation without changing its role');

Artisan::command('outbox:relay', function (Relay $relay) {
    $this->info('Events routed: '.$relay->publish());
})->purpose('Publish committed outbox events');

Artisan::command('outbox:reconcile', function (Relay $relay) {
    $this->info('Deliveries recovered: '.$relay->reconcile());
})->purpose('Recover pending deliveries after queue loss');

Schedule::command('outbox:relay')->everyMinute();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('outbox:reconcile')->everyMinute();
Artisan::command('notifications:dispatch', function (DispatchNotifications $notifications) {
    $this->info('Notification emails queued: '.$notifications->run());
})->purpose('Queue due notification emails and flag expired send leases');
Schedule::command('notifications:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('notifications:status {id?}', function () {
    $deliveries = DB::table('notification_deliveries');
    if ($id = $this->argument('id')) {
        $delivery = $deliveries->where('id', $id)->first(['id', 'template', 'status', 'attempts', 'provider_ref', 'updated_at']);
        if ($delivery === null) {
            $this->error('Delivery not found.');

            return 1;
        }
        $this->table(array_keys((array) $delivery), [(array) $delivery]);
    } else {
        $this->table(['Status', 'Count'], $deliveries->selectRaw('status, count(*) as count')->groupBy('status')->orderBy('status')->get()->map(fn ($row) => (array) $row));
    }

    return 0;
})->purpose('Inspect notification delivery status without recipient data');

Artisan::command('notifications:reconcile {id} {outcome : sent or retry}', function () {
    $next = match ($this->argument('outcome')) {
        'sent' => 'SENT',
        'retry' => 'PENDING',
        default => null,
    };
    if ($next === null || DB::table('notification_deliveries')->where('id', $this->argument('id'))
        ->where('status', 'AMBIGUOUS')->update([
            'status' => $next, 'next_attempt_at' => $next === 'PENDING' ? now() : null, 'updated_at' => now(),
        ]) !== 1) {
        $this->error('An ambiguous delivery and a valid outcome are required.');

        return 1;
    }
    $this->info('Delivery reconciled: '.$next);

    return 0;
})->purpose('Resolve a notification delivery after checking SMTP evidence');

Artisan::command('inventory:expire-holds', function (StockExpiry $expiry, StockReservations $stock) {
    $this->info('Expired RTS orders: '.$expiry->run($stock));
})->purpose('Release expired ACTIVE RTS stock holds once per order');
Schedule::command('inventory:expire-holds')->everyMinute();
Schedule::call(fn () => PaymentFlow::expireDue())->name('payments:expire')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(KomercePaymentLifecycle::class)->poll())->name('payments:komerce-poll')->everyTwoMinutes()->withoutOverlapping();
Schedule::call(fn () => app(OrderExpiry::class)->expireRequestOrders())->name('orders:expire-request-orders')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => Settlement::closeWindows())->name('payments:close-windows')->hourly()->withoutOverlapping();
Artisan::command('coupons:reconcile', function () {
    $this->info('Coupon holds settled: '.CheckoutCoupon::reconcile());
})->purpose('Settle held quota from verified initial invoices and terminal orders');
Schedule::command('coupons:reconcile')->everyMinute()->withoutOverlapping();
Artisan::command('preorders:advance-windows', function (CampaignWindow $window) {
    $this->info('Campaign windows advanced: '.$window->advanceDue());
});
Artisan::command('preorders:expire-holds', function (AllocationLifecycle $allocations) {
    $this->info('Expired preorder orders: '.$allocations->expireDue());
});
Schedule::command('preorders:advance-windows')->everyMinute();
Schedule::command('preorders:expire-holds')->everyMinute();
Artisan::command('quotations:expire', function () {
    $this->info('Expired quotations: '.QuotationLifecycle::expireDue());
});
Schedule::command('quotations:expire')->everyMinute();
Artisan::command('orders:reconcile-expired-stock', function (OrderExpiry $expiry) {
    $this->info('Reconciled expired RTS orders: '.$expiry->reconcileReleased());
})->purpose('Close unpaid checkouts whose stock expired before order lifecycle tracking was installed');
Artisan::command('files:dispatch-scans', function (ScanQueue $queue, Dispatcher $bus) {
    $this->info('File scans queued: '.$queue->dispatchDue($bus));
});
Artisan::command('files:prune', function (ScanQueue $queue) {
    $this->info('Unreferenced objects removed: '.$queue->prune());
});
Schedule::command('files:dispatch-scans')->everyMinute();
Artisan::command('invoices:dispatch-pdfs', function (Dispatcher $bus) {
    $this->info('Invoice PDFs queued: '.InvoiceDocuments::dispatchDue($bus));
});
Schedule::command('invoices:dispatch-pdfs')->everyMinute();
Schedule::command('files:prune')->daily()->withoutOverlapping();
Schedule::call(fn () => DB::table('idempotency_keys')->where('expires_at', '<=', now())->delete())
    ->name('prune-idempotency-keys')->daily();
Schedule::command('auth:clear-resets')->hourly();
Schedule::call(function () {
    DB::table('checkout_previews')->where('expires_at', '<', now()->subDay())->delete();
    DB::table('shipping_quotes')->whereNull('used_at')->where('expires_at', '<', now()->subDay())
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_charge_consents')->whereColumn('quote_id', 'shipping_quotes.id'))->delete();
})->name('prune-checkout-quotes')->hourly();
Schedule::call(fn () => DB::table('provider_freights')->where('expires_at', '<', now()->subDay())
    ->where('provider', 'API_CO_ID')
    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipping_quotes')->whereColumn('provider_freight_id', 'provider_freights.id'))
    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipments')->whereColumn('provider_freight_id', 'provider_freights.id'))->delete())
    ->name('prune-unused-provider-freights')->daily();
Schedule::call(fn () => DB::table('provider_freights')->where('provider', 'KOMERCE')->where('expires_at', '<', now()->subDay())
    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipping_quotes')->whereColumn('provider_freight_id', 'provider_freights.id'))
    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipments')->whereColumn('provider_freight_id', 'provider_freights.id'))->delete())
    ->name('prune-unused-komerce-freights')->daily();
Schedule::call(fn () => app(KomerceTracking::class)->pollActive())->name('shipping:poll-komerce-tracking')->everyThirtyMinutes()->withoutOverlapping();
Schedule::call(fn () => DB::table('staff_email_changes')->where('expires_at', '<=', now())->delete())
    ->name('prune-staff-email-changes')->hourly();
Schedule::call(fn () => DB::table('staff_invitations')->where('expires_at', '<=', now())->delete())
    ->name('prune-staff-invitations')->hourly();
Schedule::call(fn () => DB::table('oauth_link_requests')->where('expires_at', '<=', now())->delete())
    ->name('prune-google-link-requests')->hourly();
Schedule::call(fn () => DB::table('email_verification_tokens')->where('expires_at', '<=', now())->delete())
    ->name('prune-email-verification-tokens')->hourly();

Schedule::call(fn () => ChargeConsents::expire())->name('orders:expire-charges')->everyMinute()->withoutOverlapping();

Schedule::call(fn () => app(CompleteDeliveredOrders::class)->run())->name('orders:complete-delivered')->hourly()->withoutOverlapping();
