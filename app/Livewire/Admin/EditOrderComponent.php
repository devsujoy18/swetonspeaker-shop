<?php

namespace App\Livewire\Admin;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use Darryldecode\Cart\Cart as CartInstance;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EditOrderComponent extends Component
{
    public Order $order;

    public string $cartSession;

    public array $cartItems = [];

    public array $quantities = [];

    public float $subtotal = 0;

    public float $total = 0;

    public string $search = '';

    public string $categoryId = '';

    public $categories;

    public array $selectedAttributes = [];

    public array $addErrors = [];

    #[Locked]
    public array $removedOrderItemIds = [];

    public bool $shippingSameAsBilling = false;

    public string $billingName = '';

    public string $billingEmail = '';

    public string $billingPhone = '';

    public string $billingZip = '';

    public string $billingLocality = '';

    public string $billingStreet = '';

    public string $billingCity = '';

    public string $billingState = '';

    public string $billingLandmark = '';

    public ?string $billingAlternatePhone = null;

    public ?string $companyName = null;

    public ?string $gstNo = null;

    public string $shippingName = '';

    public string $shippingEmail = '';

    public string $shippingPhone = '';

    public string $shippingZip = '';

    public string $shippingLocality = '';

    public string $shippingStreet = '';

    public string $shippingCity = '';

    public string $shippingState = '';

    public string $shippingLandmark = '';

    public ?string $shippingAlternatePhone = null;

    public function mount(Order $order): void
    {
        abort_unless(auth()->user()?->can('isAdmin'), 403);

        // if ($order->payment_status !== 'success') {
        //     abort(403);
        // }

        $this->order = $order->load('orderitems.product.priceAttributes');
        $this->cartSession = 'order-edit-'.$this->order->id;

        $this->categories = Category::orderedByOrderNo()->get();

        $this->fillOrderDetails();
        $this->loadCartFromOrder();
    }

    protected function fillOrderDetails(): void
    {
        $this->shippingSameAsBilling = (bool) $this->order->shipping_same_as_billing;

        $this->billingName = (string) $this->order->billing_name;
        $this->billingEmail = (string) $this->order->billing_email;
        $this->billingPhone = (string) $this->order->billing_phone;
        $this->billingZip = (string) $this->order->billing_zip;
        $this->billingLocality = (string) $this->order->billing_locality;
        $this->billingStreet = (string) $this->order->billing_street;
        $this->billingCity = (string) $this->order->billing_city;
        $this->billingState = (string) $this->order->billing_state;
        $this->billingLandmark = (string) $this->order->billing_landmark;
        $this->billingAlternatePhone = $this->order->billing_alternate_phone;
        $this->companyName = $this->order->company_name;
        $this->gstNo = $this->order->gst_no;

        $this->shippingName = (string) ($this->order->shipping_name ?? '');
        $this->shippingEmail = (string) ($this->order->shipping_email ?? '');
        $this->shippingPhone = (string) ($this->order->shipping_phone ?? '');
        $this->shippingZip = (string) ($this->order->shipping_zip ?? '');
        $this->shippingLocality = (string) ($this->order->shipping_locality ?? '');
        $this->shippingStreet = (string) ($this->order->shipping_street ?? '');
        $this->shippingCity = (string) ($this->order->shipping_city ?? '');
        $this->shippingState = (string) ($this->order->shipping_state ?? '');
        $this->shippingLandmark = (string) ($this->order->shipping_landmark ?? '');
        $this->shippingAlternatePhone = $this->order->shipping_alternate_phone;
    }

    protected function rules(): array
    {
        $rules = [
            'billingName' => 'required|string|max:255',
            'billingEmail' => 'required|email',
            'billingPhone' => 'required|digits_between:8,15',
            'billingZip' => 'required|string|max:20',
            'billingLocality' => 'required|string|max:255',
            'billingStreet' => 'required|string|max:255',
            'billingCity' => 'required|string|max:255',
            'billingState' => 'required|string|max:255',
            'billingLandmark' => 'required|string|max:255',
            'billingAlternatePhone' => 'nullable|digits_between:8,15',
            'companyName' => 'nullable|string|max:255',
            'gstNo' => 'nullable|regex:/^[A-Z0-9]{15}$/',
        ];

        if (! $this->shippingSameAsBilling) {
            $rules = array_merge($rules, [
                'shippingName' => 'required|string|max:255',
                'shippingEmail' => 'required|email',
                'shippingPhone' => 'required|digits_between:8,15',
                'shippingZip' => 'required|string|max:20',
                'shippingLocality' => 'required|string|max:255',
                'shippingStreet' => 'required|string|max:255',
                'shippingCity' => 'required|string|max:255',
                'shippingState' => 'required|string|max:255',
                'shippingLandmark' => 'required|string|max:255',
                'shippingAlternatePhone' => 'nullable|digits_between:8,15',
            ]);
        }

        return $rules;
    }

    public function loadCartFromOrder(): void
    {
        $cart = Cart::session($this->cartSession);
        $cart->clear();
        $this->removedOrderItemIds = [];

        foreach ($this->order->orderitems as $item) {
            $cart->add([
                'id' => $this->cartItemId($item->product_id, $item->price_attribute_id, (int) $item->id),
                'name' => $item->product_name ?? $item->product?->name ?? 'Order item',
                'price' => $item->price,
                'quantity' => $item->quantity,
                'attributes' => [
                    'order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'price_attribute_id' => $item->price_attribute_id,
                    'shop_description' => $item->shop_description,
                ],
            ]);
        }

        $this->refreshCart();
    }

    protected function refreshCart(): void
    {
        $cart = Cart::session($this->cartSession);
        $this->cartItems = $cart->getContent()->sortBy('id')->values()->toArray();
        $this->subtotal = $this->roundMoney($cart->getSubTotal(false));
        $this->total = $this->roundMoney($this->unformattedCartTotal($cart));

        $this->quantities = [];
        foreach ($this->cartItems as $item) {
            $this->quantities[$item['id']] = $item['quantity'];
        }
    }

    public function updateQuantity(string $itemId): void
    {
        $quantity = (int) ($this->quantities[$itemId] ?? 1);

        if ($quantity < 1) {
            $quantity = 1;
        }

        Cart::session($this->cartSession)->update($itemId, [
            'quantity' => [
                'relative' => false,
                'value' => $quantity,
            ],
        ]);

        $this->refreshCart();
    }

    public function updatedQuantities($value, $itemId): void
    {
        $this->quantities[$itemId] = (int) $value;
        $this->updateQuantity((string) $itemId);
    }

    public function removeItem(string $itemId): void
    {
        $cart = Cart::session($this->cartSession);
        $item = $cart->get($itemId);

        if ($item && ($item->attributes->order_item_id ?? null) !== null) {
            $orderItemId = filter_var($item->attributes->order_item_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($orderItemId === false || $item->id !== $this->cartItemId(null, null, (int) $orderItemId)) {
                $this->rejectInvalidCartIdentity();
            }

            $this->removedOrderItemIds = array_values(array_unique([
                ...$this->removedOrderItemIds,
                (int) $orderItemId,
            ]));
        }

        $cart->remove($itemId);
        unset($this->quantities[$itemId]);
        $this->refreshCart();
    }

    public function addProduct(int $productId): void
    {
        $this->addErrors[$productId] = '';
        $product = Product::purchasable()->with('priceAttributes')->findOrFail($productId);

        $priceAttributeId = $this->selectedAttributes[$productId] ?? null;
        $priceAttributeId = $priceAttributeId !== null && $priceAttributeId !== ''
            ? filter_var($priceAttributeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : null;

        if ($priceAttributeId === false) {
            $this->addErrors[$productId] = 'Invalid price option.';

            return;
        }

        $priceAttributeId = $priceAttributeId !== null ? (int) $priceAttributeId : null;

        if ($product->hasPurchasablePriceAttributes() && $priceAttributeId === null) {
            $this->addErrors[$productId] = 'Select a price option.';

            return;
        }

        try {
            $priceSelection = $product->resolvePurchasablePrice($priceAttributeId);
        } catch (\RuntimeException) {
            $this->addErrors[$productId] = 'Invalid or unavailable price option.';

            return;
        }

        $cartId = $this->cartItemId($product->id, $priceSelection['price_attribute_id']);
        $cart = Cart::session($this->cartSession);
        $matchingHistoricalItem = $cart->getContent()
            ->filter(function ($item) use ($product, $priceSelection): bool {
                $itemPriceAttributeId = $item->attributes->price_attribute_id ?? null;

                return ($item->attributes->order_item_id ?? null) !== null
                    && (int) ($item->attributes->product_id ?? 0) === (int) $product->id
                    && ($itemPriceAttributeId === null ? null : (int) $itemPriceAttributeId) === $priceSelection['price_attribute_id'];
            })
            ->sortBy(fn ($item): int => (int) $item->attributes->order_item_id)
            ->first();

        if ($matchingHistoricalItem) {
            $cart->update($matchingHistoricalItem->id, [
                'quantity' => [
                    'relative' => true,
                    'value' => 1,
                ],
            ]);
        } elseif ($cart->get($cartId)) {
            $cart->update($cartId, [
                'quantity' => [
                    'relative' => true,
                    'value' => 1,
                ],
            ]);
        } else {
            $cart->add([
                'id' => $cartId,
                'name' => $product->name.($priceSelection['attribute_name'] ? ' ('.$priceSelection['attribute_name'].')' : ''),
                'price' => $priceSelection['price'],
                'quantity' => 1,
                'attributes' => [
                    'product_id' => $product->id,
                    'price_attribute_id' => $priceSelection['price_attribute_id'],
                    'shop_description' => $product->shop_description,
                ],
            ]);
        }

        $this->selectedAttributes[$productId] = null;
        $this->refreshCart();
    }

    public function saveChanges(): void
    {
        $this->validate();

        $cart = Cart::session($this->cartSession);
        $cartItems = $cart->getContent();

        if ($cartItems->isEmpty()) {
            $this->addError('cart', 'At least one item is required.');

            return;
        }

        $shippingData = $this->shippingSameAsBilling ? [
            'shipping_name' => $this->billingName,
            'shipping_email' => $this->billingEmail,
            'shipping_phone' => $this->billingPhone,
            'shipping_zip' => $this->billingZip,
            'shipping_locality' => $this->billingLocality,
            'shipping_street' => $this->billingStreet,
            'shipping_city' => $this->billingCity,
            'shipping_state' => $this->billingState,
            'shipping_landmark' => $this->billingLandmark,
            'shipping_alternate_phone' => $this->billingAlternatePhone,
        ] : [
            'shipping_name' => $this->shippingName,
            'shipping_email' => $this->shippingEmail,
            'shipping_phone' => $this->shippingPhone,
            'shipping_zip' => $this->shippingZip,
            'shipping_locality' => $this->shippingLocality,
            'shipping_street' => $this->shippingStreet,
            'shipping_city' => $this->shippingCity,
            'shipping_state' => $this->shippingState,
            'shipping_landmark' => $this->shippingLandmark,
            'shipping_alternate_phone' => $this->shippingAlternatePhone,
        ];

        DB::transaction(function () use ($cart, $cartItems, $shippingData): void {
            $existingItems = $this->order->orderitems()
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $removedItemIds = [];
            foreach ($this->removedOrderItemIds as $removedOrderItemId) {
                $removedOrderItemId = filter_var($removedOrderItemId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                if ($removedOrderItemId === false || ! $existingItems->has((int) $removedOrderItemId)) {
                    $this->rejectInvalidCartIdentity();
                }

                $removedItemIds[] = (int) $removedOrderItemId;
            }

            if (count($removedItemIds) !== count(array_unique($removedItemIds))) {
                $this->rejectInvalidCartIdentity();
            }

            $retainedItemIds = [];
            $lineTotalSumInMinorUnits = 0;

            foreach ($cartItems as $cartItem) {
                $quantity = filter_var($cartItem->quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                if ($quantity === false) {
                    $this->rejectInvalidCartIdentity();
                }

                $orderItemId = $cartItem->attributes->order_item_id ?? null;
                if ($orderItemId !== null) {
                    if (! $cartItem->attributes->has('product_id') || ! $cartItem->attributes->has('price_attribute_id')) {
                        $this->rejectInvalidCartIdentity();
                    }

                    $orderItemId = filter_var($orderItemId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

                    if ($orderItemId === false || ! $existingItems->has((int) $orderItemId) || in_array((int) $orderItemId, $retainedItemIds, true)) {
                        $this->rejectInvalidCartIdentity();
                    }

                    $orderItem = $existingItems->get((int) $orderItemId);
                    $cartProductId = $this->normalizeNullableId($cartItem->attributes->product_id ?? null);
                    $cartPriceAttributeId = $this->normalizeNullableId($cartItem->attributes->price_attribute_id ?? null);
                    $expectedCartItemId = $this->cartItemId($orderItem->product_id, $orderItem->price_attribute_id, (int) $orderItem->id);

                    if (
                        $cartItem->id !== $expectedCartItemId
                        || $cartProductId !== ($orderItem->product_id !== null ? (int) $orderItem->product_id : null)
                        || $cartPriceAttributeId !== ($orderItem->price_attribute_id !== null ? (int) $orderItem->price_attribute_id : null)
                        || $this->moneyInMinorUnits($cartItem->price) !== $this->moneyInMinorUnits($orderItem->price)
                        || in_array((int) $orderItemId, $removedItemIds, true)
                    ) {
                        $this->rejectInvalidCartIdentity();
                    }

                    $lineTotal = $this->roundMoney((float) $orderItem->price * (int) $quantity);
                    $orderItem->update([
                        'quantity' => (int) $quantity,
                        'total' => $lineTotal,
                    ]);

                    $retainedItemIds[] = (int) $orderItemId;
                    $lineTotalSumInMinorUnits += $this->moneyInMinorUnits($lineTotal);

                    continue;
                }

                if (
                    $cartItem->attributes->has('order_item_id')
                    || ! $cartItem->attributes->has('product_id')
                    || ! $cartItem->attributes->has('price_attribute_id')
                ) {
                    $this->rejectInvalidCartIdentity();
                }

                $productId = $this->normalizeNullableId($cartItem->attributes->product_id);
                $priceAttributeId = $this->normalizeNullableId($cartItem->attributes->price_attribute_id ?? null);

                if ($productId === null || $cartItem->id !== $this->cartItemId($productId, $priceAttributeId)) {
                    $this->rejectInvalidCartIdentity();
                }

                $product = Product::purchasable()->with('priceAttributes')->find($productId);
                if (! $product) {
                    $this->rejectInvalidCartIdentity();
                }

                try {
                    $priceSelection = $product->resolvePurchasablePrice($priceAttributeId);
                } catch (\RuntimeException) {
                    $this->rejectInvalidCartIdentity();
                }

                if ($this->moneyInMinorUnits($cartItem->price) !== $this->moneyInMinorUnits($priceSelection['price'])) {
                    throw ValidationException::withMessages([
                        'cart' => 'A newly added product price has changed. Please remove and add it again.',
                    ]);
                }

                $productName = $product->name.($priceSelection['attribute_name'] ? ' ('.$priceSelection['attribute_name'].')' : '');
                $lineTotal = $this->roundMoney($priceSelection['price'] * (int) $quantity);
                $this->order->orderitems()->create([
                    'product_id' => $product->id,
                    'price_attribute_id' => $priceSelection['price_attribute_id'],
                    'shop_description' => $product->shop_description,
                    'product_name' => $productName,
                    'quantity' => (int) $quantity,
                    'price' => $priceSelection['price'],
                    'total' => $lineTotal,
                ]);

                $lineTotalSumInMinorUnits += $this->moneyInMinorUnits($lineTotal);
            }

            foreach ($existingItems as $existingItem) {
                $itemId = (int) $existingItem->id;

                if (! in_array($itemId, $retainedItemIds, true) && ! in_array($itemId, $removedItemIds, true)) {
                    $this->rejectInvalidCartIdentity();
                }
            }

            if (count(array_intersect($retainedItemIds, $removedItemIds)) > 0) {
                $this->rejectInvalidCartIdentity();
            }

            foreach ($removedItemIds as $removedItemId) {
                $existingItems->get($removedItemId)->delete();
            }

            $cartLineTotalInMinorUnits = $cartItems->sum(fn ($cartItem): int => $this->moneyInMinorUnits(
                $this->roundMoney((float) $cartItem->price * (int) $cartItem->quantity)
            ));
            $subtotal = $this->roundMoney($cart->getSubTotal(false));
            $total = $this->roundMoney($this->unformattedCartTotal($cart));

            if ($lineTotalSumInMinorUnits !== $cartLineTotalInMinorUnits) {
                throw ValidationException::withMessages([
                    'cart' => 'Order item line totals do not match the cart items. Please reload the order and try again.',
                ]);
            }

            $this->order->update(array_merge([
                'billing_name' => $this->billingName,
                'billing_email' => $this->billingEmail,
                'billing_phone' => $this->billingPhone,
                'billing_zip' => $this->billingZip,
                'billing_locality' => $this->billingLocality,
                'billing_street' => $this->billingStreet,
                'billing_city' => $this->billingCity,
                'billing_state' => $this->billingState,
                'billing_landmark' => $this->billingLandmark,
                'billing_alternate_phone' => $this->billingAlternatePhone,
                'company_name' => $this->companyName,
                'gst_no' => $this->gstNo,
                'shipping_same_as_billing' => $this->shippingSameAsBilling,
                'subtotal' => $subtotal,
                'total' => $total,
                'is_modified' => 1,
            ], $shippingData));
        });

        $this->order->refresh();
        $this->order->load('orderitems.product.priceAttributes');
        $this->loadCartFromOrder();

        $this->dispatch('notify', [
            'message' => 'Order updated successfully.',
        ]);
    }

    protected function cartItemId(?int $productId, ?int $priceAttributeId, ?int $orderItemId = null): string
    {
        if ($orderItemId !== null) {
            return 'order-item-'.$orderItemId;
        }

        if ($productId === null) {
            throw new \InvalidArgumentException('A product ID or order item ID is required for a cart item.');
        }

        return 'new-product-'.$productId.($priceAttributeId !== null ? '-attribute-'.$priceAttributeId : '-base');
    }

    protected function normalizeNullableId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->rejectInvalidCartIdentity();
        }

        return (int) $id;
    }

    protected function rejectInvalidCartIdentity(): never
    {
        throw ValidationException::withMessages([
            'cart' => 'An order item has an invalid identity. Please reload the order and try again.',
        ]);
    }

    protected function roundMoney(float $amount): float
    {
        return round($amount, 2, PHP_ROUND_HALF_UP);
    }

    protected function moneyInMinorUnits(float|string|int $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    protected function unformattedCartTotal(CartInstance $cart): float
    {
        $total = (float) $cart->getSubTotal(false);
        $conditions = $cart->getConditions()->filter(fn ($condition): bool => $condition->getTarget() === 'total');

        foreach ($conditions as $condition) {
            $total = (float) $condition->applyCondition($total);
        }

        return $total;
    }

    #[Computed]
    public function products()
    {
        return Product::query()
            ->where('shop_status', 0)
            ->where('is_sealable', 1)
            ->when($this->categoryId, function ($query) {
                $query->where('category_id', $this->categoryId);
            })
            ->when($this->search, function ($query) {
                $query->where(function ($q) {
                    $q->where('name', 'like', '%'.$this->search.'%')
                        ->orWhere('shop_description', 'like', '%'.$this->search.'%');
                });
            })
            ->with('priceAttributes')
            ->orderBy('name')
            ->take(20)
            ->get();
    }

    public function render()
    {
        return view('livewire.admin.edit-order-component', [
            'products' => $this->products,
        ]);
    }
}
