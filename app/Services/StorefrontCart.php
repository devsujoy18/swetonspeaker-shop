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
        $visibleIds = Product::storefrontVisible()
            ->whereIn('id', $items->map(fn ($item): int => $this->productId($item)))
            ->pluck('id')->all();

        return $items->reject(fn ($item): bool => in_array($this->productId($item), $visibleIds, true));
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

    private function productId(mixed $item): int
    {
        return (int) ($item->attributes->product_id ?? Str::before((string) $item->id, '-'));
    }
}
