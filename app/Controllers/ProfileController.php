<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;

final class ProfileController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $this->db()->fetch('SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id', ['id' => $this->userId()]);
        $logins = $this->db()->fetchAll("SELECT action, ip_address, user_agent, created_at FROM audit_logs WHERE user_id = :u AND action IN ('auth.login','auth.logout') ORDER BY id DESC LIMIT 8", ['u' => $this->userId()]);
        $layout = App::auth()->can('dashboard.view') ? 'layouts/app' : 'layouts/portal';
        return $this->view('profile/show', ['title' => 'My account', 'user' => $user, 'logins' => $logins], $layout);
    }

    public function password(Request $request): Response
    {
        $data = $this->validate($request, ['current_password' => 'required', 'password' => 'required|password']);
        $hash = (string) $this->db()->fetchValue('SELECT password_hash FROM users WHERE id = :id', ['id' => $this->userId()]);
        if (!password_verify((string) $data['current_password'], $hash)) {
            throw new ValidationException(['current_password' => 'Your current password is incorrect.']);
        }
        if ($data['password'] !== $request->input('password_confirmation')) {
            throw new ValidationException(['password' => 'The passwords do not match.']);
        }
        $this->db()->update('users', ['password_hash' => password_hash($data['password'], PASSWORD_DEFAULT), 'password_changed_at' => date('Y-m-d H:i:s')], ['id' => $this->userId()]);
        $this->db()->delete('remember_tokens', ['user_id' => $this->userId()]);
        App::audit()->log('auth.password_changed', 'user', $this->userId(), 'Password changed');
        App::get(\App\Services\Srm\SrmService::class)->syncPasswordByUser($this->userId(), (string) $data['password']);
        return $this->redirect('/profile', 'Your password has been changed.');
    }
}
