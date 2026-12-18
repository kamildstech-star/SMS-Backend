<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as StripeRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PhaseElevenStripeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private const SECRET = 'whsec_TestSyntheticProofOnly012345';

    private const SESSION = 'cs_test_SyntheticOnly1234';

    private const INTENT = 'pi_SyntheticOnly1234';

    private School $school;

    private User $admin;

    private User $parent;

    private User $unrelated;

    private int $student;

    private int $invoice;

    private string $reference;

    private bool $paid = false;

    private ?int $checkoutFailure = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173', 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(now()->setDate(2028, 7, 20)->setTime(8, 0));
        $this->school = AccessCatalog::initialize();
        config(['stripe_sandbox.enabled' => true, 'stripe_sandbox.school_id' => $this->school->id,
            'stripe_sandbox.secret_key' => 'sk_test_SyntheticFixtureNotAKey0123456', 'stripe_sandbox.webhook_secret' => self::SECRET]);
        $this->admin = $this->actor('office', Role::ADMINISTRATOR);
        $this->parent = $this->actor('parent', 'parent');
        $this->unrelated = $this->actor('other', 'parent');
        $this->sign($this->admin);
        $this->student = $this->make('/students', ['name' => 'Fictional Stripe pupil', 'date_of_birth' => '2016-10-01']);
        $year = $this->make('/academics/years', ['code' => 'ST2028', 'name' => 'Fictional school year', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $class = $this->make('/academics/classes', ['code' => 'G6', 'name' => 'Fictional grade']);
        $level = $this->make('/academics/year-classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $this->make('/academics/sections', ['year_id' => $year, 'year_class_id' => $level, 'code' => 'A', 'name' => 'Fictional section']);
        $this->make('/academics/terms', ['year_id' => $year, 'code' => 'T1', 'name' => 'Fictional terms', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $this->postJson(self::API.'/academics/years/'.$year.'/activate', ['expected_current_year_id' => null])->assertOk();
        $this->make('/students/'.$this->student.'/enrollments', ['year_id' => $year, 'year_class_id' => $level, 'section_id' => $section, 'starts_on' => '2027-08-01']);
        $guardian = $this->make('/guardians', ['name' => 'Fictional Stripe guardian']);
        $path = '/students/'.$this->student.'/guardians';
        $link = $this->make($path, ['guardian_id' => $guardian, 'relationship' => 'Guardian']);
        $this->postJson(self::API.$path.'/'.$link.'/verify', ['reason' => 'Synthetic verified school record', 'method' => 'school_record'])->assertOk();
        $this->make('/portal-identities', ['user_id' => $this->parent->id, 'guardian_id' => $guardian, 'reason' => 'Synthetic in-person identity']);
        $head = $this->make('/fee-heads', ['name' => 'Fictional tuition', 'code' => 'TEST-TUITION']);
        $this->make('/fee-structures', ['year_id' => $year, 'year_class_id' => $level, 'name' => 'Fictional fee plan',
            'starts_on' => '2027-08-01', 'late_fee_paisa' => 0, 'items' => [['fee_head_id' => $head, 'amount_paisa' => 420000]]]);
        $batch = ['year_id' => $year, 'month' => '2028-07', 'cutoff_on' => '2028-07-01', 'due_on' => '2028-07-25'];
        $url = self::API.'/fee-invoices/generate';
        $token = $this->postJson($url, $batch + ['mode' => 'preview'])->assertOk()->json('data.preview_token');
        $this->invoice = (int) $this->postJson($url, $batch + ['mode' => 'issue', 'preview_token' => $token])->assertCreated()->json('data.invoice_ids.0');

        Http::preventStrayRequests();
        Http::fake(function (StripeRequest $request) {
            if ($request->method() === 'POST' && $request->url() === 'https://api.stripe.com/v1/checkout/sessions') {
                $data = $request->data();
                $this->reference = $data['client_reference_id'];
                $this->assertSame($this->reference, $data['metadata']['sms_payment_attempt']);
                $this->assertSame('420000', (string) $data['line_items'][0]['price_data']['unit_amount']);
                $this->assertStringNotContainsString('Fictional Stripe pupil', $request->body());
                if ($this->checkoutFailure !== null) {
                    $code = $this->checkoutFailure;
                    $this->checkoutFailure = null;

                    return Http::response([], $code);
                }

                return Http::response($this->sessionPayload());
            }
            if ($request->url() === 'https://api.stripe.com/v1/checkout/sessions/'.self::SESSION) {
                return Http::response($this->sessionPayload());
            }
            if ($request->url() === 'https://api.stripe.com/v1/payment_intents/'.self::INTENT) {
                return Http::response(['id' => self::INTENT, 'object' => 'payment_intent', 'livemode' => false,
                    'currency' => 'pkr', 'status' => 'succeeded', 'amount' => 420000, 'amount_received' => 420000]);
            }
            $this->fail('An unexpected provider request was sent.');
        });
    }

    public function test_current_verified_parent_checkout_and_authoritative_signed_confirmation_are_test_only(): void
    {
        $this->sign($this->unrelated);
        $this->postJson($this->checkout(), ['request_key' => (string) Str::uuid()])->assertNotFound();
        Http::assertNothingSent();

        $this->sign($this->parent);
        $this->getJson($this->history())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.eligible_invoices.0.balance_paisa', 420000);
        $key = (string) Str::uuid();
        $first = $this->postJson($this->checkout(), ['request_key' => $key])->assertCreated()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.checkout_url', 'https://checkout.stripe.com/c/pay/'.self::SESSION)->json('data.id');
        $this->postJson($this->checkout(), ['request_key' => $key])->assertOk()->assertJsonPath('data.id', $first);
        $this->postJson($this->checkout(), ['request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.id', $first);
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('checkout.stripe.com', DB::table('stripe_test_attempts')->value('encrypted_checkout_url'));
        $this->signed('evt_SyntheticProof', valid: false)->assertBadRequest();
        $this->signed('evt_LiveCannotApply', live: true)->assertBadRequest();
        $this->getJson($this->history().'?stripe_test=success')->assertOk()->assertJsonPath('data.attempts.0.status', 'open');
        $this->signed('evt_UnpaidEvent', type: 'checkout.session.async_payment_succeeded')->assertOk();
        $this->assertDatabaseCount('stripe_test_fee_outcomes', 0);

        $this->paid = true;
        $this->signed('evt_SyntheticProof')->assertOk();
        $this->signed('evt_SyntheticProof')->assertOk();
        $this->signed('evt_SecondType', type: 'checkout.session.async_payment_succeeded')->assertOk();
        $this->assertDatabaseCount('stripe_test_fee_outcomes', 1);
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'balance_paisa' => 420000]);
        $result = $this->getJson($this->history())->assertOk()->assertJsonPath('data.attempts.0.status', 'simulated')
            ->assertJsonPath('data.attempts.0.outcome.simulated_balance_paisa', 0)
            ->assertJsonPath('data.attempts.0.checkout_url', null)->assertJsonCount(0, 'data.eligible_invoices');
        $this->assertStringStartsWith('TST-', $result->json('data.attempts.0.outcome.receipt_no'));
        $this->getJson(self::API.'/stripe-sandbox/reconciliation')->assertForbidden();
        $this->sign($this->admin);
        $this->getJson(self::API.'/stripe-sandbox/reconciliation')->assertOk()
            ->assertJsonPath('totals.simulated_paisa', 420000)->assertJsonPath('data.0.checkout_url', null);
    }

    public function test_capture_after_real_settlement_is_unapplied_and_disabled_mode_cannot_start_checkout(): void
    {
        $this->sign($this->parent);
        config(['stripe_sandbox.enabled' => false]);
        $this->getJson($this->history())->assertOk()->assertJsonPath('data.enabled', false);
        $this->postJson($this->checkout(), ['request_key' => (string) Str::uuid()])->assertNotFound();
        Http::assertNothingSent();
        config(['stripe_sandbox.enabled' => true]);
        $key = (string) Str::uuid();
        $this->checkoutFailure = 503;
        $this->postJson($this->checkout(), ['request_key' => $key])->assertServiceUnavailable();
        $this->assertDatabaseCount('stripe_test_attempts', 1);
        $this->postJson($this->checkout(), ['request_key' => $key])->assertOk()->assertJsonPath('data.status', 'open');
        $calls = Http::recorded();
        $this->assertSame($calls[0][0]->header('Idempotency-Key'), $calls[1][0]->header('Idempotency-Key'));

        $this->sign($this->admin);
        $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => 0])->assertCreated();
        $this->postJson(self::API.'/fee-payments', ['method' => 'cash', 'student_id' => $this->student, 'amount_paisa' => 420000,
            'client_key' => (string) Str::uuid(), 'allocations' => [['invoice_id' => $this->invoice, 'amount_paisa' => 420000]]])->assertCreated();
        $before = DB::table('fee_payments')->orderBy('id')->get()->toJson();
        $this->paid = true;
        $this->signed('evt_ManualPaidBeforeCapture')->assertOk();
        $this->signed('evt_ManualPaidBeforeCapture')->assertOk();
        $this->assertSame($before, DB::table('fee_payments')->orderBy('id')->get()->toJson());
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'balance_paisa' => 0]);
        $this->assertDatabaseCount('stripe_test_fee_outcomes', 1);
        $this->getJson(self::API.'/stripe-sandbox/reconciliation?status=unapplied')->assertOk()
            ->assertJsonPath('totals.unapplied_paisa', 420000)->assertJsonPath('data.0.outcome.reason', 'invoice_changed')
            ->assertJsonPath('data.0.outcome.receipt_no', null);
    }

    private function sessionPayload(): array
    {
        return ['id' => self::SESSION, 'object' => 'checkout.session', 'mode' => 'payment', 'livemode' => false,
            'client_reference_id' => $this->reference, 'metadata' => ['sms_payment_attempt' => $this->reference],
            'currency' => 'pkr', 'amount_total' => 420000, 'status' => $this->paid ? 'complete' : 'open',
            'payment_status' => $this->paid ? 'paid' : 'unpaid', 'payment_intent' => $this->paid ? self::INTENT : null,
            'url' => 'https://checkout.stripe.com/c/pay/'.self::SESSION];
    }

    private function signed(string $id, string $type = 'checkout.session.completed', bool $valid = true, bool $live = false): TestResponse
    {
        $payload = json_encode(['object' => 'event', 'id' => $id, 'type' => $type, 'livemode' => $live,
            'data' => ['object' => ['object' => 'checkout.session', 'id' => self::SESSION, 'livemode' => $live]]], JSON_THROW_ON_ERROR);
        $ts = now()->getTimestamp();
        $hmac = hash_hmac('sha256', $ts.'.'.$payload, $valid ? self::SECRET : 'wrong synthetic secret');

        return $this->call('POST', self::API.'/stripe-sandbox/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$ts},v1={$hmac}",
        ], $payload);
    }

    private function actor(string $name, string $role): User
    {
        $account = $this->school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@stripe-phase11.example.test',
            'password' => 'Synthetic strong passphrase only!', 'is_active' => true])->refresh();
        $account->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $account;
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $user->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }

    private function make(string $path, array $data): int
    {
        return (int) $this->postJson(self::API.$path, $data)->assertCreated()->json('data.id');
    }

    private function history(): string
    {
        return self::API.'/portal/children/'.$this->student.'/stripe-payments';
    }

    private function checkout(): string
    {
        return $this->history().'/'.$this->invoice;
    }
}
