<?php

namespace App\Core;

/**
 * Session management wrapper.
 */
class Session
{
    /** @var bool */
    private static $started = false;

    /** @var int */
    private static $lifetime = 7200;

    /** @var bool */
    private static $secure = false;

    /** @var string */
    private static $samesite = 'Lax';

    /**
     * Determine whether the current request is over HTTPS.
     *
     * @return bool
     */
    public static function isHttps()
    {
        if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        // X-Forwarded-Proto is only believed when it comes from a configured reverse proxy
        // (TRUSTED_PROXIES); any client can send the header itself.
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            $trusted = config('rate_limit.trusted_proxies', []);
            if (!empty($trusted) && in_array($_SERVER['REMOTE_ADDR'] ?? '', $trusted, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Start the session if not already started and enforce idle expiration.
     *
     * @param int       $lifetime Session lifetime in seconds
     * @param bool|null $secure   Force Secure cookie flag (null = auto-detect HTTPS)
     * @param string    $samesite SameSite attribute ('Lax', 'Strict', or 'None')
     * @return void
     */
    public static function start($lifetime = 7200, $secure = null, $samesite = 'Lax')
    {
        if (self::$started) {
            return;
        }

        self::$lifetime = max(60, (int)$lifetime);
        self::$secure = ($secure === null) ? self::isHttps() : (bool)$secure;
        self::$samesite = in_array($samesite, ['Lax', 'Strict', 'None'], true) ? $samesite : 'Lax';

        if (session_status() === PHP_SESSION_NONE) {
            if (!headers_sent()) {
                @ini_set('session.cookie_httponly', '1');
                @ini_set('session.cookie_secure', self::$secure ? '1' : '0');
                @ini_set('session.use_strict_mode', '1');
                @ini_set('session.use_only_cookies', '1');
                @ini_set('session.gc_maxlifetime', (string)self::$lifetime);

                if (PHP_VERSION_ID >= 70300) {
                    @session_set_cookie_params([
                        'lifetime' => self::$lifetime,
                        'path'     => '/',
                        'domain'   => '',
                        'secure'   => self::$secure,
                        'httponly' => true,
                        'samesite' => self::$samesite,
                    ]);
                } else {
                    // PHP 7.1/7.2 SameSite workaround via path parameter
                    @session_set_cookie_params(
                        self::$lifetime,
                        '/; samesite=' . self::$samesite,
                        '',
                        self::$secure,
                        true
                    );
                }
            }

            @session_start();
            if (!isset($_SESSION)) {
                $_SESSION = [];
            }
        }

        self::$started = true;

        // Enforce deterministic server-side idle expiration
        $now = time();
        if (isset($_SESSION['_last_activity']) && ($now - (int)$_SESSION['_last_activity']) > self::$lifetime) {
            self::destroy();
            self::start(self::$lifetime, self::$secure, self::$samesite);
            return;
        }
        $_SESSION['_last_activity'] = $now;
    }

    /**
     * Get a session value.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get($key, $default = null)
    {
        return $_SESSION[$key] ?? $default;
    }

    /**
     * Set a session value.
     *
     * @param string $key
     * @param mixed $value
     * @return void
     */
    public static function set($key, $value)
    {
        $_SESSION[$key] = $value;
    }

    /**
     * Check if a session key exists.
     *
     * @param string $key
     * @return bool
     */
    public static function has($key)
    {
        return isset($_SESSION[$key]);
    }

    /**
     * Remove a session value.
     *
     * @param string $key
     * @return void
     */
    public static function remove($key)
    {
        unset($_SESSION[$key]);
    }

    /**
     * Get and remove a value (flash data).
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function flash($key, $default = null)
    {
        $value = self::get($key, $default);
        self::remove($key);
        return $value;
    }

    /**
     * Regenerate the session ID (call after authentication).
     *
     * @return void
     */
    public static function regenerate()
    {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
    }

    /**
     * Destroy the session and clear the session cookie.
     *
     * @return void
     */
    public static function destroy()
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            if (PHP_VERSION_ID >= 70300) {
                setcookie(session_name(), '', [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'] ?: '/',
                    'domain'   => $params['domain'] ?: '',
                    'secure'   => (bool)($params['secure'] ?? self::$secure),
                    'httponly' => true,
                    'samesite' => $params['samesite'] ?? self::$samesite,
                ]);
            } else {
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'] ?: '/',
                    $params['domain'] ?: '',
                    (bool)($params['secure'] ?? self::$secure),
                    true
                );
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_destroy();
        }
        self::$started = false;
    }
}
