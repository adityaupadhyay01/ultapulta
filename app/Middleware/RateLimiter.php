<?php

namespace App\Middleware;

use App\Core\Database;

/**
 * Sliding-window rate limiter backed by the rate_limits table.
 *
 * Two keying modes:
 *  - by client IP (default, $subject = null): counts hits from this IP for the action;
 *  - by subject (e.g. RateLimiter::accountKey($email)): counts hits for that subject
 *    from ANY IP, so distributing attempts across addresses does not help.
 */
class RateLimiter
{
    /**
     * Check whether another attempt is allowed.
     *
     * @param string      $action        Action identifier (e.g. 'login', 'invite')
     * @param int         $maxAttempts   Maximum attempts allowed in the window
     * @param int         $windowSeconds Window length in seconds
     * @param string|null $subject       Non-IP key, or null to key by client IP
     * @return bool True if allowed, false if rate limited
     */
    public static function check($action, $maxAttempts, $windowSeconds, $subject = null)
    {
        $db = Database::connection();
        $windowStart = date('Y-m-d H:i:s', time() - (int)$windowSeconds);

        // Clean old entries for this action (keeps the table small)
        $stmt = $db->prepare('DELETE FROM rate_limits WHERE action = ? AND window_start < ?');
        $stmt->execute([$action, $windowStart]);

        if ($subject === null) {
            $stmt = $db->prepare(
                "SELECT SUM(attempts) AS total FROM rate_limits
                 WHERE ip_address = ? AND subject = '' AND action = ? AND window_start >= ?"
            );
            $stmt->execute([getClientIp(), $action, $windowStart]);
        } else {
            $stmt = $db->prepare(
                'SELECT SUM(attempts) AS total FROM rate_limits
                 WHERE subject = ? AND action = ? AND window_start >= ?'
            );
            $stmt->execute([(string)$subject, $action, $windowStart]);
        }

        $result = $stmt->fetch();
        $total = (int)($result['total'] ?? 0);

        return $total < (int)$maxAttempts;
    }

    /**
     * Record an attempt.
     *
     * @param string      $action
     * @param string|null $subject Non-IP key, or null to key by client IP
     * @return void
     */
    public static function hit($action, $subject = null)
    {
        $db = Database::connection();
        $stmt = $db->prepare(
            'INSERT INTO rate_limits (ip_address, subject, action, attempts, window_start)
             VALUES (?, ?, ?, 1, ?)'
        );
        $stmt->execute([getClientIp(), $subject === null ? '' : (string)$subject, $action, date('Y-m-d H:i:s')]);
    }

    /**
     * Clear recorded attempts.
     *
     * @param string      $action
     * @param string|null $subject Clear this subject's attempts, or null for this IP's
     * @return void
     */
    public static function clear($action, $subject = null)
    {
        $db = Database::connection();

        if ($subject === null) {
            $stmt = $db->prepare("DELETE FROM rate_limits WHERE ip_address = ? AND subject = '' AND action = ?");
            $stmt->execute([getClientIp(), $action]);
        } else {
            $stmt = $db->prepare('DELETE FROM rate_limits WHERE subject = ? AND action = ?');
            $stmt->execute([(string)$subject, $action]);
        }
    }

    /**
     * Rate-limit subject for an account identified by email.
     *
     * Hashed so the table never stores email addresses. Fits VARCHAR(64).
     *
     * @param string $email
     * @return string
     */
    public static function accountKey($email)
    {
        return 'acct:' . substr(hash('sha256', strtolower(trim((string)$email))), 0, 48);
    }
}
