<?php

namespace App\Models;

use App\Core\Database;

/**
 * User model for authentication and user management.
 */
class User
{
    /**
     * Find a user by their ID.
     *
     * @param int $id
     * @return array|null
     */
    public static function find($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([(int)$id]);
        $user = $stmt->fetch();

        return $user ?: null;
    }

    /**
     * Find a user by their email address.
     *
     * @param string $email
     * @return array|null
     */
    public static function findByEmail($email)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([strtolower(trim($email))]);
        $user = $stmt->fetch();

        return $user ?: null;
    }

    /**
     * Create a new user with a hashed password.
     *
     * @param string $name
     * @param string $email
     * @param string $password Plain-text password (will be hashed)
     * @return int The new user's ID
     */
    public static function create($name, $email, $password)
    {
        $db = Database::connection();
        $now = date('Y-m-d H:i:s');
        $stmt = $db->prepare(
            'INSERT INTO users (name, email, password_hash, created_at, updated_at) 
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            trim($name),
            strtolower(trim($email)),
            password_hash($password, PASSWORD_DEFAULT),
            $now,
            $now,
        ]);

        return (int) $db->lastInsertId();
    }

    /**
     * Check if an email address is already registered.
     *
     * @param string $email
     * @return bool
     */
    public static function emailExists($email)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $stmt->execute([strtolower(trim($email))]);

        return (int) $stmt->fetchColumn() > 0;
    }
}
