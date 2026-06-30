# mizancore/baas-laravel

Laravel integration for the [MizanCore BaaS PHP SDK](https://github.com/mizanCoreNg/baas-sdk-php).
Adds a service provider, publishable config, a `MizanBaas` facade, and a
webhook-signature verification middleware. Laravel 10/11/12.

> This integration wraps the `mizancore/baas-sdk` package, whose `generated/`
> client is produced from the BaaS OpenAPI spec — do not hand-edit generated code.

---

## 1. What is MizanCore BaaS?

**MizanCore is the licensed bank that sits underneath your app.** You build the
product — the slick mobile wallet, the payroll tool, the savings app — and we
provide the regulated banking rails behind it: real bank accounts, real account
numbers (NUBANs), inbound transfers over NIBSS, outbound withdrawals, balances,
statements, and KYC. Your customers think they're banking with **you**; in
reality you're standing on a CBN-regulated core banking platform that handles the
ledger, the compliance, and the settlement. This package is the Laravel-friendly
way to talk to that platform.

Throughout this guide we'll use a running example: a fintech called **PayLite**
onboarding a customer named **Amaka**.

---

## 2. Install + configure

```bash
# 1. Require (pulls in mizancore/baas-sdk automatically).
composer require mizancore/baas-laravel

# 2. Set env.
MIZANCORE_BAAS_API_KEY=pk_test_xxx
MIZANCORE_BAAS_ENV=test
MIZANCORE_BAAS_WEBHOOK_SECRET=whsec_xxx
MIZANCORE_BAAS_TENANT_ID=world.test.localhost   # optional, non-prod

# 3. (Optional) publish config.
php artisan vendor:publish --tag=mizancore-baas-config
```

```php
// 4. Use the facade (resolves the configured MizanBaasClient singleton).
use MizanCore\BaasLaravel\Facades\MizanBaas;
use MizanCore\BaasSdk\Generated\Api\BaaSVirtualAccountsApi;

$accounts = MizanBaas::api(BaaSVirtualAccountsApi::class);
$result = $accounts->virtualAccountCreate(/* ... */);
```

```php
// 5. Protect your inbound webhook route with the middleware alias.
//    It reads the RAW body + X-Webhook-Signature and aborts 401 on mismatch.
Route::post('/webhooks/mizancore', WebhookController::class)
    ->middleware('mizan.webhook');
```

Service provider, config, facade, and middleware alias are auto-discovered.

### Config keys (`config/mizancore-baas.php`)

| Key | Env | Default | What it is |
|---|---|---|---|
| `api_key` | `MIZANCORE_BAAS_API_KEY` | — | Your secret key, sent as the `X-API-Key` header on every request. |
| `environment` | `MIZANCORE_BAAS_ENV` | `test` | `test` or `live`. Selects the base URL. |
| `base_url` | — | derived | Override the API base URL if you need to. |
| `webhook_secret` | `MIZANCORE_BAAS_WEBHOOK_SECRET` | — | Shared secret used to verify inbound webhook signatures. |
| `tenant_id` | `MIZANCORE_BAAS_TENANT_ID` | — | Your tenant identifier (non-prod convenience). |

### Base URLs

| Environment | Base URL |
|---|---|
| `test` | `https://test-api.mizancore.ng/api/v1` |
| `live` | `https://api.mizancore.ng/api/v1` |

> **Money is always in KOBO.** ₦1 = 100 kobo. ₦5,000 is `500000`. There are no
> decimals anywhere in the API. Burn this into your brain now and you'll never
> have a 100×-off bug.

---

## 3. Where does the money live? (read this first)

Before any code, understand **whose balance is whose**. MizanCore supports two
operating models and two settlement modes. This single decision shapes every
balance and withdrawal call you make.

### Operating models

- **MANAGED** — Each of your customers gets a **real, ring-fenced account** that
  MizanCore individually tracks. Amaka's money is Amaka's money, segregated on
  our core. This is the model used throughout this guide.
- **LICENSED** — You hold your own banking licence and run a **pooled wallet**;
  MizanCore is plumbing. You own the per-customer ledger entirely.

### Settlement modes (per-partner, default `pooled`)

- **POOLED** — Every inbound credit **sweeps into your single settlement pool**.
  MizanCore keeps a sub-ledger so it knows which customer a credit belonged to,
  but the cash all lands in one float. **You** are responsible for tracking
  per-customer balances on your side. An inbound credit that can't be attributed
  to a known customer is **rejected** (we won't silently keep unattributed money).
- **VA_HELD / MANAGED** — A **reserved** virtual account (standard or corporate)
  **keeps its own balance** (`balance_kobo`), fully segregated on its own ledger
  account. No sweeping for those. **Important:** `va_held` does **not** mean
  *every* virtual account holds its own balance — it segregates only the
  reserved (standard/corporate) VAs. A **one-time** VA **always sweeps** to your
  settlement pool, even on a `va_held` partner (see "Virtual account types" below).

### Virtual account types

A virtual account (VA) is a bank account number you hand out to collect money.
There are three kinds, and the kind decides KYC, whether it expires, what amount
it accepts, and — crucially — **where the money lands**:

- **`standard`** — an individual's account. Requires **BVN or NIN**.
  Permanent / **reserved** (assigned to one person). Accepts **any amount**.
- **`corporate`** — a company's account. Requires an **RC number + a director's
  BVN**. Permanent / **reserved**. Accepts **any amount**.
- **`one_time`** — a disposable, **no-KYC** account number (you just supply a
  name) for collecting a **single** payment. Typically **exact-amount** (it only
  accepts the amount you asked for) and it can **expire** (`expires_at`). Think of
  the checkout line "Pay N5,000 to account 90xxxxxxxx" — Amaka pays once, the
  money lands in **your settlement pool**, and that number is done (after the
  payment or once it expires). A one-time VA has **no ledger account of its own**,
  so it can never hold a balance.

#### Where an inbound credit lands (routing matrix)

| VA type | `pooled` mode | `va_held` mode |
|---|---|---|
| `standard` / `corporate` (reserved) | → your settlement pool | → **its own VA balance** (segregated) |
| `one_time` | → your settlement pool | → your settlement pool (**always**) |

So a reserved VA on a `va_held` partner is the **only** combination where the VA
holds its own balance. Everything else sweeps to your settlement float — which is
why an unattributable pooled credit (one we can't map to a known customer) is
**rejected**.

### The bucket picture

```mermaid
flowchart TB
    subgraph POOLED["POOLED settlement"]
        direction TB
        A1["Amaka pays in N5,000"] --> P[("Your ONE<br/>settlement pool")]
        B1["Bola pays in N3,000"] --> P
        P -.->|"MizanCore sub-ledger<br/>remembers who's who"| L1["Amaka owes-you 5,000<br/>Bola owes-you 3,000"]
    end

    subgraph SEG["VA_HELD / MANAGED settlement"]
        direction TB
        A2["Amaka pays in N5,000"] --> AB[("Amaka's account<br/>balance_kobo = 500000")]
        B2["Bola pays in N3,000"] --> BB[("Bola's account<br/>balance_kobo = 300000")]
    end
```

### Cheat sheet

| Question | POOLED | VA_HELD / MANAGED |
|---|---|---|
| Where does an inbound credit land? | Your one settlement pool | The specific customer's account |
| Who tracks per-customer balances? | **You** (MizanCore keeps a sub-ledger) | MizanCore (`balance_kobo` per account) |
| What is a customer's balance? | What your books say | `balance_kobo` on the managed account |
| What does `GET /baas/balance` return? | Your **partner settlement float** (not a customer) | Your partner settlement float (not a customer) |
| Withdrawal debits what? | The settlement pool | The pool, or a specific VA via `source_account` |
| Unattributed inbound credit? | **Rejected** | Lands on the targeted VA |

> **Key gotcha:** `GET /baas/balance` is **your float**, never a customer's
> balance. A customer's balance is `balance_kobo` on their managed account (see §6).

---

## 4. The end-to-end lifecycle

Here's the whole journey for one customer, start to finish:

```mermaid
flowchart LR
    O["1. Onboard<br/>customer"] --> C["2. Record<br/>consent"]
    C --> A["3. Open<br/>account"]
    A --> N["account_number<br/>issued"]
    N --> IN["4. Money IN<br/>(NIP credit, webhook)"]
    IN --> BAL["5. Check<br/>balance"]
    BAL --> OUT["6. Money OUT<br/>(withdrawal)"]
    OUT --> ST["7. Statement"]
```

Each numbered step has a worked example in §6.

---

## 5. Swimlane diagrams

These show **who talks to whom** at each step. Participants: **Your App**
(PayLite), **MizanCore API**, **NIBSS/Bank** (the inter-bank rails), and the
**Customer** (Amaka) where relevant.

### (a) Onboarding a customer

```mermaid
sequenceDiagram
    participant Cust as Customer Amaka
    participant App as Your App PayLite
    participant MC as MizanCore API

    Cust->>App: Signs up, provides BVN/NIN + details
    App->>MC: POST managed customer (BVN, NIN, name, tier)
    MC->>MC: KYC + screening
    MC-->>App: customer_id
    App->>MC: POST consent (scopes, expiry)
    MC-->>App: consent recorded
    App->>MC: POST open managed account (product_id)
    MC-->>App: account_number + balance_kobo (0)
    App-->>Cust: "Your account number is 90xxxxxxxx"
```

### (b) Money IN — inbound NIP credit via webhook

```mermaid
sequenceDiagram
    participant Payer as Sender any bank
    participant NIBSS as NIBSS Bank
    participant MC as MizanCore API
    participant App as Your App PayLite

    Payer->>NIBSS: Transfer N5,000 to Amaka's NUBAN
    NIBSS->>MC: NIP inward credit
    MC->>MC: Attribute to Amaka (reject if unattributed in POOLED)
    MC->>MC: Credit settlement pool or VA balance
    MC->>App: POST webhook baas.nip_inward.received (signed, kobo)
    App->>App: Verify signature, credit Amaka in your books
    App-->>MC: 200 OK
```

### (c) Checking balance

```mermaid
sequenceDiagram
    participant App as Your App PayLite
    participant MC as MizanCore API

    Note over App,MC: A customer's balance = balance_kobo on their managed account
    App->>MC: GET managed accounts for customer_id
    MC-->>App: accounts[] each with balance_kobo
    Note over App: GET /baas/balance is your SETTLEMENT FLOAT, not a customer
```

### (d) Money OUT — withdrawal (pooled + va_held)

```mermaid
sequenceDiagram
    participant App as Your App PayLite
    participant MC as MizanCore API
    participant NIBSS as NIBSS Bank

    App->>MC: POST withdrawal (amount, destination_account, bank, narration)
    Note over App,MC: POOLED debits settlement pool. VA_HELD adds source_account
    MC->>MC: Debit pool or source VA
    MC->>NIBSS: NIP outward transfer
    NIBSS-->>MC: Accepted / settled
    MC-->>App: withdrawal accepted (ref)
    Note over App,MC: Final settlement confirmed by webhook
```

---

## 6. Worked examples (the typed flow)

All calls go through the **X-API-Key plane** via `MizanBaas::api(...)`, which
returns a typed API class from the SDK. Money is in kobo. The SDK auto-adds an
`Idempotency-Key` on writes and retries `429`/`5xx` for you.

Throughout, `$tenant` is your tenant id (e.g. `config('mizancore-baas.tenant_id')`).

### Step 1 — Onboard a managed customer

```php
use MizanCore\BaasLaravel\Facades\MizanBaas;
use MizanCore\BaasSdk\Generated\Api\DeveloperPortalManagedCustomersApi;
use MizanCore\BaasSdk\Generated\Model\OnboardManagedCustomerRequest;

$tenant = config('mizancore-baas.tenant_id');

$customers = MizanBaas::api(DeveloperPortalManagedCustomersApi::class);

$request = new OnboardManagedCustomerRequest([
    'bvn'                => '22200011122',
    'nin'                => '11122233344',
    'first_name'         => 'Amaka',
    'last_name'          => 'Okafor',
    'phone'              => '08030000000',
    'email'              => 'amaka@example.com',
    'date_of_birth'      => new \DateTime('1994-05-12'),
    'gender'             => 'female',
    'address'            => '12 Marina Road, Lagos',
    'tier'               => 2,
    'customer_reference' => 'paylite-amaka-001', // YOUR id for Amaka
]);

// Pass an idempotency key so a retry never double-creates Amaka.
$customer = $customers->managedCustomerStore(
    $tenant,
    'onboard-amaka-001',  // idempotencyKey (nullable)
    $request,
);

$customerId = $customer->getId();
```

### Step 2 — Record consent

Amaka must consent to the data you'll access on her behalf.

```php
use MizanCore\BaasSdk\Generated\Api\DeveloperPortalConsentsApi;
use MizanCore\BaasSdk\Generated\Model\RecordConsentRequest;

$consents = MizanBaas::api(DeveloperPortalConsentsApi::class);

$consents->partnerConsentRecord($tenant, null, new RecordConsentRequest([
    'customer_reference' => 'paylite-amaka-001',
    'consent_type'       => 'data_access',
    'scope'              => ['ACCOUNT_DETAILS', 'TRANSACTION_HISTORY'],
    'expires_at'         => new \DateTime('+1 year'),
    'source_reference'   => 'paylite-consent-amaka-001',
]));
```

### Step 3 — Open a managed account

```php
use MizanCore\BaasSdk\Generated\Api\DeveloperPortalManagedAccountsApi;
use MizanCore\BaasSdk\Generated\Model\OpenManagedAccountRequest;

$accounts = MizanBaas::api(DeveloperPortalManagedAccountsApi::class);

$account = $accounts->managedAccountStore(
    $customerId,
    $tenant,
    null, // idempotencyKey
    new OpenManagedAccountRequest([
        'product_id' => 'savings-tier-2',
        'nickname'   => 'Amaka Savings',
    ]),
);

$accountNumber  = $account->getAccountNumber(); // 10-digit NUBAN
$openingBalance = $account->getBalanceKobo();   // 0
```

### Step 4 — Money in

You don't *call* anything for money-in: a sender transfers to Amaka's NUBAN over
NIBSS, MizanCore attributes and credits it, then **POSTs you a webhook**
(`baas.nip_inward.received`). See §7 for the handler.

### Step 5 — Check a customer's balance

A customer's balance is `balance_kobo` on their managed account — list the
customer's accounts and read it.

```php
$list = $accounts->managedAccountIndex($customerId, $tenant);

foreach ($list->getData() as $acct) {
    $balanceKobo  = $acct->getBalanceKobo();        // e.g. 500000
    $balanceNaira = $balanceKobo / 100;             // 5000.00 (display only)
}
```

> Do **not** use `GET /baas/balance` for this — that's your settlement float,
> not a customer's balance.

### Step 6 — Money out (withdrawal)

```php
use MizanCore\BaasSdk\Generated\Api\BaaSWithdrawalsApi;
use MizanCore\BaasSdk\Generated\Model\InitiateWithdrawalRequest;

$withdrawals = MizanBaas::api(BaaSWithdrawalsApi::class);

$withdrawals->store(new InitiateWithdrawalRequest([
    'amount'              => 250000,        // N2,500 in kobo
    'destination_account' => '0123456789',  // 10-digit NUBAN
    'destination_bank'    => '058',          // 3-char bank code
    'narration'           => 'Amaka cashout',
]));
// POOLED: this debits your settlement pool.
```

**va_held mode** — to debit a *specific* customer's VA instead of the pool, add
`source_account` (that VA's NUBAN). This field is only meaningful in `va_held`
mode:

```php
$withdrawals->store(new InitiateWithdrawalRequest([
    'amount'              => 250000,
    'destination_account' => '0123456789',
    'destination_bank'    => '058',
    'narration'           => 'Amaka cashout',
    'source_account'      => $amakaNuban, // available in va_held mode
]));
```

### Step 7 — Statement

```php
use MizanCore\BaasSdk\Generated\Api\DeveloperPortalManagedStatementsApi;

$statements = MizanBaas::api(DeveloperPortalManagedStatementsApi::class);

$statement = $statements->managedCustomerStatementShow($accountId, $tenant);

$currentBalance = $statement->getAccount()->getCurrentBalanceKobo();
foreach ($statement->getTransactions() as $txn) {
    // each entry's amount is in kobo
}
```

### Fees (cost-only price list)

```php
// GET /baas/fees -> your cost-only price list.
$fees = MizanBaas::get('/baas/fees');
// Keys: va_creation, nip_inward, nip_outward, monthly_subscription, kyc_bvn, kyc_nin
```

> The fees endpoint shows **your cost only**. It never exposes MizanCore's
> internal revenue split.

### Untyped escape hatches

When you just want raw access:

```php
$res = MizanBaas::get('/baas/fees', ['some' => 'query']);
$res = MizanBaas::post('/some/path', ['body' => 'here'], 'my-idempotency-key');
```

---

## 7. Webhooks

MizanCore POSTs events to **your** URL. Each request is signed with **HMAC-SHA256**
in the `X-Webhook-Signature` header, computed over the **raw request body** using
your `webhook_secret`. Protect the route with the `mizan.webhook` middleware — it
reads the raw body + header + configured secret and aborts **401** on mismatch.

> **Raw-body warning:** the signature is over the *exact bytes* of the body. Do
> not let any middleware re-encode or pretty-print JSON before verification, and
> read the raw body (`$request->getContent()`), not a re-serialized array.

### Route

```php
use App\Http\Controllers\MizanWebhookController;

Route::post('/webhooks/mizancore', MizanWebhookController::class)
    ->middleware('mizan.webhook');
```

### Verified handler

By the time your controller runs, the `mizan.webhook` middleware has already
verified the signature (or returned 401), so you can trust the payload.

```php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MizanWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $event = $request->json()->all();

        switch ($event['type'] ?? null) {
            case 'baas.nip_inward.received':
                // Money arrived. Amounts are in KOBO.
                $amountKobo  = $event['data']['amount_kobo'] ?? 0;
                $customerRef = $event['data']['customer_reference'] ?? null;
                // Credit the customer in YOUR books (especially in POOLED mode).
                break;

            // handle other event types...
        }

        return response('', 200); // ack quickly; do heavy work on a queue
    }
}
```

---

## 8. Error handling + idempotency

The SDK throws **typed exceptions**. Catch the specific ones you care about.

```php
use MizanCore\BaasSdk\Exception\BaasAuthError;        // 401 / 403
use MizanCore\BaasSdk\Exception\BaasValidationError;  // 422 (->errors)
use MizanCore\BaasSdk\Exception\BaasRateLimitError;   // 429
use MizanCore\BaasSdk\Exception\BaasApiError;         // base / other

try {
    $customer = $customers->managedCustomerStore($tenant, 'onboard-amaka-001', $request);
} catch (BaasValidationError $e) {
    // Field-level validation problems.
    $fieldErrors = $e->errors; // e.g. ['bvn' => ['The bvn is invalid.']]
    return back()->withErrors($fieldErrors);
} catch (BaasAuthError $e) {
    // Bad/expired API key, or insufficient scope.
    report($e);
    abort(503, 'Banking provider auth failed');
} catch (BaasRateLimitError $e) {
    // The SDK already retried; you hit a hard limit. Back off and try later.
    return response('Slow down', 429);
} catch (BaasApiError $e) {
    // Anything else from the API.
    report($e);
    abort(502, 'Banking provider error');
}
```

> **Idempotency & retries:** the SDK automatically adds an `Idempotency-Key` to
> write requests and transparently retries `429` and `5xx` responses. Still, pass
> your **own** stable idempotency key (like `onboard-amaka-001`) on critical
> writes so that *your* retry — after a timeout you never saw the response to —
> safely returns the original result instead of creating a duplicate.

---

## 9. Reference tables

### Key endpoints / methods

| Step | Typed API + method | Notes |
|---|---|---|
| Onboard customer | `DeveloperPortalManagedCustomersApi::managedCustomerStore` | Body `OnboardManagedCustomerRequest` |
| Record consent | `DeveloperPortalConsentsApi::partnerConsentRecord` | Body `RecordConsentRequest` |
| Open account | `DeveloperPortalManagedAccountsApi::managedAccountStore` | Returns `account_number` + `balance_kobo` |
| List accounts / balance | `DeveloperPortalManagedAccountsApi::managedAccountIndex` | `balance_kobo` = customer balance |
| Statement | `DeveloperPortalManagedStatementsApi::managedCustomerStatementShow` | `current_balance_kobo` + transactions |
| Withdrawal | `BaaSWithdrawalsApi::store` | `InitiateWithdrawalRequest`; `source_account` in va_held |
| Fees | `GET /baas/fees` | Cost-only price list |
| Settlement float | `GET /baas/balance` | **Partner float**, NOT a customer balance |

### Consent scopes

| Scope | Grants |
|---|---|
| `ACCOUNT_DETAILS` | Read account number, nickname, balance |
| `TRANSACTION_HISTORY` | Read statement / transaction history |

### Fee keys (`GET /baas/fees`)

`va_creation`, `nip_inward`, `nip_outward`, `monthly_subscription`, `kyc_bvn`, `kyc_nin`

### Error codes

| Exception | HTTP | Meaning |
|---|---|---|
| `BaasAuthError` | 401 / 403 | Bad API key or insufficient scope |
| `BaasValidationError` | 422 | Field validation failed — read `->errors` |
| `BaasRateLimitError` | 429 | Rate limited (SDK already retried) |
| `BaasApiError` | other | Generic API error (base class) |

### Webhook events

| Event | Meaning |
|---|---|
| `baas.nip_inward.received` | Money arrived for a customer (amount in **kobo**) |

### Reminders

- **Money is in KOBO.** N1 = 100 kobo. Divide by 100 only for display.
- **Auth header** is `X-API-Key` (set from `api_key`).
- **A customer's balance** = `balance_kobo` on their managed account.
- **`GET /baas/balance`** = your settlement float, not a customer.
- **POOLED**: you track per-customer balances; unattributed credits are rejected.
- **VA_HELD / MANAGED**: each **reserved** (standard/corporate) VA holds its own
  `balance_kobo`; **one-time VAs always sweep** to your settlement pool.
