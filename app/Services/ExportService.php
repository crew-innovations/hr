<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Response;
use App\Core\View;
use App\Support\XlsxWriter;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Turns a report table into CSV, XLSX or PDF downloads.
 */
class ExportService
{
    /**
     * @param list<string> $headers
     * @param list<list<scalar|null>> $rows
     */
    public function download(string $format, string $title, string $fileBase, array $headers, array $rows, string $subtitle = ''): Response
    {
        $fileBase = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $fileBase) ?: 'report';
        App::audit()->log('report.exported', 'report', null, "$title exported as " . strtoupper($format));
        return match ($format) {
            'xlsx' => Response::file(XlsxWriter::build($title, $headers, $rows), $fileBase . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'pdf' => Response::file($this->pdf($title, $subtitle, $headers, $rows), $fileBase . '.pdf', 'application/pdf'),
            default => Response::file($this->csv($headers, $rows), $fileBase . '.csv', 'text/csv; charset=UTF-8'),
        };
    }

    public function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF"); // BOM so Excel opens UTF-8 correctly
        fputcsv($handle, $headers, ',', '"', '\\');
        foreach ($rows as $row) {
            // neutralise spreadsheet formula injection
            $row = array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) && !preg_match('/^-?\d/', $v) ? "'" . $v : $v, $row);
            fputcsv($handle, $row, ',', '"', '\\');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    public function pdf(string $title, string $subtitle, array $headers, array $rows): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        $options->set('tempDir', storage_path('cache'));
        $options->set('fontCache', storage_path('cache'));
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(View::render('pdf/report', compact('title', 'subtitle', 'headers', 'rows'), null), 'UTF-8');
        $dompdf->setPaper('A4', count($headers) > 6 ? 'landscape' : 'portrait');
        $dompdf->render();
        return (string) $dompdf->output();
    }
}
