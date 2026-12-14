<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Services\Srm\SrmClient;
use App\Services\Srm\SrmException;
use App\Services\Srm\SrmService;
use App\Support\Crypto;

/**
 * HR admin screen for the Crew SRM integration (permission srm.manage).
 * Switch (OFF by default), the "SRM employees" list (business developers), API key (masked),
 * Test connection, the one-login readiness box, the sync log and the recent SRM days.
 */
final class SrmController extends Controller
{
    private function srm(): SrmService
    {
        return App::get(SrmService::class);
    }

    public function index(Request $request): Response
    {
        $srm = $this->srm();
        $settings = App::settings();
        $key = App::get(SrmClient::class)->apiKey();
        $employees = $this->db()->fetchAll("SELECT id, full_name, employee_code, status FROM employees WHERE deleted_at IS NULL AND status = 'active' ORDER BY full_name");
        return $this->view('settings/srm', [
            'title' => 'Crew SRM integration',
            'enabled' => $settings->bool('srm_enabled'),
            'baseUrl' => (string) $settings->get('srm_base_url', SrmClient::DEFAULT_BASE_URL),
            'keyMasked' => $key !== '' ? '••••••••' . substr($key, -4) : '',
            'hasKey' => $key !== '',
            'webhookUrl' => App::get(\App\Services\NotifyService::class)->absoluteUrl('/api/srm/webhook'),
            'pilotIds' => $srm->scopeIds(),
            'employees' => $employees,
            'readiness' => $srm->enabled() && App::get(SrmClient::class)->configured() ? $srm->loginReadiness() : null,
            'log' => $this->db()->fetchAll('SELECT * FROM srm_sync_log ORDER BY id DESC LIMIT 30'),
            'days' => $this->db()->fetchAll('SELECT d.*, e.full_name FROM srm_attendance_days d LEFT JOIN employees e ON e.id = d.employee_id ORDER BY d.srm_date DESC, d.id DESC LIMIT 30'),
            'firstLink' => $srm->enabled() && App::get(SrmClient::class)->configured() ? $srm->firstLinkLists() : null,
            'diffs' => $srm->enabled() ? $srm->logicCheck() : [],
        ]);
    }

    public function fix(Request $request): Response
    {
        $id = trim((string) $request->input('srm_day_id'));
        if ($id !== '') {
            $this->srm()->reapply($id);
            App::audit()->log('srm.reapply', 'srm', null, 'Re-applied SRM day ' . $id, null, null, $this->userId());
        }
        return $this->redirect('/settings/srm', 'Re-applied.');
    }

    public function save(Request $request): Response
    {
        $settings = App::settings();
        $uid = $this->userId();
        $wasEnabled = $settings->bool('srm_enabled');
        $enabled = (bool) $request->input('srm_enabled');
        $settings->set('srm_enabled', $enabled ? '1' : '0', $uid);
        $base = trim((string) $request->input('srm_base_url'));
        $settings->set('srm_base_url', $base !== '' ? $base : SrmClient::DEFAULT_BASE_URL, $uid);
        // The checkbox list is a bulk editor of each employee's "SRM access" (role is set on the employee form).
        $picked = array_values(array_unique(array_map('intval', (array) $request->input('pilot_ids', []))));
        $before = array_map('intval', $this->db()->fetchColumn("SELECT id FROM employees WHERE srm_access = 1 AND deleted_at IS NULL"));
        $this->db()->query("UPDATE employees SET srm_access = 0 WHERE srm_access = 1 AND deleted_at IS NULL");
        if ($picked !== []) {
            [$in, $params] = \App\Core\Database::in($picked, 'p');
            $this->db()->query("UPDATE employees SET srm_access = 1 WHERE id IN $in AND deleted_at IS NULL", $params);
        }
        // Only overwrite the key when a new one is actually entered (the field shows a mask otherwise).
        // Be forgiving of paste mistakes: strip surrounding quotes/spaces and a leading "Bearer ".
        $newKey = trim((string) $request->input('srm_api_key'));
        $newKey = trim($newKey, " \t\r\n\"'");
        if (stripos($newKey, 'bearer ') === 0) {
            $newKey = trim(substr($newKey, 7));
        }
        if ($newKey !== '' && !str_starts_with($newKey, '•')) {
            // Stored as ciphertext; SrmClient::apiKey() decrypts the v1: value when reading it.
            $settings->set('srm_api_key', Crypto::encrypt($newKey), $uid);
            App::audit()->log('srm.key_set', 'setting', null, 'SRM API key set/updated (…' . substr($newKey, -4) . ')', null, null, $uid);
        }
        App::audit()->log('srm.settings_saved', 'setting', null, 'SRM settings saved (enabled=' . ($enabled ? 'yes' : 'no') . ', ' . count($picked) . ' employee(s))', null, null, $uid);
        // Push changes to the SRM: office hours (on enable), and each employee whose access changed.
        $srm = App::get(SrmService::class);
        if ($enabled) {
            if (!$wasEnabled) {
                $srm->syncOfficeHours();
            }
            foreach (array_values(array_unique(array_merge($before, $picked))) as $eid) {
                if (in_array($eid, $before, true) !== in_array($eid, $picked, true)) {
                    $srm->syncEmployee($eid);
                }
            }
        }
        return $this->redirect('/settings/srm', 'SRM settings saved.');
    }

    public function test(Request $request): Response
    {
        $client = App::get(SrmClient::class);
        $key = $client->apiKey();
        if ($key === '') {
            \App\Core\Session::flash('error', 'No API key is saved yet. Paste the srmhr_ key in the field above, press "Save settings" first, then press Test connection.');
            return $this->redirect('/settings/srm');
        }
        // what was actually saved (helps you compare with the SRM without revealing the key)
        $about = 'saved key: …' . substr($key, -4) . ', ' . strlen($key) . ' chars, starts "srmhr_": ' . (str_starts_with($key, 'srmhr_') ? 'yes' : 'NO');
        try {
            $items = $client->getEmployees();
            return $this->redirect('/settings/srm', 'Connected to the SRM — ' . count($items) . ' SRM account(s) found (' . $about . ').');
        } catch (SrmException $e) {
            $hint = $e->srmCode === 'BAD_HR_KEY'
                ? ' The SRM rejected this key (' . $about . '). Re-copy the key from the SRM (Settings → System → Attendance and HR portal; press "New API key" if unsure it is current), paste it with no spaces, press Save settings, then Test.'
                : ($e->srmCode === 'UNAVAILABLE' ? ' Could not reach the SRM — check the base URL and that the server has internet access.' : '');
            \App\Core\Session::flash('error', 'SRM test failed: ' . $e->srmCode . ' — ' . $e->getMessage() . '.' . $hint);
            return $this->redirect('/settings/srm');
        }
    }

    public function syncNow(Request $request): Response
    {
        $srm = $this->srm();
        if (!$srm->enabled()) {
            return $this->redirect('/settings/srm', 'Turn the module on first.');
        }
        $q = $srm->processQueue();
        $n = $srm->pullRange(date('Y-m-d', strtotime('-1 day')), date('Y-m-d'));
        return $this->redirect('/settings/srm', "Synced: {$q['sent']} login change(s), $n attendance day(s) pulled.");
    }
}
