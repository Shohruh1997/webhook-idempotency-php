<div align="center">

# 🔁 webhook-idempotency

**At-most-once webhook execution — no matter how many times the provider retries delivery**

[![Packagist Version](https://img.shields.io/packagist/v/ecomdev-uz/webhook-idempotency?style=for-the-badge&logo=packagist&logoColor=white)](https://packagist.org/packages/ecomdev-uz/webhook-idempotency)
[![PHP](https://img.shields.io/badge/PHP-8.1_→_8.4-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-22c55e?style=for-the-badge)](LICENSE)
[![Tests](https://github.com/Shohruh1997/webhook-idempotency-php/actions/workflows/tests.yml/badge.svg)](https://github.com/Shohruh1997/webhook-idempotency-php/actions/workflows/tests.yml)

![Dependencies](https://img.shields.io/badge/runtime_dependencies-0-6366f1?style=flat-square)
![PHPStan](https://img.shields.io/badge/PHPStan-level_8-4F46E5?style=flat-square)
![Storage](https://img.shields.io/badge/storage-MySQL_·_SQLite-4479A1?style=flat-square)
![Tests](https://img.shields.io/badge/PHPUnit_%2B_standalone-passing-8b5cf6?style=flat-square)

[🇷🇺 Версия на русском](README.ru.md)

</div>

---

## 💥 What Breaks Without It

A webhook provider retries delivery whenever it does not receive an acknowledgement in time. Network hiccups, container restarts, or a handler taking 31 seconds instead of 30 — the same event arrives again. And again.

Without idempotency protection, this causes **double crediting**: a subscription paid twice, duplicate orders, and ledger mismatches that end up being reconciled manually against bank statements.

> The provider decides **how many times to deliver** an event.
> You decide **how many times it mutates your data**.
> Those are two different numbers, and this library exists to keep them separate.

---

## ⚡ Quick Example

```php
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\PdoStore;

$guard = new IdempotencyGuard(new PdoStore($pdo));

$outcome = $guard->run(
    new RequestKey('payme', $payload['params']['id']),
    function () use ($pdo, $payload): string {
        // Everything that mutates state lives inside this closure.
        markOrderPaid($pdo, $payload['params']['account']['order_id']);

        return json_encode(['result' => ['state' => 2]]);
    }
);

http_response_code(200);
echo $outcome->response;   // on duplicate delivery: exact saved response, closure did not run
```

See a complete endpoint example with signature verification and a DB transaction in
[`examples/payment-webhook.php`](examples/payment-webhook.php).

---

## 🔄 Receipt Lifecycle

```mermaid
%%{init: {'theme':'base','themeVariables':{'fontFamily':'ui-sans-serif,-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif','fontSize':'15px','textColor':'#1e1b4b','lineColor':'#4338ca','primaryColor':'#e0e7ff','primaryTextColor':'#1e1b4b','primaryBorderColor':'#4338ca','secondaryColor':'#ede9fe','tertiaryColor':'#f5f3ff','mainBkg':'#c7d2fe','nodeBorder':'#4338ca','nodeTextColor':'#1e1b4b','edgeLabelBackground':'#e0e7ff','attributeBackgroundColorOdd':'#eef2ff','attributeBackgroundColorEven':'#e0e7ff','noteBkgColor':'#fef3c7','noteTextColor':'#1a1a1a','noteBorderColor':'#b45309','clusterBkg':'#f5f3ff','clusterBorder':'#4338ca','labelBoxBkgColor':'#e0e7ff','labelBoxBorderColor':'#4338ca','labelTextColor':'#1e1b4b','actorBkg':'#c7d2fe','actorBorder':'#4338ca','actorTextColor':'#1e1b4b','actorLineColor':'#4338ca','signalColor':'#4338ca','signalTextColor':'#1e1b4b','sequenceNumberColor':'#ffffff','activationBkgColor':'#ddd6fe','activationBorderColor':'#4338ca','transitionColor':'#4338ca','transitionLabelColor':'#1e1b4b','stateBkg':'#c7d2fe','stateLabelColor':'#1e1b4b','altBackground':'#f5f3ff','compositeBackground':'#f5f3ff','compositeBorder':'#4338ca','compositeTitleBackground':'#e0e7ff','specialStateColor':'#4338ca','innerEndBackground':'#4338ca'}}}%%
stateDiagram-v2
    [*] --> processing: INSERT succeeded, delivery claimed
    processing --> completed: handler returned response
    processing --> failed: handler threw exception
    failed --> processing: next retry attempts again
    processing --> processing: claim expired, worker crashed
    completed --> [*]: duplicate receives stored response

    note right of completed
        No transition exits completed.
        A delayed webhook cannot roll back
        an already confirmed payment.
    end note
```

State only moves forward. A `completed → processing` transition is impossible regardless of incoming payload — the easiest mistake to avoid when handlers blindly overwrite statuses.

---

## 🧩 How Duplicate Delivery Is Handled

```mermaid
%%{init: {'theme':'base','themeVariables':{'fontFamily':'ui-sans-serif,-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif','fontSize':'15px','textColor':'#1e1b4b','lineColor':'#4338ca','primaryColor':'#e0e7ff','primaryTextColor':'#1e1b4b','primaryBorderColor':'#4338ca','secondaryColor':'#ede9fe','tertiaryColor':'#f5f3ff','mainBkg':'#c7d2fe','nodeBorder':'#4338ca','nodeTextColor':'#1e1b4b','edgeLabelBackground':'#e0e7ff','attributeBackgroundColorOdd':'#eef2ff','attributeBackgroundColorEven':'#e0e7ff','noteBkgColor':'#fef3c7','noteTextColor':'#1a1a1a','noteBorderColor':'#b45309','clusterBkg':'#f5f3ff','clusterBorder':'#4338ca','labelBoxBkgColor':'#e0e7ff','labelBoxBorderColor':'#4338ca','labelTextColor':'#1e1b4b','actorBkg':'#c7d2fe','actorBorder':'#4338ca','actorTextColor':'#1e1b4b','actorLineColor':'#4338ca','signalColor':'#4338ca','signalTextColor':'#1e1b4b','sequenceNumberColor':'#ffffff','activationBkgColor':'#ddd6fe','activationBorderColor':'#4338ca','transitionColor':'#4338ca','transitionLabelColor':'#1e1b4b','stateBkg':'#c7d2fe','stateLabelColor':'#1e1b4b','altBackground':'#f5f3ff','compositeBackground':'#f5f3ff','compositeBorder':'#4338ca','compositeTitleBackground':'#e0e7ff','specialStateColor':'#4338ca','innerEndBackground':'#4338ca'}}}%%
sequenceDiagram
    autonumber
    participant P as Provider
    participant G as IdempotencyGuard
    participant DB as Receipts Table
    participant H as Your Handler

    P->>G: callback (id = A)
    G->>DB: INSERT (provider, A)
    DB-->>G: inserted
    G->>H: execute
    H-->>G: response
    G->>DB: status = completed, save response
    G-->>P: 200 OK

    Note over P,G: response lost in transit

    P->>G: retry callback (id = A)
    G->>DB: INSERT (provider, A)
    DB-->>G: UNIQUE constraint violation
    G->>DB: SELECT receipt
    DB-->>G: completed + stored response
    G-->>P: 200 OK, handler skipped
```

**The database rejects the second insert, not application code.** A naive *"SELECT first, then INSERT if missing"* check loses race conditions: two concurrent deliveries arriving within the same millisecond both pass `SELECT` and both execute.

---

## 📐 Three Core Principles

<table>
<tr>
<td width="33%" valign="top">

### 1️⃣ Schema-Level Uniqueness

`UNIQUE (provider, external_id)` enforced by the database table, not in PHP. Application-level checks lose race conditions; a unique index never does.

</td>
<td width="33%" valign="top">

### 2️⃣ Provider-Supplied Key

Use transaction ID, `update_id`, or `event_id`. Locally generated IDs change on every delivery, making retries look like brand-new events.

</td>
<td width="33%" valign="top">

### 3️⃣ Replay 200 on Duplicates

Returning an error on a duplicate forces the provider to keep retrying until it hits its limit and flags the payment as failed.

</td>
</tr>
</table>

---

## 🚧 Handling Crashed Workers (Stale Claim Takeover)

If a worker is killed during deployment or crashes mid-request, the receipt stays in `processing` — without a takeover rule, that event would stay locked forever.

```php
// Claims are considered stale after 300 seconds by default.
$guard = new IdempotencyGuard($store, new SystemClock(), staleAfterSeconds: 600);
```

Set the threshold **above your slowest real run**, not above the average: too low and two workers run the same job; too high and a crashed delivery waits unnecessarily long for retry takeover.

While a claim is still fresh, a concurrent worker receives `RequestInProgress`. Do **not** respond with `200` in that case: changes are not committed yet, and `200` would tell the provider delivery succeeded. Return `409` or `503` so the provider retries later.

---

## 📚 API

| Class | Purpose |
|---|---|
| `IdempotencyGuard` | `run(RequestKey, callable)` — full flow: claim, execute, persist, replay |
| `RequestKey` | Delivery identity: provider + provider ID. Validates index length bounds |
| `Outcome` | `->response`, `->isReplay`, `->attempts` — what to return and log |
| `Receipt` | Persisted delivery state, including attempt count and error message |
| `PdoStore` | MySQL and SQLite storage over PDO |
| `InMemoryStore` | For unit tests and single-process workers — **not for php-fpm** |
| `Schema` | Table DDL generator for MySQL / SQLite |
| `RequestInProgress` | Thrown when another worker holds an active claim |

<details>
<summary><b>Additional Guard Methods</b></summary>

<br>

```php
// Check without claiming — for dashboards/logging, not instead of run().
$guard->alreadyHandled($key);

// Cleanup: remove completed receipts older than retention period.
$guard->purge(retentionDays: 30);
```

Keep retention **longer than your provider's retry window**. Purging a receipt while the provider can still retry makes the next retry look like a new event.

</details>

---

## 🗄️ Schema

```php
use Ecomdev\WebhookIdempotency\Store\Schema;

Schema::createTable($pdo);              // quick setup
Schema::statements('mysql');            // or export DDL into your migration
```

| Column | Type | Meaning |
|---|---|---|
| `provider` | `VARCHAR(160)` | Part of composite key: identical IDs from Payme and Click are distinct events |
| `external_id` | `VARCHAR(160)` | Delivery identifier supplied by the provider |
| `status` | `VARCHAR(16)` | `processing` · `completed` · `failed` |
| `response` | `MEDIUMTEXT` | Exact response body replayed verbatim on duplicates |
| `attempts` | `INT` | Also acts as optimistic lock during stale claim takeover |
| `claimed_at` | `DATETIME` | Timestamp used for stale claim detection |
| `finished_at` | `DATETIME` | Timestamp used for retention purge |

Indexes: `UNIQUE (provider, external_id)`, `(status, claimed_at)`, `(finished_at)`.

---

## 📦 Installation

```bash
composer require ecomdev-uz/webhook-idempotency
```

Or via VCS repository before Packagist indexing:

```bash
composer config repositories.webhook-idempotency vcs https://github.com/Shohruh1997/webhook-idempotency-php
composer require ecomdev-uz/webhook-idempotency:dev-main
```

Requires PHP 8.1+, `ext-pdo`, `ext-json`. Zero runtime third-party dependencies.

---

## 🧪 Tests & Static Analysis

```bash
composer install
composer test          # PHPUnit suite
composer analyse       # PHPStan level 8
php tests/run.php      # standalone zero-dependency suite (68 assertions)
```

Every behavioral scenario runs **twice** — against `InMemoryStore` and against real SQLite via PDO, including the exact `UNIQUE` constraint violation at the core of the design.

GitHub Actions CI tests across PHP 8.1 · 8.2 · 8.3 · 8.4.

---

## 🚫 Out of Scope (By Design)

Clear boundaries matter more than feature bloat:

- **No signature verification.** Each provider has its own scheme; verification must run **before** parsing payloads and is independent of idempotency.
- **Does not manage your business transaction.** The claim deliberately lives outside your DB transaction so other connections see it immediately.
- **Does not parse payloads or know about orders.** Business logic stays in your closure; this library only answers *"should it run?"*.
- **Not a queue.** If processing is slow, dispatch a queued job inside the closure instead of blocking the webhook HTTP request.

---

## 🔗 Related Notes

- [payment-integration-notes](https://github.com/Shohruh1997/payment-integration-notes) — Payme, Click, Uzum: payment states, signatures, reconciliation
- [db-schema-notes](https://github.com/Shohruh1997/db-schema-notes) — Production DB schemas including transaction tables
- [telegram-bot-architecture-notes](https://github.com/Shohruh1997/telegram-bot-architecture-notes) — Duplicate update handling for Telegram bots

---

<div align="center">

**Shokhrukh Ruziev** · Backend Developer, Tashkent

[![Website](https://img.shields.io/badge/ecomdev.uz-6366f1?style=for-the-badge&logo=googlechrome&logoColor=white)](https://ecomdev.uz)
[![LinkedIn](https://img.shields.io/badge/LinkedIn-0A66C2?style=for-the-badge&logo=linkedin&logoColor=white)](https://www.linkedin.com/in/shokhrukh-ruziev-939714196)

MIT License

</div>
