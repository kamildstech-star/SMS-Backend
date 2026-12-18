<?php

namespace App\Domain\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class StripeSandbox
{
    private const API = 'https://api.stripe.com/v1/checkout/sessions';

    private const INTENT_API = 'https://api.stripe.com/v1/payment_intents';

    private const API_VERSION = '2024-06-20';

    private const CHECKOUT_HOST = 'checkout.stripe.com';

    private const WEBHOOK_TOLERANCE = 300;

    private const MAX_WEBHOOK_BYTES = 262144;

    private const SESSION_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    public function enabled(): bool
    {
        return app()->environment(['local', 'testing'])
            && config('stripe_sandbox.enabled') === true
            && preg_match('/\A(?:sk|rk|rkcs)_test_[A-Za-z0-9_]{8,235}\z/D', (string) config('stripe_sandbox.secret_key')) === 1
            && preg_match('/\Awhsec_[A-Za-z0-9_]{8,235}\z/D', (string) config('stripe_sandbox.webhook_secret')) === 1;
    }

    /**
     * Send only pre-authorized, synthetic sandbox amounts. All retransmissions must
     * reuse the durable attempt UUID, callbacks, amount and optional expiration.
     */
    public function createCheckout(string $reference, int $amountPaisa, string $successUrl, string $cancelUrl, ?int $expiresAt = null): array
    {
        $this->requireEnabled();
        if (! self::reference($reference) || $amountPaisa < 1 || $amountPaisa > 99999999
            || ! $this->returnUrl($successUrl) || ! $this->returnUrl($cancelUrl)) {
            throw new InvalidArgumentException('The sandbox checkout parameters are invalid.');
        }
        $request = [
            'mode' => 'payment',
            'client_reference_id' => $reference,
            'metadata' => ['sms_payment_attempt' => $reference],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'pkr',
                    'unit_amount' => $amountPaisa,
                    'product_data' => ['name' => 'School fees (sandbox only)'],
                ],
            ]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ];
        if ($expiresAt !== null) {
            $remaining = $expiresAt - now()->timestamp;
            if ($remaining < 1800 || $remaining > 86400) {
                throw new InvalidArgumentException('The sandbox checkout expiration is invalid.');
            }
            // Stripe requires a new session to expire 30 minutes to 24 hours after
            // creation. The caller freezes this timestamp on its durable attempt.
            $request['expires_at'] = $expiresAt;
        }
        try {
            $result = $this->http()->asForm()->withHeaders(['Idempotency-Key' => 'sms-sandbox-checkout-'.$reference])
                ->post(self::API, $request);
        } catch (ConnectionException) {
            throw new RuntimeException('Sandbox checkout is unavailable; retry the same attempt.');
        }

        $body = $this->object($result);
        $session = $this->session($body);
        $url = $body['url'] ?? null;
        if ($session['reference'] !== $reference || $session['amount_paisa'] !== $amountPaisa
            || $session['status'] !== 'open' || $session['payment_status'] !== 'unpaid'
            || ! is_string($url) || ! $this->checkoutUrl($url, $session['session_id'])) {
            throw new RuntimeException('Stripe did not return a matching sandbox checkout.');
        }

        return ['session_id' => $session['session_id'], 'url' => $url];
    }

    /** A webhook is a wake-up signal; this authoritative retrieval is the payment evidence. */
    public function retrieveCheckout(string $sessionId): array
    {
        $this->requireEnabled();
        if (! self::sessionId($sessionId)) {
            throw new InvalidArgumentException('Invalid sandbox Checkout Session ID.');
        }
        try {
            $session = $this->session($this->object($this->http()->get(self::API.'/'.$sessionId)));
        } catch (ConnectionException) {
            throw new RuntimeException('Sandbox checkout verification is temporarily unavailable.');
        }
        if ($session['session_id'] !== $sessionId) {
            throw new RuntimeException('Stripe returned a different sandbox Checkout Session.');
        }

        $session['amount_received_paisa'] = $session['payment_status'] === 'paid'
            ? $this->received($session['payment_intent_id'], $session['amount_paisa']) : null;

        return $session;
    }

    /**
     * A paid session must be backed by a succeeded and fully received test intent.
     * See https://docs.stripe.com/api/payment_intents/retrieve.
     */
    private function received(string $paymentIntentId, int $expectedPaisa): int
    {
        try {
            $intent = $this->object($this->http()->get(self::INTENT_API.'/'.$paymentIntentId));
        } catch (ConnectionException) {
            throw new RuntimeException('Sandbox payment verification is temporarily unavailable.');
        }
        $received = $intent['amount_received'] ?? null;
        if (($intent['object'] ?? null) !== 'payment_intent' || ($intent['id'] ?? null) !== $paymentIntentId
            || ($intent['livemode'] ?? null) !== false || ($intent['status'] ?? null) !== 'succeeded'
            || ($intent['currency'] ?? null) !== 'pkr' || ($intent['amount'] ?? null) !== $expectedPaisa
            || $received !== $expectedPaisa) {
            throw new RuntimeException('Stripe did not confirm the received sandbox amount.');
        }

        return $received;
    }

    /**
     * Verify header + unchanged body before decoding JSON.
     * See https://docs.stripe.com/webhooks/signature and
     * https://docs.stripe.com/events/manage-webhook-endpoints#manual-verification.
     */
    public function verifyWebhook(string $rawBody, string $signatureHeader): array
    {
        $this->requireEnabled();
        $secret = (string) config('stripe_sandbox.webhook_secret');
        if ($rawBody === '' || strlen($rawBody) > self::MAX_WEBHOOK_BYTES || strlen($signatureHeader) > 8192) {
            throw new InvalidArgumentException('The Stripe signature or body is invalid.');
        }
        $timestamp = null;
        $versions = [];
        foreach (explode(',', $signatureHeader) as $entry) {
            [$tag, $value] = array_pad(explode('=', trim($entry), 2), 2, '');
            if ($tag === 't') {
                if ($timestamp !== null || preg_match('/\A[1-9][0-9]{0,10}\z/D', $value) !== 1) {
                    throw new InvalidArgumentException('The Stripe timestamp is invalid.');
                }
                $timestamp = $value;
            } elseif ($tag === 'v1' && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1) {
                $versions[] = $value;
            }
        }
        if ($timestamp === null || abs(now()->timestamp - (int) $timestamp) > self::WEBHOOK_TOLERANCE || $versions === []) {
            throw new InvalidArgumentException('The Stripe signature timestamp is missing or outside the allowed window.');
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        $valid = false;
        foreach ($versions as $version) {
            // Compare every eligible signature, including keys supplied during secret rotation.
            $valid = hash_equals($expected, $version) || $valid;
        }
        if (! $valid) {
            throw new InvalidArgumentException('The Stripe webhook signature does not match.');
        }
        try {
            $event = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The signed Stripe webhook is not valid JSON.');
        }
        if (! is_array($event) || ($event['object'] ?? null) !== 'event' || ($event['livemode'] ?? null) !== false
            || ! self::prefixId($event['id'] ?? null, 'evt_') || ! is_string($event['type'] ?? null)
            || preg_match('/\A[a-z0-9_.]{1,100}\z/D', $event['type']) !== 1) {
            throw new InvalidArgumentException('Stripe did not send a sandbox event.');
        }
        $response = ['event_id' => $event['id'], 'type' => $event['type'], 'session_id' => null];
        if (! in_array($event['type'], self::SESSION_EVENTS, true)) {
            return $response;
        }
        $session = $event['data']['object'] ?? null;
        if (! is_array($session) || ($session['object'] ?? null) !== 'checkout.session' || ($session['livemode'] ?? null) !== false
            || ! self::sessionId($session['id'] ?? null)) {
            throw new InvalidArgumentException('The signed Stripe event did not refer to a sandbox Checkout Session.');
        }
        $response['session_id'] = $session['id'];

        return $response;
    }

    private function session(array $body): array
    {
        $reference = $body['client_reference_id'] ?? null;
        $intent = $body['payment_intent'] ?? null;
        $amount = $body['amount_total'] ?? null;
        $status = $body['status'] ?? null;
        $paymentStatus = $body['payment_status'] ?? null;
        if (($body['object'] ?? null) !== 'checkout.session' || ($body['livemode'] ?? null) !== false
            || ($body['mode'] ?? null) !== 'payment' || ($body['currency'] ?? null) !== 'pkr'
            || ! self::sessionId($body['id'] ?? null) || ! self::reference($reference)
            || ($body['metadata']['sms_payment_attempt'] ?? null) !== $reference
            || ! is_int($amount) || $amount < 1 || $amount > 99999999
            || ! in_array($status, ['open', 'complete', 'expired'], true)
            || ! in_array($paymentStatus, ['paid', 'unpaid'], true)
            || ($intent !== null && ! self::prefixId($intent, 'pi_'))
            || ($paymentStatus === 'paid' && ($status !== 'complete' || $intent === null))) {
            throw new RuntimeException('Stripe did not return a valid sandbox Checkout Session.');
        }

        return [
            'session_id' => $body['id'],
            'reference' => $reference,
            'amount_paisa' => $amount,
            'currency' => 'PKR',
            'status' => $status,
            'payment_status' => $paymentStatus,
            'payment_intent_id' => $intent,
        ];
    }

    private function requireEnabled(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Stripe sandbox is disabled or not configured.');
        }
    }

    private function http(): PendingRequest
    {
        return Http::withBasicAuth((string) config('stripe_sandbox.secret_key'), '')->acceptJson()
            ->withHeaders(['Stripe-Version' => self::API_VERSION])
            ->connectTimeout(5)->timeout(12)->withoutRedirecting();
    }

    private function object(Response $response): array
    {
        // Do not throw provider payloads, identifiers, URLs, request data or credentials.
        if (! $response->successful() || ! is_array($result = $response->json())) {
            throw new RuntimeException('Stripe could not verify this sandbox request.');
        }

        return $result;
    }

    private function returnUrl(string $url): bool
    {
        $where = strlen($url) <= 2048 && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
        $front = parse_url((string) config('sms.frontend_url'));
        if ($where === false || $front === false || isset($where['user']) || isset($where['pass'])
            || isset($where['fragment']) || ! isset($where['scheme'], $where['host'], $front['scheme'], $front['host'])
            || ($where['path'] ?? null) !== '/family') {
            return false;
        }
        $scheme = strtolower($where['scheme']);
        $host = strtolower($where['host']);
        if (($scheme !== 'https' && ($scheme !== 'http' || ! in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)))
            || $scheme !== strtolower($front['scheme']) || $host !== strtolower($front['host'])) {
            return false;
        }

        return ($where['port'] ?? ($scheme === 'https' ? 443 : 80)) === ($front['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    private function checkoutUrl(string $url, string $sessionId): bool
    {
        $where = strlen($url) <= 4096 && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;

        return $where !== false && ($where['scheme'] ?? null) === 'https' && ($where['host'] ?? null) === self::CHECKOUT_HOST
            && (! isset($where['port']) || $where['port'] === 443) && ! isset($where['user']) && ! isset($where['pass']) && ! isset($where['query'])
            && in_array($where['path'] ?? null, ['/c/pay/'.$sessionId, '/g/pay/'.$sessionId, '/pay/'.$sessionId], true);
    }

    private static function sessionId(mixed $value): bool
    {
        return self::prefixId($value, 'cs_test_');
    }

    private static function prefixId(mixed $value, string $prefix): bool
    {
        return is_string($value) && preg_match('/\A'.preg_quote($prefix, '/').'[A-Za-z0-9]{1,190}\z/D', $value) === 1;
    }

    private static function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $value) === 1;
    }
}
