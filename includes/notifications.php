<?php
/**
 * SkillBridge Campus - Unified In-App & Email Notification Helpers
 *
 * Always persists the in-app notification row in the database.
 * Attempts email dispatch via sb_send_email() in non-blocking mode so any
 * SMTP connectivity issue never breaks core application workflows.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mailer.php';

/**
 * Create an in-app notification for a user and optionally send a matching email.
 */
function notify_user(
    mysqli $conn,
    int $userId,
    string $message,
    string $type,
    ?string $emailSubject = null,
    ?string $actionPath = null,
    bool $sendEmail = true,
    bool $allowNonActiveRecipient = false
): void {
    $stmt = db_exec(
        $conn,
        'INSERT INTO notifications (user_id, message, notification_type, is_read)
         VALUES (?, ?, ?, 0)',
        'iss',
        [$userId, $message, $type]
    );
    $stmt->close();

    if (!$sendEmail) {
        return;
    }

    try {
        $recipient = db_fetch_one(
            $conn,
            "SELECT full_name, email, account_status FROM users WHERE user_id = ? LIMIT 1",
            'i',
            [$userId]
        );
        if ($recipient === null || (!$allowNonActiveRecipient && ($recipient['account_status'] ?? '') !== 'Active')
) {
    return;
}

        $subject = $emailSubject !== null && trim($emailSubject) !== ''
            ? trim($emailSubject)
            : (APP_NAME . ': ' . $type);
        $url = $actionPath !== null && $actionPath !== '' ? app_url($actionPath) : app_url('index.php');

        sb_send_email(
            (string) $recipient['email'],
            (string) $recipient['full_name'],
            $subject,
            $message,
            $url,
            'Open ' . APP_NAME
        );
    } catch (Throwable $e) {
        error_log('[SkillBridge Notify Email Error] ' . $e->getMessage());
    }
}

/**
 * Notify all Active Administrator accounts in-app and via non-blocking email.
 */
function notify_active_admins(
    mysqli $conn,
    string $message,
    string $type,
    ?string $emailSubject = null,
    ?string $actionPath = 'admin/dashboard.php',
    bool $sendEmail = true
): void {
    $admins = db_fetch_all(
        $conn,
        "SELECT user_id, full_name, email
         FROM users
         WHERE role = 'Administrator' AND account_status = 'Active'"
    );

    if ($admins === []) {
        return;
    }

    $stmt = $conn->prepare(
        'INSERT INTO notifications (user_id, message, notification_type, is_read)
         VALUES (?, ?, ?, 0)'
    );
    if ($stmt instanceof mysqli_stmt) {
        try {
            foreach ($admins as $adm) {
                $admId = (int) $adm['user_id'];
                $stmt->bind_param('iss', $admId, $message, $type);
                $stmt->execute();
            }
        } finally {
            $stmt->close();
        }
    }

    if (!$sendEmail) {
        return;
    }

    $subject = $emailSubject !== null && trim($emailSubject) !== ''
        ? trim($emailSubject)
        : (APP_NAME . ' Admin Alert: ' . $type);
    $url = $actionPath !== null && $actionPath !== '' ? app_url($actionPath) : app_url('admin/dashboard.php');

    foreach ($admins as $adm) {
        try {
            sb_send_email(
                (string) $adm['email'],
                (string) $adm['full_name'],
                $subject,
                $message,
                $url,
                'Open Admin Console'
            );
        } catch (Throwable $e) {
            error_log('[SkillBridge Admin Notify Email Error] ' . $e->getMessage());
        }
    }
}
