<?php
/**
 * SkillBridge Campus - Email Delivery Helper (PHPMailer SMTP + Dev Log Mode)
 *
 * Uses PHPMailer via Composer when MAIL_MODE = "smtp".
 * Writes safe HTML email previews into storage/mail_logs/ when MAIL_MODE = "dev".
 * Failures are logged gracefully and never break core database operations.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';

/**
 * Strip CR/LF control characters to prevent email header injection.
 */
function sb_clean_mail_header(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
}

/**
 * Render an HTML email body safely with application branding.
 */
function sb_render_email_html(
    string $recipientName,
    string $subject,
    string $messageBody,
    ?string $actionUrl = null,
    ?string $actionLabel = null
): string {
    $safeAppName = htmlspecialchars(APP_NAME, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeSubject = htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeName = htmlspecialchars($recipientName !== '' ? $recipientName : 'Student', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeMessage = nl2br(htmlspecialchars($messageBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

    $ctaHtml = '';
    if ($actionUrl !== null && $actionUrl !== '') {
        $safeUrl = htmlspecialchars($actionUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLabel = htmlspecialchars($actionLabel ?: 'Open SkillBridge Campus', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $ctaHtml = '<p style="margin:20px 0;"><a href="' . $safeUrl . '" style="display:inline-block;padding:10px 18px;background:#1d4ed8;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">' . $safeLabel . '</a></p>';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>' . $safeSubject . '</title></head>
<body style="font-family:Arial,Helvetica,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:24px;">
  <div style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:24px;">
    <h2 style="margin:0 0 12px;color:#1e3a8a;">' . $safeAppName . '</h2>
    <p style="margin:0 0 12px;">Hello ' . $safeName . ',</p>
    <p style="margin:0 0 16px;line-height:1.55;">' . $safeMessage . '</p>
    ' . $ctaHtml . '
    <hr style="border:none;border-top:1px solid #e2e8f0;margin:20px 0;">
    <p style="margin:0;font-size:12px;color:#64748b;">This automated notice was sent by ' . $safeAppName . '.</p>
  </div>
</body>
</html>';
}

/**
 * Send an email via SMTP (PHPMailer) or save a preview file in MAIL_MODE = "dev".
 * Never throws; returns a status array.
 *
 * @return array{sent: bool, mode: string, error: ?string, log_file: ?string}
 */
function sb_send_email(
    string $toEmail,
    string $toName,
    string $subject,
    string $messageBody,
    ?string $actionUrl = null,
    ?string $actionLabel = null
): array {
    $cleanEmail = sb_clean_mail_header($toEmail);
    $cleanName = sb_clean_mail_header($toName);
    $cleanSubject = sb_clean_mail_header($subject);

    if ($cleanEmail === '' || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
        return ['sent' => false, 'mode' => MAIL_MODE, 'error' => 'Invalid recipient email address.', 'log_file' => null];
    }

    $htmlBody = sb_render_email_html($cleanName, $cleanSubject, $messageBody, $actionUrl, $actionLabel);
    $plainBody = "Hello " . ($cleanName !== '' ? $cleanName : 'User') . ",\n\n"
        . $messageBody . "\n"
        . ($actionUrl !== null && $actionUrl !== '' ? "\nLink: " . $actionUrl . "\n" : '')
        . "\n--\n" . APP_NAME . "\n";

    if (MAIL_MODE === 'dev') {
        try {
            $timestamp = date('Ymd_His');
            $rand = bin2hex(random_bytes(4));
            $fileName = sprintf('mail_%s_%s.html', $timestamp, $rand);
            $filePath = MAIL_LOG_STORAGE_PATH . DIRECTORY_SEPARATOR . $fileName;

            $previewHeader = "<!--\n"
                . "SKILLBRIDGE CAMPUS DEV MAIL PREVIEW\n"
                . "Date: " . date('c') . "\n"
                . "From: " . SMTP_FROM_NAME . " <" . SMTP_FROM_EMAIL . ">\n"
                . "To: " . $cleanName . " <" . $cleanEmail . ">\n"
                . "Subject: " . $cleanSubject . "\n"
                . "-->\n";

            if (file_put_contents($filePath, $previewHeader . $htmlBody, LOCK_EX) === false) {
                error_log('[SkillBridge Dev Mail Error] Unable to write preview file: ' . $filePath);
                return ['sent' => false, 'mode' => 'dev', 'error' => 'Unable to write dev mail preview.', 'log_file' => null];
            }

            $summaryLine = sprintf(
                "[%s] DEV MAIL | To: %s | Subject: %s | File: %s\n",
                date('Y-m-d H:i:s'),
                $cleanEmail,
                $cleanSubject,
                $fileName
            );
            @file_put_contents(MAIL_LOG_STORAGE_PATH . DIRECTORY_SEPARATOR . 'mail_dispatch.log', $summaryLine, FILE_APPEND | LOCK_EX);

            return ['sent' => true, 'mode' => 'dev', 'error' => null, 'log_file' => $fileName];
        } catch (Throwable $e) {
            error_log('[SkillBridge Dev Mail Exception] ' . $e->getMessage());
            return ['sent' => false, 'mode' => 'dev', 'error' => $e->getMessage(), 'log_file' => null];
        }
    }

    // Production / Staging SMTP Mode via PHPMailer
    $autoloadPath = SB_ROOT . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) && is_file($autoloadPath)) {
        require_once $autoloadPath;
    }

    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        error_log('[SkillBridge SMTP Error] PHPMailer is not installed. Run "composer install" in project root.');
        return ['sent' => false, 'mode' => 'smtp', 'error' => 'PHPMailer package is not installed.', 'log_file' => null];
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->Port = SMTP_PORT;
        $mail->CharSet = 'UTF-8';
        $mail->Timeout = 10;

        if (SMTP_USER !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = SMTP_USER;
            $mail->Password = SMTP_PASS;
        } else {
            $mail->SMTPAuth = false;
        }

        if (SMTP_ENCRYPTION === 'tls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } elseif (SMTP_ENCRYPTION === 'ssl') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPAutoTLS = false;
        }

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($cleanEmail, $cleanName);
        $mail->isHTML(true);
        $mail->Subject = $cleanSubject;
        $mail->Body = $htmlBody;
        $mail->AltBody = $plainBody;

        $mail->send();
        return ['sent' => true, 'mode' => 'smtp', 'error' => null, 'log_file' => null];
    } catch (Throwable $e) {
        error_log(sprintf('[SkillBridge SMTP Error] To=%s Subject="%s" Error=%s', $cleanEmail, $cleanSubject, $e->getMessage()));
        return ['sent' => false, 'mode' => 'smtp', 'error' => $e->getMessage(), 'log_file' => null];
    }
}
