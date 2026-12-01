<?php

use App\Modules\Customers\Profiles\CustomerProfiles;
use Database\Seeders\TrialDataSeeder;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const BUYERS = 100;
const STOCK = 12;
const SKU = 'TRIAL-TEE-LOGO-L';
const ORIGIN = 'http://shop.test:8000';

final class BenchmarkFailure extends RuntimeException {}

set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'Benchmark failed: '.($error instanceof BenchmarkFailure ? $error->getMessage() : $error::class).PHP_EOL);
    exit(1);
});

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new BenchmarkFailure($message);
    }
}

function options(CookieJar $jar, array $body, string $key): array
{
    return ['cookies' => $jar, 'json' => $body, 'headers' => [
        'X-XSRF-TOKEN' => rawurldecode($jar->getCookieByName('XSRF-TOKEN')?->getValue() ?? ''),
        'Idempotency-Key' => $key,
    ]];
}

function post(Client $http, CookieJar $jar, string $path, array $body, int $status = 200): array
{
    $r = $http->post('/api/v1/'.$path, options($jar, $body, (string) Str::uuid()));
    check($r->getStatusCode() === $status, "$path returned HTTP ".$r->getStatusCode());

    return json_decode((string) $r->getBody(), true, flags: JSON_THROW_ON_ERROR)['data'];
}

check(app()->environment('checkout-benchmark') && DB::scalar('select current_database()') === 'qa_checkout_http', 'Wrong environment or database');
check(! DB::scalar("select exists(select from information_schema.tables where table_schema = 'public')"), 'Expected a new empty database');
check(Artisan::call('migrate', ['--no-interaction' => true]) === 0, 'Migration failed');
check(Artisan::call('db:seed', ['--class' => TrialDataSeeder::class, '--no-interaction' => true]) === 0, 'Trial catalog seed failed');
$level = DB::table('inventory_levels')->where('variant_id', DB::table('product_variants')->select('id')->where('sku', SKU));
check((int) $level->value('available') === STOCK, 'Unexpected fixture stock');
$district = DB::table('regions')->where('kind', 'DISTRICT')->sole()->code;
$password = bin2hex(random_bytes(24));
$hash = Hash::make($password);

$http = new Client(['base_uri' => ORIGIN, 'headers' => ['Accept' => 'application/json', 'Origin' => ORIGIN],
    'handler' => HandlerStack::create(new CurlMultiHandler), 'http_errors' => false, 'allow_redirects' => false,
    'timeout' => 30, 'connect_timeout' => 5, 'proxy' => '']);
$intents = [];
for ($i = 0; $i < BUYERS; $i++) {
    $email = "buyer-$i@example.invalid";
    $owner = DB::table('users')->insertGetId(['email' => $email, 'account_type' => 'CUSTOMER', 'email_verified_at' => now(), 'password_hash' => $hash]);
    app(CustomerProfiles::class)->open($owner, 'QA');
    $jar = new CookieJar;
    check($http->get('/sanctum/csrf-cookie', ['cookies' => $jar])->getStatusCode() === 204, 'CSRF bootstrap failed');
    $user = post($http, $jar, 'auth/login', ['email' => $email, 'password' => $password]);
    check($user['email'] === $email && $user['email_verified'] && $user['surface'] === 'CUSTOMER', 'Unexpected session');
    $address = post($http, $jar, 'addresses', ['district_code' => $district, 'recipient' => 'QA', 'line1' => 'Trial',
        'phone' => '+620000000001', 'postal_code' => '10110'], 201);
    $cart = post($http, $jar, 'cart/items', ['cart_version' => 0, 'sku' => SKU, 'qty' => 1, 'term' => 'FULL'], 201);
    $body = ['address_id' => $address['id'], 'cart_version' => $cart['version']];
    $preview = post($http, $jar, 'checkout/previews', $body);
    $body['shipping_quote_id'] = $preview['shipping_quotes'][0]['id'];
    $body['quote_hash'] = post($http, $jar, 'checkout/previews', $body)['quote_hash'];
    $intents[] = options($jar, $body, (string) Str::uuid());
}

// Queue the complete burst on one curl multi handle before polling any response.
$pending = $times = [];
$start = hrtime(true);
foreach ($intents as $i => $intent) {
    $pending[] = $http->postAsync('/api/v1/checkout', $intent)->then(function (ResponseInterface $r) use ($i, $start, &$times) {
        $times[$i] = (hrtime(true) - $start) / 1e6;

        return $r;
    });
}
$outcomes = $winners = $samples = [];
foreach (Utils::settle($pending)->wait() as $i => $result) {
    if ($result['state'] !== 'fulfilled') {
        $outcomes[] = 'transport_error';
        continue;
    }
    $response = $result['value'];
    $data = json_decode((string) $response->getBody(), true);
    $status = $response->getStatusCode();
    $outcome = (string) $status;
    if ($status === 201 && isset($data['data']['id'])) {
        $winners[] = $data['data']['id'];
    } elseif ($status === 409 && ($data['code'] ?? null) === 'OUT_OF_STOCK') {
        $outcome = '409:OUT_OF_STOCK';
    }
    $outcomes[] = $outcome;
    $samples[$outcome] ??= [$i, $status, $data['data'] ?? $data['code'] ?? null];
}
$counts = array_count_values($outcomes);
echo 'responses='.json_encode($counts, JSON_THROW_ON_ERROR).PHP_EOL;
check(($counts[201] ?? 0) === STOCK && ($counts['409:OUT_OF_STOCK'] ?? 0) === BUYERS - STOCK, 'Unexpected HTTP outcomes');
function rank(array $ms, float $q): float
{
    sort($ms);

    return $ms[(int) ceil(count($ms) * $q) - 1];
}

foreach (array_unique($outcomes) as $outcome) {
    $ms = array_values(array_intersect_key($times, array_filter($outcomes, fn ($o) => $o === $outcome)));
    printf("outcome=%s n=%d p50_ms=%.1f p95_ms=%.1f max_ms=%.1f\n", $outcome, count($ms), rank($ms, .5), rank($ms, .95), max($ms));
}
$p95 = rank($times, .95);
printf("http_p50_ms=%.1f http_p95_ms=%.1f http_max_ms=%.1f budget_ms=1500\n", rank($times, .5), $p95, max($times));

foreach ($samples as [$i, $status, $expected]) {
    $replay = $http->post('/api/v1/checkout', $intents[$i]);
    $data = json_decode((string) $replay->getBody(), true, flags: JSON_THROW_ON_ERROR);
    check($replay->getStatusCode() === $status && ($data['data'] ?? $data['code'] ?? null) == $expected, 'Idempotent replay changed');
}
sort($winners);
check($winners === DB::table('checkouts')->orderBy('public_id')->pluck('public_id')->all(), 'Checkout IDs differ from HTTP successes');
foreach (['orders', 'invoices', 'stock_reservations'] as $table) {
    check(DB::table($table)->count() === STOCK, "$table count differs from stock");
}
check(DB::table('orders')->distinct()->count('user_id') === STOCK, 'Order owners not unique');
check(DB::table('stock_reservations')->where(['level_id' => $level->value('id'), 'status' => 'ACTIVE', 'qty' => 1])->count() === STOCK, 'Reservation mismatch');
check((clone $level)->where(['on_hand' => STOCK, 'reserved' => STOCK, 'available' => 0, 'committed' => 0])->exists(), 'Inventory balance mismatch');
check((int) DB::table('inventory_movements')->where('level_id', $level->value('id'))->sum('reserved_delta') === STOCK, 'Reservation ledger mismatch');
foreach (['InvoiceIssued', 'StockReserved', 'CheckoutCompleted'] as $event) {
    check(DB::table('outbox_events')->where('event_type', $event)->count() === STOCK, "$event count mismatch");
}
echo "integrity=pass replay=pass\n";
exit($p95 <= 1500 ? 0 : 2);
