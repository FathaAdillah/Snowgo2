<?php

use App\Modules\Foundation\Health\ReadinessProbe;
use App\Modules\Orders\OrderDirectory;
use App\Modules\Reporting\FinanceReport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

final class RestoreMismatch extends RuntimeException {}

set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Restore check failed: '.($error instanceof RestoreMismatch ? $error->getMessage() : $error::class).PHP_EOL);
    exit(1);
});

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RestoreMismatch($message);
    }
}

verify(app()->environment('testing') && in_array(DB::scalar('select current_database()'), ['qa_trial_source', 'qa_trial_restore'], true), 'Expected disposable QA database');
DB::beginTransaction();
try {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    verify(DB::table('audit_logs')->where('action', 'TrialOperationsSeeded')->count() === 1, 'Missing unique trial seed marker');
    foreach (app(ReadinessProbe::class)->run() as $component) {
        verify($component['status'] === 'ok', $component['component'].' not ready');
    }
    $start = CarbonImmutable::parse(DB::table('orders')->min('created_at'))->setTimezone('Asia/Jakarta')->startOfDay();
    $end = CarbonImmutable::parse(DB::table('audit_logs')->where('action', 'TrialOperationsSeeded')->value('created_at'))
        ->setTimezone('Asia/Jakarta')->addDay()->startOfDay();
    $report = FinanceReport::dashboard($start->toISOString(), $end->toISOString(), null);
    verify($report['orders_count'] === 6 && array_column($report['by_method'], 'orders_count') === [4, 1, 1], 'Order count by purchase method changed');
    verify($report['paid_amount'] === 1275150 && $report['refund_amount'] === 5000 && $report['net_amount'] === 1270150, 'Financial totals differ from clean trial');
    $invalid = DB::selectOne('SELECT count(*) AS n FROM inventory_levels l
        LEFT JOIN (SELECT level_id, sum(on_hand_delta) AS h, sum(reserved_delta) AS r, sum(committed_delta) AS c
                   FROM inventory_movements GROUP BY level_id) m ON l.id=m.level_id
        WHERE (l.on_hand,l.reserved,l.committed) <> (coalesce(m.h,0),coalesce(m.r,0),coalesce(m.c,0))');
    verify((int) $invalid->n === 0, 'Inventory balances differ from ledger');
    verify(! DB::table('pg_constraint')->where('contype', 'f')->where('convalidated', false)->exists(), 'Unvalidated foreign key');
    $buyer = DB::table('orders')->value('user_id');
    foreach (FinanceReport::METHODS as $method) {
        $detail = OrderDirectory::responseData(OrderDirectory::details($buyer, false)->where('o.selling_method', $method)
            ->where('o.status', 'COMPLETED')->orderBy('o.id')->firstOrFail());
        foreach (['items', 'history', 'invoice_numbers', 'payment_numbers', 'shipment_numbers'] as $field) {
            verify(count($detail[$field]) > 0, "Missing $field on restored $method order");
        }
    }
    verify(DB::table('preorder_allocations as a')->join('order_items as i', 'i.id', '=', 'a.order_item_id')
        ->join('orders as o', 'o.id', '=', 'i.order_id')->where(['a.status' => 'FULFILLED', 'o.selling_method' => 'PREORDER', 'o.payment_status' => 'PAID'])
        ->whereColumn('i.delivered_qty', 'a.qty')->count() === 1, 'Paid preorder allocation mismatch');
    verify(! DB::table('payments as p')->whereIn('p.status', ['PAID', 'PARTIALLY_REFUNDED'])
        ->whereRaw('(p.bank_tx_ref IS NULL OR p.received_amount IS DISTINCT FROM (SELECT sum(a.amount) FROM payment_allocations a WHERE a.payment_id=p.id AND a.applied_at IS NOT NULL))')
        ->exists(), 'Applied allocations do not match a captured trial transfer');
    verify(! DB::table('refund_transactions as rt')->join('payment_allocations as a', 'a.id', '=', 'rt.payment_allocation_id')
        ->selectRaw('1')->groupBy('a.id', 'a.amount', 'a.applied_at')->havingRaw('a.applied_at IS NULL OR sum(rt.amount)>a.amount')->exists(), 'Refund exceeds captured allocation');
    foreach (DB::table('payments')->pluck('instruction_snapshot_ciphertext') as $snapshot) {
        verify(is_array(json_decode(Crypt::decryptString($snapshot), true, flags: JSON_THROW_ON_ERROR)), 'Cannot recover payment snapshot');
    }

    $files = DB::table('stored_files')->where('status', 'READY')->get(['collection', 'object_key', 'sha256']);
    verify($files->count() > 8, 'Missing private trial evidence');
    $covers = DB::table('product_media as m')->join('stored_files as f', 'f.id', '=', 'm.file_id')->get(['published_key as object_key', 'sha256']);
    verify($covers->count() === 8, 'Missing trial covers');
    foreach (['private' => $files, 'catalog' => $covers] as $disk => $objects) {
        foreach ($objects as $object) {
            $stream = Storage::disk($disk)->readStream($object->object_key);
            verify(is_resource($stream), "Missing object on $disk");
            try {
                $context = hash_init('sha256');
                hash_update_stream($context, $stream);
                verify(hash_equals($object->sha256, hash_final($context)), "Object checksum mismatch on $disk");
            } finally {
                fclose($stream);
            }
        }
    }
    $proof = $files->firstWhere('collection', 'payment_proof');
    verify($proof !== null, 'No ready payment proof to test');
    $private = Storage::build(array_replace(config('filesystems.disks.private'), ['endpoint' => config('stored_files.signing_endpoint')]));
    $signed = $private->temporaryUrl($proof->object_key, now()->addMinute());
    $http = Http::timeout(5)->withoutRedirecting();
    verify($http->get(explode('?', $signed, 2)[0])->status() === 403, 'Unsigned private download not denied');
    try {
        $response = $http->get($signed);
    } catch (\Illuminate\Http\Client\ConnectionException) {
        throw new RestoreMismatch('Cannot reach signing endpoint');
    }
    verify($response->ok() && hash_equals($proof->sha256, hash('sha256', $response->body())), 'Signed private download failed');
    echo json_encode(['report' => $report, 'private_objects' => $files->count(), 'public_covers' => $covers->count(),
        'ready_pdfs' => DB::table('invoice_documents')->where('status', 'READY')->count()], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    DB::rollBack();
}
