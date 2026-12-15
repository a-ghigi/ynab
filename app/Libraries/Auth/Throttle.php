<?php

namespace App\Libraries\Auth;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;

/**
 * Counts events (failed logins, reset requests) per bucket in a sliding window.
 * Bucket values (IPs, emails) are stored hashed.
 */
class Throttle
{
    private const TABLE = 'auth_throttle';

    /** Rows older than this are deleted: longer than any window in Config\Auth. */
    private const KEEP_SECONDS = 86400;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Builds a bucket name: "login-ip" + ["1.2.3.4"] → "login-ip:<sha256>".
     */
    public static function bucket(string $name, string ...$values): string
    {
        return $name . ':' . hash('sha256', implode("\0", $values));
    }

    /**
     * Seconds to wait before the next attempt is allowed, 0 if allowed now.
     *
     * @param array<string, array{0: int, 1: int}> $limits bucket => [max, seconds]
     */
    public function retryAfter(array $limits): int
    {
        $now  = Time::now()->getTimestamp();
        $wait = 0;

        foreach ($limits as $bucket => [$max, $seconds]) {
            $rows = $this->db->table(self::TABLE)
                ->select('created_at')
                ->where('bucket', $bucket)
                ->where('created_at >=', date('Y-m-d H:i:s', $now - $seconds))
                ->orderBy('created_at', 'DESC')
                ->limit(1, $max - 1)   // the max-th most recent attempt
                ->get()->getResultArray();

            if ($rows !== []) {
                $wait = max($wait, strtotime($rows[0]['created_at']) + $seconds - $now, 1);
            }
        }

        return $wait;
    }

    /**
     * @param list<string> $buckets
     */
    public function hit(array $buckets): void
    {
        $now = Time::now()->getTimestamp();

        foreach ($buckets as $bucket) {
            $this->db->table(self::TABLE)->insert(['bucket' => $bucket, 'created_at' => date('Y-m-d H:i:s', $now)]);
        }

        // keep the table small
        if (random_int(1, 50) === 1) {
            $this->db->table(self::TABLE)->where('created_at <', date('Y-m-d H:i:s', $now - self::KEEP_SECONDS))->delete();
        }
    }

    /**
     * @param list<string> $buckets
     */
    public function clear(array $buckets): void
    {
        if ($buckets !== []) {
            $this->db->table(self::TABLE)->whereIn('bucket', $buckets)->delete();
        }
    }
}
