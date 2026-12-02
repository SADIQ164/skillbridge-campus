<?php
/**
 * SkillBridge Campus - Outgoing Learning Requests (Learner View)
 *
 * Allows students to track requests they sent, cancel Pending requests,
 * access scheduled/in-progress sessions, or submit a new request after
 * Rejected/Cancelled/Completed statuses.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('student/outgoing_requests.php');
    $action = post_string('action', 30);
    $requestId = post_int('request_id');

    if ($action !== 'cancel_request' || $requestId === null) {
        set_flash('error', 'Invalid request action.');
        redirect_to('student/outgoing_requests.php');
    }

    try {
        db_transaction(static function (mysqli $conn) use ($requestId, $userId, $student): void {
            $req = db_fetch_one(
                $conn,
                'SELECT lr.request_id, lr.status, ssl_req.user_id AS provider_id, s.skill_name
                 FROM learning_requests lr
                 INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
                 INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
                 WHERE lr.request_id = ? AND lr.requester_id = ?
                 LIMIT 1 FOR UPDATE',
                'ii',
                [$requestId, $userId]
            );

            if ($req === null) {
                throw new RuntimeException('NOT_FOUND');
            }

            if ($req['status'] !== 'Pending') {
                throw new RuntimeException('NOT_PENDING');
            }

            $stmt = db_exec(
                $conn,
                "UPDATE learning_requests SET status = 'Cancelled' WHERE request_id = ? AND requester_id = ?",
                'ii',
                [$requestId, $userId]
            );
            $stmt->close();

            $notifMsg = sprintf(
                '%s cancelled their pending learning request for "%s".',
                (string) $student['full_name'],
                (string) $req['skill_name']
            );
            notify_user(
                $conn,
                (int) $req['provider_id'],
                $notifMsg,
                'Request Cancelled',
                'Learning Request Cancelled: ' . (string) $req['skill_name'],
                'student/incoming_requests.php'
            );
        });

        set_flash('success', 'Your pending learning request has been cancelled.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'NOT_FOUND') {
            set_flash('error', 'Learning request not found or access denied.');
        } elseif ($e->getMessage() === 'NOT_PENDING') {
            set_flash('error', 'Only Pending learning requests can be cancelled here.');
        } else {
            throw $e;
        }
    }

    redirect_to('student/outgoing_requests.php');
}

$statusFilter = get_string('status', 20);
$allowedStatuses = ['Pending', 'Accepted', 'In Progress', 'Completed', 'Rejected', 'Cancelled'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$sql = "SELECT lr.request_id, lr.listing_id, lr.offered_listing_id, lr.request_type,
               lr.request_message, lr.status, lr.request_date,
               s.skill_name, sc.category_name,
               ssl_req.status AS listing_status,
               provider.user_id AS provider_id, provider.full_name AS provider_name,
               offered_s.skill_name AS offered_skill_name
        FROM learning_requests lr
        INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
        INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
        INNER JOIN skill_categories sc ON sc.category_id = s.category_id
        INNER JOIN users provider ON provider.user_id = ssl_req.user_id
        LEFT JOIN student_skill_listings ssl_off ON ssl_off.listing_id = lr.offered_listing_id
        LEFT JOIN skills offered_s ON offered_s.skill_id = ssl_off.skill_id
        WHERE lr.requester_id = ?";

$types = 'i';
$params = [$userId];

if ($statusFilter !== '') {
    $sql .= ' AND lr.status = ?';
    $types .= 's';
    $params[] = $statusFilter;
}

$sql .= ' ORDER BY lr.request_date DESC, lr.request_id DESC';
$requests = db_fetch_all($conn, $sql, $types, $params);

$pageTitle = 'My Outgoing Learning Requests';
$activeNav = 'outgoing_requests';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Outgoing Learning Requests</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Track requests you sent to learn skills from peers.
        </p>
    </div>
    <a class="btn btn-primary" href="<?= e(app_url('browse.php')) ?>">Browse More Skills</a>
</div>

<section class="card">
    <form method="get" action="<?= e(app_url('student/outgoing_requests.php')) ?>" style="display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: end;">
        <div class="form-group" style="margin-bottom: 0; min-width: 220px;">
            <label for="status">Filter by Status</label>
            <select id="status" name="status" class="form-control">
                <option value="">All Statuses</option>
                <?php foreach ($allowedStatuses as $st): ?>
                    <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-secondary">Apply</button>
        <?php if ($statusFilter !== ''): ?>
            <a class="btn btn-secondary" href="<?= e(app_url('student/outgoing_requests.php')) ?>">Reset</a>
        <?php endif; ?>
    </form>
</section>

<?php if ($requests === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">No outgoing learning requests found</h2>
        <a class="btn btn-primary" href="<?= e(app_url('browse.php')) ?>">Browse Available Skills</a>
    </section>
<?php else: ?>
    <section class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Requested Skill</th>
                        <th>Provider</th>
                        <th>Arrangement</th>
                        <th>Status</th>
                        <th>Requested</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $req): ?>
                        <?php
                        $st = (string) $req['status'];
                        $badgeClass = match ($st) {
                            'Accepted', 'Completed' => 'badge-success',
                            'In Progress'           => 'badge-info',
                            'Pending'               => 'badge-warning',
                            'Rejected', 'Cancelled' => 'badge-danger',
                            default                 => '',
                        };
                        ?>
                        <tr>
                            <td>
                                <strong>
                                    <a href="<?= e(app_url('skill_details.php?id=' . (int) $req['listing_id'])) ?>">
                                        <?= e($req['skill_name']) ?>
                                    </a>
                                </strong>
                                <br><small class="muted"><?= e($req['category_name']) ?></small>
                                <?php if (!empty($req['request_message'])): ?>
                                    <div style="margin-top: 0.35rem; font-size: 0.85rem;" class="muted">
                                        &ldquo;<?= e($req['request_message']) ?>&rdquo;
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= e(app_url('provider_profile.php?id=' . (int) $req['provider_id'])) ?>">
                                    <?= e($req['provider_name']) ?>
                                </a>
                            </td>
                            <td>
                                <span class="badge <?= $req['request_type'] === 'Open Learning' ? 'badge-success' : 'badge-warning' ?>">
                                    <?= e($req['request_type']) ?>
                                </span>
                                <?php if ($req['request_type'] === 'Skill Exchange' && !empty($req['offered_skill_name'])): ?>
                                    <br><small class="muted">Offering: <?= e($req['offered_skill_name']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= e($badgeClass) ?>"><?= e($st) ?></span></td>
                            <td><small class="muted"><?= e($req['request_date']) ?></small></td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <?php if ($st === 'Pending'): ?>
                                        <form method="post" action="<?= e(app_url('student/outgoing_requests.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="cancel_request">
                                            <input type="hidden" name="request_id" value="<?= e((string) $req['request_id']) ?>">
                                            <button
                                                type="submit"
                                                class="btn btn-danger btn-sm"
                                                data-confirm="Cancel this pending learning request?"
                                            >Cancel</button>
                                        </form>
                                    <?php elseif (in_array($st, ['Accepted', 'In Progress', 'Completed'], true)): ?>
                                        <a class="btn btn-primary btn-sm" href="<?= e(app_url('student/sessions.php?request_id=' . (int) $req['request_id'])) ?>">Sessions</a>
                                    <?php endif; ?>

                                    <?php if (in_array($st, ['Rejected', 'Cancelled', 'Completed'], true) && $req['listing_status'] === 'Active'): ?>
                                        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/request_create.php?listing_id=' . (int) $req['listing_id'])) ?>">Request Again</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
