<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

/**
 * Send an HTML email via SMTP using PHPMailer.
 *
 * @return array{ok: bool, error: string}
 */
function womgo_send_mail(
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $plainBody = ''
): array {
    $phpMailerDir = dirname(__DIR__) . '/phpmailer';
    if (!is_file($phpMailerDir . '/PHPMailer.php')) {
        return ['ok' => false, 'error' => 'PHPMailer library is missing on the server.'];
    }
    require_once $phpMailerDir . '/Exception.php';
    require_once $phpMailerDir . '/PHPMailer.php';
    require_once $phpMailerDir . '/SMTP.php';

    if (!defined('WOMGO_SMTP_HOST') || WOMGO_SMTP_HOST === '') {
        return ['ok' => false, 'error' => 'SMTP is not configured (set WOMGO_SMTP_HOST in config.php).'];
    }

    $mail = new PHPMailer(true);
    $debugLog = '';
    $debugEnabled = defined('WOMGO_SMTP_DEBUG') && WOMGO_SMTP_DEBUG;

    try {
        $mail->isSMTP();
        $mail->Host       = WOMGO_SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = defined('WOMGO_SMTP_USER') ? WOMGO_SMTP_USER : '';
        $mail->Password   = defined('WOMGO_SMTP_PASS') ? WOMGO_SMTP_PASS : '';
        $mail->Port       = defined('WOMGO_SMTP_PORT') ? (int) WOMGO_SMTP_PORT : 587;
        if (defined('WOMGO_SMTP_SECURE') && WOMGO_SMTP_SECURE !== '') {
            $mail->SMTPSecure = WOMGO_SMTP_SECURE;
        } else {
            $mail->SMTPSecure = ((int) $mail->Port === 465)
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
        }
        $mail->CharSet = 'UTF-8';

        if ($debugEnabled) {
            $mail->SMTPDebug   = 3;
            $mail->Debugoutput = function ($str, $level) use (&$debugLog) {
                $debugLog .= '[' . $level . '] ' . $str . "\n";
            };
        }

        $fromEmail = defined('WOMGO_SMTP_FROM_EMAIL') ? WOMGO_SMTP_FROM_EMAIL : WOMGO_SMTP_USER;
        $fromName  = defined('WOMGO_SMTP_FROM_NAME')  ? WOMGO_SMTP_FROM_NAME  : 'womgo';
        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($toEmail, $toName);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->AltBody = $plainBody !== '' ? $plainBody : strip_tags($htmlBody);

        $mail->send();
        return ['ok' => true, 'error' => ''];
    } catch (Exception $e) {
        $msg = $mail->ErrorInfo ?: $e->getMessage();
        if ($debugEnabled && $debugLog !== '') {
            $msg .= "\n\n--- SMTP debug log ---\n" . $debugLog;
        }
        return ['ok' => false, 'error' => $msg];
    }
}
