<?php
/**
 * SkillBridge Campus - Learning Sessions Overview & Scheduling
 *
 * Allows participants of Accepted / In Progress learning requests to schedule
 * one or multiple Online / Physical sessions, inspect upcoming/past sessions,
 * and allows the skill provider to confirm overall request completion once all
 * planned sessions are finished.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/lifecycle.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$selectedRequestId = get_int('request_id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('request_id') !== null) {
    $selectedRequestId = post_int('request_id');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'student/sessions.php' . ($selectedRequestId !== null ? '?request_id=' . $selectedRequestId : '');
    require_valid_csrf($fallback);
    $action = post_string('action', 40);

    if ($action === 'schedule_session') {
        $requestId = post_int('request_id');
        $rawDate = post_string('session_date', 20);
        $rawStart = post_string('start_time', 20);
        $rawEnd = post_string('end_time', 20);
        $mode = post_string('session_mode', 20);
        $meetingLink = post_string('meeting_link', 255);
        $locationDetails = post_string('location_details', 255);

        $errors = [];
        if ($requestId === null) {
            $errors[] = 'Please select an Accepted or In Progress learning request.';
        }

        $sessionDate = parse_session_date($rawDate);
        if ($sessionDate === null) {
            $errors[] = 'Please enter a valid session date (YYYY-MM-DD).';
        } elseif ($sessionDate < date('Y-m-d')) {
            $errors[] = 'Session date cannot be in the past.';
        }

        $startTime = parse_session_time($rawStart);
        $endTime = parse_session_time($rawEnd);
        if ($startTime === null || $endTime === null) {
            $errors[] = 'Please enter valid start and end times.';
        } elseif ($endTime <= $startTime) {
            $errors[] = 'Session end time must be later than start time.';
        }

        if (!in_array($mode, ['Online', 'Physical'], true)) {
            $errors[] = 'Please choose Online or Physical as the session mode.';
        } elseif ($mode === 'Online') {
            if (!is_valid_http_url($meetingLink)) {
                $errors[] = 'Online sessions require a valid meeting URL starting with http:// or https://.';
            }
            $locationDetails = '';
        } else {
            if ($locationDetails === '' || mb_strlen($locationDetails, 'UTF-8') < 3) {
                $errors[] = 'Physical sessions require agreed campus location details.';
            }
            $meetingLink = '';
        }

        if ($errors !== []) {
            set_old_input($_POST);
            set_validation_errors($errors);
            redirect_to($fallback);
        }

        $linkParam = $meetingLink !== '' ? $meetingLink : null;
        $locParam = $locationDetails !== '' ? $locationDetails : null;

        try {
            db_transaction(static function (mysqli $conn) use (
                $requestId,
                $userId,
                $sessionDate,
                $startTime,
                $endTime,
                $mode,
                $linkParam,
                $locParam,
                $student
            ): void {
                $req = fetch_learning_request_for_participant($conn, $requestId, $userId, true);
                if ($req === null) {
                    throw new RuntimeException('NOT_PARTICIPANT');
                }
                if (!in_array($req['status'], ['Accepted', 'In Progress'], true)) {
                    throw new RuntimeException('REQUEST_NOT_SCHEDULABLE');
                }

                $stmt = db_exec(
                    $conn,
                    "INSERT INTO learning_sessions
                        (request_id, session_date, start_time, end_time, session_mode, session_status, meeting_link, location_details, change_request_status)
                     VALUES (?, ?, ?, ?, ?, 'Scheduled', ?, ?, 'None')",
                    'issssss',
                    [$requestId, $sessionDate, $startTime, $endTime, $mode, $linkParam, $locParam]
                );
                $stmt->close();

                $partnerId = ((int) $req['requester_id'] === $userId)
                    ? (int) $req['provider_id']
                    : (int) $req['requester_id'];

                $notifMsg = sprintf(
                    '%s scheduled a %s learning session for "%s" on %s (%s–%s).',
                    (string) $student['full_name'],
                    $mode,
                    (string) $req['skill_name'],
                    $sessionDate,
                    substr($startTime, 0, 5),
                    substr($endTime, 0, 5)
                );
                lifecycle_notify($conn, $partnerId, $notifMsg, 'Session Scheduled');
            });

            clear_old_input();
            set_flash('success', 'Learning session scheduled successfully.');
        } catch (RuntimeException $e) {
            set_old_input($_POST);
            if ($e->getMessage() === 'NOT_PARTICIPANT') {
                set_flash('error', 'You do not have permission to schedule sessions for this request.');
            } elseif ($e->getMessage() === 'REQUEST_NOT_SCHEDULABLE') {
                set_flash('error', 'Sessions can only be scheduled for Accepted or In Progress learning requests.');
            } else {
                throw $e;
            }
        }

        redirect_to($fallback);
    }

    if ($action === 'complete_learning_request') {
        $requestId = post_int('request_id');
        if ($requestId === null) {
            set_flash('error', 'Invalid learning request.');
            redirect_to('student/sessions.php');
        }

        try {
            db_transaction(static function (mysqli $conn) use ($requestId, $userId, $student): void {
                $req = fetch_learning_request_for_participant($conn, $requestId, $userId, true);
                if ($req === null) {
                    throw new RuntimeException('NOT_FOUND');
                }
                if ((int) $req['provider_id'] !== $userId) {
                    throw new RuntimeException('NOT_PROVIDER');
                }

                $check = evaluate_request_completion_eligibility($conn, $requestId);
                if (!$check['eligible']) {
                    throw new RuntimeException('INELIGIBLE:' . $check['reason']);
                }

                $stmt = db_exec(
                    $conn,
                    "UPDATE learning_requests SET status = 'Completed' WHERE request_id = ?",
                    'i',
                    [$requestId]
                );
                $stmt->close();

                $notifMsg = sprintf(
                    '%s confirmed overall completion for your "%s" learning arrangement.',
                    (string) $student['full_name'],
                    (string) $req['skill_name']
                );
                lifecycle_notify($conn, (int) $req['requester_id'], $notifMsg, 'Learning Request Completed');
            });

            set_flash('success', 'Learning request marked as Completed.');
        } catch (RuntimeException $e) {
            $msg = $e->getMessage();
            if ($msg === 'NOT_FOUND') {
                set_flash('error', 'Learning request not found or access denied.');
            } elseif ($msg === 'NOT_PROVIDER') {
                set_flash('error', 'Only the skill provider can confirm overall learning request completion.');
            } elseif (str_starts_with($msg, 'INELIGIBLE:')) {
                set_flash('error', substr($msg, 11));
            } else {
                throw $e;
            }
        }

        redirect_to($fallback);
    }

    set_flash('error', 'Unsupported session action.');
    redirect_to($fallback);
}

// Fetch all requests where current user is participant and can view/schedule sessions
$participantRequests = db_fetch_all(
    $conn,
    "SELECT lr.request_id, lr.request_type, lr.status, lr.requester_id,
            ssl_req.user_id AS provider_id,
            s.skill_name,
            req_u.full_name AS requester_name,
            prov_u.full_name AS provider_name
     FROM learning_requests lr
     INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
     INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
     INNER JOIN users req_u ON req_u.user_id = lr.requester_id
     INNER JOIN users prov_u ON prov_u.user_id = ssl_req.user_id
     WHERE (lr.requester_id = ? OR ssl_req.user_id = ?)
       AND lr.status IN ('Accepted', 'In Progress', 'Completed')
     ORDER BY FIELD(lr.status, 'In Progress', 'Accepted', 'Completed'), lr.request_date DESC",
    'ii',
    [$userId, $userId]
);

$schedulableRequests = array_values(array_filter(
    $participantRequests,
    static fn (array $r): bool => in_array($r['status'], ['Accepted', 'In Progress'], true)
));

$selectedRequest = null;
$completionCheck = null;
if ($selectedRequestId !== null) {
    $selectedRequest = fetch_learning_request_for_participant($conn, $selectedRequestId, $userId);
    if ($selectedRequest === null) {
        set_flash('error', 'Learning request not found or access denied.');
        redirect_to('student/sessions.php');
    }
    $completionCheck = evaluate_request_completion_eligibility($conn, $selectedRequestId);
}

// Fetch sessions (all for user, or filtered to selectedRequestId)
$sessionSql = "SELECT ls.*,
                      lr.request_type, lr.status AS request_status, lr.requester_id,
                      ssl_req.user_id AS provider_id,
                      s.skill_name,
                      req_u.full_name AS requester_name,
                      prov_u.full_name AS provider_name,
                      (
                          SELECT r.review_id
                          FROM reviews r
                          WHERE r.session_id = ls.session_id AND r.reviewer_id = ?
                          LIMIT 1
                      ) AS my_review_id
               FROM learning_sessions ls
               INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
               INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
               INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
               INNER JOIN users req_u ON req_u.user_id = lr.requester_id
               INNER JOIN users prov_u ON prov_u.user_id = ssl_req.user_id
               WHERE (lr.requester_id = ? OR ssl_req.user_id = ?)";

$sessionTypes = 'iii';
$sessionParams = [$userId, $userId, $userId];

if ($selectedRequestId !== null) {
    $sessionSql .= ' AND ls.request_id = ?';
    $sessionTypes .= 'i';
    $sessionParams[] = $selectedRequestId;
}

$sessionSql .= " ORDER BY FIELD(ls.session_status, 'In Progress', 'Scheduled', 'Completed', 'Cancelled'), ls.session_date ASC, ls.start_time ASC";
$sessions = db_fetch_all($conn, $sessionSql, $sessionTypes, $sessionParams);

$pageTitle = 'Learning Sessions';
$activeNav = 'sessions';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Learning Sessions</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Schedule and manage learning sessions for accepted arrangements.
        </p>
    </div>
    <?php if ($selectedRequestId !== null): ?>
        <a class="btn btn-secondary" href="<?= e(app_url('student/sessions.php')) ?>">View All My Sessions</a>
    <?php endif; ?>
</div>

<?php if ($selectedRequest !== null): ?>
    <section class="card">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem;">
            <div>
                <h2 class="card-title" style="margin-bottom: 0.35rem;">
                    Arrangement #<?= e((string) $selectedRequest['request_id']) ?>: <?= e($selectedRequest['skill_name']) ?>
                </h2>
                <p class="muted" style="margin: 0;">
                    Type: <strong><?= e($selectedRequest['request_type']) ?></strong>
                    &middot; Provider: <strong><?= e($selectedRequest['provider_name']) ?></strong>
                    &middot; Learner: <strong><?= e($selectedRequest['requester_name']) ?></strong>
                    &middot; Request Status:
                    <span class="badge badge-info"><?= e($selectedRequest['status']) ?></span>
                </p>
            </div>

            <?php if ((int) $selectedRequest['provider_id'] === $userId && $selectedRequest['status'] === 'In Progress'): ?>
                <div>
                    <?php if ($completionCheck !== null && $completionCheck['eligible']): ?>
                        <form method="post" action="<?= e(app_url('student/sessions.php?request_id=' . $selectedRequestId)) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="complete_learning_request">
                            <input type="hidden" name="request_id" value="<?= e((string) $selectedRequestId) ?>">
                            <button
                                type="submit"
                                class="btn btn-primary"
                                data-confirm="Confirm that all planned sessions are finished and mark this learning request Completed?"
                            >
                                Mark Learning Request Completed
                            </button>
                        </form>
                    <?php else: ?>
                        <span class="muted" style="font-size: 0.86rem;">
                            <?= e($completionCheck['reason'] ?? '') ?>
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($schedulableRequests !== []): ?>
    <section class="card">
        <h2 class="card-title">Schedule a New Learning Session</h2>
        <form method="post" action="<?= e(app_url('student/sessions.php' . ($selectedRequestId !== null ? '?request_id=' . $selectedRequestId : ''))) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="schedule_session">

            <div class="grid grid-2">
                <div class="form-group">
                    <label for="request_id">Learning Arrangement</label>
                    <select id="request_id" name="request_id" class="form-control" required>
                        <option value="">Select accepted arrangement...</option>
                        <?php
                        $preselectReq = (int) old('request_id', (string) ($selectedRequestId ?? 0));
                        foreach ($schedulableRequests as $sr):
                            $roleLabel = ((int) $sr['provider_id'] === $userId) ? 'Teaching' : 'Learning';
                            $partner = ((int) $sr['provider_id'] === $userId) ? $sr['requester_name'] : $sr['provider_name'];
                        ?>
                            <option value="<?= e((string) $sr['request_id']) ?>" <?= $preselectReq === (int) $sr['request_id'] ? 'selected' : '' ?>>
                                <?= e((string) $sr['skill_name'] . ' — ' . $roleLabel . ' with ' . (string) $partner . ' [' . (string) $sr['status'] . ']') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="session_date">Session Date</label>
                    <input
                        type="date"
                        id="session_date"
                        name="session_date"
                        class="form-control"
                        min="<?= e(date('Y-m-d')) ?>"
                        required
                        value="<?= e(old('session_date')) ?>"
                    >
                </div>
            </div>

            <div class="grid grid-3">
                <div class="form-group">
                    <label for="start_time">Start Time</label>
                    <input
                        type="time"
                        id="start_time"
                        name="start_time"
                        class="form-control"
                        required
                        value="<?= e(old('start_time')) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="end_time">End Time</label>
                    <input
                        type="time"
                        id="end_time"
                        name="end_time"
                        class="form-control"
                        required
                        value="<?= e(old('end_time')) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="session_mode">Session Mode</label>
                    <?php $selMode = old('session_mode', 'Online'); ?>
                    <select id="session_mode" name="session_mode" class="form-control" required>
                        <option value="Online" <?= $selMode === 'Online' ? 'selected' : '' ?>>Online (External Meeting Link)</option>
                        <option value="Physical" <?= $selMode === 'Physical' ? 'selected' : '' ?>>Physical (Campus Location)</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-2">
                <div class="form-group">
                    <label for="meeting_link">Meeting Link <span class="muted">(Required for Online)</span></label>
                    <input
                        type="url"
                        id="meeting_link"
                        name="meeting_link"
                        class="form-control"
                        maxlength="255"
                        placeholder="https://meet.google.com/..."
                        value="<?= e(old('meeting_link')) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="location_details">Campus Location <span class="muted">(Required for Physical)</span></label>
                    <input
                        type="text"
                        id="location_details"
                        name="location_details"
                        class="form-control"
                        maxlength="255"
                        placeholder="e.g., Engineering Block Room 204 / Main Library"
                        value="<?= e(old('location_details')) ?>"
                    >
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Schedule Session</button>
        </form>
    </section>
<?php endif; ?>

<section class="card">
    <h2 class="card-title">
        <?= $selectedRequest !== null ? 'Sessions for This Arrangement' : 'All My Learning Sessions' ?>
        (<?= e((string) count($sessions)) ?>)
    </h2>

    <?php if ($sessions === []): ?>
        <div class="empty-state">
            <p style="margin: 0 0 0.75rem;">No learning sessions scheduled yet.</p>
            <?php if ($schedulableRequests === []): ?>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Skill &amp; Partner</th>
                        <th>Date &amp; Time</th>
                        <th>Mode &amp; Venue</th>
                        <th>Session Status</th>
                        <th>Request Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessions as $sess): ?>
                        <?php
                        $isProvider = (int) $sess['provider_id'] === $userId;
                        $partnerName = $isProvider ? $sess['requester_name'] : $sess['provider_name'];
                        $sStatus = (string) $sess['session_status'];
                        $sBadge = match ($sStatus) {
                            'Completed'   => 'badge-success',
                            'In Progress' => 'badge-info',
                            'Scheduled'   => 'badge-warning',
                            'Cancelled'   => 'badge-danger',
                            default       => '',
                        };
                        ?>
                        <tr>
                            <td>
                                <strong><?= e($sess['skill_name']) ?></strong>
                                <br><small class="muted"><?= $isProvider ? 'Learner: ' : 'Provider: ' ?><?= e($partnerName) ?></small>
                                <?php if ($sess['change_request_status'] === 'Pending'): ?>
                                    <br><span class="badge badge-warning">Pending <?= e($sess['change_type']) ?> Request</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= e($sess['session_date']) ?><br>
                                <small class="muted"><?= e(substr((string) $sess['start_time'], 0, 5)) ?>&ndash;<?= e(substr((string) $sess['end_time'], 0, 5)) ?></small>
                            </td>
                            <td>
                                <span class="badge badge-info"><?= e($sess['session_mode']) ?></span><br>
                                <?php if ($sess['session_mode'] === 'Online' && !empty($sess['meeting_link'])): ?>
                                    <a href="<?= e(safe_url((string) $sess['meeting_link'])) ?>" target="_blank" rel="noopener noreferrer" style="font-size: 0.84rem;">Join Link</a>
                                <?php elseif (!empty($sess['location_details'])): ?>
                                    <small class="muted"><?= e($sess['location_details']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= e($sBadge) ?>"><?= e($sStatus) ?></span></td>
                            <td><span class="badge"><?= e($sess['request_status']) ?></span></td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/session_details.php?id=' . (int) $sess['session_id'])) ?>">Manage</a>
                                    <?php if ($sStatus === 'Completed' && $sess['my_review_id'] === null): ?>
                                        <a class="btn btn-primary btn-sm" href="<?= e(app_url('student/review_create.php?session_id=' . (int) $sess['session_id'])) ?>">Review</a>
                                    <?php elseif ($sStatus === 'Completed'): ?>
                                        <span class="badge badge-success">Reviewed</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
