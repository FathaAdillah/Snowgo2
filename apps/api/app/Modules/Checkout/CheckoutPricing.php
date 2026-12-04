<?php

namespace App\Modules\Checkout;

use App\Modules\Cart\CustomerCart;
use App\Modules\Customers\Addresses\AddressSnapshot;
use App\Modules\Shipping\CheckoutDestination;
use App\Modules\Shipping\DomesticQuotes;
use App\Modules\Shipping\KomerceFreight;
use App\Support\Http\ApiProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class CheckoutPricing
{
    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function preview(int $owner, array $data): array
    {
        CheckoutDestination::prepare($owner, $data['address_id']);

        return KomerceFreight::withLookup(fn (bool $lookup) => DB::transaction(fn () => $this->createPreview($owner, $data, $lookup)));
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function createPreview(int $owner, array $data, bool $lookup): array
    {
        $carts = app(CustomerCart::class);
        $carts->lockOwner($owner);
        $cart = $carts->checkoutCart($owner, (int) $data['cart_version']);
        $plan = $this->calculate($cart, $data, false, $lookup);
        $groups = [];
        foreach ($plan['groups'] as $group) {
            $groups[] = array_filter(Arr::only($group, ['method', 'campaign_slug', 'subtotal_amount', 'discount_amount', 'tax_amount',
                'shipping_amount', 'total_amount', 'due_now_amount']), fn ($v) => $v !== null);
        }
        $result = ['cart_version' => $cart->version, 'expires_at' => $plan['expires']->toIso8601String(),
            'shipping_quotes' => $plan['options'], 'groups' => $groups];
        if (isset($data['shipping_quote_id'])) {
            $token = bin2hex(random_bytes(32));
            DB::table('checkout_previews')->insert(['user_id' => $owner, 'cart_id' => $cart->id, 'cart_version' => $cart->version,
                'quote_hash' => $token, 'pricing_hash' => $plan['hash'], 'expires_at' => $plan['expires']]);
            $result['quote_hash'] = $token;
        }

        return $result;
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function calculate(object $cart, array $data, bool $submit, bool $lookup = false): array
    {
        $address = app(AddressSnapshot::class)->capture($cart->user_id, $data['address_id']);
        $receiver = Cache::get(CheckoutDestination::key($address));
        if ($receiver) {
            $address['region_snapshot']['komerce_destination_id'] = $receiver;
        }
        $groups = app(GroupPricing::class)->groups($cart, $submit);
        $selection = $data['shipping_quote_id'] ?? null;
        $expires = CarbonImmutable::now()->startOfSecond()->addMinutes(15);
        if ($submit && ! $selection) {
            throw new ApiProblem(409, 'QUOTE_CHANGED', 'Pilih layanan pengiriman sebelum konfirmasi.');
        }
        $options = app(DomesticQuotes::class)->resolve(
            $cart, $address, array_sum(array_column($groups, 'weight')), $selection, $expires, $lookup,
            array_sum(array_column($groups, 'subtotal_amount')),
        );
        if ($selection !== null) {
            $rate = $options[0];
            $expires = CarbonImmutable::parse($rate['expires_at']);
            // Split a single cart tariff across orders, assigning any spare rupiah to the first units.
            $units = (int) $cart->items->sum('qty');
            $remainder = $rate['amount'] % $units;
            foreach ($groups as &$group) {
                $qty = array_sum(array_column($group['lines'], 'qty'));
                $extra = min($remainder, $qty);
                $remainder -= $extra;
                $shipping = intdiv($rate['amount'], $units) * $qty + $extra;
                $group['checkout_freight'] = true;
                $group['shipping_amount'] = $shipping;
                $group['total_amount'] = GroupPricing::bounded($group['total_amount'] + $shipping);
                $group['due_now_amount'] = GroupPricing::bounded($group['due_now_amount'] + $shipping);
            }
            unset($group);
        }
        $hash = hash('sha256', json_encode([$cart->user_id, $cart->id, $cart->version, $address, $groups, $selection], JSON_THROW_ON_ERROR));

        return compact('address', 'groups', 'options', 'hash', 'expires');
    }
}
