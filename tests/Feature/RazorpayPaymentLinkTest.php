<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\WatiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Razorpay\Api\Api;

uses(DatabaseTransactions::class);

function paymentTestOrder(array $attributes = []): Order
{
    return Order::create(array_replace([
        'order_number' => 'SW-TEST-'.Str::random(10),
        'payment_method' => 'razorpay',
        'payment_status' => 'processing',
        'order_status' => 'processing',
        'token' => Str::random(16),
        'total' => 100,
        'subtotal' => 100,
        'billing_email' => 'customer@example.com',
        'billing_phone' => '9876543210',
    ], $attributes));
}

function fakePaymentApi(array $payment = []): Api
{
    $api = new class extends Api
    {
        public int $createdOrders = 0;

        public array $paymentData = [];

        public function __construct() {}

        public function __get($name): object
        {
            return match ($name) {
                'order' => new class($this)
                {
                    public function __construct(private Api $api) {}

                    public function create(array $data): array
                    {
                        $this->api->createdOrders++;

                        return ['id' => 'order_created'];
                    }
                },
                'payment' => new class($this)
                {
                    public function __construct(private Api $api) {}

                    public function fetch(string $id): array
                    {
                        return $this->api->paymentData;
                    }
                },
                'utility' => new class
                {
                    public function verifyPaymentSignature(array $attributes): void {}

                    public function verifyWebhookSignature(string $payload, ?string $signature, ?string $secret): void {}
                },
            };
        }
    };

    $api->paymentData = $payment;
    app()->instance(Api::class, $api);

    return $api;
}

function paymentWebhook(string $event, string $orderId, string $paymentId = 'pay_test'): array
{
    return [
        'event' => $event,
        'payload' => ['payment' => ['entity' => [
            'id' => $paymentId,
            'order_id' => $orderId,
            'amount' => 10000,
            'status' => $event === 'payment.captured' ? 'captured' : 'failed',
            'method' => 'card',
        ]]],
    ];
}

function paymentTestProduct(): Product
{
    $category = Category::unguarded(fn () => Category::create([
        'name' => 'Payment category '.Str::uuid(), 'slug' => Str::uuid(), 'type_id' => 1,
        'order_no' => 0, 'status' => 0, 'shop_status' => 0,
    ]));

    return Product::unguarded(fn () => Product::create([
        'name' => 'Payment product '.Str::uuid(), 'slug' => Str::uuid(),
        'category_id' => $category->id, 'order_no' => 0, 'status' => 0,
        'shop_status' => 0, 'is_sealable' => 1, 'price' => 100,
    ]));
}

it('rejects invalid, expired, paid, and failed payment links', function (): void {
    fakePaymentApi();
    $this->get(route('razorpay.payment.page', 'missing'))->assertNotFound();

    $expired = paymentTestOrder();
    $expired->created_at = now()->subMinutes(31);
    $expired->save();
    $this->get(route('razorpay.payment.page', $expired->token))->assertStatus(410);

    $paid = paymentTestOrder(['payment_status' => 'success']);
    $this->get(route('razorpay.payment.page', $paid->token))->assertNotFound();

    $failed = paymentTestOrder(['payment_status' => 'failed']);
    $this->get(route('razorpay.payment.page', $failed->token))->assertNotFound();
});

it('keeps an abandoned link open within thirty minutes and reuses its Razorpay order', function (): void {
    $api = fakePaymentApi();
    $order = paymentTestOrder();

    $this->get(route('razorpay.payment.page', $order->token))->assertOk()->assertViewHas('razorpayOrderId', 'order_created');
    $this->get(route('razorpay.payment.page', $order->token))->assertOk()->assertViewHas('razorpayOrderId', 'order_created');

    expect($api->createdOrders)->toBe(1)
        ->and($order->refresh()->razorpay_order_id)->toBe('order_created');
});

it('blocks payment initiation for an order item that became non sellable', function (): void {
    $api = fakePaymentApi();
    $product = paymentTestProduct();
    $order = paymentTestOrder();
    $order->orderitems()->create([
        'product_id' => $product->id, 'product_name' => $product->name,
        'quantity' => 1, 'price' => 100, 'total' => 100,
    ]);
    $product->is_sealable = 0;
    $product->save();

    $this->get(route('razorpay.payment.page', $order->token))
        ->assertRedirect(route('cart'))->assertSessionHasErrors('cart');
    expect($api->createdOrders)->toBe(0)
        ->and($order->refresh()->razorpay_order_id)->toBeNull();
});

it('retains a captured payment for reconciliation if the item became non sellable', function (): void {
    $product = paymentTestProduct();
    $product->is_sealable = 0;
    $product->save();
    $order = paymentTestOrder(['razorpay_order_id' => 'order_review']);
    $order->orderitems()->create([
        'product_id' => $product->id, 'product_name' => $product->name,
        'quantity' => 1, 'price' => 100, 'total' => 100,
    ]);
    fakePaymentApi(['status' => 'captured', 'order_id' => 'order_review', 'amount' => 10000, 'method' => 'card']);

    $payload = ['razorpay_order_id' => 'order_review', 'razorpay_payment_id' => 'pay_review', 'razorpay_signature' => 'signed'];
    $this->postJson(route('razorpay.verify'), $payload)->assertOk();
    $this->postJson(route('razorpay.verify'), $payload)->assertOk();

    expect($order->refresh()->payment_status)->toBe('success')
        ->and($order->order_status)->toBe('reconciliation_required')
        ->and(DB::table('payments')->where('payment_id', 'pay_review')->value('status'))->toBe('captured');
});

it('keeps a captured webhook payment for reconciliation without sending an order confirmation', function (): void {
    Mail::fake();
    fakePaymentApi();
    $product = paymentTestProduct();
    $order = paymentTestOrder(['razorpay_order_id' => 'order_webhook_review']);
    $order->orderitems()->create([
        'product_id' => $product->id, 'product_name' => $product->name,
        'quantity' => 1, 'price' => 100, 'total' => 100,
    ]);
    $product->is_sealable = 0;
    $product->save();

    $this->postJson(route('razorpay.webhook'), paymentWebhook('payment.captured', 'order_webhook_review', 'pay_webhook_review'))->assertOk();
    $this->postJson(route('razorpay.webhook'), paymentWebhook('payment.captured', 'order_webhook_review', 'pay_webhook_review'))->assertOk();

    expect($order->refresh()->payment_status)->toBe('success')
        ->and($order->order_status)->toBe('reconciliation_required')
        ->and(DB::table('payments')->where('payment_id', 'pay_webhook_review')->value('status'))->toBe('captured');
    Mail::assertNothingSent();
});

it('confirms a captured in-progress payment after the page link expires and stays idempotent', function (): void {
    $order = paymentTestOrder(['razorpay_order_id' => 'order_late']);
    $order->created_at = now()->subMinutes(31);
    $order->save();
    fakePaymentApi(['status' => 'captured', 'order_id' => 'order_late', 'amount' => 10000, 'method' => 'card']);
    $payload = ['razorpay_order_id' => 'order_late', 'razorpay_payment_id' => 'pay_late', 'razorpay_signature' => 'signed'];

    $this->postJson(route('razorpay.verify'), $payload)->assertOk()->assertJsonPath('success', true);
    $this->postJson(route('razorpay.verify'), $payload)->assertOk()->assertJsonPath('success', true);

    expect($order->refresh()->payment_status)->toBe('success')
        ->and($order->token)->toBeNull();
});

it('does not confirm an uncaptured payment', function (): void {
    $order = paymentTestOrder(['razorpay_order_id' => 'order_pending']);
    fakePaymentApi(['status' => 'authorized', 'order_id' => 'order_pending', 'amount' => 10000]);

    $this->postJson(route('razorpay.verify'), [
        'razorpay_order_id' => 'order_pending',
        'razorpay_payment_id' => 'pay_pending',
        'razorpay_signature' => 'signed',
    ])->assertStatus(409)->assertJsonPath('success', false);

    expect($order->refresh()->payment_status)->toBe('processing')
        ->and($order->token)->not->toBeNull();
});

it('allows a late captured webhook after a failed attempt and ignores later failure', function (): void {
    Mail::fake();
    $wati = Mockery::mock(WatiService::class);
    $wati->shouldReceive('sendTemplateMessage')->once();
    app()->instance(WatiService::class, $wati);
    fakePaymentApi();
    $order = paymentTestOrder(['razorpay_order_id' => 'order_webhook']);
    $order->created_at = now()->subMinutes(31);
    $order->save();

    $this->postJson(route('razorpay.webhook'), paymentWebhook('payment.failed', 'order_webhook', 'pay_failed'))->assertOk();
    expect($order->refresh()->payment_status)->toBe('processing');

    $this->postJson(route('razorpay.webhook'), paymentWebhook('payment.captured', 'order_webhook', 'pay_captured'))->assertOk();
    $this->postJson(route('razorpay.webhook'), paymentWebhook('payment.captured', 'order_webhook', 'pay_captured'))->assertOk();
    $this->postJson(route('razorpay.webhook'), paymentWebhook('payment.failed', 'order_webhook', 'pay_later'))->assertOk();

    expect($order->refresh()->payment_status)->toBe('success')
        ->and($order->order_status)->toBe('confirmed')
        ->and($order->token)->toBeNull();
    expect(DB::table('payments')->where('payment_id', 'pay_captured')->value('status'))->toBe('captured');
});
