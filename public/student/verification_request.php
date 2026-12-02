<?php
/**
 * SkillBridge Campus - Optional Skill Verification Submission & History
 *
 * Allows students to voluntarily upload verification evidence (PDF, JPG, PNG)
 * stored outside public/ for their own Active skill listings.
 * Unverified listings remain active and usable; the latest verification record
 * determines whether the Verified badge displays. Blocks duplicate Pending requests.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/upload.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$selectedListingId = get_int('listing_id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('listing_id') !== null) {
    $selectedListingId = post_int('listing_id');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'student/verification_request.php' . ($selectedListingId !== null ? '?listing_id=' . $selectedListingId : '');
    require_valid_csrf($fallback);

    $listingId = post_int('listing_id');
    $evidenceNotes = post_string('evidence_notes', 1000);

    if ($listingId === null) {
        set_flash('error', 'Please select one of your active skill listings to verify.');
        redirect_to('student/verification_request.php');
    }

    // Preliminary ownership & status checks before touching disk upload
    $ownedListing = db_fetch_one(
        $conn,
        'SELECT ssl_tbl.listing_id, ssl_tbl.status, s.skill_name
         FROM student_skill_listings ssl_tbl
         INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
         WHERE ssl_tbl.listing_id = ? AND ssl_tbl.user_id = ?
         LIMIT 1',
        'ii',
        [$listingId, $userId]
    );

    if ($ownedListing === null) {
        set_flash('error', 'Skill listing not found or you do not own this listing.');
        redirect_to('student/verification_request.php');
    }

    if ($ownedListing['status'] !== 'Active') {
        set_flash('error', 'Verification can only be requested for Active skill listings.');
        redirect_to($fallback);
    }

    $pendingCheck = db_fetch_one(
        $conn,
        "SELECT verification_id FROM skill_verifications WHERE listing_id = ? AND status = 'Pending' LIMIT 1",
        'i',
        [$listingId]
    );
    if ($pendingCheck !== null) {
        set_flash('error', 'A verification request is already pending administrator review for this listing.');
        redirect_to($fallback);
    }

    $uploadResult = sb_store_verification_evidence($_FILES['evidence_file'] ?? [], $listingId);
    if (!$uploadResult['success'] || $uploadResult['stored_name'] === null) {
        set_old_input($_POST);
        set_validation_errors([(string) ($uploadResult['error'] ?? 'File upload failed.')]);
        redirect_to($fallback);
    }

    $storedFileName = $uploadResult['stored_name'];
    $notesParam = $evidenceNotes !== '' ? $evidenceNotes : null;

    try {
        db_transaction(static function (mysqli $conn) use (
            $listingId,
            $userId,
            $storedFileName,
            $notesParam,
            $student,
            $ownedListing
        ): void {
            $lockedListing = db_fetch_one(
                $conn,
                'SELECT listing_id, status FROM student_skill_listings WHERE listing_id = ? AND user_id = ? LIMIT 1 FOR UPDATE',
                'ii',
                [$listingId, $userId]
            );
            if ($lockedListing === null || $lockedListing['status'] !== 'Active') {
                throw new RuntimeException('LISTING_UNAVAILABLE');
            }

            $lockedPending = db_fetch_one(
                $conn,
                "SELECT verification_id FROM skill_verifications WHERE listing_id = ? AND status = 'Pending' LIMIT 1 FOR UPDATE",
                'i',
                [$listingId]
            );
            if ($lockedPending !== null) {
                throw new RuntimeException('DUPLICATE_PENDING');
            }

            $stmt = db_exec(
                $conn,
                "INSERT INTO skill_verifications (listing_id, status, evidence_path, evidence_notes)
                 VALUES (?, 'Pending', ?, ?)",
                'iss',
                [$listingId, $storedFileName, $notesParam]
            );
            $stmt->close();

            $notifMsg = sprintf(
                '%s submitted skill verification evidence for "%s".',
                (string) $student['full_name'],
                (string) $ownedListing['skill_name']
            );
            notify_active_admins(
                $conn,
                $notifMsg,
                'Verification Requested',
                'Skill Verification Submitted: ' . (string) $ownedListing['skill_name'],
                'admin/verifications.php?status=Pending'
            );
        });

        clear_old_input();
        set_flash('success', 'Verification evidence submitted for administrator review.');
        redirect_to('student/verification_request.php?listing_id=' . $listingId);
    } catch (Throwable $e) {
        sb_delete_verification_evidence($storedFileName);
        if ($e instanceof RuntimeException && $e->getMessage() === 'DUPLICATE_PENDING') {
            set_flash('error', 'A verification request is already pending review for this listing.');
        } elseif ($e instanceof RuntimeException && $e->getMessage() === 'LISTING_UNAVAILABLE') {
            set_flash('error', 'Verification can only be submitted for your Active skill listings.');
        } else {
            error_log('[SkillBridge Verification Submit Error] ' . $e->getMessage());
            set_flash('error', 'Unable to submit verification request. Please try again.');
        }
        redirect_to($fallback);
    }
}

// Load student's listings + latest verification status
$myListings = db_fetch_all(
    $conn,
    "SELECT ssl_tbl.listing_id, ssl_tbl.proficiency_level, ssl_tbl.status,
            s.skill_name, sc.category_name,
            (
                SELECT sv.status
                FROM skill_verifications sv
                WHERE sv.listing_id = ssl_tbl.listing_id
                ORDER BY sv.verification_id DESC
                LIMIT 1
            ) AS latest_verification_status
     FROM student_skill_listings ssl_tbl
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     WHERE ssl_tbl.user_id = ?
     ORDER BY FIELD(ssl_tbl.status, 'Active', 'Inactive', 'Suspended'), s.skill_name ASC",
    'i',
    [$userId]
);

$activeListings = array_values(array_filter(
    $myListings,
    static fn (array $l): bool => $l['status'] === 'Active'
));

$selectedListing = null;
$listingHistory = [];
if ($selectedListingId !== null) {
    foreach ($myListings as $l) {
        if ((int) $l['listing_id'] === $selectedListingId) {
            $selectedListing = $l;
            break;
        }
    }
    if ($selectedListing === null) {
        set_flash('error', 'Selected skill listing not found or does not belong to you.');
        redirect_to('student/verification_request.php');
    }

    $listingHistory = db_fetch_all(
        $conn,
        'SELECT sv.verification_id, sv.status, sv.evidence_notes, sv.verification_date,
                sv.remarks, sv.created_at
         FROM skill_verifications sv
         WHERE sv.listing_id = ?
         ORDER BY sv.verification_id DESC',
        'i',
        [$selectedListingId]
    );
}

$allVerifications = db_fetch_all(
    $conn,
    'SELECT sv.verification_id, sv.listing_id, sv.status, sv.evidence_notes,
            sv.verification_date, sv.remarks, sv.created_at,
            s.skill_name
     FROM skill_verifications sv
     INNER JOIN student_skill_listings ssl_tbl ON ssl_tbl.listing_id = sv.listing_id
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     WHERE ssl_tbl.user_id = ?
     ORDER BY sv.verification_id DESC',
    'i',
    [$userId]
);

$hasPendingForSelected = false;
if ($listingHistory !== []) {
    foreach ($listingHistory as $h) {
        if ($h['status'] === 'Pending') {
            $hasPendingForSelected = true;
            break;
        }
    }
}

$pageTitle = 'Optional Skill Verification';
$activeNav = 'my_listings';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Optional Skill Verification</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Upload optional evidence (certificate, transcript excerpt, or portfolio PDF/image) to earn a Verified badge. Unverified listings remain active.
        </p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('student/my_listings.php')) ?>">Back to My Listings</a>
</div>

<section class="alert alert-info" role="note">
    <div class="alert-body">
        <strong>Privacy &amp; Badge Rule:</strong> Uploaded evidence is stored securely in private server storage outside the public web root and reviewed only by Administrators.
        Your listing displays the <strong>Verified</strong> badge strictly when your latest verification submission is <strong>Approved</strong>.
    </div>
</section>

<?php if ($activeListings === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">No Active Skill Listings</h2>
        <p>You need at least one Active skill listing before submitting optional verification evidence.</p>
        <a class="btn btn-primary" href="<?= e(app_url('student/listing_form.php')) ?>">Create Skill Listing</a>
    </section>
<?php else: ?>
    <div class="grid grid-2">
        <section class="card">
            <h2 class="card-title">Submit Verification Evidence</h2>
            <form method="post" action="<?= e(app_url('student/verification_request.php' . ($selectedListingId !== null ? '?listing_id=' . $selectedListingId : ''))) ?>" enctype="multipart/form-data" novalidate>
                <?= csrf_field() ?>

                <div class="form-group">
                    <label for="listing_id">Select Active Skill Listing</label>
                    <select id="listing_id" name="listing_id" class="form-control" required>
                        <option value="">Choose a skill listing...</option>
                        <?php
                        $preselectListing = (int) old('listing_id', (string) ($selectedListingId ?? 0));
                        foreach ($activeListings as $al):
                            $lStatus = $al['latest_verification_status'] ?? 'Unverified';
                        ?>
                            <option value="<?= e((string) $al['listing_id']) ?>" <?= $preselectListing === (int) $al['listing_id'] ? 'selected' : '' ?>>
                                <?= e((string) $al['skill_name'] . ' (' . (string) $al['proficiency_level'] . ') — ' . (string) $lStatus) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($selectedListing !== null && $selectedListing['status'] !== 'Active'): ?>
                    <div class="alert alert-warning">
                        <div class="alert-body">Selected listing is currently <?= e($selectedListing['status']) ?> and cannot receive new verification submissions.</div>
                    </div>
                <?php elseif ($hasPendingForSelected): ?>
                    <div class="alert alert-warning">
                        <div class="alert-body">
                            This listing already has a <strong>Pending</strong> verification request under administrator review.
                        </div>
                    </div>
                <?php endif; ?>

                <div class="form-group">
                    <label for="evidence_file">
                        Evidence File
                        <span class="muted">(PDF, JPG, or PNG; max <?= e((string) ceil(MAX_UPLOAD_BYTES / 1048576)) ?> MB)</span>
                    </label>
                    <input
                        type="file"
                        id="evidence_file"
                        name="evidence_file"
                        class="form-control"
                        accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                        <?= ($hasPendingForSelected || ($selectedListing !== null && $selectedListing['status'] !== 'Active')) ? 'disabled' : 'required' ?>
                    >
                </div>

                <div class="form-group">
                    <label for="evidence_notes">Evidence Notes <span class="muted">(Optional)</span></label>
                    <textarea
                        id="evidence_notes"
                        name="evidence_notes"
                        class="form-control"
                        rows="3"
                        maxlength="1000"
                        placeholder="Briefly describe your uploaded certificate, coursework grade, or project artifact..."
                    ><?= e(old('evidence_notes')) ?></textarea>
                </div>

                <button
                    type="submit"
                    class="btn btn-primary"
                    <?= ($hasPendingForSelected || ($selectedListing !== null && $selectedListing['status'] !== 'Active')) ? 'disabled' : '' ?>
                >
                    Submit for Verification
                </button>
            </form>
        </section>

        <section class="card">
            <h2 class="card-title">
                <?= $selectedListing !== null ? 'Status History: ' . e($selectedListing['skill_name']) : 'All My Verification Requests' ?>
            </h2>
            <?php
            $rowsToShow = $selectedListing !== null ? $listingHistory : $allVerifications;
            if ($rowsToShow === []):
            ?>
                <div class="empty-state">
                    <p style="margin: 0;">No verification requests submitted yet.</p>
                </div>
            <?php else: ?>
                <div style="display: flex; flex-direction: column; gap: 0.75rem;">
                    <?php foreach ($rowsToShow as $row): ?>
                        <?php
                        $vStatus = (string) $row['status'];
                        $vBadge = match ($vStatus) {
                            'Approved' => 'badge-success',
                            'Pending'  => 'badge-warning',
                            'Rejected' => 'badge-danger',
                            default    => '',
                        };
                        ?>
                        <div style="padding: 0.8rem 0.95rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle);">
                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.35rem;">
                                <strong>
                                    <?= e($row['skill_name'] ?? ($selectedListing['skill_name'] ?? 'Listing')) ?>
                                    (#<?= e((string) $row['verification_id']) ?>)
                                </strong>
                                <span class="badge <?= e($vBadge) ?>"><?= e($vStatus) ?></span>
                            </div>
                            <div class="muted" style="font-size: 0.84rem;">
                                Submitted: <?= e($row['created_at']) ?>
                                <?php if (!empty($row['verification_date'])): ?>
                                    &middot; Reviewed: <?= e($row['verification_date']) ?>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($row['evidence_notes'])): ?>
                                <p style="margin: 0.4rem 0 0; font-size: 0.9rem;">
                                    <strong>Your Notes:</strong> <?= e($row['evidence_notes']) ?>
                                </p>
                            <?php endif; ?>
                            <?php if (!empty($row['remarks'])): ?>
                                <p style="margin: 0.4rem 0 0; font-size: 0.9rem;">
                                    <strong>Administrator Remarks:</strong> <?= e($row['remarks']) ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
