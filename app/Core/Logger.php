<?php

namespace App\Core;

/**
 * Minimal structured application logger.
 *
 * Writes one JSON object per line to a private log file (outside the web root).
 * Falls back to PHP's error_log() if the file cannot be written.
 *
 * Design rules:
 * - Logging must never break a request: every failure inside the logger is swallowed.
 * - Never log request bodies, passwords, CSRF tokens, or raw invitation tokens.
 * - Stack traces are built from file/line/function only (never call arguments),
 *   because arguments can contain credentials (e.g. Auth::attempt($email, $password)).
 *
 * Compatible with PHP 7.1+.
 */
class Logger
{
    /** @var array<string,int> */
    private static $levels = [
        'debug'    => 100,
        'info'     => 200,
        'warning'  => 300,
        'error'    => 400,
        'critical' => 500,
    ];

    /** @var string|null */
    private static $path = null;

    /** @var int */
    private static $minLevel = 200;

    /** @var string|null */
    private static $requestId = null;

    /**
     * Configure the log destination and minimum level.
     *
     * @param string|null $path     Absolute log file path (null = PHP error_log only)
     * @param string      $minLevel debug|info|warning|error|critical
     * @return void
     */
    public static function configure($path, $minLevel = 'info')
    {
        self::$path = ($path !== null && $path !== '') ? (string)$path : null;
        $minLevel = strtolower((string)$minLevel);
        self::$minLevel = self::$levels[$minLevel] ?? 200;
    }

    /**
     * Short random identifier for the current request, shown on error pages
     * so a user-reported problem can be matched to a log line.
     *
     * @return string
     */
    public static function requestId()
    {
        if (self::$requestId === null) {
            try {
                self::$requestId = bin2hex(random_bytes(6));
            } catch (\Throwable $e) {
                self::$requestId = substr(md5(uniqid('', true)), 0, 12);
            }
        }
        return self::$requestId;
    }

    public static function debug($message, array $context = [])
    {
        self::log('debug', $message, $context);
    }

    public static function info($message, array $context = [])
    {
        self::log('info', $message, $context);
    }

    public static function warning($message, array $context = [])
    {
        self::log('warning', $message, $context);
    }

    public static function error($message, array $context = [])
    {
        self::log('error', $message, $context);
    }

    public static function critical($message, array $context = [])
    {
        self::log('critical', $message, $context);
    }

    /**
     * Log a caught exception/error with a sanitized trace.
     *
     * @param \Throwable $e
     * @param string     $message
     * @param array      $context
     * @param string     $level
     * @return void
     */
    public static function exception($e, $message = 'exception', array $context = [], $level = 'error')
    {
        if (!($e instanceof \Throwable)) {
            return;
        }
        $context['exception'] = self::describeThrowable($e);
        self::log($level, $message, $context);
    }

    /**
     * Write a log record.
     *
     * @param string $level
     * @param string $message
     * @param array  $context
     * @return void
     */
    public static function log($level, $message, array $context = [])
    {
        try {
            $level = strtolower((string)$level);
            $levelValue = self::$levels[$level] ?? 200;
            if ($levelValue < self::$minLevel) {
                return;
            }

            $record = [
                'ts'         => date('c'),
                'level'      => $level,
                'msg'        => (string)$message,
                'request_id' => self::requestId(),
            ];

            if (PHP_SAPI !== 'cli') {
                $record['method'] = $_SERVER['REQUEST_METHOD'] ?? null;
                $record['uri'] = self::redactUri($_SERVER['REQUEST_URI'] ?? '');
                $record['ip'] = function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? null);
                if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id'])) {
                    $record['user_id'] = (int)$_SESSION['user_id'];
                }
            } else {
                $record['sapi'] = 'cli';
            }

            if (!empty($context)) {
                $record['context'] = $context;
            }

            $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;
            $line = json_encode($record, $flags);
            if ($line === false) {
                $line = '{"level":"' . $level . '","msg":"log encoding failed"}';
            }

            if (!self::writeToFile($line . "\n")) {
                error_log('[project-workspace] ' . $line);
            }
        } catch (\Throwable $ignored) {
            // Logging must never break the request.
        }
    }

    /**
     * Describe a throwable without call arguments.
     *
     * @param \Throwable $e
     * @param int        $depth
     * @return array
     */
    private static function describeThrowable($e, $depth = 0)
    {
        $frames = [];
        foreach (array_slice($e->getTrace(), 0, 20) as $frame) {
            $fn = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
            $loc = isset($frame['file']) ? self::relativePath($frame['file']) . ':' . ($frame['line'] ?? '?') : '[internal]';
            $frames[] = $loc . ' ' . $fn . '()';
        }

        $info = [
            'class'   => get_class($e),
            'message' => $e->getMessage(),
            'code'    => $e->getCode(),
            'file'    => self::relativePath($e->getFile()) . ':' . $e->getLine(),
            'trace'   => $frames,
        ];

        $previous = $e->getPrevious();
        if ($previous !== null && $depth < 3) {
            $info['previous'] = self::describeThrowable($previous, $depth + 1);
        }

        return $info;
    }

    /**
     * Strip the application base path from file paths to keep logs short.
     *
     * @param string $file
     * @return string
     */
    private static function relativePath($file)
    {
        $file = (string)$file;
        if (defined('BASE_PATH')) {
            $base = rtrim(BASE_PATH, '/\\');
            if ($base !== '' && strpos($file, $base) === 0) {
                return ltrim(substr($file, strlen($base)), '/\\');
            }
        }
        return $file;
    }

    /**
     * Remove secrets that can appear in request URIs (raw invitation tokens).
     *
     * @param string $uri
     * @return string
     */
    public static function redactUri($uri)
    {
        $uri = str_replace(["\r", "\n"], '', (string)$uri);
        return preg_replace('#/invitations/[^/?]+#', '/invitations/[redacted]', $uri);
    }

    /**
     * Append a line to the configured log file, creating its directory if needed.
     *
     * @param string $line
     * @return bool
     */
    private static function writeToFile($line)
    {
        if (self::$path === null) {
            return false;
        }

        $dir = dirname(self::$path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }

        return @file_put_contents(self::$path, $line, FILE_APPEND | LOCK_EX) !== false;
    }
}
