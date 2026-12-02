<?php
/**
 * SkillBridge Campus - Incoming Learning Requests (Provider View)
 *
 * Provider identity is strictly verified via listing ownership
 * (student_skill_listings.user_id = current student).
 * Providers can Accept or Reject Pending requests.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('student/incoming_requests.php');
    $action = post_string('action', 30);
    $requestId = post_int('request_id');

    if ($requestId === null || !in_array($action, ['accept_request', 'reject_request'], true)) {
        set_flash('error', 'Invalid incoming request action.');
        redirect_to('student/incoming_requests.php');
    }

    $targetStatus = $action === 'accept_request' ? 'Accepted' : 'Rejected';
    $notifType = $action === 'accept_request' ? 'Request Accepted' : 'Request Rejected';

    try {
        db_transaction(static function (mysqli $conn) use ($requestId, $userId, $targetStatus, $notifType, $student): void {
            $req = db_fetch_one(
                $conn,
                'SELECT lr.request_id, lr.requester_id, lr.status, lr.request_type,
                        s.skill_name
                 FROM learning_requests lr
                 INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
                 INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
                 WHERE lr.request_id = ? AND ssl_req.user_id = ?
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
                'UPDATE learning_requests SET status = ? WHERE request_id = ?',
                'si',
                [$targetStatus, $requestId]
            );
            $stmt->close();

            $notifMsg = $targetStatus === 'Accepted'
                ? sprintf('%s accepted your %s request for "%s". You can now schedule learning sessions.', (string) $student['full_name'], (string) $req['request_type'], (string) $req['skill_name'])
                : sprintf('%s declined your %s request for "%s".', (string) $student['full_name'], (string) $req['request_type'], (string) $req['skill_name']);

            notify_user(
                $conn,
                (int) $req['requester_id'],
                $notifMsg,
                $notifType,
                $notifType . ': ' . (string) $req['skill_name'],
                $targetStatus === 'Accepted' ? 'student/sessions.php?request_id=' . $requestId : 'student/outgoing_requests.php'
            );
        });

        set_flash(
            'success',
            $targetStatus === 'Accepted'
                ? 'Learning request accepted! You can now schedule a learning session.'
                : 'Learning request has been rejected.'
        );
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'NOT_FOUND') {
            set_flash('error', 'Learning request not found or you are not the provider for this listing.');
        } elseif ($e->getMessage() === 'NOT_PENDING') {
            set_flash('error', 'Only Pending learning requests can be accepted or rejected.');
        } else {
            throw $e;
        }
    }

    redirect_to('student/incoming_requests.php');
}

$statusFilter = get_string('status', 20);
$allowedStatuses = ['Pending', 'Accepted', 'In Progress', 'Completed', 'Rejected', 'Cancelled'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$sql = "SELECT lr.request_id, lr.listing_id, lr.offered_listing_id, lr.request_type,
               lr.request_message, lr.status, lr.request_date,
               s.skill_name, sc.category_name,
               requester.user_id AS requester_id, requester.full_name AS requester_name,
               requester.department AS requester_department, requester.level AS requester_level,
               offered_s.skill_name AS offered_skill_name,
               ssl_off.proficiency_level AS offered_proficiency
        FROM learning_requests lr
        INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
        INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
        INNER JOIN skill_categories sc ON sc.category_id = s.category_id
        INNER JOIN users requester ON requester.user_id = lr.requester_id
        LEFT JOIN student_skill_listings ssl_off ON ssl_off.listing_id = lr.offered_listing_id
        LEFT JOIN skills offered_s ON offered_s.skill_id = ssl_off.skill_id
        WHERE ssl_req.user_id = ?";

$types = 'i';
$params = [$userId];

if ($statusFilter !== '') {
    $sql .= ' AND lr.status = ?';
    $types .= 's';
    $params[] = $statusFilter;
}

$sql .= ' ORDER BY FIELD(lr.status, "Pending", "Accepted", "In Progress", "Completed", "Rejected", "Cancelled"), lr.request_date DESC';
$requests = db_fetch_all($conn, $sql, $types, $params);

$pageTitle = 'Incoming Learning Requests';
$activeNav = 'incoming_requests';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Incoming Learning Requests</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Review requests from fellow students wanting to learn your offered skills.
        </p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('student/my_listings.php')) ?>">My Skill Listings</a>
</div>

<section class="card">
    <form method="get" action="<?= e(app_url('student/incoming_requests.php')) ?>" style="display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: end;">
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
            <a class="btn btn-secondary" href="<?= e(app_url('student/incoming_requests.php')) ?>">Reset</a>
        <?php endif; ?>
    </form>
</section>

<?php if ($requests === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">No incoming requests found</h2>
        <p>Requests submitted by learners for your active skill listings will appear here.</p>
        <a class="btn btn-secondary" href="<?= e(app_url('student/my_listings.php')) ?>">Manage My Listings</a>
    </section>
<?php else: ?>
    <section class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Requested Skill</th>
                        <th>Learner</th>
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
                                <strong><?= e($req['skill_name']) ?></strong>
                                <br><small class="muted"><?= e($req['category_name']) ?></small>
                                <?php if (!empty($req['request_message'])): ?>
                                    <div style="margin-top: 0.35rem; font-size: 0.85rem;" class="muted">
                                        &ldquo;<?= e($req['request_message']) ?>&rdquo;
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= e(app_url('provider_profile.php?id=' . (int) $req['requester_id'])) ?>">
                                    <?= e($req['requester_name']) ?>
                                </a>
                                <br><small class="muted">
                                    <?= e($req['requester_department'] ?? '') ?>
                                    <?= !empty($req['requester_level']) ? ' · ' . e($req['requester_level']) : '' ?>
                                </small>
                            </td>
                            <td>
                                <span class="badge <?= $req['request_type'] === 'Open Learning' ? 'badge-success' : 'badge-warning' ?>">
                                    <?= e($req['request_type']) ?>
                                </span>
                                <?php if ($req['request_type'] === 'Skill Exchange' && !empty($req['offered_skill_name'])): ?>
                                    <br>
                                    <small class="muted">
                                        Offers:
                                        <a href="<?= e(app_url('skill_details.php?id=' . (int) $req['offered_listing_id'])) ?>">
                                            <?= e($req['offered_skill_name']) ?>
                                        </a>
                                        (<?= e($req['offered_proficiency']) ?>)
                                    </small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= e($badgeClass) ?>"><?= e($st) ?></span></td>
                            <td><small class="muted"><?= e($req['request_date']) ?></small></td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <?php if ($st === 'Pending'): ?>
                                        <form method="post" action="<?= e(app_url('student/incoming_requests.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="accept_request">
                                            <input type="hidden" name="request_id" value="<?= e((string) $req['request_id']) ?>">
                                            <button type="submit" class="btn btn-primary btn-sm">Accept</button>
                                        </form>
                                        <form method="post" action="<?= e(app_url('student/incoming_requests.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="reject_request">
                                            <input type="hidden" name="request_id" value="<?= e((string) $req['request_id']) ?>">
                                            <button
                                                type="submit"
                                                class="btn btn-danger btn-sm"
                                                data-confirm="Decline this learning request?"
                                            >Reject</button>
                                        </form>
                                    <?php elseif (in_array($st, ['Accepted', 'In Progress', 'Completed'], true)): ?>
                                        <a class="btn btn-primary btn-sm" href="<?= e(app_url('student/sessions.php?request_id=' . (int) $req['request_id'])) ?>">Sessions</a>
                                    <?php else: ?>
                                        <span class="muted">Closed</span>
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
