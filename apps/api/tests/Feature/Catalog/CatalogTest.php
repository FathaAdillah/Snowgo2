<?php

use App\Models\User;
use App\Modules\Catalog\CheckoutProducts;
use App\Modules\Catalog\Resource;
use App\Modules\Foundation\Files\MalwareScanner;
use App\Modules\Foundation\Files\ScanStoredFile;
use App\Modules\Foundation\Outbox\ConsumeEvent;
use App\Modules\Identity\Sessions\DeviceSessions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(DatabaseTruncation::class);

beforeEach(function () {
    config(['sanctum.stateful' => ['admin.localhost'], 'auth.admin_url' => 'http://admin.localhost']);
    $this->seed(PermissionSeeder::class);
    $this->actor = User::factory()->staff()->create(['two_factor_confirmed_at' => now()])->refresh();
    $this->actingAs($this->actor)->withHeader('Origin', 'http://admin.localhost')->withSession([
        DeviceSessions::SURFACE_KEY => 'STAFF', 'staff.version' => $this->actor->staff_session_version,
        'staff.seen' => now()->timestamp, 'staff.started' => now()->timestamp,
    ]);
    $this->api = fn ($method, $path, $body = [], $key = null) => $this->json($method, '/api/v1/admin/'.$path, $body,
        ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    $this->create = fn ($path, $body) => ($this->api)('POST', $path, $body)->assertCreated()->json('data.id');
    $this->item = ['name' => 'Kopi Pin', 'slug' => 'kopi-pin', 'description' => 'Koleksi pin', 'status' => 'DRAFT', 'authenticity' => 'OFFICIAL', 'category_ids' => []];
    $this->variant = ['sku' => 'PIN-1', 'name' => 'Pin', 'unit_id' => DB::table('units')->insertGetId(['code' => 'pcs', 'name' => 'Buah']),
        'weight_g' => 40, 'rts_enabled' => true, 'rts_price_amount' => 25000, 'active' => true, 'attribute_value_ids' => []];
});

it('denies all nine resources without grants and separates create, edit, publish and archive', function () {
    $api = $this->api;
    foreach (Resource::cases() as $kind) {
        $api('GET', $kind->path())->assertForbidden();
        $api('GET', $kind->path().'/1')->assertForbidden();
        $api('POST', $kind->path())->assertForbidden();
        $api('PATCH', $kind->path().'/1')->assertForbidden();
    }
    $this->actor->givePermissionTo('catalog.product.create');
    $id = $api('POST', 'products', $this->item, 'draft')->assertCreated()->json('data.id');
    $api('POST', 'products', $this->item, 'draft')->assertCreated()->assertJsonPath('data.id', $id);
    $this->assertDatabaseCount('products', 1);
    $api('GET', "products/$id")->assertForbidden();
    $api('PATCH', "products/$id", ['name' => 'Other'])->assertForbidden();
    $this->actor->givePermissionTo('catalog.product.update');
    $api('PATCH', "products/$id", ['status' => 'PUBLISHED'])->assertForbidden();
    $api('PATCH', "products/$id", ['status' => 'ARCHIVED'])->assertForbidden();
    $api('PATCH', "products/$id", ['search_vector' => 'test'])->assertUnprocessable();
    $api('PATCH', "products/$id", [])->assertUnprocessable();
    $api('POST', 'products', $this->item)->assertConflict()->assertJsonPath('code', 'DUPLICATE_RESOURCE');
    $this->assertDatabaseCount('audit_logs', 1);
    $this->assertDatabaseCount('outbox_events', 1);
});

it('grants content managers read-only catalog access on a fresh install', function () {
    $this->actor->assignRole('content_manager');
    foreach (Resource::cases() as $kind) {
        ($this->api)('GET', $kind->path())->assertOk();
        ($this->api)('POST', $kind->path())->assertForbidden();
        ($this->api)('PATCH', $kind->path().'/1')->assertForbidden();
        expect($this->actor->can($kind->permission('archive')))->toBeFalse();
    }
    expect($this->actor->can('catalog.product.publish'))->toBeFalse();
});

it('lets checkout read a published variant while staff are about to lock its product for an edit', function () {
    $this->actor->assignRole('product_manager');
    $category = ($this->create)('categories', ['name' => 'Pins', 'slug' => 'pins', 'active' => true]);
    $product = ($this->create)('products', $this->item);
    $variant = ($this->create)('variants', ['product_id' => $product] + $this->variant);
    ($this->api)('PATCH', "products/$product", ['status' => 'PUBLISHED', 'category_ids' => [$category]])->assertOk();

    config(['database.connections.checkout_reader' => config('database.connections.pgsql')]);
    $seen = null;
    DB::connection()->beforeExecuting(function (string $sql) use ($variant, &$seen) {
        if ($seen === null && str_contains($sql, 'from "products"') && str_contains($sql, 'for update')) {
            $seen = DB::usingConnection('checkout_reader', fn () => DB::transaction(function () use ($variant) {
                DB::statement("SET LOCAL lock_timeout = '1s'");

                return app(CheckoutProducts::class)->snapshots(collect([$variant]))->get($variant)->rts_price_amount;
            }));
        }
    });
    ($this->api)('PATCH', "variants/$variant", ['rts_price_amount' => 30000])->assertOk()->assertJsonPath('data.rts_price_amount', 30000);
    expect($seen)->toBe(25000);
});

it('rejects cycles and duplicates and applies active filters before pagination', function () {
    $this->actor->assignRole('product_manager');
    $create = $this->create;
    $api = $this->api;
    $root = $create('categories', ['name' => 'Root', 'slug' => 'root', 'active' => true]);
    $child = $create('categories', ['name' => 'Child', 'slug' => 'child', 'parent_id' => $root, 'active' => true]);
    $api('PATCH', "categories/$root", ['parent_id' => $child])->assertUnprocessable();
    $api('PATCH', "categories/$root", ['active' => false])->assertConflict();
    $this->getJson('/api/v1/categories?parent=root')->assertOk()->assertJsonPath('data.0.parent_slug', 'root')->assertJsonMissingPath('data.0.id');
    $api('PATCH', "categories/$child", ['active' => false])->assertOk();
    $this->getJson('/api/v1/categories?per_page=1')->assertOk()->assertJsonPath('meta.total', 1);
    $api('GET', 'categories?q=child&active=0')->assertOk()->assertJsonPath('meta.total', 1);
    $api('POST', 'categories', ['slug' => 'Root!', 'name' => 'bad', 'active' => true])->assertUnprocessable();
});

it('publishes only with valid category and SKU, keeps prices in IDR and never fabricates stock or preorder availability', function () {
    $this->actor->assignRole('product_manager');
    $create = $this->create;
    $api = $this->api;
    $dictionary = ['slug' => 'pins', 'name' => 'Pins', 'active' => true];
    $category = $create('categories', $dictionary);
    $brand = $create('brands', $dictionary);
    $tag = $create('tags', $dictionary);
    $collection = $create('collections', $dictionary);
    $product = $create('products', $this->item + ['brand_id' => $brand]);
    $api('PATCH', "products/$product", ['status' => 'PUBLISHED'])->assertConflict();
    $this->getJson('/api/v1/products/kopi-pin')->assertNotFound();
    $this->getJson('/api/v1/products')->assertJsonCount(0, 'data');
    $variant = $create('variants', ['product_id' => $product] + $this->variant);
    $api('PATCH', "products/$product", ['status' => 'PUBLISHED', 'category_ids' => []])->assertConflict();
    $api('PATCH', "products/$product", ['status' => 'PUBLISHED', 'category_ids' => [$category], 'collection_ids' => [$collection], 'tag_ids' => [$tag]])->assertOk();
    $this->getJson('/api/v1/products?brand=pins&category=pins&tag=pins&collection=pins&method=RTS&q=pin&sort=name')
        ->assertOk()->assertJsonPath('data.0.offers.0.from_amount', 25000)->assertJsonPath('data.0.category_slugs', ['pins'])
        ->assertJsonPath('data.0.brand_slug', 'pins')->assertJsonPath('data.0.offers.0.available', false)->assertJsonMissingPath('data.0.id');
    $this->getJson('/api/v1/products/kopi-pin')->assertOk()->assertJsonPath('data.variants.0.offers.0.unit_amount', 25000)
        ->assertJsonPath('data.variants.0.sku', 'PIN-1')->assertJsonMissingPath('data.variants.0.unit_id');
    $this->getJson('/api/v1/products?method=PO')->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/products?status=DRAFT')->assertUnprocessable();
    $api('PATCH', "categories/$category", ['active' => false])->assertConflict();
    $api('PATCH', "variants/$variant", ['active' => false])->assertConflict();
    $api('PATCH', "products/$product", ['status' => 'ARCHIVED'])->assertOk();
    $this->getJson('/api/v1/products/kopi-pin')->assertNotFound();
    $api('PATCH', "variants/$variant", ['active' => false])->assertOk();
});

it('enforces global SKUs, canonical unordered options, one option per attribute and one default per product', function () {
    $this->actor->assignRole('product_manager');
    $create = $this->create;
    $api = $this->api;
    $product = $create('products', $this->item);
    $other = $create('products', ['slug' => 'other'] + $this->item);
    $color = $create('attributes', ['code' => 'color', 'name' => 'Warna', 'active' => true]);
    $size = $create('attributes', ['code' => 'size', 'name' => 'Ukuran', 'active' => true]);
    $value = fn ($attr, $code) => $create('attribute-values', ['attribute_id' => $attr, 'code' => $code, 'label' => $code, 'position' => 0]);
    $red = $value($color, 'Red');
    $blue = $value($color, 'Blue');
    $small = $value($size, 'S');
    $input = ['product_id' => $product, 'attribute_value_ids' => [$red, $small]] + $this->variant;
    $id = $create('variants', $input);
    $api('GET', "variants?product_id=$product")->assertOk()->assertJsonPath('data.0.attribute_value_ids', [$red, $small]);
    $api('POST', 'variants', ['product_id' => $other] + $input)->assertConflict();
    $api('POST', 'variants', ['sku' => 'PIN-2', 'attribute_value_ids' => [$small, $red]] + $input)->assertConflict();
    $api('POST', 'variants', ['sku' => 'PIN-2', 'attribute_value_ids' => [$blue, $red]] + $input)->assertUnprocessable();
    $api('PATCH', "variants/$id", ['product_id' => $other])->assertUnprocessable();
    $api('PATCH', "variants/$id", ['weight_g' => 0])->assertUnprocessable();
    $api('PATCH', "variants/$id", ['rts_price_amount' => null])->assertUnprocessable();
    $api('PATCH', "variants/$id", ['rts_price_amount' => 27000])->assertOk();
    $audit = DB::table('audit_logs')->where(['subject_type' => 'variant', 'subject_id' => $id])->latest('id')->first();
    expect(json_decode($audit->before)->rts_price_amount)->toBe(25000)
        ->and(json_decode($audit->after)->rts_price_amount)->toBe(27000);
    $api('PATCH', "attribute-values/$red", ['active' => false])->assertConflict();
    $api('PATCH', "variants/$id", ['active' => false])->assertOk();
    $api('PATCH', "attribute-values/$red", ['active' => false])->assertOk();
    $api('PATCH', "variants/$id", ['active' => true])->assertUnprocessable();
    $api('PATCH', "variants/$id", ['active' => true, 'attribute_value_ids' => []])->assertOk();
    $api('POST', 'variants', ['sku' => 'PIN-2', 'attribute_value_ids' => []] + $input)->assertConflict();
    $api('POST', 'variants', ['sku' => 'PIN-2', 'attribute_value_ids' => [$small]] + $input)->assertCreated();
    DB::table('units')->where('id', $input['unit_id'])->update(['active' => false]);
    $api('PATCH', "variants/$id", ['active' => false])->assertOk();
    $api('PATCH', "variants/$id", ['active' => true])->assertUnprocessable();
});

it('keeps staged images private, binds READY media to its actual owner, and reconciles exposure after publish and archive', function () {
    Storage::fake('private');
    $public = Storage::fake('catalog');
    $this->actor->assignRole('product_manager');
    $create = $this->create;
    $api = $this->api;
    $category = $create('categories', ['slug' => 'pins', 'name' => 'Pins', 'active' => true]);
    $product = $create('products', ['category_ids' => [$category]] + $this->item);
    $other = $create('products', ['slug' => 'other'] + $this->item);
    $variant = $create('variants', ['product_id' => $product] + $this->variant);
    $upload = fn ($type, $owner) => $this->post('/api/v1/admin/files', ['owner_type' => $type, 'owner_ref' => (string) $owner, 'collection' => 'catalog_media',
        'file' => UploadedFile::fake()->image('pin.png')], ['Accept' => 'application/json', 'Idempotency-Key' => $type.'image'])->assertAccepted()->json('data.id');
    $ref = $upload('variant', $variant);
    $productRef = $upload('product', $product);
    $media = ['product_id' => $product, 'variant_id' => $variant, 'file_id' => $ref, 'alt' => 'Pin merah', 'position' => 1];
    $api('POST', 'product-media', $media)->assertConflict()->assertJsonPath('code', 'FILE_NOT_READY');
    $scanner = new class implements MalwareScanner
    {
        public function clean(string $bytes): bool
        {
            return true;
        }
    };
    foreach ([$ref, $productRef] as $file) {
        $token = (string) Str::uuid();
        $target = DB::table('stored_files')->where('public_id', $file);
        $target->update(['status' => 'SCANNING', 'scan_token' => $token]);
        (new ScanStoredFile($target->value('id'), $token))->handle($scanner);
    }
    $api('POST', 'product-media', ['variant_id' => null] + $media)->assertNotFound();
    $api('POST', 'product-media', ['product_id' => $other] + $media)->assertUnprocessable();
    $id = $create('product-media', $media);
    $productMedia = $create('product-media', ['file_id' => $productRef, 'variant_id' => null, 'position' => 2] + $media);
    $api('PATCH', "product-media/$id", ['variant_id' => (string) $variant, 'position' => 1])->assertOk();
    $api('PATCH', "product-media/$productMedia", ['variant_id' => null, 'position' => 2])->assertOk();
    $api('PATCH', "product-media/$id", ['variant_id' => null])->assertUnprocessable();
    $api('PATCH', "product-media/$productMedia", ['variant_id' => $variant])->assertUnprocessable();
    $runConsumers = function () {
        foreach (DB::table('event_consumptions')->where('status', 'PROCESSING')->orderByDesc('id')->pluck('id') as $receipt) {
            (new ConsumeEvent($receipt))->handle();
        }
    };
    $runConsumers();
    expect($public->allFiles())->toBeEmpty();
    $api('PATCH', "products/$product", ['status' => 'PUBLISHED'])->assertOk();
    $this->getJson('/api/v1/products/kopi-pin')->assertOk()->assertJsonPath('data.cover_url', null);
    $runConsumers();
    $key = "published/catalog/$product/$id";
    $public->assertExists($key);
    $api('PATCH', "variants/$variant", ['product_id' => (string) $product, 'weight_g' => 45])->assertOk();
    $runConsumers();
    $public->assertExists("published/catalog/$product/$productMedia");
    $this->getJson('/api/v1/products/kopi-pin')->assertOk()->assertJsonPath('data.cover_url', $public->url($key))
        ->assertJsonPath('data.media.0.sku', 'PIN-1')->assertJsonPath('data.media.0.alt', 'Pin merah')->assertJsonMissingPath('data.media.0.file_id');
    // Staff lists carry display names and the published thumbnail, so screens need not show raw IDs.
    $api('GET', "products/$product")->assertOk()->assertJsonPath('data.thumbnail_url', $public->url($key))
        ->assertJsonPath('data.variant_count', 1)->assertJsonPath('data.brand_name', null);
    $api('GET', "variants/$variant")->assertOk()->assertJsonPath('data.product_name', $this->item['name'])
        ->assertJsonPath('data.thumbnail_url', $public->url($key));
    $api('GET', "variants?product_id=$product")->assertOk()->assertJsonPath('data.0.thumbnail_url', $public->url($key));
    $api('GET', 'variants?q=kopi')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.sku', 'PIN-1');
    $api('GET', 'variants?q=tidak-ada')->assertOk()->assertJsonPath('meta.total', 0);
    $api('GET', "product-media/$id")->assertOk()->assertJsonPath('data.url', $public->url($key))->assertJsonPath('data.file_status', 'READY');
    $api('PATCH', "products/$product", ['status' => 'ARCHIVED'])->assertOk();
    $this->getJson('/api/v1/products/kopi-pin')->assertNotFound();
    $runConsumers();
    $public->assertMissing($key);
});

it('serves only published products in storefront search and sitemap', function () {
    $this->actor->assignRole('product_manager');
    $category = ($this->create)('categories', ['name' => 'Pins', 'slug' => 'pins', 'active' => true]);
    $published = ($this->create)('products', $this->item);
    ($this->create)('variants', ['product_id' => $published] + $this->variant);
    ($this->api)('PATCH', "products/$published", ['status' => 'PUBLISHED', 'category_ids' => [$category]])->assertOk();
    ($this->create)('products', ['slug' => 'draft-pin', 'name' => 'Draft Pin'] + $this->item);
    $this->getJson('/api/v1/search?q=pin&category=pins&method=RTS')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'kopi-pin');
    $this->getJson('/api/v1/search?q=draft')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/sitemap/products')->assertOk()->assertJsonPath('data', ['kopi-pin']);
});

it('shows the live preorder campaign price on the staff product list', function () {
    $this->actor->assignRole('product_manager');
    $api = $this->api;
    $product = ($this->create)('products', $this->item);
    $variant = ($this->create)('variants', ['product_id' => $product] + $this->variant);
    DB::table('product_variants')->where('id', $variant)->update(['rts_enabled' => false, 'rts_price_amount' => null]);
    $campaign = DB::table('preorder_campaigns')->insertGetId(['number' => 'PO-1', 'slug' => 'po-1', 'name' => 'PO', 'status' => 'OPEN',
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'ready_eta_from' => today(), 'ready_eta_to' => today(),
        'ship_eta_from' => today(), 'ship_eta_to' => today(), 'origin' => 'KR', 'transport_mode' => 'AIR',
        'payment_scheme' => 'FULL_OR_DEPOSIT', 'terms' => 'T']);
    DB::table('preorder_campaign_variants')->insert(['campaign_id' => $campaign, 'variant_id' => $variant, 'quota' => 5, 'max_qty' => 5,
        'unit_amount' => 21000, 'min_qty' => 1]);
    $row = $api('GET', 'products')->assertOk()->json('data.0');
    expect($row['price_from'])->toBeNull()->and($row['preorder_price_from'])->toBe(21000);
    DB::table('preorder_campaigns')->where('id', $campaign)->update(['status' => 'CANCELLED']);
    $api('GET', 'products')->assertOk()->assertJsonPath('data.0.preorder_price_from', null);
});
