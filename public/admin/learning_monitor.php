<?php
/**
 * SkillBridge Campus - Administrator Learning Requests & Sessions Monitor
 *
 * Read-only oversight console allowing Administrators to track Open Learning
 * and Skill Exchange arrangements and inspect scheduled/completed sessions.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

require_admin();
$conn = db();

$reqStatus = get_string('request_status', 20);
$allowedReqStatuses = ['Pending', 'Accepted', 'In Progress', 'Completed', 'Rejected', 'Cancelled'];
if (!in_array($reqStatus, $allowedReqStatuses, true)) {
    $reqStatus = '';
}

$reqType = get_string('request_type', 20);
if (!in_array($reqType, ['Open Learning', 'Skill Exchange'], true)) {
    $reqType = '';
}

$sessStatus = get_string('session_status', 20);
$allowedSessStatuses = ['Scheduled', 'In Progress', 'Completed', 'Cancelled'];
if (!in_array($sessStatus, $allowedSessStatuses, true)) {
    $sessStatus = '';
}

$reqSql = "SELECT lr.request_id, lr.request_type, lr.status, lr.request_date,
                  s.skill_name,
                  req_u.full_name AS learner_name,
                  prov_u.full_name AS provider_name,
                  offered_s.skill_name AS offered_skill_name
           FROM learning_requests lr
           INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
           INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
           INNER JOIN users req_u ON req_u.user_id = lr.requester_id
           INNER JOIN users prov_u ON prov_u.user_id = ssl_req.user_id
           LEFT JOIN student_skill_listings ssl_off ON ssl_off.listing_id = lr.offered_listing_id
           LEFT JOIN skills offered_s ON offered_s.skill_id = ssl_off.skill_id
           WHERE 1 = 1";

$reqTypes = '';
$reqParams = [];
if ($reqStatus !== '') {
    $reqSql .= ' AND lr.status = ?';
    $reqTypes .= 's';
    $reqParams[] = $reqStatus;
}
if ($reqType !== '') {
    $reqSql .= ' AND lr.request_type = ?';
    $reqTypes .= 's';
    $reqParams[] = $reqType;
}
$reqSql .= ' ORDER BY lr.request_date DESC, lr.request_id DESC LIMIT 50';
$requests = db_fetch_all($conn, $reqSql, $reqTypes, $reqParams);

$sessSql = "SELECT ls.session_id, ls.request_id, ls.session_date, ls.start_time, ls.end_time,
                   ls.session_mode, ls.session_status, ls.change_type, ls.change_request_status,
                   s.skill_name,
                   req_u.full_name AS learner_name,
                   prov_u.full_name AS provider_name
            FROM learning_sessions ls
            INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
            INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
            INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
            INNER JOIN users req_u ON req_u.user_id = lr.requester_id
            INNER JOIN users prov_u ON prov_u.user_id = ssl_req.user_id
            WHERE 1 = 1";

$sessTypes = '';
$sessParams = [];
if ($sessStatus !== '') {
    $sessSql .= ' AND ls.session_status = ?';
    $sessTypes .= 's';
    $sessParams[] = $sessStatus;
}
$sessSql .= ' ORDER BY ls.session_date DESC, ls.start_time DESC, ls.session_id DESC LIMIT 50';
$sessions = db_fetch_all($conn, $sessSql, $sessTypes, $sessParams);

$pageTitle = 'Learning Activity Monitor';
$activeNav = 'admin_learning';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Learning Activity Monitor</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Oversight view of Open Learning and Skill Exchange requests and scheduled peer learning sessions.
        </p>
    </div>
</div>

<section class="card">
    <form method="get" action="<?= e(app_url('admin/learning_monitor.php')) ?>" class="grid grid-4" style="align-items: end;">
        <div class="form-group" style="margin-bottom: 0;">
            <label for="request_status">Request Status</label>
            <select id="request_status" name="request_status" class="form-control">
                <option value="">All Request Statuses</option>
                <?php foreach ($allowedReqStatuses as $rs): ?>
                    <option value="<?= e($rs) ?>" <?= $reqStatus === $rs ? 'selected' : '' ?>><?= e($rs) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="request_type">Arrangement Type</label>
            <select id="request_type" name="request_type" class="form-control">
                <option value="">All Types</option>
                <option value="Open Learning" <?= $reqType === 'Open Learning' ? 'selected' : '' ?>>Open Learning</option>
                <option value="Skill Exchange" <?= $reqType === 'Skill Exchange' ? 'selected' : '' ?>>Skill Exchange</option>
            </select>
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="session_status">Session Status</label>
            <select id="session_status" name="session_status" class="form-control">
                <option value="">All Session Statuses</option>
                <?php foreach ($allowedSessStatuses as $ss): ?>
                    <option value="<?= e($ss) ?>" <?= $sessStatus === $ss ? 'selected' : '' ?>><?= e($ss) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="display: flex; gap: 0.5rem;">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a class="btn btn-secondary" href="<?= e(app_url('admin/learning_monitor.php')) ?>">Reset</a>
        </div>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Learning Requests (<?= e((string) count($requests)) ?>)</h2>
    <?php if ($requests === []): ?>
        <div class="empty-state">No learning requests match the selected filters.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Skill</th>
                        <th>Learner</th>
                        <th>Provider</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Requested</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $r): ?>
                        <tr>
                            <td>#<?= e((string) $r['request_id']) ?></td>
                            <td><strong><?= e($r['skill_name']) ?></strong></td>
                            <td><?= e($r['learner_name']) ?></td>
                            <td><?= e($r['provider_name']) ?></td>
                            <td>
                                <span class="badge <?= $r['request_type'] === 'Open Learning' ? 'badge-success' : 'badge-warning' ?>">
                                    <?= e($r['request_type']) ?>
                                </span>
                                <?php if (!empty($r['offered_skill_name'])): ?>
                                    <br><small class="muted">Offered: <?= e($r['offered_skill_name']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-info"><?= e($r['status']) ?></span></td>
                            <td><small class="muted"><?= e($r['request_date']) ?></small></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h2 class="card-title">Learning Sessions (<?= e((string) count($sessions)) ?>)</h2>
    <?php if ($sessions === []): ?>
        <div class="empty-state">No learning sessions match the selected filters.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Session</th>
                        <th>Skill &amp; Participants</th>
                        <th>Date &amp; Time</th>
                        <th>Mode</th>
                        <th>Status</th>
                        <th>Change Proposal</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessions as $s): ?>
                        <tr>
                            <td>#<?= e((string) $s['session_id']) ?> <small class="muted">(Req #<?= e((string) $s['request_id']) ?>)</small></td>
                            <td>
                                <strong><?= e($s['skill_name']) ?></strong><br>
                                <small class="muted"><?= e($s['learner_name']) ?> &harr; <?= e($s['provider_name']) ?></small>
                            </td>
                            <td>
                                <?= e($s['session_date']) ?><br>
                                <small class="muted"><?= e(substr((string) $s['start_time'], 0, 5)) ?>&ndash;<?= e(substr((string) $s['end_time'], 0, 5)) ?></small>
                            </td>
                            <td><span class="badge badge-info"><?= e($s['session_mode']) ?></span></td>
                            <td><span class="badge"><?= e($s['session_status']) ?></span></td>
                            <td>
                                <?php if ($s['change_request_status'] !== 'None'): ?>
                                    <span class="badge badge-warning">
                                        <?= e(($s['change_type'] ?? 'Change') . ': ' . $s['change_request_status']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="muted">None</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
