<?php

declare(strict_types=1);

/**
 * A payment webhook endpoint, start to finish.
 *
 * The order of the first three steps is the point of the example:
 * verify the signature, then build the key, then guard the work. Parsing the
 * body before the signature check means acting on data from whoever found the
 * URL; guarding after the work means guarding nothing.
 */

use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\PdoStore;

require __DIR__ . '/../vendor/autoload.php';

$rawBody = file_get_contents('php://input') ?: '';

// 1. Signature first, before the body is trusted enough to be parsed.
if (!signatureIsValid($rawBody, getallheaders())) {
    http_response_code(401);
    echo json_encode(['error' => 'bad signature']);

    return;
}

$payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

// 2. The identity comes from the provider. A locally generated id would be
//    different on every delivery, and every retry would look like a new event.
$key = new RequestKey('payme', (string) $payload['params']['id']);

$pdo = new PDO('mysql:host=localhost;dbname=shop;charset=utf8mb4', 'user', 'secret', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$guard = new IdempotencyGuard(new PdoStore($pdo));

try {
    // 3. Everything that changes data lives inside the closure.
    $outcome = $guard->run($key, static function () use ($pdo, $payload): string {
        $pdo->beginTransaction();

        try {
            markOrderPaid($pdo, (int) $payload['params']['account']['order_id']);
            recordPayment($pdo, $payload);
            $pdo->commit();
        } catch (Throwable $failure) {
            $pdo->rollBack();

            throw $failure;
        }

        return json_encode(['result' => ['state' => 2]], JSON_THROW_ON_ERROR);
    });

    // A replay returns the same body the first delivery got, so the provider
    // sees a consistent answer no matter how many times it asks.
    if ($outcome->isReplay) {
        error_log(sprintf('[payme] duplicate delivery of %s, replaying', (string) $key));
    }

    http_response_code(200);
    echo $outcome->response;
} catch (RequestInProgress) {
    // Another worker holds this delivery. Nothing is written yet, so saying
    // "done" would be a lie — ask the provider to come back instead.
    http_response_code(409);
    echo json_encode(['error' => 'in progress']);
} catch (Throwable $failure) {
    // The receipt is already marked failed, so the next delivery will retry.
    error_log(sprintf('[payme] %s failed: %s', (string) $key, $failure->getMessage()));
    http_response_code(500);
    echo json_encode(['error' => 'internal']);
}
