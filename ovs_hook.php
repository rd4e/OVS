<?php
declare(strict_types=1);

/**
 * OVS webhook, called by a PlentyONE flow when an order status is changed to 4.1 or 5.
 *
 *   GET or POST /ovs/hook?token=<OVS_TOKEN>&orderId=<plenty order id>
 *
 * The token can also be sent as header "X-OVS-Token". The hook only queues the order and
 * answers right away; the validation runs in ovs_worker.php.
 */

use Ovs\Config;
use Ovs\Db;
use Ovs\Log;
use Ovs\Queue;
use Ovs\Response;

require __DIR__ . '/bootstrap.php';

const OVS_QUEUE_ORDER = 'ovs.order';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    Response::error('Method Not Allowed', 405, ['Allow' => 'GET, POST']);
}

// POST may come as form data or as JSON body
$input = $_POST;
if ($method === 'POST' && $input === []) {
    $json = json_decode(file_get_contents('php://input') ?: '', true);
    $input = is_array($json) ? $json : [];
}
$input += $_GET;

$expectedToken = Config::get('OVS_TOKEN');
if ($expectedToken === '') {
    Log::error('Hook: OVS_TOKEN is not configured.');
    Response::error('Server misconfigured', 500);
}

$token = (string) ($_SERVER['HTTP_X_OVS_TOKEN'] ?? $input['token'] ?? '');
if (!hash_equals($expectedToken, $token)) {
    Log::warning('Hook: invalid token.', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
    Response::error('Forbidden', 403);
}

$orderId = (string) ($input['orderId'] ?? $input['order_id'] ?? '');
if (!ctype_digit($orderId) || (int) $orderId <= 0) {
    Response::error('Missing or invalid orderId', 400);
}
$orderId = (int) $orderId;

try {
    $queued = (new Queue(Db::connect()))->push(
        OVS_QUEUE_ORDER,
        ['orderId' => $orderId],
        'order:' . $orderId,
        Config::int('OVS_QUEUE_DELAY', 0)
    );
} catch (\Throwable $e) {
    Log::error('Hook: could not queue order.', ['orderId' => $orderId, 'error' => $e->getMessage()]);
    // non-2xx, so the flow in Plenty shows the call as failed
    Response::error('Could not queue order', 500);
}

Log::info($queued ? 'Hook: order queued.' : 'Hook: order already queued.', ['orderId' => $orderId]);

Response::json(['ok' => true, 'orderId' => $orderId, 'queued' => $queued]);
