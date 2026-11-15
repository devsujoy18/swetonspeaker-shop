<?php

namespace App\Http\Controllers;

use App\Mail\OrderPlacedMail;
use App\Models\Order;
use App\Models\User;
use App\Services\StorefrontCart;
use App\Services\WatiService;
use Carbon\Carbon;
use Darryldecode\Cart\Facades\CartFacade as Cart;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Razorpay\Api\Api;

class CheckoutController extends Controller
{
    public function index()
    {
        app(StorefrontCart::class)->ensurePurchasable();

        $user = Auth::user();

        // Check if user has any previous orders
        $latestOrder = Order::where('user_id', $user->id)
            ->latest('id')
            ->first();

        if ($latestOrder) {
            // Prefill from latest order
            $billingData = [
                'name' => $latestOrder->billing_name,
                'email' => $latestOrder->billing_email,
                'phone' => $latestOrder->billing_phone,
                'zip' => $latestOrder->billing_zip,
                'locality' => $latestOrder->billing_locality,
                'street' => $latestOrder->billing_street,
                'city' => $latestOrder->billing_city,
                'state' => $latestOrder->billing_state,
                'landmark' => $latestOrder->billing_landmark,
                'alternate_phone' => $latestOrder->billing_alternate_phone,
                'company_name' => $latestOrder->company_name ?? '',
                'gst_no' => $latestOrder->gst_no ?? '',
            ];

            $shippingData = [
                'name' => $latestOrder->shipping_name,
                'email' => $latestOrder->shipping_email,
                'phone' => $latestOrder->shipping_phone,
                'zip' => $latestOrder->shipping_zip,
                'locality' => $latestOrder->shipping_locality,
                'street' => $latestOrder->shipping_street,
                'city' => $latestOrder->shipping_city,
                'state' => $latestOrder->shipping_state,
                'landmark' => $latestOrder->shipping_landmark,
                'alternate_phone' => $latestOrder->shipping_alternate_phone,
            ];
        } else {
            // Fallback from user table
            $billingData = [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone_number,
                'zip' => $user->zip_postal_code,
                'locality' => $user->locality_house_no,
                'street' => $user->street_address,
                'city' => $user->city_district_town,
                'state' => $user->state,
                'landmark' => $user->landmark,
                'alternate_phone' => null,
                'company_name' => $user->company_name ?? '',
                'gst_no' => $user->gst_no ?? '',
            ];

            $shippingData = [
                'name' => '',
                'email' => '',
                'phone' => '',
                'zip' => '',
                'locality' => '',
                'street' => '',
                'city' => '',
                'state' => '',
                'landmark' => '',
                'alternate_phone' => '',
            ]; // default same as billing initially
        }

        return view('checkout', compact('user', 'billingData', 'shippingData'));
    }

    public function guestCheckout()
    {
        app(StorefrontCart::class)->ensurePurchasable();

        return view('guest_checkout');
    }

    public function placeOrder(Request $request)
    {
        app(StorefrontCart::class)->ensurePurchasable();

        /**
         * Check User/Guest is blocked or not
         */
        $blockedUser = User::where(function ($q) use ($request) {
            $q->where('email', $request->billing_email)
                ->orWhere('phone_number', $request->billing_phone);
        })
            ->whereNotNull('blocked_at')
            ->first();

        if ($blockedUser) {
            return redirect()->back()
                ->withInput()
                ->withErrors([
                    'blocked' => 'Your account has been blocked. Please contact support.',
                ]);
        }
        $rules = [
            // Billing details
            'billing_name' => 'required|string|max:255|regex:/^[A-Za-z\s\.\'-]+$/|not_regex:/^\d+$/',
            'billing_email' => 'required|email',
            'billing_phone' => 'required|regex:/\A[0-9]{10}\z/',
            'billing_zip' => 'required|string|max:20',
            'billing_locality' => 'required|string|max:255',
            'billing_street' => 'required|string|max:255',
            'billing_city' => 'required|string|max:255',
            'billing_state' => 'required|string|max:255',
            'billing_landmark' => 'required|string|max:255',
            'billing_alternate_phone' => 'nullable|regex:/\A[0-9]{10}\z/',
            'company_name' => 'nullable|string|max:255',
            'gst_no' => 'nullable|regex:/^[A-Z0-9]{15}$/',

            // Payment & terms
            'paymentMethod' => 'required|in:razorpay,cod',
            'termsCheckbox' => 'accepted',
        ];

        // Only validate shipping if not using same address
        if (! $request->has('shipping_same_as_billing')) {
            $rules = array_merge($rules, [
                'shipping_name' => 'required|string|max:255|regex:/^[A-Za-z\s\.\'-]+$/|not_regex:/^\d+$/',
                'shipping_email' => 'required|email',
                'shipping_phone' => 'required|regex:/\A[0-9]{10}\z/',
                'shipping_zip' => 'required|string|max:20',
                'shipping_locality' => 'required|string|max:255',
                'shipping_street' => 'required|string|max:255',
                'shipping_city' => 'required|string|max:255',
                'shipping_state' => 'required|string|max:255',
                'shipping_landmark' => 'required|string|max:255',
                'shipping_alternate_phone' => 'nullable|regex:/\A[0-9]{10}\z/',
            ]);
        }

        $messages = [
            // Billing messages
            'billing_name.required' => 'Please enter your full name.',
            'billing_name.regex' => 'Name can only contain letters, spaces, dots, hyphens and apostrophes.',
            'billing_name.not_regex' => 'Name cannot be only numbers.',
            'billing_email.required' => 'We need your email address.',
            'billing_email.email' => 'Please enter a valid email address.',
            'billing_phone.required' => 'Phone number is required.',
            'billing_phone.regex' => 'Phone number must be exactly 10 digits.',
            'billing_alternate_phone.regex' => 'Alternate phone number must be exactly 10 digits.',
            'billing_zip.required' => 'ZIP / Postal code is required.',
            'billing_city.required' => 'City / District is required.',
            'billing_state.required' => 'State is required.',
            'billing_landmark.required' => 'Please provide a landmark for delivery.',

            'gst_no.regex' => 'Please enter a valid GST number (15 characters, A–Z and 0–9 only).',

            // Shipping messages
            'shipping_name.required' => 'Shipping name is required.',
            'shipping_name.regex' => 'Name can only contain letters, spaces, dots, hyphens and apostrophes.',
            'shipping_name.not_regex' => 'Name cannot be only numbers.',
            'shipping_email.required' => 'Shipping email is required.',
            'shipping_phone.required' => 'Shipping phone is required.',
            'shipping_phone.regex' => 'Shipping phone number must be exactly 10 digits.',
            'shipping_alternate_phone.regex' => 'Shipping alternate phone number must be exactly 10 digits.',
            'shipping_zip.required' => 'Shipping ZIP code is required.',
            'shipping_city.required' => 'Shipping city is required.',
            'shipping_state.required' => 'Shipping state is required.',
            'shipping_landmark.required' => 'Please provide a shipping landmark.',

            // Payment & terms
            'paymentMethod.required' => 'Please select a payment method.',
            'termsCheckbox.accepted' => 'You must agree to the terms and conditions before placing the order.',
        ];

        $validated = $request->validate($rules, $messages);

        // ðŸ”’ Always override shipping zip with session value
        $shippingZip = session('checkout_postcode');

        // âœ… If shipping = same as billing â†’ copy server-side
        if ($request->boolean('shipping_same_as_billing')) {
            $validated['shipping_name'] = $validated['billing_name'];
            $validated['shipping_email'] = $validated['billing_email'];
            $validated['shipping_phone'] = $validated['billing_phone'];
            $validated['shipping_zip'] = $shippingZip;
            $validated['shipping_locality'] = $validated['billing_locality'];
            $validated['shipping_street'] = $validated['billing_street'];
            $validated['shipping_city'] = $validated['billing_city'];
            $validated['shipping_state'] = $validated['billing_state'];
            $validated['shipping_landmark'] = $validated['billing_landmark'];
            $validated['shipping_alternate_phone'] = $request->billing_alternate_phone;
        }

        // dd($request->all());

        /**Process and insert data**/
        $cartItems = app(StorefrontCart::class)->currentItems();
        $subtotal = round($cartItems->sum('total'), 2);
        $total = $subtotal;

        // 🔹 Determine the user (logged-in or guest)
        if (Auth::check()) {
            $userId = Auth::id();
        } else {
            // Check if a guest user already exists by email
            $guestUser = User::firstOrCreate(
                ['email' => $validated['billing_email']],
                [
                    'name' => $validated['billing_name'],
                    'phone_number' => $validated['billing_phone'],
                    'zip_postal_code' => $validated['billing_zip'],
                    'locality_house_no' => $validated['billing_locality'],
                    'street_address' => $validated['billing_street'],
                    'city_district_town' => $validated['billing_city'],
                    'state' => $validated['billing_state'],
                    'landmark' => $validated['billing_landmark'],
                    'company_name' => $validated['company_name'] ?? null,
                    'gst_no' => $validated['gst_no'] ?? null,
                    'password' => Hash::make('Password@123'), // Default password - Password@123
                    'user_type' => 'guest',
                ]
            );

            $userId = $guestUser->id;
        }

        $order = Order::create([
            // 'user_id'                  => Auth::id(), // null if guest
            'user_id' => $userId, // null if guest
            'billing_name' => $validated['billing_name'],
            'billing_email' => $validated['billing_email'],
            'billing_phone' => $validated['billing_phone'],
            'billing_zip' => $validated['billing_zip'],
            'billing_locality' => $validated['billing_locality'],
            'billing_street' => $validated['billing_street'],
            'billing_city' => $validated['billing_city'],
            'billing_state' => $validated['billing_state'],
            'billing_landmark' => $validated['billing_landmark'],
            'billing_alternate_phone' => $validated['billing_alternate_phone'] ?? null,
            'company_name' => $validated['company_name'] ?? null,
            'gst_no' => $validated['gst_no'] ?? null,

            'shipping_same_as_billing' => $request->boolean('shipping_same_as_billing'),
            'shipping_name' => $validated['shipping_name'] ?? null,
            'shipping_email' => $validated['shipping_email'] ?? null,
            'shipping_phone' => $validated['shipping_phone'] ?? null,
            'shipping_zip' => session('checkout_postcode') ?? null,
            'shipping_locality' => $validated['shipping_locality'] ?? null,
            'shipping_street' => $validated['shipping_street'] ?? null,
            'shipping_city' => $validated['shipping_city'] ?? null,
            'shipping_state' => $validated['shipping_state'] ?? null,
            'shipping_landmark' => $validated['shipping_landmark'] ?? null,
            'shipping_alternate_phone' => $validated['shipping_alternate_phone'] ?? null,

            'subtotal' => $subtotal,
            'total' => $total,
            'payment_method' => $request->paymentMethod,
            'payment_status' => 'processing',
            'order_status' => 'processing',
            'token' => $this->createToken(),
        ]);

        // Save order items
        foreach ($cartItems as $item) {
            $order->orderitems()->create($item);

        }

        /**
         * Razorpay Integrations
         */
        if ($request->paymentMethod == 'razorpay') {
            return redirect()->route('razorpay.payment.page', $order->token)->with('success', 'Process the payment');
        }

        /**
         * COD Integrations
         */
        if ($request->paymentMethod == 'cod') {
            $order->load(['orderitems.product.combinations']);
            // Send email
            try {
                Mail::to($order->billing_email)->send(new OrderPlacedMail($order));

                $emails = explode(',', env('ADMIN_EMAILS'));
                // Mail::to('satnam1122@gmail.com')->send(new OrderPlacedMail($order, true));
                Mail::to($emails)->send(new OrderPlacedMail($order, true));
            } catch (\Throwable $e) {
                \Log::error('Order confirmation email failed: '.$e->getMessage());
            }

            // Clear cart
            Cart::clear();

            return redirect()->route('checkout.success', $order->order_number)
                ->with('success', 'Order placed successfully!');
        }
    }

    public function razorpayPaymentPage($token)
    {
        $order = Order::where('token', $token)->firstOrFail();

        abort_unless($order->payment_method === 'razorpay' && $order->payment_status === 'processing', 404);
        abort_if($order->created_at->addMinutes(30)->isPast(), 410, 'This payment link has expired.');

        if ($this->hasUnavailableOrderItems($order)) {
            throw ValidationException::withMessages([
                'cart' => 'An item in your order is no longer available for purchase. Please review your cart.',
            ])->redirectTo(route('cart'));
        }

        $razorpayOrderId = DB::transaction(function () use ($order): string {
            $order = Order::lockForUpdate()->findOrFail($order->id);

            abort_unless($order->payment_status === 'processing' && $order->token !== null, 404);
            abort_if($order->created_at->addMinutes(30)->isPast(), 410, 'This payment link has expired.');
            if ($this->hasUnavailableOrderItems($order)) {
                throw ValidationException::withMessages([
                    'cart' => 'An item in your order is no longer available for purchase. Please review your cart.',
                ])->redirectTo(route('cart'));
            }

            if (! $order->razorpay_order_id) {
                $razorpayOrder = $this->razorpayApi()->order->create([
                    'receipt' => $order->order_number,
                    'amount' => (int) round($order->total * 100),
                    'currency' => 'INR',
                    'payment_capture' => 1,
                ]);
                $order->razorpay_order_id = $razorpayOrder['id'];
                $order->save();
            }

            return $order->razorpay_order_id;
        });

        return view('razorpay_payment', [
            'order' => $order,
            'razorpayOrderId' => $razorpayOrderId,
            'razorpayKey' => env('RAZORPAY_KEY'),
        ]);
    }

    private function razorpayApi(): Api
    {
        return app()->bound(Api::class)
            ? app(Api::class)
            : new Api(env('RAZORPAY_KEY'), env('RAZORPAY_SECRET'));
    }

    private function hasUnavailableOrderItems(Order $order): bool
    {
        return $order->orderitems()->whereDoesntHave('product', fn ($query) => $query->purchasable())->exists();
    }

    public function razorpayVerify(Request $request)
    {
        $attributes = $request->validate([
            'razorpay_order_id' => ['required', 'string'],
            'razorpay_payment_id' => ['required', 'string'],
            'razorpay_signature' => ['required', 'string'],
        ]);

        try {
            $api = $this->razorpayApi();
            $api->utility->verifyPaymentSignature($attributes);
            $payment = $api->payment->fetch($attributes['razorpay_payment_id']);

            if ($payment['status'] !== 'captured' || $payment['order_id'] !== $attributes['razorpay_order_id']) {
                return response()->json(['success' => false, 'message' => 'Payment has not been captured yet.'], 409);
            }

            $order = DB::transaction(function () use ($attributes, $payment): Order {
                $order = Order::where('razorpay_order_id', $attributes['razorpay_order_id'])
                    ->lockForUpdate()->firstOrFail();

                abort_unless($order->payment_method === 'razorpay' && (int) $payment['amount'] === (int) round($order->total * 100), 409);
                abort_unless(in_array($order->payment_status, ['processing', 'failed', 'success'], true), 409);

                if ($order->payment_status !== 'success') {
                    $needsReconciliation = $this->hasUnavailableOrderItems($order);
                    $order->update([
                        'payment_status' => 'success',
                        'order_status' => $needsReconciliation ? 'reconciliation_required' : 'confirmed',
                        'transaction_id' => $attributes['razorpay_order_id'],
                        'token' => null,
                    ]);

                    if ($needsReconciliation) {
                        Log::warning('Captured payment requires product availability review.', ['order_id' => $order->id]);
                    }
                }

                DB::table('payments')->updateOrInsert(
                    ['payment_id' => $attributes['razorpay_payment_id']],
                    [
                        'order_id' => $order->id,
                        'transaction_id' => $attributes['razorpay_order_id'],
                        'amount' => $order->total,
                        'status' => 'captured',
                        'method' => $payment['method'] ?? null,
                        'event' => 'payment.captured',
                    ]
                );

                return $order;
            });

            Cart::clear();

            return response()->json(['success' => true, 'redirect' => route('checkout.success', $order->order_number)]);
        } catch (\Exception $e) {
            Log::error('Razorpay verification failed: '.$e->getMessage());

            return response()->json(['success' => false, 'message' => 'Payment verification failed. Please contact support.'], 422);
        }
    }

    public function createToken()
    {
        $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'; // Generate token

        return $token = substr(str_shuffle(str_repeat($characters, 16)), 0, 16);
    }

    public function success($orderNo)
    {
        $order = Order::where('order_number', $orderNo)->firstOrFail();

        return view('checkout_success', compact('order'));
    }

    public function failed()
    {
        return view('checkout_failed');
    }

    /**
     * public function generateOrderslno(Order $order)
    {
        return DB::transaction(function () use ($order) {

            $date = Carbon::parse($order->created_at)
                ->timezone(config('app.timezone'))
                ->toDateString();

            $lastSerial = Order::whereDate('created_at', $date)
                ->where('payment_status', 'success')
                ->lockForUpdate() // 🔥 THIS IS THE KEY
                ->max('order_sl_no');

            $nextSerial = ($lastSerial ?? 0) + 1;

            $order->update([
                'order_sl_no' => $nextSerial
            ]);

            return $nextSerial;
        });
    }
     */
    public function generateOrderslno(Order $order)
    {
        if ($order->order_sl_no > 0) {
            return $order->order_sl_no;
        }

        $date = Carbon::parse($order->created_at)
            ->timezone(config('app.timezone'))
            ->toDateString();

        // 🔥 LOCK ACTUAL ROWS (not MAX)
        $lastOrder = Order::whereDate('created_at', $date)
            ->where('order_sl_no', '>', 0)
            ->orderByDesc('order_sl_no')
            ->lockForUpdate()
            ->first();

        $lastSerial = $lastOrder?->order_sl_no ?? 0;

        $nextSerial = $lastSerial + 1;

        $order->update([
            'order_sl_no' => $nextSerial,
        ]);

        return $nextSerial;
    }

    /**
     * Method : handlePayment
     * Description : Handle webhook response and update payment status
     *
     * @input : $event
     *
     * @output : 200
     **/
    public function handlePayment(Request $request)
    {
        $payload = $request->getContent();

        try {
            $this->razorpayApi()->utility->verifyWebhookSignature(
                $payload,
                $request->header('X-Razorpay-Signature'),
                env('RAZORPAY_WEBHOOK_SECRET')
            );
        } catch (\Throwable $e) {
            Log::error('Razorpay Webhook Signature Failed: '.$e->getMessage());

            return response()->json(['status' => 'invalid signature'], 400);
        }

        $data = json_decode($payload, true);
        $event = $data['event'] ?? null;

        if (! in_array($event, ['payment.captured', 'payment.failed'], true)) {
            return response()->json(['status' => 'ok']);
        }

        $payment = $data['payload']['payment']['entity'] ?? null;

        if (! is_array($payment) || ! isset($payment['id'], $payment['order_id'], $payment['amount'])) {
            return response()->json(['status' => 'invalid payment'], 400);
        }

        try {
            $confirmedOrder = DB::transaction(function () use ($event, $payment): ?Order {
                $order = Order::where('razorpay_order_id', $payment['order_id'])
                    ->lockForUpdate()->first();

                if (! $order || $order->payment_method !== 'razorpay') {
                    return null;
                }

                if ($event === 'payment.captured' && (
                    ($payment['status'] ?? null) !== 'captured' ||
                    (int) $payment['amount'] !== (int) round($order->total * 100)
                )) {
                    return null;
                }

                $alreadyCaptured = DB::table('payments')
                    ->where('payment_id', $payment['id'])
                    ->where('status', 'captured')
                    ->exists();

                if (! $alreadyCaptured) {
                    DB::table('payments')->updateOrInsert(
                        ['payment_id' => $payment['id']],
                        [
                            'order_id' => $order->id,
                            'transaction_id' => $payment['order_id'],
                            'amount' => $payment['amount'] / 100,
                            'status' => $event === 'payment.captured' ? 'captured' : 'failed',
                            'method' => $payment['method'] ?? null,
                            'event' => $event,
                        ]
                    );
                }

                if ($order->payment_status === 'success') {
                    return null;
                }

                if (! in_array($order->payment_status, ['processing', 'failed'], true)) {
                    return null;
                }

                if ($event === 'payment.failed') {
                    return null;
                }

                $needsReconciliation = $this->hasUnavailableOrderItems($order);
                $order->update([
                    'transaction_id' => $payment['order_id'],
                    'payment_status' => 'success',
                    'order_status' => $needsReconciliation ? 'reconciliation_required' : 'confirmed',
                    'token' => null,
                ]);

                if ($needsReconciliation) {
                    Log::warning('Captured payment requires product availability review.', ['order_id' => $order->id]);
                }

                $this->generateOrderslno($order);

                return $order;
            });

            if ($confirmedOrder && $confirmedOrder->order_status === 'confirmed') {
                try {
                    Mail::to($confirmedOrder->billing_email)->send(new OrderPlacedMail($confirmedOrder));
                    Mail::to(explode(',', env('ADMIN_EMAILS')))->send(new OrderPlacedMail($confirmedOrder, true));
                } catch (\Throwable $e) {
                    Log::error('Order confirmation email failed: '.$e->getMessage());
                }

                try {
                    app(WatiService::class)->sendTemplateMessage(
                        mobile: $confirmedOrder->billing_phone,
                        templateName: 'order_success_new',
                        parameters: [['name' => 'order_id', 'value' => $confirmedOrder->order_number]],
                        broadcastName: 'order_success'
                    );
                } catch (\Throwable $e) {
                    Log::error('WhatsApp notification failed', [
                        'order_id' => $confirmedOrder->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return response()->json(['status' => 'ok']);
        } catch (\Exception $e) {
            Log::error('Razorpay Webhook Handling Error: '.$e->getMessage());

            return response()->json(['status' => 'error'], 500);
        }
    }
}
