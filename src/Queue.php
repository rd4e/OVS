<?php
declare(strict_types=1);

namespace Ovs;

/**
 * Job queue in tbl_ovs_queue (MySQL 8 / MariaDB 10.6+, needs FOR UPDATE SKIP LOCKED).
 *
 * A job with the same queue name and dedupe key can only be pending or processing once,
 * so the same order can be queued again after its previous job has finished.
 */
final class Queue
{
    /** A job that is still "processing" after this time is considered crashed and picked up again. */
    private const LOCK_TIMEOUT_SECONDS = 900;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return bool false if an identical job is already waiting or running
     */
    public function push(
        string $queueName,
        array $payload,
        ?string $dedupeKey = null,
        int $delaySeconds = 0,
        int $maxAttempts = 5
    ): bool {
        $sql = <<<SQL
INSERT INTO tbl_ovs_queue (queue_name, payload, dedupe_key, status, attempts, max_attempts, available_at)
VALUES (:queue_name, :payload, :dedupe_key, 'pending', 0, :max_attempts, UTC_TIMESTAMP() + INTERVAL :delay_seconds SECOND)
ON DUPLICATE KEY UPDATE id = id
SQL;

        return $this->db->exec($sql, [
            'queue_name' => $queueName,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'dedupe_key' => $dedupeKey,
            'max_attempts' => $maxAttempts,
            'delay_seconds' => max(0, $delaySeconds),
        ]) > 0;
    }

    /**
     * Takes the next due job and marks it as processing. Counts the attempt right away,
     * so a job whose worker crashed is not retried forever.
     *
     * @return array{id: int, queue_name: string, payload: array, attempts: int, max_attempts: int}|null
     */
    public function reserve(string $queueName): ?array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();

        try {
            $sql = <<<SQL
SELECT id, queue_name, payload, attempts, max_attempts
FROM tbl_ovs_queue
WHERE queue_name = :queue_name
  AND (
        (status = 'pending' AND available_at <= UTC_TIMESTAMP())
     OR (status = 'processing' AND locked_at < UTC_TIMESTAMP() - INTERVAL :lock_timeout SECOND)
  )
ORDER BY available_at, id
LIMIT 1
FOR UPDATE SKIP LOCKED
SQL;

            $job = $this->db->record($sql, [
                'queue_name' => $queueName,
                'lock_timeout' => self::LOCK_TIMEOUT_SECONDS,
            ]);

            if ($job === null) {
                $pdo->commit();

                return null;
            }

            $this->db->exec(
                "UPDATE tbl_ovs_queue
                 SET status = 'processing', attempts = attempts + 1, locked_at = UTC_TIMESTAMP()
                 WHERE id = :id",
                ['id' => $job['id']]
            );

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }

        return [
            'id' => (int) $job['id'],
            'queue_name' => (string) $job['queue_name'],
            'payload' => json_decode((string) $job['payload'], true, 512, JSON_THROW_ON_ERROR),
            'attempts' => (int) $job['attempts'] + 1,
            'max_attempts' => (int) $job['max_attempts'],
        ];
    }

    public function markDone(int $jobId): void
    {
        $this->db->exec(
            "UPDATE tbl_ovs_queue
             SET status = 'done', processed_at = UTC_TIMESTAMP(), locked_at = NULL, last_error = NULL
             WHERE id = :id",
            ['id' => $jobId]
        );
    }

    /**
     * Puts a failed job back with a growing delay, or marks it as failed after the last attempt.
     *
     * @param int $attempts the attempts including the one that just failed, as reserve() returned it
     */
    public function release(int $jobId, int $attempts, int $maxAttempts, string $errorMessage): void
    {
        $error = mb_substr($errorMessage, 0, 4000);

        if ($attempts >= $maxAttempts) {
            $this->db->exec(
                "UPDATE tbl_ovs_queue
                 SET status = 'failed', locked_at = NULL, processed_at = UTC_TIMESTAMP(), last_error = :last_error
                 WHERE id = :id",
                ['id' => $jobId, 'last_error' => $error]
            );

            return;
        }

        $this->db->exec(
            "UPDATE tbl_ovs_queue
             SET status = 'pending', locked_at = NULL, last_error = :last_error,
                 available_at = UTC_TIMESTAMP() + INTERVAL :delay_seconds SECOND
             WHERE id = :id",
            [
                'id' => $jobId,
                'last_error' => $error,
                'delay_seconds' => $this->backoffSeconds($attempts),
            ]
        );
    }

    private function backoffSeconds(int $attempts): int
    {
        return match ($attempts) {
            1 => 60,
            2 => 300,
            3 => 900,
            4 => 3600,
            default => 21600,
        };
    }
}
