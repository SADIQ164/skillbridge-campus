<?php
/**
 * SkillBridge Campus - Immediate Post-Session Peer Review
 *
 * Participants can submit a 1-5 rating and optional comment immediately after
 * an individual learning session reaches Completed status, even while the
 * parent learning request remains In Progress for future sessions.
 * Enforces participant-only access, no self-reviews, and UNIQUE(session_id, reviewer_id, recipient_id).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/lifecycle.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$sessionId = get_int('session_id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('session_id') !== null) {
    $sessionId = post_int('session_id');
}

if ($sessionId === null) {
    set_flash('error', 'No learning session was specified for review.');
    redirect_to('student/sessions.php');
}

$session = fetch_session_for_participant($conn, $sessionId, $userId);
if ($session === null) {
    set_flash('error', 'Learning session not found or you are not a participant.');
    redirect_to('student/sessions.php');
}

$isProvider = (int) $session['provider_id'] === $userId;
$recipientId = $isProvider ? (int) $session['requester_id'] : (int) $session['provider_id'];
$recipientName = $isProvider ? (string) $session['requester_name'] : (string) $session['provider_name'];

if ($recipientId === $userId) {
    set_flash('error', 'Self-reviews are not permitted.');
    redirect_to('student/session_details.php?id=' . $sessionId);
}

$existingReview = db_fetch_one(
    $conn,
    'SELECT review_id, rating, comment, created_at
     FROM reviews
     WHERE session_id = ? AND reviewer_id = ? AND recipient_id = ?
     LIMIT 1',
    'iii',
    [$sessionId, $userId, $recipientId]
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectSelf = 'student/review_create.php?session_id=' . $sessionId;
    require_valid_csrf($redirectSelf);

    $rating = post_int('rating');
    $comment = post_string('comment', 1500);

    $errors = [];
    if ($session['session_status'] !== 'Completed') {
        $errors[] = 'Reviews can only be submitted after the session has been marked Completed.';
    }
    if ($rating === null || $rating < 1 || $rating > 5) {
        $errors[] = 'Please choose a rating between 1 and 5.';
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to($redirectSelf);
    }

    $commentParam = $comment !== '' ? $comment : null;

    try {
        db_transaction(static function (mysqli $conn) use (
            $sessionId,
            $userId,
            $recipientId,
            $rating,
            $commentParam,
            $student
        ): void {
            $lockedSess = fetch_session_for_participant($conn, $sessionId, $userId, true);
            if ($lockedSess === null) {
                throw new RuntimeException('NOT_PARTICIPANT');
            }
            if ($lockedSess['session_status'] !== 'Completed') {
                throw new RuntimeException('SESSION_NOT_COMPLETED');
            }

            $lockedRecipientId = ((int) $lockedSess['provider_id'] === $userId)
                ? (int) $lockedSess['requester_id']
                : (int) $lockedSess['provider_id'];

            if ($lockedRecipientId === $userId || $lockedRecipientId !== $recipientId) {
                throw new RuntimeException('INVALID_RECIPIENT');
            }

            $dup = db_fetch_one(
                $conn,
                'SELECT review_id
                 FROM reviews
                 WHERE session_id = ? AND reviewer_id = ? AND recipient_id = ?
                 LIMIT 1 FOR UPDATE',
                'iii',
                [$sessionId, $userId, $lockedRecipientId]
            );
            if ($dup !== null) {
                throw new RuntimeException('ALREADY_REVIEWED');
            }

            $stmt = db_exec(
                $conn,
                'INSERT INTO reviews (session_id, reviewer_id, recipient_id, rating, comment)
                 VALUES (?, ?, ?, ?, ?)',
                'iiiis',
                [$sessionId, $userId, $lockedRecipientId, $rating, $commentParam]
            );
            $stmt->close();

            $notifMsg = sprintf(
                '%s left a %d/5 peer review for your "%s" session on %s.',
                (string) $student['full_name'],
                $rating,
                (string) $lockedSess['skill_name'],
                (string) $lockedSess['session_date']
            );
            lifecycle_notify($conn, $lockedRecipientId, $notifMsg, 'Review Received');
        });

        clear_old_input();
        set_flash('success', 'Thank you! Your session review has been published.');
        redirect_to('student/session_details.php?id=' . $sessionId);
    } catch (mysqli_sql_exception $e) {
        if ((int) $e->getCode() === 1062) {
            set_flash('info', 'You have already submitted a review for this session.');
            redirect_to('student/session_details.php?id=' . $sessionId);
        }
        throw $e;
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
        if ($msg === 'ALREADY_REVIEWED') {
            set_flash('info', 'You have already submitted a review for this session.');
            redirect_to('student/session_details.php?id=' . $sessionId);
        } elseif ($msg === 'SESSION_NOT_COMPLETED') {
            set_flash('error', 'Only Completed learning sessions can be reviewed.');
        } else {
            set_flash('error', 'Unable to submit review for this session.');
        }
        redirect_to($redirectSelf);
    }
}

$pageTitle = 'Submit Session Review';
$activeNav = 'sessions';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Submit Session Review</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Session #<?= e((string) $sessionId) ?> &middot; <?= e($session['skill_name']) ?> on <?= e($session['session_date']) ?>
        </p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>">Back to Session</a>
</div>

<section class="card" style="max-width: 680px;">
    <div style="margin-bottom: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--border);">
        <div><strong>Reviewing Peer:</strong> <?= e($recipientName) ?> (<?= $isProvider ? 'Learner' : 'Skill Provider' ?>)</div>
        <div>
            <strong>Session Status:</strong>
            <span class="badge <?= $session['session_status'] === 'Completed' ? 'badge-success' : 'badge-warning' ?>">
                <?= e($session['session_status']) ?>
            </span>
        </div>
    </div>

    <?php if ($existingReview !== null): ?>
        <div class="alert alert-success" role="status">
            <div class="alert-body">
                <strong>Review Already Submitted</strong>
                <div style="margin-top: 0.35rem;">
                    Rating: <strong><?= e((string) $existingReview['rating']) ?> / 5</strong>
                </div>
                <?php if (!empty($existingReview['comment'])): ?>
                    <p style="margin: 0.35rem 0 0;"><?= e($existingReview['comment']) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <a class="btn btn-secondary" href="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>">Return to Session Details</a>

    <?php elseif ($session['session_status'] !== 'Completed'): ?>
        <div class="alert alert-warning" role="alert">
            <div class="alert-body">
                This session is currently <strong><?= e($session['session_status']) ?></strong>.
                Peer reviews unlock immediately once the session is marked <strong>Completed</strong>.
            </div>
        </div>
        <a class="btn btn-secondary" href="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>">Return to Session Details</a>

    <?php else: ?>
        <form method="post" action="<?= e(app_url('student/review_create.php?session_id=' . $sessionId)) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="session_id" value="<?= e((string) $sessionId) ?>">

            <div class="form-group">
                <label for="rating">Rating (1 to 5)</label>
                <?php $selectedRating = old('rating', '5'); ?>
                <select id="rating" name="rating" class="form-control" required>
                    <option value="5" <?= $selectedRating === '5' ? 'selected' : '' ?>>5 - Excellent</option>
                    <option value="4" <?= $selectedRating === '4' ? 'selected' : '' ?>>4 - Very Good</option>
                    <option value="3" <?= $selectedRating === '3' ? 'selected' : '' ?>>3 - Good</option>
                    <option value="2" <?= $selectedRating === '2' ? 'selected' : '' ?>>2 - Fair</option>
                    <option value="1" <?= $selectedRating === '1' ? 'selected' : '' ?>>1 - Poor</option>
                </select>
            </div>

            <div class="form-group">
                <label for="comment">Feedback Comment <span class="muted">(Optional)</span></label>
                <textarea
                    id="comment"
                    name="comment"
                    class="form-control"
                    rows="4"
                    maxlength="1500"
                    placeholder="Share helpful feedback about communication, punctuality, or the session experience..."
                ><?= e(old('comment')) ?></textarea>
            </div>

            <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">Submit Review</button>
                <a class="btn btn-secondary" href="<?= e(app_url('student/session_details.php?id=' . $sessionId)) ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
