<?php
/**
 * SkillBridge Campus - Admin-Authorized Verification Evidence Endpoint
 *
 * Streams private verification evidence stored outside public/ strictly to
 * authenticated Administrators. Blocks direct public URL access and path traversal.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/upload.php';

require_admin();

$verificationId = get_int('verification_id');
if ($verificationId === null) {
    http_response_code(400);
    exit('Bad Request: Missing verification ID.');
}

$conn = db();
$record = db_fetch_one(
    $conn,
    'SELECT verification_id, evidence_path
     FROM skill_verifications
     WHERE verification_id = ?
     LIMIT 1',
    'i',
    [$verificationId]
);

if ($record === null) {
    http_response_code(404);
    exit('Verification record not found.');
}

$resolved = sb_resolve_verification_evidence((string) $record['evidence_path']);
if ($resolved === null) {
    http_response_code(404);
    exit('Verification evidence file not found or unavailable.');
}

$forceDownload = get_string('download', 5) === '1';
$disposition = $forceDownload ? 'attachment' : 'inline';

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $resolved['mime']);
header('Content-Length: ' . (string) $resolved['size']);
header('Content-Disposition: ' . $disposition . '; filename="' . str_replace('"', '', $resolved['filename']) . '"');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($resolved['path']);
exit;
