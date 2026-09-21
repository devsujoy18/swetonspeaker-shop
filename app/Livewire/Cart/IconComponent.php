<?php

namespace App\Livewire\Cart;

use App\Services\StorefrontCart;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

class IconComponent extends Component
{
    public $cartCount = 0;

    public $cartItems;

    public $cartTotal;

    public $cartSubTotal;

    public function mount(): void
    {
        $this->refreshCart();
    }

    #[On('cart-preview-refresh')]
    public function refreshCart(): void
    {
        app(StorefrontCart::class)->removeUnavailableItems();
        $this->cartCount = Cart::getTotalQuantity();
        $this->cartItems = Cart::getContent();
        $this->cartTotal = Cart::getTotal();
        $this->cartSubTotal = Cart::getSubTotal();
    }

    public function render(): View
    {
        $this->refreshCart();

        return view('livewire.cart.icon-component');
    }
}
