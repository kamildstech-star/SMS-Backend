<?php

namespace Tests\Feature;

use App\Domain\Payments\StripeSandbox;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class PhaseElevenStripeSandboxAdapterTest extends TestCase
{
    private const API = 'https://api.stripe.com/v1/checkout/sessions';

    private const INTENT = 'https://api.stripe.com/v1/payment_intents/pi_FictionalIntent';

    private const KEY = 'sk_test_FictionalFixtureOnly';

    private const SECRET = 'whsec_FictionalFixtureOnly';

    private const REFERENCE = '09b44cc3-8893-45d5-bf87-e612c4438a90';

    private const CALLBACK = 'http://127.0.0.1:5173/family?child=1&stripe_test=return';

    private const SESSION = 'cs_test_FictionalCheckout';

    private const URL = 'https://checkout.stripe.com/g/pay/'.self::SESSION.'#fictional';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2028-06-15T10:45:00Z'));
        config(['stripe_sandbox.enabled' => true, 'stripe_sandbox.secret_key' => self::KEY,
            'stripe_sandbox.webhook_secret' => self::SECRET, 'sms.frontend_url' => 'http://127.0.0.1:5173']);
        Http::preventStrayRequests();
    }

    public function test_create_checkout_sends_card_only_pkr_with_stable_idempotency_and_no_student_details(): void
    {
        $expiration = now()->addHour()->timestamp;
        Http::fake([self::API => Http::response($this->fixtureSession(), 200)]);
        $adapter = app(StripeSandbox::class);
        $expected = ['session_id' => self::SESSION, 'url' => self::URL];
        for ($retry = 0; $retry < 2; $retry++) {
            $this->assertSame($expected, $adapter->createCheckout(self::REFERENCE, 420000, self::CALLBACK, self::CALLBACK, $expiration));
        }
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(self::API, $request->url());
            $this->assertTrue($request->hasHeader('Stripe-Version', '2024-06-20'));
            $this->assertTrue($request->hasHeader('Authorization', 'Basic '.base64_encode(self::KEY.':')));
            $this->assertTrue($request->hasHeader('Idempotency-Key', 'sms-sandbox-checkout-'.self::REFERENCE));
            $this->assertTrue($request->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
            $data = $request->data();
            $this->assertSame('payment', $data['mode']);
            $this->assertArrayNotHasKey('payment_method_types', $data);
            $this->assertSame(['sms_payment_attempt' => self::REFERENCE], $data['metadata']);
            $this->assertSame('pkr', $data['line_items'][0]['price_data']['currency']);
            $this->assertSame($expiration, (int) $data['expires_at']);
            $this->assertSame(420000, (int) $data['line_items'][0]['price_data']['unit_amount']);
            $this->assertArrayNotHasKey('customer_email', $data);
            $this->assertArrayNotHasKey('customer', $data);
        }
    }

    public function test_retrieve_checkout_returns_only_authoritative_test_payment_evidence(): void
    {
        Http::fake([self::API.'/'.self::SESSION => Http::response($this->fixtureSession([
            'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_FictionalIntent',
            'customer_details' => ['email' => 'fictional@fixture.example.test'],
        ])), self::INTENT => Http::response($this->fixtureIntent())]);
        $this->assertSame([
            'session_id' => self::SESSION, 'reference' => self::REFERENCE, 'amount_paisa' => 420000,
            'currency' => 'PKR', 'status' => 'complete', 'payment_status' => 'paid', 'payment_intent_id' => 'pi_FictionalIntent',
            'amount_received_paisa' => 420000,
        ], app(StripeSandbox::class)->retrieveCheckout(self::SESSION));
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::API.'/'.self::SESSION);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::INTENT);
    }

    public function test_unpaid_checkout_does_not_query_intent_or_count_amount_as_received(): void
    {
        Http::fake([self::API.'/'.self::SESSION => Http::response($this->fixtureSession(['payment_intent' => 'pi_FictionalIntent']))]);
        $result = app(StripeSandbox::class)->retrieveCheckout(self::SESSION);
        $this->assertSame('unpaid', $result['payment_status']);
        $this->assertNull($result['amount_received_paisa']);
        Http::assertSentCount(1);
    }

    public static function invalidIntentData(): iterable
    {
        yield 'live intent' => [['livemode' => true]];
        yield 'different intent' => [['id' => 'pi_Different']];
        yield 'not succeeded' => [['status' => 'processing']];
        yield 'wrong currency' => [['currency' => 'usd']];
        yield 'wrong received amount' => [['amount_received' => 400000]];
        yield 'missing received amount' => [['amount_received' => null]];
        yield 'numeric text rather than integer' => [['amount_received' => '420000']];
        yield 'conflicting intent total' => [['amount' => 425000]];
    }

    #[DataProvider('invalidIntentData')]
    public function test_paid_checkout_requires_matching_succeeded_test_intent(array $overrides): void
    {
        Http::fake([
            self::API.'/'.self::SESSION => Http::response($this->fixtureSession([
                'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_FictionalIntent',
            ])),
            self::INTENT => Http::response($this->fixtureIntent($overrides)),
        ]);
        $this->expectException(RuntimeException::class);
        app(StripeSandbox::class)->retrieveCheckout(self::SESSION);
    }

    public function test_non_test_keys_and_production_fail_closed_without_http(): void
    {
        Http::fake();
        $adapter = app(StripeSandbox::class);
        config(['stripe_sandbox.secret_key' => 'sk_live_FictionalWrongMode']);
        $this->assertFalse($adapter->enabled());
        try {
            $adapter->createCheckout(self::REFERENCE, 420000, self::CALLBACK, self::CALLBACK);
            $this->fail('Live key should be refused.');
        } catch (RuntimeException $failure) {
            $this->assertStringNotContainsString('sk_live_', $failure->getMessage());
        }
        config(['stripe_sandbox.secret_key' => 'rk_test_FictionalLimitedKey']);
        $this->assertTrue($adapter->enabled());
        config(['stripe_sandbox.secret_key' => 'rkcs_test_FictionalClaimableSandboxKey']);
        $this->assertTrue($adapter->enabled());
        config(['stripe_sandbox.secret_key' => 'rkcs_live_FictionalWrongMode']);
        $this->assertFalse($adapter->enabled());
        config(['stripe_sandbox.secret_key' => 'rk_test_FictionalLimitedKey']);
        config(['stripe_sandbox.webhook_secret' => '']);
        $this->assertFalse($adapter->enabled());
        config(['stripe_sandbox.webhook_secret' => self::SECRET]);
        app()->detectEnvironment(fn () => 'production');
        $this->assertFalse($adapter->enabled());
        Http::assertNothingSent();
    }

    public function test_local_checkout_rejects_untrusted_return_urls_and_provider_redirects(): void
    {
        Http::fake([self::API => Http::response('', 302, ['Location' => 'https://not-stripe.example.test'])]);
        $adapter = app(StripeSandbox::class);
        foreach (['https://wrong-origin.example.test/family', 'http://127.0.0.1:5173/not-family',
            'http://user@127.0.0.1:5173/family', 'http://127.0.0.1:5173/family#fragment'] as $bad) {
            try {
                $adapter->createCheckout(self::REFERENCE, 420000, $bad, self::CALLBACK);
                $this->fail('Untrusted return URL reached Stripe.');
            } catch (InvalidArgumentException) {
                Http::assertNothingSent();
            }
        }
        $this->expectException(RuntimeException::class);
        $adapter->createCheckout(self::REFERENCE, 420000, self::CALLBACK, self::CALLBACK);
    }

    public function test_checkout_rejects_expiration_outside_stripes_create_window_without_egress(): void
    {
        Http::fake();
        foreach ([now()->addSeconds(1799)->timestamp, now()->addSeconds(86401)->timestamp] as $expires) {
            try {
                app(StripeSandbox::class)->createCheckout(self::REFERENCE, 420000, self::CALLBACK, self::CALLBACK, $expires);
                $this->fail('Checkout expiration is outside the documented bounds.');
            } catch (InvalidArgumentException) {
                Http::assertNothingSent();
            }
        }
    }

    public static function malformedCheckoutData(): iterable
    {
        yield 'provider live mode' => [['livemode' => true]];
        yield 'provider live session prefix' => [['id' => 'cs_live_Fictional']];
        yield 'mismatched integer amount' => [['amount_total' => 420001]];
        yield 'wrong currency' => [['currency' => 'usd']];
        yield 'untrusted hosted URL' => [['url' => 'https://checkout.stripe.com.wrong.example.test/c/pay/'.self::SESSION]];
        yield 'different hosted checkout ID' => [['url' => 'https://checkout.stripe.com/c/pay/cs_test_Different']];
        yield 'wrong mode' => [['mode' => 'subscription']];
        yield 'missing binding' => [['metadata' => []]];
    }

    #[DataProvider('malformedCheckoutData')]
    public function test_create_rejects_every_malformed_provider_response(array $overrides): void
    {
        Http::fake([self::API => Http::response($this->fixtureSession($overrides))]);
        $this->expectException(RuntimeException::class);
        app(StripeSandbox::class)->createCheckout(self::REFERENCE, 420000, self::CALLBACK, self::CALLBACK);
    }

    public function test_webhook_verifies_exact_raw_body_and_a_rotating_v1_signature_without_trusting_amount(): void
    {
        $adapter = app(StripeSandbox::class);
        $timestamp = now()->timestamp;
        $raw = json_encode($this->event(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $valid = hash_hmac('sha256', "$timestamp.$raw", self::SECRET);
        $this->assertSame(['event_id' => 'evt_FictionalEvent', 'type' => 'checkout.session.completed', 'session_id' => self::SESSION],
            $adapter->verifyWebhook($raw, 't='.$timestamp.',v0='.$valid.',v1='.str_repeat('1', 64).',v1='.$valid));

        $ignored = json_encode($this->event(['type' => 'charge.succeeded']), JSON_THROW_ON_ERROR);
        $this->assertSame(['event_id' => 'evt_FictionalEvent', 'type' => 'charge.succeeded', 'session_id' => null],
            $adapter->verifyWebhook($ignored, $this->signature($ignored, $timestamp)));
        Http::assertNothingSent();
    }

    public function test_bad_signature_tampering_stale_future_and_live_events_fail_closed(): void
    {
        $adapter = app(StripeSandbox::class);
        $now = now()->timestamp;
        $raw = json_encode($this->event(), JSON_THROW_ON_ERROR);
        $liveEvent = json_encode($this->event(['livemode' => true]), JSON_THROW_ON_ERROR);
        $badId = json_encode($this->event(['id' => ['untrusted']]), JSON_THROW_ON_ERROR);
        $badType = json_encode($this->event(['type' => ['untrusted']]), JSON_THROW_ON_ERROR);
        $liveSession = json_encode($this->event(['data' => ['object' => $this->fixtureSession(['livemode' => true])]]), JSON_THROW_ON_ERROR);
        $cases = [
            [$raw, 't='.$now.',v1='.str_repeat('a', 64)],
            [$raw.' ', $this->signature($raw, $now)],
            [$raw, $this->signature($raw, $now - 301)],
            [$raw, $this->signature($raw, $now + 301)],
            [$raw, $this->signature($raw, $now).',t='.$now],
            [$liveEvent, $this->signature($liveEvent, $now)],
            [$liveSession, $this->signature($liveSession, $now)],
            [$badId, $this->signature($badId, $now)],
            [$badType, $this->signature($badType, $now)],
            ['{', $this->signature('{', $now)],
        ];
        foreach ($cases as [$body, $signature]) {
            try {
                $adapter->verifyWebhook($body, $signature);
                $this->fail('An invalid webhook was accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    private function fixtureSession(array $overrides = []): array
    {
        return array_replace([
            'id' => self::SESSION, 'object' => 'checkout.session', 'livemode' => false, 'mode' => 'payment',
            'client_reference_id' => self::REFERENCE, 'metadata' => ['sms_payment_attempt' => self::REFERENCE],
            'currency' => 'pkr', 'amount_total' => 420000, 'status' => 'open', 'payment_status' => 'unpaid',
            'payment_intent' => null, 'url' => self::URL,
        ], $overrides);
    }

    private function fixtureIntent(array $overrides = []): array
    {
        return array_replace(['id' => 'pi_FictionalIntent', 'object' => 'payment_intent', 'livemode' => false,
            'status' => 'succeeded', 'currency' => 'pkr', 'amount' => 420000, 'amount_received' => 420000], $overrides);
    }

    private function event(array $overrides = []): array
    {
        return array_replace(['id' => 'evt_FictionalEvent', 'object' => 'event', 'type' => 'checkout.session.completed',
            'livemode' => false, 'data' => ['object' => $this->fixtureSession()]], $overrides);
    }

    private function signature(string $payload, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', "$timestamp.$payload", self::SECRET);
    }
}
