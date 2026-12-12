<?php

namespace App\Core;

/**
 * Database connection manager using PDO.
 */
class Database
{
    /** @var \PDO|null */
    private static $instance = null;

    /** @var array */
    private static $config = [];

    /**
     * Set database configuration.
     *
     * @param array $config
     * @return void
     */
    public static function configure(array $config)
    {
        self::$config = $config;
        self::$instance = null;
    }

    /**
     * Inject an existing PDO instance (used in automated integration tests).
     *
     * @param \PDO|null $pdo
     * @return void
     */
    public static function setConnection(\PDO $pdo = null)
    {
        self::$instance = $pdo;
    }

    /**
     * Get or create the PDO connection.
     *
     * @return \PDO
     */
    public static function connection()
    {
        if (self::$instance === null) {
            $driver = self::$config['driver'] ?? 'mysql';

            if ($driver === 'sqlite') {
                $path = self::$config['path'] ?? ':memory:';
                self::$instance = new \PDO('sqlite:' . $path, null, null, [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                self::$instance->exec('PRAGMA foreign_keys = ON');
            } else {
                $dsn = sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                    self::$config['host'],
                    self::$config['port'],
                    self::$config['name'],
                    self::$config['charset'] ?? 'utf8mb4'
                );

                self::$instance = new \PDO($dsn, self::$config['user'], self::$config['pass'], [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES => false,
                    // UTC session time zone so CURRENT_TIMESTAMP defaults match PHP's UTC timestamps
                    \PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'",
                ]);
            }
        }

        return self::$instance;
    }

    /**
     * Return SQL row-locking clause when supported by the active driver.
     *
     * @return string
     */
    public static function forUpdateClause()
    {
        $driver = self::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        return $driver === 'mysql' ? ' FOR UPDATE' : '';
    }

    /**
     * Begin a database transaction.
     *
     * @return void
     */
    public static function beginTransaction()
    {
        self::connection()->beginTransaction();
    }

    /**
     * Commit the current transaction.
     *
     * @return void
     */
    public static function commit()
    {
        self::connection()->commit();
    }

    /**
     * Roll back the current transaction.
     *
     * @return void
     */
    public static function rollBack()
    {
        self::connection()->rollBack();
    }

    /**
     * Whether a transaction is open on an already-established connection.
     *
     * Never opens a new connection (safe to call from error handlers when the DB is down).
     *
     * @return bool
     */
    public static function inTransaction()
    {
        return self::$instance !== null && self::$instance->inTransaction();
    }

    /**
     * Roll back only if a transaction is open.
     *
     * @return void
     */
    public static function rollBackIfActive()
    {
        if (self::inTransaction()) {
            self::$instance->rollBack();
        }
    }

    /**
     * Whether a PDOException is a UNIQUE/duplicate-key violation (MySQL/MariaDB or SQLite).
     *
     * Foreign-key violations share SQLSTATE 23000, so the driver code is checked too.
     *
     * @param \PDOException $e
     * @return bool
     */
    public static function isUniqueViolation(\PDOException $e)
    {
        $info = $e->errorInfo;
        if (!is_array($info) || ($info[0] ?? '') !== '23000') {
            return false;
        }

        $driverCode = (int)($info[1] ?? 0);
        $driverMessage = (string)($info[2] ?? '');

        // MySQL/MariaDB ER_DUP_ENTRY
        if ($driverCode === 1062) {
            return true;
        }

        // SQLite constraint violation (code 19) reporting a UNIQUE failure
        return $driverCode === 19 && stripos($driverMessage, 'UNIQUE') !== false;
    }
}
