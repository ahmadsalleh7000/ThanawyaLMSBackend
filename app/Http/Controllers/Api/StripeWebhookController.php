<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, OrderPaymentService $payments): JsonResponse
    {
        $payload = $request->getContent();
        $this->verifySignature($payload, $request->header('Stripe-Signature', ''));
        $event = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        if (($event['type'] ?? null) === 'checkout.session.completed') {
            $session = $event['data']['object'] ?? [];
            $order = Order::where('provider_session_id', $session['id'] ?? '')->firstOrFail();
            abort_unless($payments->stripeSessionPaysFor($session, $order), 409, 'Payment data does not match the order.');
            $payments->complete($order, $session['payment_intent'] ?? null, ['stripe_event_id' => $event['id'] ?? null]);
        }

        return response()->json(['received' => true]);
    }

    private function verifySignature(string $payload, string $header): void
    {
        $secret = config('payments.stripe.webhook_secret');
        abort_unless($secret, 503, 'Stripe webhook is not configured.');
        // Not parse_str: it keeps only the last of repeated "v1" keys, and Stripe sends one per secret while a secret is rotated.
        $timestamp = 0;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }
        abort_if(abs(time() - $timestamp) > 300, 400, 'Expired Stripe signature.');
        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        abort_unless(collect($signatures)->contains(fn ($signature) => hash_equals($expected, $signature)), 400, 'Invalid Stripe signature.');
    }
}
