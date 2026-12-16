<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Models\User;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
class AuthController
{
    public function showLogin(
        Request $request
    ): string {
        return view('auth.login');
    }
    public function login(
        Request $request
    ): string {
        $email = trim((string) $request->input('email', ''));
        $password = (string) $request->input('password', '');

        if ($email === '' || $password === '') {
            flash('error', 'Invalid credentials.');
            return view('auth.login');
        }

        $user = User::whereForAuth('email', $email);

        // WZ-AZ-20 / WP-13: a closed account is refused with the same generic
        // failure as invalid credentials - the login response does not reveal
        // whether the account exists or what state it is in.
        if (! $user || ! password_verify($password, $user->password)) {
            flash('error', 'Invalid credentials.');
            return view('auth.login');
        }

        if (\App\Services\AccountService::statusOf((int) $user->id) !== 'active') {
            flash('error', 'Invalid credentials.');
            return view('auth.login');
        }

        Auth::login((int) $user->id);
        // WZ-AZ-20 / WP-13: stamp the epoch this session authenticated under;
        // a reset or change later invalidates sessions carrying an older one.
        \App\Services\AccountService::stampSessionEpoch((int) $user->id);
        flash('success', 'Welcome back!');
        // WZ-AZ-19 / WP-06: the post-authentication landing is the product's
        // core, not an administrative surface. The dashboard is admin-gated:
        // landing every sign-in there made the journey dead-end (503 whenever
        // admin.enabled is off, a stub welcome page whenever it is on). The
        // dashboard stays reachable from navigation for those who administer.
        Response::redirect('/');

        return '';
    }
    public function showRegister(
        Request $request
    ): string {
        return view(
            'auth.register'
        );
    }
    public function register(
        Request $request
    ): string {
        $username = trim((string) $request->input('username', ''));
        $email = trim((string) $request->input('email', ''));
        $password = (string) $request->input('password', '');
        $handle = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', $username) ?? '');

        if ($username === '' || strlen($username) > 50) {
            flash('error', 'Invalid username.');
            return view('auth.register');
        }

        if ($handle === '' || strlen($handle) > 50) {
            flash('error', 'Invalid handle.');
            return view('auth.register');
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            flash('error', 'Invalid email.');
            return view('auth.register');
        }

        if (strlen($password) < 8) {
            flash('error', 'Password must be at least 8 characters.');
            return view('auth.register');
        }

        if (User::where('email', $email) || User::where('handle', $handle) || User::where('username', $username)) {
            flash('error', 'Account could not be created.');
            return view('auth.register');
        }

        try {
            $id = User::create([
                'username' => $username,
                'handle' => $handle,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        } catch (\Throwable $e) {
            flash('error', 'Account could not be created.');
            return view('auth.register');
        }

        Auth::login((int) $id);
        // WZ-AZ-20 / WP-13: same epoch stamp as the login surface.
        \App\Services\AccountService::stampSessionEpoch((int) $id);
        flash('success', 'Account created successfully.');
        // WZ-AZ-19 / WP-06: same correction as login - a new account lands on
        // the product's core, not on an admin-gated stub.
        Response::redirect('/');

        return '';
    }
    public function logout(
        Request $request
    ): string {
        Auth::logout();
        flash(
            'success',
            'You have been signed out.'
        );
        Response::redirect(
            '/'
        );
        return '';
    }
}