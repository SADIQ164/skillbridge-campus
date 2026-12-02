<?php
/**
 * SkillBridge Campus - Submit Learning Request (Open Learning or Skill Exchange)
 *
 * Critical Rule: Students without any skill listings MUST be able to submit
 * Open Learning requests without restriction (offered_listing_id = NULL).
 * Prevents self-requests and duplicate active requests (Pending/Accepted/In Progress).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$student = require_student();
$requesterId = (int) $student['user_id'];
$conn = db();

$listingId = get_int('listing_id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('listing_id') !== null) {
    $listingId = post_int('listing_id');
}

if ($listingId === null) {
    set_flash('error', 'Please select an active skill listing to request learning.');
    redirect_to('browse.php');
}

// Fetch target listing and verify it is currently active and requestable
$listing = db_fetch_one(
    $conn,
    "SELECT ssl_tbl.listing_id, ssl_tbl.user_id AS provider_id, ssl_tbl.proficiency_level,
            ssl_tbl.description, ssl_tbl.availability,
            ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange,
            ssl_tbl.status AS listing_status,
            s.skill_name, s.status AS skill_status,
            sc.category_name, sc.status AS category_status,
            u.full_name AS provider_name, u.department AS provider_department, u.account_status AS provider_status
     FROM student_skill_listings ssl_tbl
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     INNER JOIN users u ON u.user_id = ssl_tbl.user_id
     WHERE ssl_tbl.listing_id = ? AND u.role = 'Student'
     LIMIT 1",
    'i',
    [$listingId]
);

if (
    $listing === null ||
    $listing['listing_status'] !== 'Active' ||
    $listing['skill_status'] !== 'Active' ||
    $listing['category_status'] !== 'Active' ||
    $listing['provider_status'] !== 'Active'
) {
    set_flash('error', 'This skill listing is not currently active or available for learning requests.');
    redirect_to('browse.php');
}

if ((int) $listing['provider_id'] === $requesterId) {
    set_flash('error', 'You cannot submit a learning request for your own skill listing.');
    redirect_to('skill_details.php?id=' . $listingId);
}

// Check if requester already has an active request for this listing
$existingActive = db_fetch_one(
    $conn,
    "SELECT request_id, status
     FROM learning_requests
     WHERE requester_id = ?
       AND listing_id = ?
       AND status IN ('Pending', 'Accepted', 'In Progress')
     LIMIT 1",
    'ii',
    [$requesterId, $listingId]
);

if ($existingActive !== null) {
    set_flash(
        'info',
        'You already have an active learning request (' . (string) $existingActive['status'] . ') for this listing.'
    );
    redirect_to('student/outgoing_requests.php');
}

// Fetch requester's own active listings (only needed if choosing Skill Exchange)
$myActiveListings = db_fetch_all(
    $conn,
    "SELECT ssl_tbl.listing_id, ssl_tbl.proficiency_level, s.skill_name, sc.category_name
     FROM student_skill_listings ssl_tbl
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     WHERE ssl_tbl.user_id = ?
       AND ssl_tbl.status = 'Active'
       AND s.status = 'Active'
       AND sc.status = 'Active'
     ORDER BY s.skill_name ASC",
    'i',
    [$requesterId]
);

$acceptsOpen = (int) $listing['accepts_open_learning'] === 1;
$acceptsExchange = (int) $listing['accepts_skill_exchange'] === 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectSelf = 'student/request_create.php?listing_id=' . $listingId;
    require_valid_csrf($redirectSelf);

    $requestType = post_string('request_type', 20);
    $offeredListingId = post_int('offered_listing_id');
    $requestMessage = post_string('request_message', 1500);

    $errors = [];

    if (!in_array($requestType, ['Open Learning', 'Skill Exchange'], true)) {
        $errors[] = 'Please choose a valid learning arrangement.';
    } elseif ($requestType === 'Open Learning') {
        if (!$acceptsOpen) {
            $errors[] = 'This provider does not accept Open Learning for this listing.';
        }
        // Open Learning must never carry an offered_listing_id
        $offeredListingId = null;
    } elseif ($requestType === 'Skill Exchange') {
        if (!$acceptsExchange) {
            $errors[] = 'This provider does not accept Skill Exchange for this listing.';
        }
        if ($offeredListingId === null) {
            $errors[] = 'Please select one of your active skill listings to offer in exchange.';
        } elseif ($offeredListingId === $listingId) {
            $errors[] = 'You cannot offer the same listing you are requesting.';
        }
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to($redirectSelf);
    }

    $msgParam = $requestMessage !== '' ? $requestMessage : null;

    try {
        db_transaction(static function (mysqli $conn) use (
            $requesterId,
            $listingId,
            $requestType,
            $offeredListingId,
            $msgParam,
            $student
        ): void {
            // Re-validate target listing inside transaction
            $target = db_fetch_one(
                $conn,
                "SELECT ssl_tbl.listing_id, ssl_tbl.user_id, ssl_tbl.status,
                        ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange,
                        s.skill_name, s.status AS skill_status,
                        sc.status AS category_status,
                        u.account_status AS provider_status
                 FROM student_skill_listings ssl_tbl
                 INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
                 INNER JOIN skill_categories sc ON sc.category_id = s.category_id
                 INNER JOIN users u ON u.user_id = ssl_tbl.user_id
                 WHERE ssl_tbl.listing_id = ?
                 LIMIT 1 FOR UPDATE",
                'i',
                [$listingId]
            );

            if (
                $target === null ||
                $target['status'] !== 'Active' ||
                $target['skill_status'] !== 'Active' ||
                $target['category_status'] !== 'Active' ||
                $target['provider_status'] !== 'Active'
            ) {
                throw new RuntimeException('TARGET_INACTIVE');
            }

            if ((int) $target['user_id'] === $requesterId) {
                throw new RuntimeException('SELF_REQUEST');
            }

            if ($requestType === 'Open Learning' && (int) $target['accepts_open_learning'] !== 1) {
                throw new RuntimeException('MODE_NOT_ACCEPTED');
            }

            if ($requestType === 'Skill Exchange') {
                if ((int) $target['accepts_skill_exchange'] !== 1) {
                    throw new RuntimeException('MODE_NOT_ACCEPTED');
                }

                // Verify offered listing belongs to requester and is Active
                $offered = db_fetch_one(
                    $conn,
                    "SELECT ssl_tbl.listing_id
                     FROM student_skill_listings ssl_tbl
                     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
                     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
                     WHERE ssl_tbl.listing_id = ?
                       AND ssl_tbl.user_id = ?
                       AND ssl_tbl.status = 'Active'
                       AND s.status = 'Active'
                       AND sc.status = 'Active'
                     LIMIT 1",
                    'ii',
                    [$offeredListingId, $requesterId]
                );

                if ($offered === null) {
                    throw new RuntimeException('INVALID_OFFERED_LISTING');
                }
            }

            // Duplicate active request guard (Pending, Accepted, In Progress)
            $dup = db_fetch_one(
                $conn,
                "SELECT request_id
                 FROM learning_requests
                 WHERE requester_id = ?
                   AND listing_id = ?
                   AND status IN ('Pending', 'Accepted', 'In Progress')
                 LIMIT 1 FOR UPDATE",
                'ii',
                [$requesterId, $listingId]
            );

            if ($dup !== null) {
                throw new RuntimeException('DUPLICATE_ACTIVE');
            }

            $stmt = db_exec(
                $conn,
                "INSERT INTO learning_requests
                    (requester_id, listing_id, offered_listing_id, request_type, request_message, status)
                 VALUES (?, ?, ?, ?, ?, 'Pending')",
                'iiiss',
                [$requesterId, $listingId, $offeredListingId, $requestType, $msgParam]
            );
            $stmt->close();

            // Notify the skill provider in-app and via email
            $notifMsg = sprintf(
                '%s submitted a new %s request for your "%s" listing.',
                (string) $student['full_name'],
                $requestType,
                (string) $target['skill_name']
            );
            notify_user(
                $conn,
                (int) $target['user_id'],
                $notifMsg,
                'New Learning Request',
                'New ' . $requestType . ' Request: ' . (string) $target['skill_name'],
                'student/incoming_requests.php'
            );
        });

        clear_old_input();
        set_flash('success', 'Your ' . $requestType . ' request has been sent to ' . (string) $listing['provider_name'] . '.');
        redirect_to('student/outgoing_requests.php');
    } catch (RuntimeException $e) {
        set_old_input($_POST);
        $map = [
            'TARGET_INACTIVE'         => 'This skill listing is no longer active.',
            'SELF_REQUEST'            => 'You cannot request your own skill listing.',
            'MODE_NOT_ACCEPTED'       => 'The provider does not accept the selected learning arrangement.',
            'INVALID_OFFERED_LISTING' => 'The offered skill listing must be one of your own active listings.',
            'DUPLICATE_ACTIVE'        => 'You already have an active learning request (Pending, Accepted, or In Progress) for this listing.',
        ];
        $msg = $map[$e->getMessage()] ?? null;
        if ($msg !== null) {
            set_validation_errors([$msg]);
            redirect_to($redirectSelf);
        }
        throw $e;
    } catch (mysqli_sql_exception $e) {
        set_old_input($_POST);
        if ((int) $e->getCode() === 1062) {
            set_validation_errors(['You already have an active learning request for this listing.']);
            redirect_to($redirectSelf);
        }
        error_log('[SkillBridge Request Create Error] ' . $e->getMessage());
        set_flash('error', 'Unable to submit your learning request due to a system error.');
        redirect_to($redirectSelf);
    }
}

$pageTitle = 'Request Learning';
$activeNav = 'outgoing_requests';
require_once dirname(__DIR__, 2) . '/includes/header.php';

$defaultType = old('request_type', $acceptsOpen ? 'Open Learning' : 'Skill Exchange');
$selectedOffered = (int) old('offered_listing_id', '0');
?>

<div class="page-header">
    <div>
        <h1>Submit Learning Request</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Requesting <strong><?= e($listing['skill_name']) ?></strong> (<?= e($listing['category_name']) ?>) from
            <a href="<?= e(app_url('provider_profile.php?id=' . (int) $listing['provider_id'])) ?>">
                <?= e($listing['provider_name']) ?>
            </a>.
        </p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('skill_details.php?id=' . $listingId)) ?>">Back to Skill Details</a>
</div>

<section class="card form-card" style="max-width: 680px;">
    <?php if (!$acceptsOpen && $myActiveListings === []): ?>
        <div class="alert alert-warning" role="alert">
            <div class="alert-body">
                This provider only accepts <strong>Skill Exchange</strong> for this listing, and you do not have an active skill listing to offer in exchange yet.
                You can <a href="<?= e(app_url('browse.php?mode=open')) ?>">browse Open Learning listings</a> (no skill required) or
                <a href="<?= e(app_url('student/listing_form.php')) ?>">create a skill listing</a> first.
            </div>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(app_url('student/request_create.php?listing_id=' . $listingId)) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="listing_id" value="<?= e((string) $listingId) ?>">

            <div class="form-group">
                <label>Choose Learning Arrangement</label>

                <?php if ($acceptsOpen): ?>
                    <label class="checkbox-row" style="padding: 0.75rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle);">
                        <input
                            type="radio"
                            name="request_type"
                            value="Open Learning"
                            <?= $defaultType === 'Open Learning' ? 'checked' : '' ?>
                        >
                        <span>
                            <strong>Open Learning (Free, No Skill Required)</strong><br>
                            <small class="muted">Learn this skill without offering any skill in return.</small>
                        </span>
                    </label>
                <?php endif; ?>

                <?php if ($acceptsExchange): ?>
                    <label class="checkbox-row" style="padding: 0.75rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle);">
                        <input
                            type="radio"
                            name="request_type"
                            value="Skill Exchange"
                            <?= $defaultType === 'Skill Exchange' ? 'checked' : '' ?>
                            <?= $myActiveListings === [] ? 'disabled' : '' ?>
                        >
                        <span>
                            <strong>Skill Exchange</strong><br>
                            <small class="muted">
                                <?= $myActiveListings !== []
                                    ? 'Offer one of your active skill listings in return.'
                                    : 'Unavailable until you have at least one active skill listing. Choose Open Learning above.' ?>
                            </small>
                        </span>
                    </label>
                <?php endif; ?>
            </div>

            <?php if ($acceptsExchange && $myActiveListings !== []): ?>
                <div class="form-group" id="offered-listing-group">
                    <label for="offered_listing_id">Skill You Will Offer in Exchange</label>
                    <select id="offered_listing_id" name="offered_listing_id" class="form-control">
                        <option value="">Select one of your active listings...</option>
                        <?php foreach ($myActiveListings as $mine): ?>
                            <option value="<?= e((string) $mine['listing_id']) ?>" <?= $selectedOffered === (int) $mine['listing_id'] ? 'selected' : '' ?>>
                                <?= e((string) $mine['skill_name'] . ' (' . (string) $mine['category_name'] . ' — ' . (string) $mine['proficiency_level'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="form-group">
                <label for="request_message">Message to Provider <span class="muted">(Optional)</span></label>
                <textarea
                    id="request_message"
                    name="request_message"
                    class="form-control"
                    rows="4"
                    maxlength="1500"
                    placeholder="Introduce yourself, mention your learning goals, or share your preferred days..."
                ><?= e(old('request_message')) ?></textarea>
            </div>

            <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">Submit Learning Request</button>
                <a class="btn btn-secondary" href="<?= e(app_url('skill_details.php?id=' . $listingId)) ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
