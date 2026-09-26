<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\ApiKeyService;
use App\Services\BiometricService;
use App\Support\Crypto;

final class BiometricController extends Controller
{
    public function index(Request $request): Response
    {
        $newKey = Session::get('_new_api_key');
        Session::forget('_new_api_key');
        return $this->view('biometric/index', [
            'title' => 'Biometric integration',
            'devices' => $this->db()->fetchAll(
                'SELECT d.*, (SELECT COUNT(*) FROM employees e WHERE e.biometric_device_id = d.id AND e.deleted_at IS NULL) AS employees FROM biometric_devices d ORDER BY d.name'
            ),
            'keys' => $this->db()->fetchAll('SELECT k.*, d.name AS device_name FROM api_keys k LEFT JOIN biometric_devices d ON d.id = k.device_id ORDER BY k.revoked_at IS NULL DESC, k.id DESC'),
            'pending' => (int) $this->db()->fetchValue('SELECT COUNT(*) FROM biometric_logs WHERE processed_at IS NULL'),
            'unmatched' => $this->db()->fetchAll('SELECT biometric_user_id, COUNT(*) c, MAX(punch_time) last FROM biometric_logs WHERE employee_id IS NULL GROUP BY biometric_user_id ORDER BY last DESC LIMIT 20'),
            'recent' => $this->db()->fetchAll('SELECT l.*, e.full_name, d.name AS device_name FROM biometric_logs l LEFT JOIN employees e ON e.id = l.employee_id LEFT JOIN biometric_devices d ON d.id = l.device_id ORDER BY l.id DESC LIMIT 25'),
            'newKey' => $newKey,
            'scopes' => ApiKeyService::SCOPES,
            'baseUrl' => rtrim((string) \App\Core\Config::get('app.url'), '/'),
        ]);
    }

    private function deviceData(Request $request, ?int $ignoreId = null): array
    {
        $data = $this->validate($request, [
            'name' => 'required|max:150', 'device_identifier' => 'required|max:100', 'driver' => 'required|in:push_api,pull_http_json',
            'api_url' => 'nullable|url|max:255', 'api_key' => 'nullable|max:255', 'location' => 'nullable|max:150',
            'status' => 'required|in:active,inactive', 'sync_frequency_minutes' => 'required|int|min_value:5|max_value:1440', 'notes' => 'nullable|max:2000',
        ]);
        if ($this->db()->fetchValue('SELECT id FROM biometric_devices WHERE device_identifier = :d' . ($ignoreId ? ' AND id <> :id' : ''), ['d' => $data['device_identifier']] + ($ignoreId ? ['id' => $ignoreId] : []))) {
            throw new ValidationException(['device_identifier' => 'A device with this ID already exists.']);
        }
        if ($data['driver'] === 'pull_http_json' && !$data['api_url']) {
            throw new ValidationException(['api_url' => 'An API URL is required for pull devices.']);
        }
        $key = $data['api_key'];
        unset($data['api_key']);
        if ($key) {
            $data['api_key_encrypted'] = Crypto::encrypt($key);
        }
        return $data;
    }

    public function storeDevice(Request $request): Response
    {
        $data = $this->deviceData($request);
        $id = $this->db()->insert('biometric_devices', $data);
        App::audit()->log('biometric.device_created', 'biometric_device', $id, "Device {$data['name']} added");
        return $this->redirect('/biometric', 'Device added.');
    }

    public function updateDevice(Request $request, string $id): Response
    {
        $device = $this->findOrFail('SELECT * FROM biometric_devices WHERE id = :id', ['id' => $this->intParam($id)]);
        $data = $this->deviceData($request, (int) $device['id']);
        $this->db()->update('biometric_devices', $data, ['id' => $device['id']]);
        App::audit()->log('biometric.device_updated', 'biometric_device', $device['id'], "Device {$data['name']} updated");
        return $this->redirect('/biometric', 'Device updated.');
    }

    public function sync(Request $request, string $id): Response
    {
        $result = App::get(BiometricService::class)->pullDevice($this->intParam($id));
        return $this->redirect('/biometric', "Pulled {$result['stored']} new punch(es) ({$result['duplicates']} duplicates, {$result['unmatched']} unmatched).");
    }

    public function process(Request $request): Response
    {
        $result = App::get(BiometricService::class)->process($this->userId());
        if ($result['errors']) {
            Session::flash('warning', implode(' ', array_slice($result['errors'], 0, 5)));
        }
        return $this->redirect('/biometric', "Processed punches into {$result['imported']} attendance day(s).");
    }

    public function storeKey(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|max:150', 'device_id' => 'nullable|int']);
        $result = App::get(ApiKeyService::class)->create($data['name'], array_map('strval', $request->array('scopes')), $data['device_id'], $this->userId());
        Session::put('_new_api_key', $result['key']);
        return $this->redirect('/biometric', 'API key created. Copy it now — it will not be shown again.');
    }

    public function revokeKey(Request $request, string $id): Response
    {
        App::get(ApiKeyService::class)->revoke($this->intParam($id));
        return $this->redirect('/biometric', 'API key revoked.');
    }
}
