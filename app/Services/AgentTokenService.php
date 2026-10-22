<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Per-employee tokens for the Crew Tracker desktop app. Only a SHA-256 hash is
 * stored; the plain token is shown once at creation. One active token per
 * employee at a time (issuing a new one revokes the old), so a lost or shared
 * token can be rotated instantly.
 */
class AgentTokenService
{
    /**
     * Issues a fresh token for an employee, revoking any existing active one.
     * @return array{id:int,token:string}
     */
    public function issue(int $employeeId, ?string $label, ?int $userId): array
    {
        App::db()->query('UPDATE tracker_agents SET revoked_at = NOW() WHERE employee_id = :e AND revoked_at IS NULL', ['e' => $employeeId]);
        $token = 'cta_' . bin2hex(random_bytes(24));
        $id = App::db()->insert('tracker_agents', [
            'employee_id' => $employeeId,
            'label' => $label !== null && $label !== '' ? mb_substr($label, 0, 100) : null,
            'token_prefix' => substr($token, 0, 12),
            'token_hash' => hash('sha256', $token),
            'created_by' => $userId,
        ]);
        App::audit()->log('tracker_agent.issued', 'tracker_agent', $id, 'Tracker token issued', null, ['employee_id' => $employeeId]);
        return ['id' => $id, 'token' => $token];
    }

    /** Resolves a token to its (active) agent row joined with the employee, or null. */
    public function verify(string $token, ?string $ip, ?string $platform = null, ?string $version = null): ?array
    {
        if (!str_starts_with($token, 'cta_')) {
            return null;
        }
        $row = App::db()->fetch(
            'SELECT a.*, e.full_name, e.employee_code, e.attendance_provider, e.status AS employee_status, e.deleted_at
             FROM tracker_agents a JOIN employees e ON e.id = a.employee_id
             WHERE a.token_hash = :h AND a.revoked_at IS NULL',
            ['h' => hash('sha256', $token)]
        );
        if ($row === null || $row['deleted_at'] !== null || $row['employee_status'] !== 'active') {
            return null;
        }
        $row['last_seen_at'] = date('Y-m-d H:i:s');
        $row['last_seen_ip'] = $ip;
        $row['platform'] = $platform !== null ? mb_substr($platform, 0, 20) : $row['platform'];
        $row['app_version'] = $version !== null ? mb_substr($version, 0, 20) : $row['app_version'];
        App::db()->update('tracker_agents', [
            'last_seen_at' => $row['last_seen_at'],
            'last_seen_ip' => $row['last_seen_ip'],
            'platform' => $row['platform'],
            'app_version' => $row['app_version'],
        ], ['id' => $row['id']]);
        return $row;
    }

    public function revoke(int $id): void
    {
        App::db()->query('UPDATE tracker_agents SET revoked_at = NOW() WHERE id = :id AND revoked_at IS NULL', ['id' => $id]);
        App::audit()->log('tracker_agent.revoked', 'tracker_agent', $id, 'Tracker token revoked');
    }

    /** Remembers why the app's last screenshot failed (null clears it after a good one). */
    public function shotProblem(int $agentId, ?string $message): void
    {
        // every new problem (crash, failed screenshot, could not start) is kept in the audit log
        $row = App::db()->fetch('SELECT a.employee_id, a.shot_error, e.full_name FROM tracker_agents a JOIN employees e ON e.id = a.employee_id WHERE a.id = :id', ['id' => $agentId]);
        if ($message !== null && $row !== null && $row['shot_error'] !== mb_substr($message, 0, 255)) {
            App::audit()->log('tracker.problem', 'employee', (int) $row['employee_id'], 'Crew Tracker problem for ' . $row['full_name'] . ': ' . mb_substr($message, 0, 400));
        }
        App::db()->update('tracker_agents', $message === null ? ['shot_error' => null, 'shot_error_at' => null]
            : ['shot_error' => mb_substr($message, 0, 255), 'shot_error_at' => date('Y-m-d H:i:s')], ['id' => $agentId]);
    }

    /** The active token row for an employee (no secret), or null. */
    public function activeFor(int $employeeId): ?array
    {
        return App::db()->fetch(
            'SELECT id, label, token_prefix, platform, app_version, last_seen_at, shot_error, shot_error_at, skip_update_notice, created_at FROM tracker_agents WHERE employee_id = :e AND revoked_at IS NULL ORDER BY id DESC LIMIT 1',
            ['e' => $employeeId]
        );
    }
}
