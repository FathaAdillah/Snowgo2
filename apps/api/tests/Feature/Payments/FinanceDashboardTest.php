<?php

use App\Models\User;
use App\Modules\Identity\Sessions\DeviceSessions;
use App\Modules\Reporting\FinanceReport;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(DatabaseTruncation::class);

it('includes the final partial Jakarta day of a UTC window without including the upper bound', function () {
    $buyer = User::factory()->create();
    foreach (['2026-11-30T23:59:59Z', '2026-12-01T00:00:00Z'] as $index => $at) {
        DB::table('orders')->insert(['number' => "ORD-$index", 'user_id' => $buyer->id,
            'selling_method' => 'READY_TO_SHIP', 'payment_due_at' => now(), 'created_at' => $at]);
    }
    $report = FinanceReport::dashboard('2026-11-30T00:00:00Z', '2026-12-01T00:00:00Z', null);
    expect(array_column($report['trend'], 'date'))->toBe(['2026-11-30', '2026-12-01'])
        ->and(array_column($report['trend'], 'orders'))->toBe([0, 1])
        ->and($report['orders_count'])->toBe(1);
});

it('separates WIB cash periods from current collectible balances and enforces the finance grant', function () {
    $this->travelTo(now()->parse('2026-12-02 10:00:00+07'));
    $this->seed(PermissionSeeder::class);
    config(['sanctum.stateful' => ['admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $actor = User::factory()->staff()->create(['two_factor_confirmed_at' => now()]);
    $this->actingAs($actor)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $actor->staff_session_version,
        'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp,
    ]);
    $url = '/api/v1/admin/finance-dashboard?from=2026-11-30&to=2026-12-02';
    $actor->assignRole('warehouse');
    $this->getJson('/api/v1/admin/dashboard')->assertOk();
    $this->getJson($url)->assertForbidden();
    $actor->syncRoles(['finance']);

    $order = fn ($method) => DB::table('orders')->insertGetId(['number' => 'ORD-'.$method, 'user_id' => $actor->id,
        'selling_method' => $method, 'payment_due_at' => now()->addDay()]);
    $po = $order('PREORDER');
    $rts = $order('READY_TO_SHIP');
    $invoice = fn ($order, $num, $amount, $status, $due, $purpose = 'FULL_PAYMENT', $old = null) => DB::table('invoices')->insertGetId([
        'order_id' => $order, 'number' => $num, 'source_ref' => $num, 'purpose' => $purpose, 'subtotal_amount' => $amount,
        'total_amount' => $amount, 'tax_amount' => 0, 'shipping_amount' => 0, 'status' => $status, 'due_at' => $due, 'replaces_invoice_id' => $old]);
    $dp = $invoice($po, 'INV-DP', 80000, 'PAID', now()->subDays(2), 'DEPOSIT');
    $void = $invoice($po, 'INV-OLD', 60000, 'VOID', now()->subDay(), 'BALANCE');
    $invoice($po, 'INV-NEW', 60000, 'ISSUED', now()->addDay(), 'BALANCE', $void);
    $late = $invoice($rts, 'INV-DUE', 45000, 'ISSUED', now()->subMinute());
    $bank = DB::table('bank_accounts')->insertGetId(['code' => 'TEST', 'bank_code' => 'QA', 'account_ref_ciphertext' => 'test',
        'account_ref_hash' => str_repeat('a', 64), 'masked_number' => '****', 'holder_name' => 'QA']);
    $allocation = function ($invoice, $num, $amount, $applied) use ($bank, $actor) {
        $pay = DB::table('payments')->insertGetId(['number' => $num, 'user_id' => $actor->id, 'bank_account_id' => $bank,
            'instruction_snapshot_ciphertext' => 'test', 'amount' => $amount, 'status' => $applied ? 'PARTIALLY_REFUNDED' : 'UNDER_REVIEW', 'expires_at' => now()]);

        return DB::table('payment_allocations')->insertGetId(['payment_id' => $pay, 'invoice_id' => $invoice, 'amount' => $amount, 'applied_at' => $applied]);
    };
    $applied = $allocation($dp, 'PAY-DP', 80000, '2026-11-30T16:59:59Z');
    $allocation($late, 'PAY-PENDING', 45000, null);
    $reason = DB::table('reason_codes')->insertGetId(['domain' => 'refunds', 'code' => 'QA-FIN', 'label' => 'QA']);
    $refund = DB::table('refunds')->insertGetId(['order_id' => $po, 'number' => 'REF-01', 'requested_by' => $actor->id, 'reason_id' => $reason,
        'kind' => 'PARTIAL', 'status' => 'COMPLETED', 'requested_amount' => 5000, 'approved_amount' => 5000, 'cancel_order' => false]);
    $file = DB::table('stored_files')->insertGetId(['public_id' => (string) Str::ulid(), 'owner_type' => 'refund', 'owner_id' => $refund,
        'collection' => 'refund_transfer_proof', 'uploaded_by' => $actor->id, 'status' => 'READY', 'object_key' => 'qa/test', 'mime' => 'image/png', 'size_bytes' => 5, 'sha256' => str_repeat('a', 64)]);
    $transfer = DB::table('refund_transfers')->insertGetId(['refund_id' => $refund, 'transfer_ref' => 'QA-OUT',
        'confirmed_by' => $actor->id, 'proof_file_id' => $file, 'transferred_at' => '2026-11-30T17:00:00Z']);
    DB::table('refund_transactions')->insert(['transfer_id' => $transfer, 'payment_allocation_id' => $applied, 'amount' => 5000]);

    $day = $this->getJson($url)->assertOk()->assertJsonPath('data.paid_amount', 80000)->assertJsonPath('data.refund_amount', 5000)
        ->assertJsonPath('data.net_amount', 75000)->assertJsonPath('data.trend.0.net_amount', 80000)
        ->assertJsonPath('data.trend.1.net_amount', -5000)->assertJsonPath('data.trend.2.net_amount', 0)
        ->assertJsonPath('data.receivables.upcoming_amount', 60000)->assertJsonPath('data.receivables.overdue_amount', 45000);
    expect(array_sum(array_column($day->json('data.by_method'), 'net_amount')))->toBe(75000);
    $this->getJson($url.'&interval=month&method=preorder')->assertOk()->assertJsonCount(2, 'data.trend')->assertJsonCount(1, 'data.by_method')
        ->assertJsonPath('data.trend.0.period', '2026-11-01')->assertJsonPath('data.trend.1.refund_amount', 5000)
        ->assertJsonPath('data.receivables.overdue_amount', 0);
    $this->getJson($url.'&method=request_order')->assertOk()->assertJsonPath('data.net_amount', 0);
    $this->getJson($url.'&interval=year')->assertUnprocessable();
    $actor->syncRoles(['warehouse']);
    $this->getJson('/api/v1/admin/dashboard?from=2026-11-30&to=2026-12-02')->assertOk()
        ->assertJsonPath('data.net_amount', null)->assertJsonPath('data.paid_amount', null)->assertJsonPath('data.refund_amount', null)
        ->assertJsonPath('data.by_method.1.paid_amount', null)->assertJsonPath('data.trend.0.amount', null);
});
