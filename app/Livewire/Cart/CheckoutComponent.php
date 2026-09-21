<?php

namespace App\Livewire\Cart;

use App\Services\StorefrontCart;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Livewire\Component;

class CheckoutComponent extends Component
{
    public $cartItems;

    public $subtotal = 0;

    public $total = 0;

    public function mount()
    {
        $this->cartItems = Cart::getContent()->sortBy('id');
        $this->subtotal = Cart::getSubTotal();
        $this->total = Cart::getTotal();
    }

    public function render()
    {
        app(StorefrontCart::class)->removeUnavailableItems();
        $this->mount();

        return view('livewire.cart.checkout-component');
    }
}
