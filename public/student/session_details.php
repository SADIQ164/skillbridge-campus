<?php
/**
 * SkillBridge Campus - Session Details & Mutual Change/Cancellation Workflow
 *
 * Enforces:
 * - Only the two participants can view or manage the session
 * - Starting first session transitions parent request Accepted -> In Progress
 * - Completing a session NEVER auto-completes parent request
 * - Agreed sessions cannot be overwritten directly; Reschedule / Cancel proposals
 *   require approval/confirmation by the other participant
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/lifecycle.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$sessionId = get_int('id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('session_id') !== null) {
    $sessionId = post_int('session_id');
}

if ($sessionId === null) {
    set_flash('error', 'No learning session specified.');
    redirect_to('student/sessions.php');
}

$session = fetch_session_for_participant($conn, $sessionId, $userId);
if ($session === null) {
    set_flash('error', 'Learning session not found or access denied.');
    redirect_to('student/sessions.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectSelf = 'student/session_details.php?id=' . $sessionId;
    require_valid_csrf($redirectSelf);
    $action = post_string('action', 40);

    // 1. Start Scheduled session -> In Progress (and parent request Accepted -> In Progress)
    if ($action === 'start_session') {
        try {
            db_transaction(static function (mysqli $conn) use ($sessionId, $userId, $student): void {
                $sess = fetch_session_for_participant($conn, $sessionId, $userId, true);
                if ($sess === null) {
                    throw new RuntimeException('NOT_FOUND');
                }
                if ($sess['session_status'] !== 'Scheduled') {
                    throw new RuntimeException('Only Scheduled sessions can be started.');
                }
                if ($sess['change_request_status'] === 'Pending') {
                    throw new RuntimeException('Resolve the pending change or cancellation request before starting this session.');
                }
                if (!in_array($sess['request_status'], ['Accepted', 'In Progress'], true)) {
                    throw new RuntimeException('Parent learning request is not active.');
                }

                $stmt = db_exec(
                    $conn,
                    "UPDATE learning_sessions SET session_status = 'In Progress' WHERE session_id = ?",
                    'i',
                    [$sessionId]
                );
                $stmt->close();

                if ($sess['request_status'] === 'Accepted') {
                    $rStmt = db_exec(
                        $conn,
                        "UPDATE learning_requests SET status = 'In Progress' WHERE request_id = ?",
                        'i',
                        [(int) $sess['request_id']]
                    );
                    $rStmt->close();
                }

                $partnerId = ((int) $sess['requester_id'] === $userId)
                    ? (int) $sess['provider_id']
                    : (int) $sess['requester_id'];

                lifecycle_notify(
                    $conn,
                    $partnerId,
                    sprintf('%s marked the "%s" session on %s as In Progress.', (string) $student['full_name'], (string) $sess['skill_name'], (string) $sess['session_date']),
                    'Session In Progress'
                );
            });

            set_flash('success', 'Session is now In Progress.');
        } catch (RuntimeException $e) {
            set_flash('error', $e->getMessage());
        }
        redirect_to($redirectSelf);
    }

    // 2. Mark In Progress session -> Completed (keeps parent request In Progress!)
    if ($action === 'complete_session') {
        try {
            db_transaction(static function (mysqli $conn) use ($sessionId, $userId, $student): void {
                $sess = fetch_session_for_participant($conn, $sessionId, $userId, true);
                if ($sess === null) {
                    throw new RuntimeException('NOT_FOUND');
                }
                if ($sess['session_status'] !== 'In Progress') {
                    throw new RuntimeException('Only an In Progress session can be marked Completed.');
                }

                $stmt = db_exec(
                    $conn,
                    "UPDATE learning_sessions SET session_status = 'Completed' WHERE session_id = ?",
                    'i',
                    [$sessionId]
                );
                $stmt->close();

                // Parent learning_requests.status remains In Progress until provider explicitly confirms overall completion!
                $partnerId = ((int) $sess['requester_id'] === $userId)
                    ? (int) $sess['provider_id']
                    : (int) $sess['requester_id'];

                lifecycle_notify(
                    $conn,
                    $partnerId,
                    sprintf('Your "%s" session on %s was marked Completed. You may now submit a peer review.', (string) $sess['skill_name'], (string) $sess['session_date']),
                    'Session Completed'
                );
            });

            set_flash('success', 'Session marked Completed! Both participants can now review this session. The parent learning request remains In Progress until all planned sessions finish and the provider confirms completion.');
        } catch (RuntimeException $e) {
            set_flash('error', $e->getMessage());
        }
        redirect_to($redirectSelf);
    }

    // 3. Propose Reschedule on a Scheduled session
    if ($action === 'propose_reschedule') {
        $rawDate = post_string('proposed_date', 20);
        $rawStart = post_string('proposed_start_time', 20);
        $rawEnd = post_string('proposed_end_time', 20);
        $pMode = post_string('proposed_mode', 20);
        $pLink = post_string('proposed_meeting_link', 255);
        $pLocation = post_string('proposed_location_details', 255);
        $reason = post_string('change_reason', 1000);

        $errors = [];
        $pDate = parse_session_date($rawDate);
        $pStart = parse_session_time($rawStart);
        $pEnd = parse_session_time($rawEnd);

        if ($pDate === null) {
            $errors[] = 'Please provide a valid proposed session date.';
        } elseif ($pDate < date('Y-m-d')) {
            $errors[] = 'Proposed session date cannot be in the past.';
        }

        if ($pStart === null || $pEnd === null) {
            $errors[] = 'Please provide valid proposed start and end times.';
        } elseif ($pEnd <= $pStart) {
            $errors[] = 'Proposed end time must be later than proposed start time.';
        }

        if (!in_array($pMode, ['Online', 'Physical'], true)) {
            $errors[] = 'Please select a valid proposed session mode.';
        } elseif ($pMode === 'Online') {
            if (!is_valid_http_url($pLink)) {
                $errors[] = 'Online mode requires a valid http:// or https:// meeting link.';
            }
            $pLocation = '';
        } else {
            if ($pLocation === '' || mb_strlen($pLocation, 'UTF-8') < 3) {
                $errors[] = 'Physical mode requires agreed location details.';
            }
            $pLink = '';
        }

        if ($reason === '' || mb_strlen($reason, 'UTF-8') < 5) {
            $errors[] = 'Please provide a brief reason for requesting this schedule change.';
        }

        if ($errors !== []) {
            set_old_input($_POST);
            set_validation_errors($errors);
            redirect_to($redirectSelf);
        }

        $pLinkParam = $pLink !== '' ? $pLink : null;
        $pLocParam = $pLocation !== '' ? $pLocation : null;

        try {
            db_transaction(static function (mysqli $conn) use (
                $sessionId,
                $userId,
                $pDate,
                $pStart,
                $pEnd,
                $pMode,
                $pLinkParam,
                $pLocParam,
                $reason,
                $student
            ): void {
                $sess = fetch_session_for_participant($conn, $sessionId, $userId, true);
                if ($sess === null) {
                    throw new RuntimeException('Session not found.');
                }
                if ($sess['session_status'] !== 'Scheduled') {
                    throw new RuntimeException('Only Scheduled sessions can have change requests.');
                }
                if ($sess['change_request_status'] === 'Pending') {
                    throw new RuntimeException('A change or cancellation request is already pending approval.');
                }

                $stmt = db_exec(
                    $conn,
                    "UPDATE learning_sessions
                     SET change_type = 'Reschedule',
                         proposed_date = ?,
                         proposed_start_time = ?,
                         proposed_end_time = ?,
                         proposed_mode = ?,
                         proposed_meeting_link = ?,
                         proposed_location_details = ?,
                         change_reason = ?,
                         change_requested_by = ?,
                         change_request_status = 'Pending'
                     WHERE session_id = ?",
                    'sssssssii',
                    [$pDate, $pStart, $pEnd, $pMode, $pLinkParam, $pLocParam, $reason, $userId, $sessionId]
                );
                $stmt->close();

                $partnerId = ((int) $sess['requester_id'] === $userId)
                    ? (int) $sess['provider_id']
                    : (int) $sess['requester_id'];

                lifecycle_notify(
                    $conn,
                    $partnerId,
                    sprintf('%s proposed rescheduling the "%s" session to %s (%s–%s). Please approve or reject.', (string) $student['full_name'], (string) $sess['skill_name'], $pDate, substr($pStart, 0, 5), substr($pEnd, 0, 5)),
                    'Session Change Requested'
                );
            });

            clear_old_input();
            set_flash('success', 'Schedule change proposal sent. The session will only update if your partner approves it.');
        } catch (RuntimeException $e) {
            set_old_input($_POST);
            set_flash('error', $e->getMessage());
        }
        redirect_to($redirectSelf);
    }

    // 4. Propose Cancellation on a Scheduled session
    if ($action === 'propose_cancel') {
        $reason = post_string('change_reason', 1000);
        if ($reason === '' || mb_strlen($reason, 'UTF-8') < 5) {
            set_validation_errors(['Please enter a reason (at least 5 characters) to request session cancellation.']);
            redirect_to($redirectSelf);
        }

        try {
            db_transaction(static function (mysqli $conn) use ($sessionId, $userId, $reason, $student): void {
                $sess = fetch_session_for_participant($conn, $sessionId, $userId, true);
                if ($sess === null) {
                    throw new RuntimeException('Session not found.');
                }
                if ($sess['session_status'] !== 'Scheduled') {
                    throw new RuntimeException('Only Scheduled sessions can be requested for cancellation.');
                }
                if ($sess['change_request_status'] === 'Pending') {
                    throw new RuntimeException('A change or cancellation request is already pending approval.');
                }

                $stmt = db_exec(
                    $conn,
                    "UPDATE learning_sessions
                     SET change_type = 'Cancel',
                         proposed_date = NULL,
                         proposed_start_time = NULL,
                         proposed_end_time = NULL,
                         proposed_mode = NULL,
                         proposed_meeting_link = NULL,
                         proposed_location_details = NULL,
                         change_reason = ?,
                         change_requested_by = ?,
                         change_request_status = 'Pending'
                     WHERE session_id = ?",
                    'sii',
                    [$reason, $userId, $sessionId]
                );
                $stmt->close();

                $partnerId = ((int) $sess['requester_id'] === $userId)
                    ? (int) $sess['provider_id']
                    : (int) $sess['requester_id'];

                lifecycle_notify(
                    $conn,
                    $partnerId,
                    sprintf('%s requested to cancel the "%s" session on %s. Please confirm or reject.', (string) $student['full_name'], (string) $sess['skill_name'], (string) $sess['session_date']),
                    'Session Cancellation Requested'
                );
            });

            set_flash('success', 'Cancellation request submitted. The session will remain Scheduled until the other participant confirms.');
        } catch (RuntimeException $e) {
            set_flash('error', $e->getMessage());
        }
        redirect_to($redirectSelf);
    }

    // 5. Approve or Reject pending change / cancellation (ONLY the OTHER participant!)
    if (in_array($action, ['approve_change', 'reject_change'], true)) {
        $isApprove = $action === 'approve_change';

        try {
            db_transaction(static function (mysqli $conn) use ($sessionId, $userId, $isApprove, $student): void {
                $sess = fetch_session_for_participant($conn, $sessionId, $userId, true);
                if ($sess === null) {
                    throw new RuntimeException('Session not found.');
                }
                if ($sess['session_status'] !== 'Scheduled' || $sess['change_request_status'] !== 'Pending') {
                    throw new RuntimeException('No pending change or cancellation request found.');
                }
                if ((int) $sess['change_requested_by'] === $userId) {
                    throw new RuntimeException('You cannot approve or reject your own change request.');
                }

                $proposerId = (int) $sess['change_requested_by'];

                if ($isApprove) {
                    if ($sess['change_type'] === 'Reschedule') {
                        $stmt = db_exec(
                            $conn,
                            "UPDATE learning_sessions
                             SET session_date = proposed_date,
                                 start_time = proposed_start_time,
                                 end_time = proposed_end_time,
                                 session_mode = proposed_mode,
                                 meeting_link = proposed_meeting_link,
                                 location_details = proposed_location_details,
                                 change_request_status = 'Approved'
                             WHERE session_id = ?",
                            'i',
                            [$sessionId]
                        );
                        $stmt->close();

                        lifecycle_notify(
                            $conn,
                            $proposerId,
                            sprintf('%s approved your reschedule proposal for "%s" (%s).', (string) $student['full_name'], (string) $sess['skill_name'], (string) $sess['proposed_date']),
                            'Session Change Approved'
                        );
                    } else {
                        $stmt = db_exec(
                            $conn,
                            "UPDATE learning_sessions
                             SET session_status = 'Cancelled',
                                 change_request_status = 'Approved'
                             WHERE session_id = ?",
                            'i',
                            [$sessionId]
                        );
                        $stmt->close();

                        lifecycle_notify(
                            $conn,
                            $proposerId,
                            sprintf('%s confirmed cancellation of the "%s" session on %s.', (string) $student['full_name'], (string) $sess['skill_name'], (string) $sess['session_date']),
                            'Session Cancelled'
                        );
                    }
                } else {
                    $stmt = db_exec(
                        $conn,
                        "UPDATE learning_sessions
                         SET change_request_status = 'Rejected'
                         WHERE session_id = ?",
                        'i',
                        [$sessionId]
                    );
                    $stmt->close();

                    lifecycle_notify(
                        $conn,
                        $proposerId,
                        sprintf('%s declined your %s request for "%s". The original schedule remains unchanged.', (string) $student['full_name'], strtolower((string) $sess['change_type']), (string) $sess['skill_name']),
                        'Session Change Rejected'
                    );
                }
            });

            set_flash(
                'success',
                $isApprove ? 'Change request approved and session updated.' : 'Change request rejected. Original session arrangement retained.'
            );
        } catch (RuntimeException $e) {
            set_flash('error', $e->getMessage());
        }
        redirect_to($redirectSelf);
    }

    set_flash('error', 'Unsupported session action.');
    redirect_to($redirectSelf);
}

$isProvider = (int) $session['provider_id'] === $userId;
$partnerId = $isProvider ? (int) $session['requester_id'] : (int) $session['provider_id'];
$partnerName = $isProvider ? (string) $session['requester_name'] : (string) $session['provider_name'];
$completionCheck = evaluate_request_completion_eligibility($conn, (int) $session['request_id']);

$existingReview = db_fetch_one(
    $conn,
    'SELECT review_id, rating, comment, created_at
     FROM reviews
     WHERE session_id = ? AND reviewer_id = ?
     LIMIT 1',
    'ii',
    [$sessionId, $userId]
);

$pageTitle = 'Session Details';
$activeNav = 'sessions';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Session #<?= e((string) $sessionId) ?>: <?= e($session['skill_name']) ?></h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            <?= e($session['request_type']) ?> &middot;
            <?= $isProvider ? 'Learner' : 'Provider' ?>:
            <a href="<?= e(app_url('provider_profile.php?id=' . $partnerId)) ?>"><?= e($partnerName) ?></a>
            &middot; Request Status: <span class="badge badge-info"><?= e($session['request_status']) ?></span>
        </p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('student/sessions.php?request_id=' . (int) $session['request_id'])) ?>">
        Back to Arrangement Sessions
    </a>
</div>

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title">Agreed Session Arrangement</h2>
        <div style="display: grid; gap: 0.5rem; font-size: 0.95rem; margin-bottom: 1rem;">
            <div>
                <strong>Session Status:</strong>
                <span class="badge badge-info"><?= e($session['session_status']) ?></span>
            </div>
            <div><strong>Date:</strong> <?= e($session['session_date']) ?></div>
            <div>
                <strong>Time:</strong>
                <?= e(substr((string) $session['start_time'], 0, 5)) ?> &ndash; <?= e(substr((string) $session['end_time'], 0, 5)) ?>
            </div>
            <div><strong>Mode:</strong> <?= e($session['session_mode']) ?></div>
            <?php if ($session['session_mode'] === 'Online'): ?>
                <div style="text-overflow: ellipsis; overflow: hidden; white-space: nowrap;">
                    <strong>Meeting Link:</strong>
                    <?php if (!empty($session['meeting_link'])): ?>
                        <a href="<?= e(safe_url((string) $session['meeting_link'])) ?>" target="_blank" rel="noopener noreferrer">
                            <?= e($session['meeting_link']) ?>
                        </a>
                    <?php else: ?>
                        <span class="muted">Not provided</span>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div><strong>Campus Location:</strong> <?= e($session['location_details'] ?? 'Not specified') ?></div>
            <?php endif; ?>
        </div>

        <div style="display: flex; gap: 0.6rem; flex-wrap: wrap; padding-top: 0.75rem; border-top: 1px solid var(--border);">
            <?php if ($session['session_status'] === 'Scheduled'): ?>
                <?php if ($session['change_request_status'] !== 'Pending'): ?>
                    <form method="post" action="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="start_session">
                        <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">
                        <button type="submit" class="btn btn-primary">Start Session (Mark In Progress)</button>
                    </form>
                <?php else: ?>
                    <span class="muted">Resolve pending change/cancellation proposal before starting.</span>
                <?php endif; ?>
            <?php elseif ($session['session_status'] === 'In Progress'): ?>
                <form method="post" action="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="complete_session">
                    <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">
                    <button type="submit" class="btn btn-primary">Mark Session Completed</button>
                </form>
            <?php elseif ($session['session_status'] === 'Completed'): ?>
                <?php if ($existingReview === null): ?>
                    <a class="btn btn-primary" href="<?= e(app_url('student/review_create.php?session_id=' . $sessionId)) ?>">
                        Submit Peer Review
                    </a>
                <?php else: ?>
                    <span class="badge badge-success">
                        You reviewed this session (<?= e((string) $existingReview['rating']) ?>/5)
                    </span>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($isProvider && $session['request_status'] === 'In Progress' && $completionCheck['eligible']): ?>
            <div class="alert alert-info" style="margin-top: 1rem; margin-bottom: 0;">
                <div class="alert-body">
                    All planned sessions for this learning request have finished.
                    <a href="<?= e(app_url('student/sessions.php?request_id=' . (int) $session['request_id'])) ?>">
                        Go to arrangement page to confirm overall completion
                    </a>.
                </div>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2 class="card-title">Change &amp; Cancellation Status</h2>

        <?php if ($session['change_request_status'] === 'Pending'): ?>
            <div class="alert alert-warning" role="alert">
                <div class="alert-body">
                    <strong>Pending <?= e($session['change_type']) ?> Request</strong>
                    requested by <?= e($session['change_requester_name'] ?? 'Participant') ?>.
                    <div style="margin-top: 0.45rem; font-size: 0.92rem;">
                        <strong>Reason:</strong> <?= e($session['change_reason'] ?? '') ?>
                    </div>
                    <?php if ($session['change_type'] === 'Reschedule'): ?>
                        <div style="margin-top: 0.45rem; font-size: 0.92rem;">
                            <strong>Proposed Schedule:</strong>
                            <?= e($session['proposed_date']) ?>
                            (<?= e(substr((string) $session['proposed_start_time'], 0, 5)) ?>&ndash;<?= e(substr((string) $session['proposed_end_time'], 0, 5)) ?>),
                            Mode: <?= e($session['proposed_mode']) ?>
                            <?php if ($session['proposed_mode'] === 'Online' && !empty($session['proposed_meeting_link'])): ?>
                                &mdash; <?= e($session['proposed_meeting_link']) ?>
                            <?php elseif (!empty($session['proposed_location_details'])): ?>
                                &mdash; <?= e($session['proposed_location_details']) ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ((int) $session['change_requested_by'] !== $userId): ?>
                <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                    <form method="post" action="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve_change">
                        <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">
                        <button type="submit" class="btn btn-primary">
                            <?= $session['change_type'] === 'Cancel' ? 'Confirm Cancellation' : 'Approve Schedule Change' ?>
                        </button>
                    </form>

                    <form method="post" action="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="reject_change">
                        <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">
                        <button type="submit" class="btn btn-secondary">Reject Proposal</button>
                    </form>
                </div>
            <?php else: ?>
                <p class="muted">Waiting for <?= e($partnerName) ?> to approve or reject your proposal.</p>
            <?php endif; ?>
        <?php else: ?>
            <?php if ($session['change_request_status'] === 'Approved'): ?>
                <div class="alert alert-success">
                    <div class="alert-body">Last <?= e(strtolower((string) $session['change_type'])) ?> proposal was approved.</div>
                </div>
            <?php elseif ($session['change_request_status'] === 'Rejected'): ?>
                <div class="alert alert-info">
                    <div class="alert-body">Last <?= e(strtolower((string) $session['change_type'])) ?> proposal was rejected; original arrangement retained.</div>
                </div>
            <?php else: ?>
                <p class="muted" style="margin-top: 0;">No pending change or cancellation requests.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<?php if ($session['session_status'] === 'Scheduled' && $session['change_request_status'] !== 'Pending'): ?>
    <div class="grid grid-2">
        <section class="card">
            <h2 class="card-title">Propose Reschedule</h2>
            <p class="muted" style="font-size: 0.9rem;">
                Propose a new date, time, or venue. Your partner must approve before the session updates.
            </p>
            <form method="post" action="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="propose_reschedule">
                <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">

                <div class="form-group">
                    <label for="proposed_date">Proposed Date</label>
                    <input
                        type="date"
                        id="proposed_date"
                        name="proposed_date"
                        class="form-control"
                        min="<?= e(date('Y-m-d')) ?>"
                        required
                        value="<?= e(old('proposed_date', (string) $session['session_date'])) ?>"
                    >
                </div>

                <div class="grid grid-2">
                    <div class="form-group">
                        <label for="proposed_start_time">Proposed Start Time</label>
                        <input
                            type="time"
                            id="proposed_start_time"
                            name="proposed_start_time"
                            class="form-control"
                            required
                            value="<?= e(old('proposed_start_time', substr((string) $session['start_time'], 0, 5))) ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="proposed_end_time">Proposed End Time</label>
                        <input
                            type="time"
                            id="proposed_end_time"
                            name="proposed_end_time"
                            class="form-control"
                            required
                            value="<?= e(old('proposed_end_time', substr((string) $session['end_time'], 0, 5))) ?>"
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="proposed_mode">Proposed Mode</label>
                    <?php $pModeVal = old('proposed_mode', (string) $session['session_mode']); ?>
                    <select id="proposed_mode" name="proposed_mode" class="form-control" required>
                        <option value="Online" <?= $pModeVal === 'Online' ? 'selected' : '' ?>>Online</option>
                        <option value="Physical" <?= $pModeVal === 'Physical' ? 'selected' : '' ?>>Physical</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="proposed_meeting_link">Meeting Link <span class="muted">(If Online)</span></label>
                    <input
                        type="url"
                        id="proposed_meeting_link"
                        name="proposed_meeting_link"
                        class="form-control"
                        maxlength="255"
                        value="<?= e(old('proposed_meeting_link', (string) ($session['meeting_link'] ?? ''))) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="proposed_location_details">Location Details <span class="muted">(If Physical)</span></label>
                    <input
                        type="text"
                        id="proposed_location_details"
                        name="proposed_location_details"
                        class="form-control"
                        maxlength="255"
                        value="<?= e(old('proposed_location_details', (string) ($session['location_details'] ?? ''))) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="reschedule_reason">Reason for Change</label>
                    <textarea
                        id="reschedule_reason"
                        name="change_reason"
                        class="form-control"
                        rows="2"
                        maxlength="1000"
                        required
                    ><?= e(old('change_reason')) ?></textarea>
                </div>

                <button type="submit" class="btn btn-primary">Send Reschedule Proposal</button>
            </form>
        </section>

        <section class="card">
            <h2 class="card-title">Request Session Cancellation</h2>
            <p class="muted" style="font-size: 0.9rem;">
                A Scheduled session cannot be cancelled unilaterally. The other participant must confirm your cancellation request.
            </p>
            <form method="post" action="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="propose_cancel">
                <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">

                <div class="form-group">
                    <label for="cancel_reason">Reason for Cancellation</label>
                    <textarea
                        id="cancel_reason"
                        name="change_reason"
                        class="form-control"
                        rows="4"
                        maxlength="1000"
                        required
                    ></textarea>
                </div>

                <button
                    type="submit"
                    class="btn btn-danger"
                    data-confirm="Submit a cancellation request to your partner?"
                >Request Cancellation</button>
            </form>
        </section>
    </div>
<?php endif; ?>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
