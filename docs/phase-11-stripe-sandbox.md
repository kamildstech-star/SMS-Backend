# Phase 11 payment slice: Stripe Checkout sandbox

This feature is for a **disposable SMS database with fictional records**. It is
disabled by default, hard-disabled outside `local` or `testing`, and deliberately
requires a sandbox-only Stripe key and signing secret. Do not test against a
real school's database or enter actual card or student information. This branch
does not add public admissions, live merchant support, provider payouts or refunds.

## Configure a sandbox test

1. Check out matching `phase-11-stripe-sandbox` frontend and backend branches.
   Use the usual local Vue/Vite + Laravel/PHP 8.2 setup, a fresh disposable SQLite
   or MySQL database, and a stable test application key. Run `php artisan migrate`.
2. Use a [Stripe Sandbox](https://docs.stripe.com/sandboxes) and configure the
   following **only in the backend local .env**, using your own sandbox values.
   Never put keys in Vue, Git, screenshots, chat, or the actual school environment.

   ```dotenv
   APP_ENV=local
   FRONTEND_URL=http://127.0.0.1:5173
   SMS_STRIPE_TEST_ENABLED=true
   SMS_STRIPE_TEST_SCHOOL_ID=
   SMS_STRIPE_TEST_SECRET_KEY=
   SMS_STRIPE_TEST_WEBHOOK_SECRET=
   ```

   Set the school ID to the fictional school in this disposable database.
   The API key must be a sandbox secret or appropriately restricted test key.
   When using the Stripe CLI, forward only to the local test backend:
   `stripe listen --forward-to http://127.0.0.1:8000/api/v1/stripe-sandbox/webhook`.
   Take the signing secret from that test listener. See the [Stripe testing guide](https://docs.stripe.com/testing)
   and [signature verification](https://docs.stripe.com/webhooks/signature). If
   Laravel configuration was cached, clear it locally and restart the server.
3. Create a fictional unpaid PKR invoice, link a verified fictional parent and
   choose a Stripe test checkout under **School fees**. Enter a
   [Stripe-provided test card](https://docs.stripe.com/testing#cards) on Stripe's
   hosted page only. The browser's return is neutral; wait for the signed event
   and the server's separate verification. Test receipts are labeled `TST-`.
4. A permitted staff user can open **Stripe sandbox reconciliation** to review
   simulated and unapplied amounts. The actual school invoice, cash/bank
   collections, regular balances and receipts are unchanged even in this test.
   The invoice's test projection is shown separately, not as a paid school bill.

## Design and evidence boundaries

- The server finds the invoice through the currently verified parent's child and
  calculates the PKR amount from the authoritative fee ledger. An HTTP retry
  reuses an attempt UUID and Stripe idempotency key. There is at most one active
  test checkout per invoice. An unconfirmed start is retried against the same
  request, never silently replaced after the safe retry window.
- Input from the browser return never counts as payment evidence. The webhook
  signature binds the unchanged request body with a bounded timestamp; an
  independent Stripe API read verifies the test Checkout Session and succeeded
  PaymentIntent before the app records a simulated outcome.
- If a manual payment, invoice adjustment, or access revocation happens after
  the checkout opens, a later confirmed Stripe test capture is recorded once as
  **unapplied for review**. It does not create a second fee receipt, mark actual
  fees paid, or auto-refund. Duplicate/out-of-order events cannot undo a stored
  outcome. Stripe retries safely if a transient verification error occurs.
- Configuration alone is not live approval. No production switching is
  implemented. A merchant must separately confirm eligibility, available
  presentment/settlement currencies, safeguards, finance exception handling
  and reporting before an independently approved future live integration.
