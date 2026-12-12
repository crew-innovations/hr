<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\MailService;

final class AuthController extends Controller
{
    public function showLogin(Request $request): Response
    {
        return $this->view('auth/login', ['title' => 'Sign in', 'auth' => true], 'layouts/minimal');
    }

    public function login(Request $request): Response
    {
        $data = $this->validate($request, ['email' => 'required|email|max:190', 'password' => 'required|max:200']);
        if (trim((string) $request->input('website', '')) !== '') {
            // Hidden bot-trap field was filled in: answer exactly like a wrong password, never sign in.
            App::audit()->log('auth.bot_blocked', 'user', null, 'Automated sign-in attempt blocked for ' . $data['email']);
            Session::flashInput(['email' => $data['email']]);
            Session::flash('error', 'These credentials do not match our records.');
            return Response::redirect('/login');
        }
        $result = App::auth()->attempt($data['email'], (string) $request->input('password'), (bool) $request->input('remember'), $request);
        if (!$result['ok']) {
            Session::flashInput(['email' => $data['email']]);
            Session::flash('error', $result['message']);
            return Response::redirect('/login');
        }
        $intended = Session::get('_intended');
        Session::forget('_intended');
        if (!App::auth()->can('dashboard.view')) {
            return Response::redirect('/portal');
        }
        return Response::redirect(is_string($intended) && str_starts_with($intended, '/') && !str_starts_with($intended, '//') ? $intended : '/');
    }

    public function logout(Request $request): Response
    {
        App::auth()->logout();
        Session::flash('success', 'You have been signed out.');
        return Response::redirect('/login');
    }

    public function showForgot(Request $request): Response
    {
        return $this->view('auth/forgot', ['title' => 'Forgot password', 'auth' => true], 'layouts/minimal');
    }

    public function sendReset(Request $request): Response
    {
        $data = $this->validate($request, ['email' => 'required|email|max:190']);
        $user = $this->db()->fetch("SELECT id, name, email FROM users WHERE email = :e AND status = 'active' AND deleted_at IS NULL", ['e' => $data['email']]);
        if ($user !== null) {
            $token = bin2hex(random_bytes(32));
            $this->db()->insert('password_resets', [
                'user_id' => $user['id'],
                'token_hash' => hash('sha256', $token),
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            ]);
            $link = rtrim((string) \App\Core\Config::get('app.url'), '/') . url('/reset-password/' . $token);
            try {
                App::get(MailService::class)->send($user['email'], $user['name'], 'Reset your password',
                    "Hello {$user['name']},\n\nA password reset was requested for your account. Open the link below within 60 minutes to choose a new password:\n\n$link\n\nIf you did not request this, you can ignore this email.");
            } catch (\Throwable $e) {
                \App\Core\Logger::exception($e, ['context' => 'password reset']);
            }
            App::audit()->log('auth.reset_requested', 'user', $user['id'], 'Password reset requested', null, null, (int) $user['id']);
        }
        // Same response whether or not the account exists (no user enumeration)
        return $this->redirect('/login', 'If that email belongs to an account, a reset link has been sent.');
    }

    private function findReset(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        return $this->db()->fetch(
            'SELECT * FROM password_resets WHERE token_hash = :h AND used_at IS NULL AND expires_at > NOW()',
            ['h' => hash('sha256', $token)]
        );
    }

    public function showReset(Request $request, string $token): Response
    {
        if ($this->findReset($token) === null) {
            return $this->redirect('/forgot-password')->withHeader('X-Reset', 'invalid');
        }
        return $this->view('auth/reset', ['title' => 'Reset password', 'auth' => true, 'token' => $token], 'layouts/minimal');
    }

    public function reset(Request $request, string $token): Response
    {
        $reset = $this->findReset($token);
        if ($reset === null) {
            Session::flash('error', 'This reset link is invalid or has expired.');
            return Response::redirect('/forgot-password');
        }
        $data = Validator::validate($request->all(), ['password' => 'required|password']);
        if ($data['password'] !== $request->input('password_confirmation')) {
            throw new ValidationException(['password' => 'The passwords do not match.']);
        }
        $this->db()->transaction(function ($db) use ($reset, $data): void {
            $db->update('users', ['password_hash' => password_hash($data['password'], PASSWORD_DEFAULT), 'password_changed_at' => date('Y-m-d H:i:s'), 'must_change_password' => 0], ['id' => $reset['user_id']]);
            $db->update('password_resets', ['used_at' => date('Y-m-d H:i:s')], ['id' => $reset['id']]);
            $db->delete('remember_tokens', ['user_id' => $reset['user_id']]);
        });
        App::audit()->log('auth.password_reset', 'user', $reset['user_id'], 'Password reset completed', null, null, (int) $reset['user_id']);
        App::get(\App\Services\Srm\SrmService::class)->syncPasswordByUser((int) $reset['user_id'], (string) $data['password']);
        return $this->redirect('/login', 'Your password has been updated. Please sign in.');
    }

    /** First sign-in with a temporary password: the user must choose their own. */
    public function showChangePassword(Request $request): Response
    {
        return $this->view('auth/change_password', ['title' => 'Choose your password', 'auth' => true], 'layouts/minimal');
    }

    public function changePassword(Request $request): Response
    {
        $user = App::auth()->user();
        $data = Validator::validate($request->all(), ['current_password' => 'required', 'password' => 'required|password'], ['current_password' => 'Temporary password', 'password' => 'New password']);
        $hash = (string) $this->db()->fetchValue('SELECT password_hash FROM users WHERE id = :id', ['id' => $user['id']]);
        if (!password_verify((string) $data['current_password'], $hash)) {
            throw new ValidationException(['current_password' => 'The temporary password is not correct.']);
        }
        if ($data['password'] !== $request->input('password_confirmation')) {
            throw new ValidationException(['password' => 'The passwords do not match.']);
        }
        if (password_verify((string) $data['password'], $hash)) {
            throw new ValidationException(['password' => 'Choose a password different from the temporary one.']);
        }
        $this->db()->update('users', ['password_hash' => password_hash($data['password'], PASSWORD_DEFAULT), 'password_changed_at' => date('Y-m-d H:i:s'), 'must_change_password' => 0], ['id' => $user['id']]);
        $this->db()->delete('remember_tokens', ['user_id' => $user['id']]);
        Session::regenerate();
        App::audit()->log('auth.password_changed', 'user', $user['id'], 'Temporary password replaced at first sign-in', null, null, (int) $user['id']);
        App::get(\App\Services\Srm\SrmService::class)->syncPasswordByUser((int) $user['id'], (string) $data['password']);
        return $this->redirect(!empty($user['employee_id']) && App::settings()->bool('employee_portal_enabled') ? '/portal/profile' : '/', 'Password saved. Welcome!');
    }
}
