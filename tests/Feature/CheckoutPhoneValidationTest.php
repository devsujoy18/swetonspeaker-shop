<?php

use App\Models\User;
use App\Services\StorefrontCart;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

test('checkout validates billing and shipping phone numbers', function (bool $authenticated, ?string $phone, bool $valid, bool $optionalOnly): void {
    $this->mock(StorefrontCart::class)->shouldReceive('ensurePurchasable')->once();

    if ($authenticated) {
        $this->actingAs(User::factory()->make());
    }

    /** Keep submission at validation so no orders, users, or payments are created. */
    $payload = ['paymentMethod' => 'invalid', 'termsCheckbox' => '1'];

    foreach (['billing', 'shipping'] as $address) {
        $payload += [
            $address.'_name' => 'Checkout Customer',
            $address.'_email' => 'checkout-validation@example.test',
            $address.'_phone' => $optionalOnly ? '0123456789' : $phone,
            $address.'_alternate_phone' => $phone,
            $address.'_zip' => '700001',
            $address.'_locality' => 'Test locality',
            $address.'_street' => 'Test street',
            $address.'_city' => 'Kolkata',
            $address.'_state' => 'West Bengal',
            $address.'_landmark' => 'Test landmark',
        ];
    }

    $response = $this->from($authenticated ? '/checkout' : '/guest-checkout')
        ->post(route('checkout.place'), $payload);

    $response->assertSessionHasErrors('paymentMethod');

    foreach (['billing', 'shipping'] as $address) {
        foreach (['phone', 'alternate_phone'] as $field) {
            $key = $address.'_'.$field;

            if ($valid || ($field === 'alternate_phone' && blank($phone))) {
                $response->assertSessionDoesntHaveErrors($key);
            } else {
                $response->assertSessionHasErrors($key);
            }
        }
    }
})->with([false, true])->with([
    'ten digits' => ['9876543210', true, false],
    'leading zero' => ['0123456789', true, false],
    'eight digits' => ['12345678', false, false],
    'nine digits' => ['123456789', false, false],
    'eleven digits' => ['12345678901', false, false],
    'fifteen digits' => ['123456789012345', false, false],
    'letters' => ['123456789a', false, false],
    'plus sign' => ['+123456789', false, false],
    'internal space' => ['12345 6789', false, false],
    'decimal point' => ['12345.6789', false, false],
    'empty required phone' => ['', false, false],
    'empty optional phone' => ['', true, true],
    'null optional phone' => [null, true, true],
]);

test('checkout forms display alternate phone validation errors', function (string $view, string $address): void {
    $source = file_get_contents(resource_path('views/'.$view.'.blade.php'));
    $field = $address.'_alternate_phone';
    preg_match('/<div>\s*<label[^>]*>Alternate Phone(?:(?!<\/div>).)*?name="'.preg_quote($field, '/').'".*?<\/div>/s', $source, $matches);

    expect($matches)->not->toBeEmpty();

    $message = 'Alternate phone number must be exactly 10 digits.';
    $errors = (new ViewErrorBag)->put('default', new MessageBag([$field => $message]));

    $html = Blade::render($matches[0], [
        'errors' => $errors,
        'billingData' => ['alternate_phone' => '123'],
        'shippingData' => ['alternate_phone' => '123'],
    ]);

    expect($html)->toContain($message)->toContain('Alternate Phone (Optional)');
})->with(['checkout', 'guest_checkout'])->with(['billing', 'shipping']);
