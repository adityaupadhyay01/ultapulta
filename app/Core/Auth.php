<?php

namespace App\Core;

use App\Models\User;

/**
 * Authentication helper.
 */
class Auth
{
    /** @var array|null Cached user data */
    private static $user = null;

    /**
     * Attempt to authenticate a user.
     *
     * @param string $email
     * @param string $password
     * @return bool
     */
    public static function attempt($email, $password)
    {
        $user = User::findByEmail($email);

        if (!$user) {
            // Spend the same bcrypt time as a real check so response timing
            // does not reveal whether the email is registered.
            password_verify($password, self::dummyHash());
            return false;
        }

        if (!password_verify($password, $user['password_hash'])) {
            return false;
        }

        // Regenerate session ID to prevent fixation
        Session::regenerate();

        Session::set('user_id', $user['id']);
        Session::set('user_name', $user['name']);
        Session::set('user_email', $user['email']);

        self::$user = $user;

        return true;
    }

    /**
     * A bcrypt hash with the same cost as real hashes, computed once per request.
     *
     * @return string
     */
    private static function dummyHash()
    {
        static $hash = null;
        if ($hash === null) {
            $hash = password_hash('timing-equalisation-only', PASSWORD_DEFAULT);
        }
        return $hash;
    }

    /**
     * Log the current user out.
     *
     * @return void
     */
    public static function logout()
    {
        self::$user = null;
        Session::destroy();
    }

    /**
     * Check if a user is authenticated.
     *
     * @return bool
     */
    public static function check()
    {
        return Session::has('user_id');
    }

    /**
     * Get the authenticated user's ID.
     *
     * @return int|null
     */
    public static function id()
    {
        return Session::get('user_id');
    }

    /**
     * Get the authenticated user's data.
     *
     * @return array|null
     */
    public static function user()
    {
        if (!self::check()) {
            return null;
        }

        if (self::$user === null) {
            self::$user = User::find(self::id());
        }

        return self::$user;
    }

    /**
     * Get the authenticated user's name.
     *
     * @return string|null
     */
    public static function name()
    {
        return Session::get('user_name');
    }

    /**
     * Require authentication — redirect to login if not authenticated.
     *
     * @return void
     */
    public static function requireLogin()
    {
        if (!self::check()) {
            if (wantsJson()) {
                jsonResponse([
                    'ok'       => false,
                    'error'    => 'Your session has expired. Please sign in again.',
                    'redirect' => '/login',
                ], 401);
            }

            // Only remember GET pages: redirecting back to a POST-only URL after
            // login would 404 (and the submitted form data is gone anyway).
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                Session::set('intended_url', safeRedirectPath($_SERVER['REQUEST_URI'] ?? '/projects'));
            } else {
                flash('warning', 'Your session expired before the form was submitted. Please sign in and try again.');
            }
            redirect('/login');
            exit;
        }
    }
}
