<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AccountService;
use App\Services\RecoveryDelivery;
use Core\Authentication\Auth;
use Core\Http\Request;
use Core\Http\Response;
use Core\Session\Session;

/**
 * WZ-AZ-20 / WP-13: the account lifecycle surfaces (domain A).
 *
 * Every transition is owned by AccountService; this controller maps HTTP to
 * the service and nothing else. The security properties that matter here:
 *
 *   - the forgot-password response is identical whether or not the account
 *     exists (no account enumeration);
 *   - recovery tokens are expiring, single-use and stored hashed; replay and
 *     expiry are the same generic failure;
 *   - password change and account closure confirm the current password;
 *   - closure destroys the session (a farewell flash is written into a fresh
 *     session, because the old one is gone by design);
 *   - rate limits use the existing limiter profiles (password_recovery on the
 *     request endpoint, auth_action on the signed-in actions).
 */
class AccountController
{
    public function showForgot(
        Request $request
    ): string {
        return view('auth.forgot');
    }

    public function sendForgot(
        Request $request
    ): string {
        $email = trim((string) $request->input('email', ''));

        $result = AccountService::requestPasswordRecovery($email);
        if ($result !== null) {
            RecoveryDelivery::deliver($email, $result['token']);
        }

        // Identical response either way: the account's existence is not a
        // fact the response is allowed to carry. PRG, so the message survives
        // one navigation and a refresh cannot re-trigger the request.
        flash('success', 'If that account exists, a recovery link is on its way.');
        Response::redirect('/password/forgot');
    }

    public function showReset(
        Request $request
    ): string {
        $token = (string) $request->input('token', '');
        if ($token === '') {
            flash('error', 'That recovery link is not valid.');
            return Response::redirect('/password/forgot');
        }
        return view('auth.reset', ['token' => $token]);
    }

    public function sendReset(
        Request $request
    ): string {
        $token = (string) $request->input('token', '');
        $password = (string) $request->input('password', '');

        if ($token === '' || ! AccountService::completePasswordRecovery($token, $password)) {
            // Expired, used, unknown and too-short are one answer.
            flash('error', 'That recovery link is not valid or has expired.');
            return Response::redirect('/password/forgot');
        }

        flash('success', 'Your password has been reset. Please sign in.');
        return Response::redirect('/login');
    }

    public function showAccount(
        Request $request
    ): string {
        return view('account.index', [
            'user' => Auth::user(),
        ]);
    }

    public function changePassword(
        Request $request
    ): string {
        $userId = (int) Auth::id();
        $current = (string) $request->input('current_password', '');
        $new = (string) $request->input('new_password', '');

        if (! AccountService::changePassword($userId, $current, $new)) {
            flash('error', 'Your password could not be changed.');
            return Response::redirect('/account');
        }

        // The actor's own session is re-stamped with the NEW epoch: it
        // authenticated the change, so it survives it; every other session
        // still carries the old epoch and is invalid.
        AccountService::stampSessionEpoch($userId);

        flash('success', 'Your password has been changed.');
        return Response::redirect('/account');
    }

    public function closeAccount(
        Request $request
    ): string {
        $userId = (int) Auth::id();
        $current = (string) $request->input('current_password', '');

        if (! AccountService::closeAccount($userId, $current)) {
            flash('error', 'Your account could not be closed.');
            return Response::redirect('/account');
        }

        // The session is destroyed by design (D-008). The farewell is written
        // into a fresh session, because the one carrying the request is gone.
        Session::destroy();
        Session::start();
        flash('success', 'Your account has been closed. Your content is preserved.');
        return Response::redirect('/');
    }
}