<?php
/**
 * SkillBridge Campus - Learning Request & Session Lifecycle Helpers
 *
 * Enforces:
 * - Two-participant authorization (requester + listing provider)
 * - Accepted -> In Progress transition on first session start
 * - Parent request stays In Progress between sessions (never auto-completes)
 * - Provider-only overall completion confirmation once all planned sessions finish
 * - Mutual approval workflow for Reschedule / Cancel proposals on Scheduled sessions
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notifications.php';

/**
 * Fetch a learning request only if $userId is either the requester or listing provider.
 *
 * @return array<string, mixed>|null
 */
function fetch_learning_request_for_participant(mysqli $conn, int $requestId, int $userId, bool $forUpdate = false): ?array
{
    $sql = "SELECT lr.request_id, lr.requester_id, lr.listing_id, lr.offered_listing_id,
                   lr.request_type, lr.request_message, lr.status, lr.request_date,
                   ssl_req.user_id AS provider_id,
                   s.skill_name, sc.category_name,
                   req_u.full_name AS requester_name,
                   prov_u.full_name AS provider_name,
                   offered_s.skill_name AS offered_skill_name
            FROM learning_requests lr
            INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
            INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
            INNER JOIN skill_categories sc ON sc.category_id = s.category_id
            INNER JOIN users req_u ON req_u.user_id = lr.requester_id
            INNER JOIN users prov_u ON prov_u.user_id = ssl_req.user_id
            LEFT JOIN student_skill_listings ssl_off ON ssl_off.listing_id = lr.offered_listing_id
            LEFT JOIN skills offered_s ON offered_s.skill_id = ssl_off.skill_id
            WHERE lr.request_id = ?
              AND (lr.requester_id = ? OR ssl_req.user_id = ?)
            LIMIT 1";

    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    return db_fetch_one($conn, $sql, 'iii', [$requestId, $userId, $userId]);
}

/**
 * Fetch a learning session only if $userId is a participant of the parent request.
 *
 * @return array<string, mixed>|null
 */
function fetch_session_for_participant(mysqli $conn, int $sessionId, int $userId, bool $forUpdate = false): ?array
{
    $sql = "SELECT ls.*,
                   lr.requester_id, lr.listing_id, lr.request_type, lr.status AS request_status,
                   ssl_req.user_id AS provider_id,
                   s.skill_name, sc.category_name,
                   req_u.full_name AS requester_name,
                   prov_u.full_name AS provider_name,
                   chg_u.full_name AS change_requester_name
            FROM learning_sessions ls
            INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
            INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
            INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
            INNER JOIN skill_categories sc ON sc.category_id = s.category_id
            INNER JOIN users req_u ON req_u.user_id = lr.requester_id
            INNER JOIN users prov_u ON prov_u.user_id = ssl_req.user_id
            LEFT JOIN users chg_u ON chg_u.user_id = ls.change_requested_by
            WHERE ls.session_id = ?
              AND (lr.requester_id = ? OR ssl_req.user_id = ?)
            LIMIT 1";

    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    return db_fetch_one($conn, $sql, 'iii', [$sessionId, $userId, $userId]);
}

/**
 * Evaluate whether a learning request satisfies all rules for provider-confirmed completion.
 *
 * @return array{eligible: bool, reason: string, stats: array<string, int>}
 */
function evaluate_request_completion_eligibility(mysqli $conn, int $requestId): array
{
    $req = db_fetch_one(
        $conn,
        'SELECT request_id, status FROM learning_requests WHERE request_id = ? LIMIT 1',
        'i',
        [$requestId]
    );

    $row = db_fetch_one(
        $conn,
        "SELECT COUNT(*) AS total_count,
                SUM(CASE WHEN session_status = 'Scheduled' THEN 1 ELSE 0 END) AS scheduled_count,
                SUM(CASE WHEN session_status = 'In Progress' THEN 1 ELSE 0 END) AS in_progress_count,
                SUM(CASE WHEN session_status = 'Completed' THEN 1 ELSE 0 END) AS completed_count,
                SUM(CASE WHEN session_status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN change_request_status = 'Pending' THEN 1 ELSE 0 END) AS pending_changes_count
         FROM learning_sessions
         WHERE request_id = ?",
        'i',
        [$requestId]
    );

    $stats = [
        'total'           => (int) ($row['total_count'] ?? 0),
        'scheduled'       => (int) ($row['scheduled_count'] ?? 0),
        'in_progress'     => (int) ($row['in_progress_count'] ?? 0),
        'completed'       => (int) ($row['completed_count'] ?? 0),
        'cancelled'       => (int) ($row['cancelled_count'] ?? 0),
        'pending_changes' => (int) ($row['pending_changes_count'] ?? 0),
    ];

    if ($req === null) {
        return ['eligible' => false, 'reason' => 'Learning request not found.', 'stats' => $stats];
    }

    if ($req['status'] === 'Completed') {
        return ['eligible' => false, 'reason' => 'This learning request is already marked Completed.', 'stats' => $stats];
    }

    if ($req['status'] !== 'In Progress') {
        return ['eligible' => false, 'reason' => 'At least one learning session must start before the request can be completed.', 'stats' => $stats];
    }

    if ($stats['total'] === 0) {
        return ['eligible' => false, 'reason' => 'At least one learning session must exist.', 'stats' => $stats];
    }

    if ($stats['completed'] === 0) {
        return ['eligible' => false, 'reason' => 'At least one session must be marked Completed.', 'stats' => $stats];
    }

    if ($stats['scheduled'] > 0 || $stats['in_progress'] > 0) {
        return [
            'eligible' => false,
            'reason'   => 'All planned sessions must finish before confirming completion (Scheduled or In Progress sessions still remain).',
            'stats'    => $stats,
        ];
    }

    if ($stats['pending_changes'] > 0) {
        return ['eligible' => false, 'reason' => 'Resolve all pending session change or cancellation requests first.', 'stats' => $stats];
    }

    return ['eligible' => true, 'reason' => 'All planned sessions have finished and this request is ready for completion.', 'stats' => $stats];
}

/**
 * Validate YYYY-MM-DD date string.
 */
function parse_session_date(string $rawDate): ?string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', trim($rawDate));
    if ($dt === false || $dt->format('Y-m-d') !== trim($rawDate)) {
        return null;
    }
    return $dt->format('Y-m-d');
}

/**
 * Validate HH:MM or HH:MM:SS time string and normalize to HH:MM:SS.
 */
function parse_session_time(string $rawTime): ?string
{
    $trimmed = trim($rawTime);
    foreach (['H:i', 'H:i:s'] as $format) {
        $dt = DateTimeImmutable::createFromFormat($format, $trimmed);
        if ($dt !== false && $dt->format($format) === $trimmed) {
            return $dt->format('H:i:s');
        }
    }
    return null;
}

/**
 * Insert an in-app notification record and send non-blocking email via Notification Service.
 */
function lifecycle_notify(mysqli $conn, int $recipientUserId, string $message, string $type): void
{
    notify_user($conn, $recipientUserId, $message, $type, null, 'student/sessions.php', true);
}
