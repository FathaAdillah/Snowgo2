<?php

namespace App\Modules\Catalog;

use App\Modules\Inventory\StockAvailability;
use App\Modules\Preorders\CampaignOffers;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ProductDirectory
{
    public static function published(): Builder
    {
        return DB::table('products')->where('products.status', 'PUBLISHED')->whereNull('products.deleted_at');
    }

    public static function identity(string $slug): Builder
    {
        return DB::table('products')->select('id')->where('slug', $slug);
    }

    public static function publicMedia(): Builder
    {
        return DB::table('product_media as m')->join('stored_files as f', 'f.id', '=', 'm.file_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'm.variant_id')
            ->whereIn('m.product_id', self::published()->select('products.id'))->where('m.active', true)->where('f.status', 'READY')->whereNotNull('m.published_key')
            ->where(fn ($q) => $q->whereNull('m.variant_id')->orWhere('v.active', true))->whereNull('v.deleted_at')
            ->orderBy('m.product_id')->orderBy('m.position')->orderBy('m.id');
    }

    public static function variants(): Builder
    {
        return DB::table('product_variants')->where('active', true)->whereNull('deleted_at');
    }

    public static function activeTaxClasses(): Builder
    {
        return DB::table('tax_classes')->where('active', true);
    }

    public static function offerableVariants(): Builder
    {
        $products = self::published()->where(fn ($q) => $q->whereNull('tax_class_id')
            ->orWhereIn('tax_class_id', self::activeTaxClasses()->select('id')));

        return self::variants()->whereIn('product_id', $products->select('products.id'));
    }

    public static function storefrontVariants(): Builder
    {
        return self::offerableVariants()->where(fn (Builder $query) => $query->where('rts_enabled', true)
            ->orWhereIn('product_variants.id', CampaignOffers::open()->select('product_variants.id')));
    }

    public static function storefrontProducts(): Builder
    {
        return self::published()->whereIn('products.id', self::storefrontVariants()->select('product_id'));
    }

    /**
     * @param  Collection<int,\stdClass>  $products
     * @return list<array<string,mixed>>
     */
    public static function cards(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }
        $ids = $products->pluck('id')->all();
        $categories = DB::table('product_categories as pc')->join('categories as c', 'c.id', '=', 'pc.category_id')
            ->where('c.active', true)->whereIntegerInRaw('pc.product_id', $ids)->orderBy('c.slug')
            ->get(['pc.product_id', 'c.slug'])->groupBy('product_id');
        $brands = DB::table('brands')->where('active', true)->whereIntegerInRaw('id', $products->pluck('brand_id')->filter()->all())->pluck('slug', 'id');
        $covers = self::storefrontMedia()->whereIntegerInRaw('m.product_id', $ids)->selectRaw('DISTINCT ON (m.product_id) m.product_id,m.published_key')
            ->get()->keyBy('product_id');
        $prices = self::offerableVariants()->whereIntegerInRaw('product_id', $ids)->where('rts_enabled', true)
            ->leftJoinSub(StockAvailability::readyToShip(), 'stock', 'stock.variant_id', '=', 'product_variants.id')
            ->selectRaw('product_id, COALESCE(min(rts_price_amount) FILTER (WHERE stock.variant_id IS NOT NULL),min(rts_price_amount)) AS price,
                bool_or(stock.variant_id IS NOT NULL) AS available')->groupBy('product_id')->get()->keyBy('product_id');

        $po = DB::query()->fromSub(CampaignOffers::open()->addSelect('product_variants.product_id', 'c.ends_at', 'c.origin')->whereIntegerInRaw('product_variants.product_id', $ids), 'po')
            ->selectRaw('product_id,campaign_slug,ends_at,origin,coalesce(min(unit_amount) FILTER (WHERE max_qty>=min_qty),min(unit_amount)) AS price,bool_or(max_qty>=min_qty) AS available')
            ->groupBy('product_id', 'campaign_slug', 'ends_at', 'origin')->orderBy('ends_at')->orderBy('campaign_slug')->get()->groupBy('product_id');
        $cards = [];
        foreach ($products as $p) {
            $offers = isset($prices[$p->id]) ? [['method' => 'RTS', 'from_amount' => $prices[$p->id]->price, 'available' => $prices[$p->id]->available]] : [];
            foreach ($po[$p->id] ?? [] as $offer) {
                $offers[] = ['method' => 'PO', 'campaign_slug' => $offer->campaign_slug, 'ends_at' => Carbon::parse($offer->ends_at)->toISOString(), 'origin' => $offer->origin,
                    'from_amount' => $offer->price, 'available' => $offer->available];
            }
            $cards[] = ['slug' => $p->slug, 'name' => $p->name, 'brand_slug' => $brands[$p->brand_id] ?? null,
                'category_slugs' => isset($categories[$p->id]) ? $categories[$p->id]->pluck('slug')->all() : [],
                'cover_url' => isset($covers[$p->id]) ? Storage::disk('catalog')->url($covers[$p->id]->published_key) : null,
                'offers' => $offers,
            ];
        }

        return $cards;
    }

    /** @return array<string,mixed> */
    public static function detail(string $slug): array
    {
        $p = self::storefrontProducts()->where('slug', $slug)->first(['id', 'name', 'slug', 'brand_id', 'description', 'seo_title', 'seo_description']) ?? abort(404);
        $variants = self::storefrontVariants()->where('product_id', $p->id)->orderBy('id')
            ->leftJoinSub(StockAvailability::readyToShip(), 'stock', 'stock.variant_id', '=', 'product_variants.id')
            ->select('product_variants.*')->selectRaw('stock.variant_id IS NOT NULL AS available, coalesce(stock.available, 0) as available_qty')->get();
        $options = DB::table('variant_attribute_values as o')->join('attribute_values as av', 'av.id', '=', 'o.value_id')
            ->whereIntegerInRaw('o.variant_id', $variants->pluck('id')->all())->orderBy('o.attribute_id')->get(['o.variant_id', 'av.code', 'av.label'])->groupBy('variant_id');
        $media = self::storefrontMedia()->where('m.product_id', $p->id)->get(['m.published_key', 'm.alt', 'm.position', 'v.sku']);

        $card = self::cards(collect([$p]))[0];
        $po = CampaignOffers::open()->addSelect('cv.deposit_unit_amount', 'c.starts_at', 'c.ends_at', 'c.transport_mode', 'c.transport_estimate', 'c.import_estimate', 'c.terms', 'c.ready_eta_from', 'c.ready_eta_to')
            ->selectRaw('cv.quota-cv.reserved_qty-cv.confirmed_qty as available_qty')
            ->where('product_variants.product_id', $p->id)->orderBy('c.ends_at')->get()->groupBy('variant_id');

        return $card + ['description' => $p->description, 'seo_title' => $p->seo_title, 'seo_description' => $p->seo_description,
            'media' => $media->map(fn ($m) => ['url' => Storage::disk('catalog')->url($m->published_key), 'alt' => $m->alt, 'position' => $m->position, 'sku' => $m->sku])->all(),
            'variants' => $variants->map(fn ($v) => ['sku' => $v->sku, 'name' => $v->name, 'weight_g' => $v->weight_g,
                'options' => ($options[$v->id] ?? collect())->map(fn ($o) => ['code' => $o->code, 'label' => $o->label])->all(),
                'offers' => [...($v->rts_enabled && $card['offers'] ? [['method' => 'RTS', 'unit_amount' => $v->rts_price_amount, 'available' => $v->available, 'available_qty' => $v->available_qty]] : []),
                    ...($po[$v->id] ?? collect())->map(fn ($o) => ['method' => 'PO', 'campaign_slug' => $o->campaign_slug, 'unit_amount' => $o->unit_amount, 'available' => $o->max_qty >= $o->min_qty,
                        'available_qty' => $o->available_qty, 'min_qty' => $o->min_qty, 'max_qty' => $o->max_qty, 'full_allowed' => $o->full_allowed, 'deposit_allowed' => $o->deposit_allowed, 'deposit_unit_amount' => $o->deposit_unit_amount,
                        'starts_at' => Carbon::parse($o->starts_at)->toISOString(), 'ends_at' => Carbon::parse($o->ends_at)->toISOString(), 'transport_mode' => $o->transport_mode, 'transport_estimate' => $o->transport_estimate, 'import_estimate' => $o->import_estimate, 'terms' => $o->terms, 'ready_eta_from' => $o->ready_eta_from, 'ready_eta_to' => $o->ready_eta_to])->all()],
            ])->all()];
    }

    private static function storefrontMedia(): Builder
    {
        return self::publicMedia()->where(fn (Builder $query) => $query->whereNull('m.variant_id')
            ->orWhereIn('m.variant_id', self::storefrontVariants()->select('product_variants.id')));
    }
}
