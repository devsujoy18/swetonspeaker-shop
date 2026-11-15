<?php

use App\Livewire\Cart\CheckoutComponent;
use App\Livewire\Cart\DetailsComponent;
use App\Livewire\Cart\IconComponent;
use App\Livewire\Category\CategoryProductsComponent;
use App\Livewire\Category\HomeComponent;
use App\Livewire\Category\ProductFiltersComponent;
use App\Livewire\Category\TypeProductComponent;
use App\Livewire\Products\ManageComponent;
use App\Livewire\Products\PublicDetailsComponent;
use App\Livewire\Products\PublicOtherDetailsComponent;
use App\Livewire\Products\PublicReviewsComponent;
use App\Livewire\Products\RelatedProductComponent;
use App\Livewire\Search\Autocomplete;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductPriceAttribute;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\CategoryService;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    Cache::flush();
    Cart::clear();
    Mail::fake();
    SiteSetting::getSettings()->update(['cart_enabled' => true]);
});

afterEach(function (): void {
    Cart::clear();
    Cache::flush();
});

function visibilityFixture(float $basePrice, array $attributePrices = []): array
{
    $category = Category::unguarded(function () {
        return Category::create([
            'name' => 'Pricing Category '.Str::uuid(),
            'slug' => Str::uuid()->toString(),
            'type_id' => 1,
            'image' => null,
            'order_no' => 0,
            'status' => 0,
            'show_on_home' => 0,
            'shop_status' => 0,
            'shop_order_no' => 0,
            'shop_show_on_home' => 0,
        ]);
    });

    $product = Product::unguarded(function () use ($basePrice, $category) {
        return Product::create([
            'name' => 'Pricing Product '.Str::uuid(),
            'slug' => Str::uuid()->toString(),
            'category_id' => $category->id,
            'description' => null,
            'order_no' => 0,
            'show_on_home' => 0,
            'is_sealable' => 1,
            'buy_link' => null,
            'drawing' => null,
            'datasheet' => null,
            'status' => 0,
            'mrp' => $basePrice + 100,
            'price' => $basePrice,
            'shop_status' => 0,
            'shop_order_no' => 0,
            'shop_description' => null,
        ]);
    });

    foreach ($attributePrices as $index => $attributePrice) {
        ProductPriceAttribute::create([
            'product_id' => $product->id,
            'name' => 'Option '.($index + 1),
            'mrp' => $attributePrice + 100,
            'price' => $attributePrice,
        ]);
    }

    return [
        $product->fresh()->load('priceAttributes'),
        $category,
    ];
}

function visibilityParameters(Product $product, Category $category): array
{
    return ['type' => 'pro-loudspeaker', 'categorySlug' => $category->slug, 'productSlug' => $product->slug];
}

function visibilityCartItem(Product $product, bool $legacy = false): void
{
    Cart::add([
        'id' => $product->id.'-99', 'name' => $product->name, 'price' => 1000, 'quantity' => 1,
        'attributes' => $legacy ? [] : ['product_id' => $product->id, 'price_attribute_id' => null],
    ]);
}

function visibilityCheckoutData(): array
{
    return [
        'billing_name' => 'Test Customer', 'billing_email' => 'visibility@example.com',
        'billing_phone' => '9876543210', 'billing_zip' => '700001',
        'billing_locality' => 'House One', 'billing_street' => 'Main Street',
        'billing_city' => 'Kolkata', 'billing_state' => 'West Bengal', 'billing_landmark' => 'Station',
        'shipping_same_as_billing' => '1', 'paymentMethod' => 'cod', 'termsCheckbox' => '1',
    ];
}

test('admin status selection wins over stale bound state and invalidates warmed caches in both directions', function (): void {
    [$product, $category] = visibilityFixture(1000);
    $category->show_on_home = 1;
    $category->save();
    $admin = User::factory()->create(['user_type' => 'admin']);
    $this->actingAs($admin);
    $service = app(CategoryService::class);
    $component = Livewire::test(ManageComponent::class)->set('search', $product->name);

    foreach ([1, 0] as $status) {
        $service->getSellableCategoriesGroupedByType();
        $service->getSellableCategoriesforhome();
        $service->getCategoryWithProducts($category->slug);
        $component->call('editField', $product->id, 'shop_status', (string) (1 - $status))
            ->call('saveField', $product->id, (string) $status)->assertHasNoErrors()->assertSee($product->name);
        expect((int) $product->refresh()->shop_status)->toBe($status)
            ->and(Cache::has('sellable_categories_for_home'))->toBeFalse()
            ->and(Cache::has('category_with_products_'.$category->slug))->toBeFalse();
        $navigation = $service->getSellableCategoriesGroupedByType()['pro']->flatMap->products;
        expect($navigation->contains('id', $product->id))->toBe($status === 0)
            ->and($service->getSellableCategoriesforhome()['pro']->contains('id', $category->id))->toBe($status === 0);
    }
    $component->call('editField', $product->id, 'shop_status', '0')
        ->call('saveField', $product->id, '2')->assertHasErrors(['editedValue']);
    expect((int) $product->refresh()->shop_status)->toBe(0);
});

test('storefront pages and search respect active inactive active transitions', function (): void {
    [$product, $category] = visibilityFixture(1000);
    $parameters = visibilityParameters($product, $category);
    $categoryList = Livewire::test(CategoryProductsComponent::class, $parameters);
    $typeList = Livewire::test(TypeProductComponent::class, ['type' => 'pro-loudspeaker']);
    $search = Livewire::test(Autocomplete::class)->set('query', substr($product->name, -16));
    foreach ([0, 1, 0] as $status) {
        $product->shop_status = $status;
        $product->save();
        foreach ([$categoryList, $typeList, $search] as $component) {
            $component->call('$refresh');
            if ($status === 0) {
                $component->assertSee($product->name);
            } else {
                $component->assertDontSee($product->name);
            }
        }
        $response = $this->get(route('product.details', $parameters));
        if ($status === 0) {
            $response->assertOk()->assertSee($product->name);
        } else {
            $response->assertNotFound();
        }
    }
});

test('all product detail components reject inactive products including hydrated requests', function (string $component): void {
    [$product, $category] = visibilityFixture(1000);
    $parameters = visibilityParameters($product, $category);
    $livewire = Livewire::test($component, $parameters)->assertOk();
    $product->shop_status = 1;
    $product->save();
    $livewire->call('$refresh')->assertNotFound();
    expect(fn () => Livewire::test($component, $parameters))->toThrow(ModelNotFoundException::class);
})->with([PublicDetailsComponent::class, PublicOtherDetailsComponent::class, PublicReviewsComponent::class, RelatedProductComponent::class]);

test('related products exclude inactive siblings and restore them after activation', function (): void {
    [$product, $category] = visibilityFixture(1000);
    [$sibling] = visibilityFixture(1200);
    $sibling->category_id = $category->id;
    $sibling->shop_status = 1;
    $sibling->save();
    $component = Livewire::test(RelatedProductComponent::class, visibilityParameters($product, $category))
        ->assertDontSee($sibling->name);
    $sibling->shop_status = 0;
    $sibling->save();
    $component->call('$refresh')->assertSee($sibling->name);
});

test('listing actions cannot add inactive products by id or through an already open attribute modal', function (string $component): void {
    [$product, $category] = visibilityFixture(1000, [1200]);
    $livewire = Livewire::test($component, visibilityParameters($product, $category))
        ->call('openAttributeModal', $product->id, 'add-to-cart')
        ->set('selectedAttributeId', $product->priceAttributes->first()->id);
    $product->shop_status = 1;
    $product->save();
    $livewire->call('confirmAction');
    expect(Cart::isEmpty())->toBeTrue();
    foreach (['addTocart', 'buyNow', 'openAttributeModal'] as $action) {
        Livewire::test($component, visibilityParameters($product, $category))->call($action, $product->id, null);
        expect(Cart::isEmpty())->toBeTrue();
    }
})->with(['category' => [CategoryProductsComponent::class], 'type' => [TypeProductComponent::class]]);

test('stale product details cannot add a newly inactive product', function (): void {
    [$product, $category] = visibilityFixture(1000);
    $component = Livewire::test(PublicDetailsComponent::class, visibilityParameters($product, $category));
    $product->shop_status = 1;
    $product->save();
    $component->call('addToCart')->assertNotFound();
    expect(Cart::isEmpty())->toBeTrue();
});

test('cart views remove inactive items from both session and rendered state', function (string $component, bool $legacy): void {
    [$product] = visibilityFixture(1000);
    visibilityCartItem($product, $legacy);
    $livewire = Livewire::test($component)->assertSee($product->name);
    $product->shop_status = 1;
    $product->save();
    $livewire->call('$refresh')->assertDontSee($product->name);
    expect(Cart::isEmpty())->toBeTrue();
})->with(['cart' => [DetailsComponent::class], 'preview' => [IconComponent::class], 'checkout summary' => [CheckoutComponent::class]])->with([true, false]);

test('checkout rejects stale inactive carts before creating users or orders', function (string $paymentMethod): void {
    [$product] = visibilityFixture(1000);
    visibilityCartItem($product);
    $product->shop_status = 1;
    $product->save();
    $orders = Order::count();
    $users = User::count();
    $this->postJson(route('checkout.place'), array_replace(visibilityCheckoutData(), ['paymentMethod' => $paymentMethod]))
        ->assertUnprocessable()->assertJsonValidationErrors('cart');
    expect(Order::count())->toBe($orders)->and(User::count())->toBe($users);
    $this->getJson(route('guest.checkout'))->assertUnprocessable()->assertJsonValidationErrors('cart');
    $this->actingAs(User::factory()->create())->getJson(route('checkout'))->assertUnprocessable()->assertJsonValidationErrors('cart');
})->with(['cod', 'razorpay']);

test('reactivated products can be purchased and historical references survive deactivation', function (): void {
    [$product, $category] = visibilityFixture(1000);
    $user = User::factory()->create(['user_type' => 'admin']);
    $this->actingAs($user);
    $product->shop_status = 1;
    $product->save();
    $product->shop_status = 0;
    $product->save();
    Livewire::test(PublicDetailsComponent::class, visibilityParameters($product, $category))->call('addToCart');
    expect(Cart::getContent()->first()->attributes->product_id)->toBe($product->id);
    $this->withSession(['checkout_postcode' => '700001'])->post(route('checkout.place'), visibilityCheckoutData())->assertRedirect();
    $order = Order::where('user_id', $user->id)->latest('id')->firstOrFail();
    $item = $order->orderitems()->firstOrFail();
    $original = $item->getAttributes();
    $product->shop_status = 1;
    $product->save();
    expect($item->fresh()->getAttributes())->toBe($original)
        ->and($item->fresh()->product->id)->toBe($product->id);
    $this->get(route('orders.show', $order->order_number))->assertOk()->assertSee($product->name);
    Livewire::test(ManageComponent::class)->set('search', $product->name)->assertSee($product->name);
    $this->get(route('products.manage'))->assertOk();
    $this->get(route('razorpay.payment.page', $order->token))->assertNotFound();
});

test('homepage categories and navigation refresh after a warmed status change', function (): void {
    [$product, $category] = visibilityFixture(1000);
    $category->show_on_home = 1;
    $category->save();
    $component = Livewire::test(HomeComponent::class)->assertSee($category->name);
    $this->get(route('home'))->assertOk()->assertSee($product->name);
    $product->shop_status = 1;
    $product->save();
    $component->call('$refresh')->assertDontSee($category->name);
    $this->get(route('home'))->assertOk()->assertDontSee($product->name);
    $product->shop_status = 0;
    $product->save();
    $component->call('$refresh')->assertSee($category->name);
    $this->get(route('home'))->assertOk()->assertSee($product->name);
});

test('ohm options exclude inactive products after hydration', function (string $component): void {
    [$product, $category] = visibilityFixture(1000);
    $name = 'Visibility Ohm '.Str::uuid();
    $product->combinations()->create(['name' => $name]);
    $livewire = Livewire::test($component, visibilityParameters($product, $category))->assertSee($name);
    $product->shop_status = 1;
    $product->save();
    $livewire->call('$refresh')->assertDontSee($name);
    $product->shop_status = 0;
    $product->save();
    $livewire->call('$refresh')->assertSee($name);
})->with(['category' => [CategoryProductsComponent::class], 'type' => [TypeProductComponent::class]]);

test('standalone filter retrieval excludes inactive combinations', function (): void {
    [$product, $category] = visibilityFixture(1000);
    $product->combinations()->create(['name' => '8 Ohm']);
    $livewire = Livewire::test(ProductFiltersComponent::class, ['categorySlug' => $category->slug]);
    expect($livewire->get('availableOhms'))->toHaveCount(1);
    $product->shop_status = 1;
    $product->save();
    $livewire->call('$refresh')->assertSet('availableOhms', []);
});

test('stale checkout redirects to cart with a visible message instead of looping', function (): void {
    [$product] = visibilityFixture(1000);
    visibilityCartItem($product);
    $product->shop_status = 1;
    $product->save();
    $this->from(route('guest.checkout'))->post(route('checkout.place'), visibilityCheckoutData())
        ->assertRedirect(route('cart'))->assertSessionHasErrors('cart');
    $this->get(route('cart'))->assertOk()->assertSee('Please review your cart before checkout.')->assertDontSee($product->name);
});

test('non sellable product remains visible but cannot be added by direct Livewire actions', function (string $component): void {
    [$product, $category] = visibilityFixture(1000, [1200]);
    $product->is_sealable = 0;
    $product->save();

    expect(Product::storefrontVisible()->whereKey($product->id)->exists())->toBeTrue()
        ->and(Product::purchasable()->whereKey($product->id)->exists())->toBeFalse();

    if ($component === PublicDetailsComponent::class) {
        Livewire::test($component, visibilityParameters($product, $category))
            ->assertSee('disabled')
            ->call('addToCart')
            ->assertDispatched('alert', function (string $event, array $params): bool {
                return str_contains($params['message'], 'no longer available');
            });
    } else {
        foreach (['openAttributeModal', 'addTocart', 'buyNow'] as $action) {
            Livewire::test($component, visibilityParameters($product, $category))
                ->call($action, $product->id, $product->priceAttributes->first()->id);
        }
    }

    expect(Cart::isEmpty())->toBeTrue();
})->with([PublicDetailsComponent::class, CategoryProductsComponent::class, TypeProductComponent::class]);

test('stale non sellable carts are removed and rejected before order creation', function (): void {
    [$product] = visibilityFixture(1000);
    visibilityCartItem($product);
    $product->is_sealable = 0;
    $product->save();

    $this->postJson(route('checkout.place'), visibilityCheckoutData())
        ->assertUnprocessable()->assertJsonValidationErrors('cart');
    expect(Cart::isEmpty())->toBeFalse();

    Livewire::test(DetailsComponent::class)->assertDontSee($product->name);
    expect(Cart::isEmpty())->toBeTrue();
});

test('checkout rejects invalid price options and quantities', function (string $case): void {
    [$product] = visibilityFixture(1000, [1200]);
    Cart::add([
        'id' => $product->id.'-'.($case === 'option' ? 999999 : $product->priceAttributes->first()->id),
        'name' => $product->name,
        'price' => 1200,
        'quantity' => 1,
        'attributes' => [
            'product_id' => $product->id,
            'price_attribute_id' => $case === 'option' ? 999999 : $product->priceAttributes->first()->id,
        ],
    ]);

    if ($case === 'quantity') {
        Cart::getContent()->first()->put('quantity', 0);
    }

    $orders = Order::count();
    $this->postJson(route('checkout.place'), visibilityCheckoutData())
        ->assertUnprocessable()->assertJsonValidationErrors('cart');
    expect(Order::count())->toBe($orders);
})->with(['option', 'quantity']);

test('checkout uses the current database price instead of a stale cart price', function (): void {
    [$product] = visibilityFixture(1000);
    visibilityCartItem($product);
    $product->price = 1450;
    $product->save();

    $this->postJson(route('checkout.place'), visibilityCheckoutData())
        ->assertUnprocessable()->assertJsonValidationErrors('cart');
    expect((float) Cart::getContent()->first()->price)->toBe(1450.0);

    $this->withSession(['checkout_postcode' => '700001'])
        ->post(route('checkout.place'), visibilityCheckoutData())
        ->assertRedirect();

    $order = Order::latest('id')->firstOrFail();
    expect((float) $order->total)->toBe(1450.0)
        ->and((float) $order->orderitems()->firstOrFail()->price)->toBe(1450.0);
});

test('cart checkout action rechecks availability and retains other active items', function (): void {
    [$product] = visibilityFixture(1000);
    [$other] = visibilityFixture(1200);
    visibilityCartItem($product);
    visibilityCartItem($other);
    $livewire = Livewire::test(DetailsComponent::class);
    $product->shop_status = 1;
    $product->save();
    $livewire->call('proceedToCheckout')->assertHasErrors('cart')->assertDontSee($product->name)->assertSee($other->name);
    expect(Cart::getContent())->toHaveCount(1);
});
