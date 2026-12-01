<?php

namespace App\Modules\Promotions;

use InvalidArgumentException;

final readonly class PromotionScope
{
    /**
     * @param  array<int,true>  $products
     * @param  array<int,true>  $categories
     * @param  array<int,true>  $customers
     */
    private function __construct(private array $products, private array $categories, private array $customers) {}

    /** SQL NULL means unrestricted; an unrecognized stored rule must never become a global offer. */
    public static function fromRule(mixed $rule): self
    {
        if ($rule === null) {
            return new self([], [], []);
        }
        if (! is_array($rule) || ($rule['version'] ?? null) !== 1 ||
            array_diff(array_keys($rule), ['version', 'product_ids', 'category_ids', 'customer_ids']) || count($rule) < 2) {
            throw new InvalidArgumentException('Invalid promotion scope.');
        }
        $sets = [];
        foreach (['product_ids', 'category_ids', 'customer_ids'] as $key) {
            $set = [];
            if (array_key_exists($key, $rule)) {
                $ids = $rule[$key];
                if (! is_array($ids) || ! array_is_list($ids) || ! $ids || count($ids) > 100) {
                    throw new InvalidArgumentException('Invalid promotion targets.');
                }
                foreach ($ids as $id) {
                    if (! is_int($id) || $id < 1 || isset($set[$id])) {
                        throw new InvalidArgumentException('Invalid promotion target ID.');
                    }
                    $set[$id] = true;
                }
            }
            $sets[] = $set;
        }

        return new self(...$sets);
    }

    /** @param list<int> $categoryIds Active categories from the catalog, not client input. */
    public function matches(int $customerId, int $productId, array $categoryIds): bool
    {
        if ($this->customers && ! isset($this->customers[$customerId])) {
            return false;
        }
        if (isset($this->products[$productId]) || (! $this->products && ! $this->categories)) {
            return true;
        }
        foreach ($categoryIds as $id) {
            if (isset($this->categories[$id])) {
                return true;
            }
        }

        return false;
    }
}
