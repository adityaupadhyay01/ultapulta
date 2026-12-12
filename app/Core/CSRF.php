<?php

namespace App\Core;

/**
 * CSRF token generation and validation.
 */
class CSRF
{
    const TOKEN_NAME = '_csrf_token';

    /**
     * Generate or retrieve the current CSRF token.
     *
     * @return string
     */
    public static function token()
    {
        if (!Session::has(self::TOKEN_NAME)) {
            Session::set(self::TOKEN_NAME, bin2hex(random_bytes(32)));
        }

        return Session::get(self::TOKEN_NAME);
    }

    /**
     * Generate a hidden HTML input field with the CSRF token.
     *
     * @return string
     */
    public static function field()
    {
        return '<input type="hidden" name="' . self::TOKEN_NAME . '" value="' . self::token() . '">';
    }

    /**
     * Validate the submitted CSRF token.
     *
     * @param string|null $token
     * @return bool
     */
    public static function validate($token = null)
    {
        if ($token === null) {
            $token = $_POST[self::TOKEN_NAME] ?? '';
        }

        $sessionToken = Session::get(self::TOKEN_NAME, '');

        if (empty($sessionToken) || empty($token)) {
            return false;
        }

        return hash_equals($sessionToken, $token);
    }

    /**
     * Validate CSRF and abort with 419 (page expired) if invalid.
     *
     * @return void
     */
    public static function validateOrFail()
    {
        if (!self::validate()) {
            Logger::warning('security.csrf_failed', [
                'token_present' => !empty($_POST[self::TOKEN_NAME]),
            ]);
            if (wantsJson()) {
                jsonResponse([
                    'ok'    => false,
                    'error' => 'Your security token has expired. Refresh the page and try again.',
                ], 419);
            }
            setHttpStatus(419);
            View::render('errors/error', [
                'code' => 419,
                'message' => 'Invalid security token. Please go back and try again.',
            ]);
            exit;
        }
    }

    /**
     * Regenerate the CSRF token.
     *
     * @return string
     */
    public static function regenerate()
    {
        Session::remove(self::TOKEN_NAME);
        return self::token();
    }
}
