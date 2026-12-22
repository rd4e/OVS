<?php
declare(strict_types=1);

/**
 * OVS worker: validates the orders queued by the hook. Command line only.
 *
 *   php ovs_worker.php                  process due jobs until the queue is empty or the
 *                                       time limit (OVS_WORKER_MAX_RUNTIME, default 50 s) is reached
 *   php ovs_worker.php --order=14581    validate one order right away and print the result,
 *                                       without queue and without saving (for testing)
 *
 * Run it from cron every minute; several workers can run at the same time.
 *   * * * * * php /var/www/clients/client1/web7/web/ovs/ovs_worker.php >> /var/www/clients/client1/web7/web/ovs/var/log/worker.log 2>&1
 */

use Ovs\Config;
use Ovs\Db;
use Ovs\FailureHandler;
use Ovs\Log;
use Ovs\Order;
use Ovs\OrderValidator;
use Ovs\PlentyClient;
use Ovs\Queue;
use Ovs\SuccessHandler;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

const OVS_QUEUE_ORDER = 'ovs.order';

$options = getopt('', ['order:']);

$db = Db::connect();
$plenty = new PlentyClient($db);
$validator = OrderValidator::create();
$failureHandler = new FailureHandler($plenty);
$successHandler = new SuccessHandler($plenty);

$loadOrder = static fn (int $orderId): Order => new Order($plenty->getOrder($orderId), $plenty->getCountryIsoCodes());

// test mode: one order, print only, nothing is changed in Plenty
if (isset($options['order'])) {
    $orderId = (int) $options['order'];
    $issues = $validator->validate($loadOrder($orderId));
    echo json_encode(['orderId' => $orderId, 'passed' => $issues === [], 'issues' => $issues], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit($issues === [] ? 0 : 1);
}

$queue = new Queue($db);
$deadline = time() + Config::int('OVS_WORKER_MAX_RUNTIME', 50);
$processed = 0;

while (time() < $deadline && ($job = $queue->reserve(OVS_QUEUE_ORDER)) !== null) {
    $orderId = (int) ($job['payload']['orderId'] ?? 0);

    try {
        if ($orderId <= 0) {
            throw new \RuntimeException('Job has no orderId.');
        }

        $order = $loadOrder($orderId);
        $issues = $validator->validate($order);

        $newStatus = $issues === []
            ? $successHandler->handle($order)
            : $failureHandler->handle($order, $issues);

        $db->exec(
            'INSERT INTO tbl_ovs_result (order_id, job_id, passed, issues) VALUES (:order_id, :job_id, :passed, :issues)',
            [
                'order_id' => $orderId,
                'job_id' => $job['id'],
                'passed' => $issues === [] ? 1 : 0,
                'issues' => json_encode($issues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]
        );

        $queue->markDone($job['id']);
        ++$processed;

        if ($issues === []) {
            Log::info('Order passed.', ['orderId' => $orderId, 'status' => $newStatus]);
        } else {
            Log::warning('Order has issues.', [
                'orderId' => $orderId,
                'status' => $newStatus,
                'issues' => array_column($issues, 'message'),
            ]);
        }
    } catch (\Throwable $e) {
        Log::error('Job failed.', [
            'jobId' => $job['id'],
            'orderId' => $orderId,
            'attempt' => $job['attempts'] . '/' . $job['max_attempts'],
            'error' => $e->getMessage(),
        ]);
        $queue->release($job['id'], $job['attempts'], $job['max_attempts'], $e->getMessage());
    }
}

if ($processed > 0) {
    Log::info('Worker finished.', ['processed' => $processed]);
}
