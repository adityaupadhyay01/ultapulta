<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Logger;
use App\Core\Session;
use App\Core\View;
use App\Models\AuditEvent;
use App\Models\User;
use App\Middleware\RateLimiter;

/**
 * Handles user authentication: login, registration, and logout.
 */
class AuthController
{
    /**
     * Home page — redirect authenticated users to projects, otherwise show login.
     *
     * @return void
     */
    public function home()
    {
        if (Auth::check()) {
            redirect('/projects');
        }

        redirect('/login');
    }

    /**
     * Show the login form.
     *
     * @return void
     */
    public function showLogin()
    {
        if (Auth::check()) {
            redirect('/projects');
        }

        View::render('auth/login', [
            'pageTitle' => 'Sign In',
        ]);
    }

    /**
     * Process the login form submission.
     *
     * @return void
     */
    public function login()
    {
        CSRF::validateOrFail();

        $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        // Rate limiting counts FAILED attempts only, on two keys:
        //  - per account (any IP): stops guessing one user's password from many addresses;
        //  - per IP (any account): stops one address spraying many accounts.
        // A successful login clears only that account's counter. The IP counter is never
        // reset early, so logging into your own account cannot be used to reset it.
        $window = (int)config('rate_limit.login_window', 900);
        $accountMax = (int)config('rate_limit.login_attempts', 5);
        $ipMax = (int)config('rate_limit.login_ip_attempts', 20);
        $accountKey = $email !== '' ? RateLimiter::accountKey($email) : null;

        $ipAllowed = RateLimiter::check('login_failed', $ipMax, $window);
        $accountAllowed = $accountKey === null || RateLimiter::check('login_failed', $accountMax, $window, $accountKey);

        if (!$ipAllowed || !$accountAllowed) {
            Logger::warning('security.login_rate_limited', [
                'email' => $email,
                'limit' => $ipAllowed ? 'account' : 'ip',
            ]);
            rateLimitedResponse('Too many failed sign-in attempts. Please wait a few minutes and try again.', '/login', $window);
        }

        // Basic validation
        if ($email === '' || $password === '') {
            RateLimiter::hit('login_failed');
            flash('error', 'Email and password are required.');
            redirect('/login');
        }

        // Attempt authentication
        if (!Auth::attempt($email, $password)) {
            RateLimiter::hit('login_failed');
            RateLimiter::hit('login_failed', $accountKey);
            Logger::warning('security.login_failed', ['email' => $email]);
            flash('error', 'Invalid email or password.');
            redirect('/login');
        }

        // Success — clear this account's failures, rotate CSRF token, and log
        RateLimiter::clear('login_failed', $accountKey);
        CSRF::regenerate();
        AuditEvent::log(Auth::id(), null, 'user.login', 'user', Auth::id());

        // Redirect to safe local intended URL or default
        $intended = safeRedirectPath(Session::flash('intended_url'));
        redirect($intended);
    }

    /**
     * Show the registration form.
     *
     * @return void
     */
    public function showRegister()
    {
        if (Auth::check()) {
            redirect('/projects');
        }

        // Coming from an invitation link: pre-fill the invited address
        $inviteEmail = Session::get('invite_email');

        View::render('auth/register', [
            'pageTitle'   => 'Create Account',
            'email'       => $inviteEmail,
            'inviteEmail' => $inviteEmail,
        ]);
    }

    /**
     * Process the registration form submission.
     *
     * @return void
     */
    public function register()
    {
        CSRF::validateOrFail();

        $maxAttempts = config('rate_limit.register_attempts', 5);
        $window = config('rate_limit.register_window', 3600);

        if (!RateLimiter::check('register', $maxAttempts, $window)) {
            Logger::warning('security.register_rate_limited');
            rateLimitedResponse('Too many registration attempts. Please try again later.', '/register', $window);
        }

        RateLimiter::hit('register');

        $name = trim($_POST['name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $passwordConfirm = $_POST['password_confirmation'] ?? '';

        // Collect all validation errors
        $errors = [];

        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors[] = 'Name is required and must be between 2 and 100 characters.';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
            $errors[] = 'Please enter a valid email address.';
        } elseif (User::emailExists($email)) {
            $errors[] = 'An account with this email already exists.';
        }

        if (mb_strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters long.';
        }

        if ($password !== $passwordConfirm) {
            $errors[] = 'Password confirmation does not match.';
        }

        if (!empty($errors)) {
            View::render('auth/register', [
                'pageTitle'   => 'Create Account',
                'errors'      => $errors,
                'name'        => $name,
                'email'       => $email,
                'inviteEmail' => Session::get('invite_email'),
            ]);
            return;
        }

        // Create user
        $userId = User::create($name, $email, $password);

        // Auto-login & rotate CSRF token
        Auth::attempt($email, $password);
        CSRF::regenerate();

        AuditEvent::log($userId, null, 'user.register', 'user', $userId);

        // Return to the page that sent the user here (e.g. the invitation they
        // followed), so a pending invitation is not lost by registering.
        $intended = safeRedirectPath(Session::flash('intended_url'));
        $isInvitation = strpos($intended, '/invitations/') === 0;

        flash('success', $isInvitation
            ? 'Welcome! Your account has been created. You can now accept the invitation.'
            : 'Welcome! Your account has been created.');
        redirect($intended);
    }

    /**
     * Log the user out.
     *
     * @return void
     */
    public function logout()
    {
        CSRF::validateOrFail();

        if (Auth::check()) {
            $userId = Auth::id();
            AuditEvent::log($userId, null, 'user.logout', 'user', $userId);
        }

        Auth::logout();

        redirect('/login');
    }
}
