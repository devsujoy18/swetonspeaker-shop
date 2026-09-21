<?php

namespace App\Livewire\Products;

use App\Models\Product;
use Livewire\Component;

class PublicOtherDetailsComponent extends Component
{
    public $type;

    public $categorySlug;

    public $productSlug;

    public $product;

    public function mount($type, $categorySlug, $productSlug)
    {
        $this->type = $type;
        $this->categorySlug = $categorySlug;
        $this->productSlug = $productSlug;
        $this->loadProductdetails();
    }

    public function loadProductdetails()
    {
        $this->product = Product::storefrontVisible()->with([
            'category',
            'productimages' => function ($query) {
                $query->where('status', 0)
                    ->orderBy('order_no');
            },
            'combinations.productkeyfeatures' => function ($query) {
                $query->where('status', 0)
                    ->orderBy('order_no');
            },
            'combinations.productmountinginfos' => function ($query) {
                $query->where('status', 0)
                    ->orderBy('order_no');
            },
            'combinations.productspecifications' => function ($query) {
                $query->where('status', 0)
                    ->orderBy('order_no');
            },
            'combinations.producttsparameters' => function ($query) {
                $query->where('status', 0)
                    ->orderBy('order_no');
            },
            'combinations.productreconkits' => function ($query) {
                $query->where('status', 0)
                    ->orderBy('order_no');
            },
        ])->where('slug', $this->productSlug)->firstOrFail();
    }

    public function hydrate(): void
    {
        abort_unless(Product::storefrontVisible()->whereKey($this->product->id)->exists(), 404);
    }

    public function render()
    {
        return view('livewire.products.public-other-details-component');
    }
}
