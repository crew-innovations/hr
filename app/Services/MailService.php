<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Logger;
use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends mail through PHPMailer using settings (DB) or .env values.
 * send() returns only when the SMTP server accepted the message; any failure
 * throws, so callers never mark a message "sent" that was not accepted.
 */
class MailService
{
    /**
     * @param list<array{path:string,name:string}> $attachments
     */
    public function send(string $toEmail, ?string $toName, string $subject, string $body, array $attachments = [], ?bool $confidential = null): void
    {
        $settings = App::settings();
        $driver = (string) $settings->get('mail_driver', 'smtp');
        $fromAddress = (string) $settings->get('mail_from_address', '');
        $fromName = (string) $settings->get('mail_from_name', 'HR');
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException("Invalid recipient address: $toEmail");
        }

        if ($driver === 'log') {
            Logger::info('MAIL (log driver, not delivered)', ['to' => $toEmail, 'subject' => $subject, 'attachments' => array_column($attachments, 'name')]);
            return;
        }
        if ($fromAddress === '' || !filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Sender address is not configured (Settings > Email > From email).');
        }

        $mail = new PHPMailer(true);
        try {
            $mail->CharSet = PHPMailer::CHARSET_UTF8;
            if ($driver === 'smtp') {
                $host = (string) $settings->get('smtp_host', '');
                if ($host === '') {
                    throw new \RuntimeException('SMTP host is not configured (Settings > Email).');
                }
                $mail->isSMTP();
                $mail->Host = $host;
                $mail->Port = $settings->int('smtp_port', 587);
                $username = (string) $settings->get('smtp_username', '');
                if ($username !== '') {
                    $mail->SMTPAuth = true;
                    $mail->Username = $username;
                    $mail->Password = (string) $settings->get('smtp_password', '');
                }
                $encryption = (string) $settings->get('smtp_encryption', 'tls');
                $mail->SMTPSecure = match ($encryption) {
                    'ssl' => PHPMailer::ENCRYPTION_SMTPS,
                    'tls' => PHPMailer::ENCRYPTION_STARTTLS,
                    default => '',
                };
                $mail->SMTPAutoTLS = $encryption !== 'none';
                $mail->Timeout = 20;
            } else {
                $mail->isMail();
            }
            $mail->setFrom($fromAddress, $fromName);
            $mail->addAddress($toEmail, (string) $toName);
            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->Body = $this->htmlBody($body, $confidential ?? ($attachments !== []));
            $mail->AltBody = $body;
            foreach ($attachments as $attachment) {
                if (!is_file($attachment['path'])) {
                    throw new \RuntimeException('Attachment not found: ' . $attachment['name']);
                }
                $mail->addAttachment($attachment['path'], $attachment['name'], PHPMailer::ENCODING_BASE64, $attachment['type'] ?? '');
            }
            $mail->send();
        } catch (MailException $e) {
            throw new \RuntimeException($mail->ErrorInfo ?: $e->getMessage(), 0, $e);
        }
    }

    /** @param bool $confidential payslip emails (with a PDF) get the confidentiality note, others a plain one */
    private function htmlBody(string $text, bool $confidential = false): string
    {
        $company = e((string) App::settings()->get('company_name', ''));
        $footer = $confidential
            ? 'This message contains confidential salary information intended only for the named recipient.'
            : 'This is an automatic message from ' . ($company !== '' ? $company : 'the') . ' HR system. If something is not right, please contact HR.';
        $paragraphs = array_map(fn ($p) => '<p style="margin:0 0 14px">' . nl2br(e(trim($p))) . '</p>', preg_split("/\n\s*\n/", trim($text)) ?: []);
        return '<!doctype html><html><body style="margin:0;background:#f4f6fa;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;color:#1f2a44;font-size:14px;line-height:1.55">'
            . '<table role="presentation" width="100%" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e3e7ef;border-radius:8px">'
            . '<tr><td style="height:4px;background:#2553c7;border-radius:8px 8px 0 0"></td></tr>'
            . '<tr><td style="padding:24px 28px 10px;font-weight:bold;font-size:16px;color:#152a4d">' . $company . '</td></tr>'
            . '<tr><td style="padding:6px 28px 18px">' . implode('', $paragraphs) . '</td></tr>'
            . '<tr><td style="padding:14px 28px;border-top:1px solid #e3e7ef;color:#8a93a6;font-size:12px">' . $footer . '</td></tr>'
            . '</table></body></html>';
    }

    /** @param array<string,string> $vars */
    public static function interpolate(string $template, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => $vars[$m[1]] ?? $m[0], $template) ?? $template;
    }
}
