<?php

namespace App\Livewire\Products;

use App\Models\Product;
use Livewire\Attributes\Computed;
use Livewire\Component;

class RelatedProductComponent extends Component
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

        // Find the current product to get its category ID
        $this->product = Product::storefrontVisible()->with('category')->where('slug', $this->productSlug)->firstOrFail();
    }

    #[Computed]
    public function relatedProducts()
    {
        if ($this->product) {
            return Product::storefrontVisible()->with('productimages')
                ->where('category_id', $this->product->category_id)
                ->where('id', '!=', $this->product->id)
                ->inRandomOrder() // Optional: Show a random selection of related products
                ->take(10) // Limit to a manageable number of related products
                ->get();
        }

        return collect();
    }

    public function hydrate(): void
    {
        abort_unless(Product::storefrontVisible()->whereKey($this->product->id)->exists(), 404);
    }

    public function render()
    {
        return view('livewire.products.related-product-component', [
            'relatedProducts' => $this->relatedProducts,
        ]);
    }
}
