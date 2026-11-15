<?php

namespace App\Services;

use App\Models\Product;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StorefrontCart
{
    public function unavailableItems(): Collection
    {
        $items = Cart::getContent();
        $purchasableIds = Product::purchasable()
            ->whereIn('id', $items->map(fn ($item): int => $this->productId($item)))
            ->pluck('id')->all();

        return $items->reject(fn ($item): bool => in_array($this->productId($item), $purchasableIds, true));
    }

    public function removeUnavailableItems(): void
    {
        foreach ($this->unavailableItems() as $item) {
            Cart::remove($item->id);
        }
    }

    public function ensurePurchasable(): void
    {
        if (Cart::isEmpty() || $this->unavailableItems()->isNotEmpty()) {
            throw ValidationException::withMessages([
                'cart' => 'Your cart contains unavailable products or is empty. Please review your cart before checkout.',
            ])->redirectTo(route('cart'));
        }
    }

    /**
     * @return Collection<int, array{product_id: int, price_attribute_id: int|null, shop_description: string|null, product_name: string, quantity: int, price: float, total: float}>
     */
    public function currentItems(): Collection
    {
        $this->ensurePurchasable();

        return Cart::getContent()->sortBy('id')->values()->map(function ($item): array {
            $product = Product::purchasable()->with('priceAttributes')->find($this->productId($item));
            $quantity = filter_var($item->quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $attributeId = $item->attributes->price_attribute_id ?? null;

            if (! $product || $quantity === false || ($attributeId !== null && filter_var($attributeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                throw $this->unavailableItemException();
            }

            try {
                $price = $product->resolvePurchasablePrice($attributeId !== null ? (int) $attributeId : null);
            } catch (\RuntimeException) {
                throw $this->unavailableItemException();
            }

            if (round((float) $item->price, 2) !== round($price['price'], 2)) {
                Cart::update($item->id, ['price' => $price['price']]);

                throw ValidationException::withMessages([
                    'cart' => 'A price in your cart has changed. Please review the updated total before checkout.',
                ])->redirectTo(route('cart'));
            }

            return [
                'product_id' => $product->id,
                'price_attribute_id' => $price['price_attribute_id'],
                'shop_description' => $product->shop_description,
                'product_name' => $product->name.($price['attribute_name'] ? ' ('.$price['attribute_name'].')' : ''),
                'quantity' => $quantity,
                'price' => $price['price'],
                'total' => round($price['price'] * $quantity, 2),
            ];
        });
    }

    private function unavailableItemException(): ValidationException
    {
        return ValidationException::withMessages([
            'cart' => 'An item in your cart is no longer available for purchase. Please review your cart.',
        ])->redirectTo(route('cart'));
    }

    private function productId(mixed $item): int
    {
        return (int) ($item->attributes->product_id ?? Str::before((string) $item->id, '-'));
    }
}
