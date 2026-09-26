<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\PayrollLockService;
use App\Services\PayrollService;
use App\Services\PayslipService;
use App\Support\Period;

final class PayslipController extends Controller
{
    public function index(Request $request): Response
    {
        $runs = $this->db()->fetchAll("SELECT * FROM payroll_runs WHERE status IN ('finalized','paid','emailed') ORDER BY period DESC");
        $period = Period::isValid($request->query('period')) ? (string) $request->query('period') : ($runs[0]['period'] ?? Period::current()->key());
        $run = App::get(PayrollService::class)->run($period);
        $final = $run && in_array($run['status'], PayrollLockService::LOCKED_STATUSES, true);
        $items = $final ? App::get(PayrollService::class)->items((int) $run['id']) : [];
        return $this->view('payslips/index', ['title' => 'Payslips', 'runs' => $runs, 'period' => $period, 'run' => $run, 'final' => $final, 'items' => $items]);
    }

    public function generate(Request $request): Response
    {
        $data = $this->validate($request, ['run_id' => 'required|int']);
        $run = App::get(PayrollService::class)->runById((int) $data['run_id']);
        $result = App::get(PayslipService::class)->generateForRun((int) $data['run_id'], $this->userId(), (bool) $request->input('force'));
        if ($result['errors']) {
            Session::flash('warning', implode(' ', array_slice($result['errors'], 0, 5)));
        }
        return $this->redirect('/payslips?period=' . ($run['period'] ?? ''), $result['generated'] . ' payslip(s) generated.');
    }

    public function download(Request $request, string $id): Response
    {
        $service = App::get(PayslipService::class);
        $item = $service->item($this->intParam($id));
        if (!$service->isFinal($item)) {
            return $this->preview($request, $id);
        }
        $path = $service->ensure((int) $item['id'], $this->userId());
        App::audit()->log('payslip.downloaded', 'payroll_item', $item['id'], 'Payslip downloaded: ' . $item['employee_name'] . ' — ' . period_label($item['period']));
        return Response::download($path, $service->fileName($item), 'application/pdf', (bool) $request->query('inline'));
    }

    /** Draft preview for non-finalized payroll (not stored, watermarked). */
    public function preview(Request $request, string $id): Response
    {
        $service = App::get(PayslipService::class);
        $item = $service->item($this->intParam($id));
        $pdf = $service->renderPdf($item, !$service->isFinal($item));
        return (new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $service->fileName($item) . '"',
            'Cache-Control' => 'private, no-store',
        ]));
    }
}
