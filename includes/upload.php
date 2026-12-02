<?php
/**
 * SkillBridge Campus - Private File Upload & Evidence Resolution Helpers
 *
 * Enforces strict verification evidence upload security:
 * - Stored strictly outside the public/ web root (VERIFICATION_STORAGE_PATH)
 * - Validates upload error codes, size limits, extension allowlist, real MIME bytes (finfo),
 *   and image integrity (getimagesize) for JPEG/PNG files
 * - Generates randomized, non-executable filenames
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';

/**
 * Translate PHP upload error codes into clear user-facing messages.
 */
function sb_upload_error_message(int $errorCode): string
{
    return match ($errorCode) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
            'The uploaded file exceeds the maximum allowed size of %d MB.',
            (int) ceil(MAX_UPLOAD_BYTES / 1048576)
        ),
        UPLOAD_ERR_PARTIAL   => 'The file was only partially uploaded. Please try again.',
        UPLOAD_ERR_NO_FILE   => 'Please select a verification evidence file (PDF, JPG, or PNG).',
        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'Server upload storage is unavailable. Please contact an administrator.',
        default              => 'Unable to process the uploaded file. Please try again.',
    };
}

/**
 * Validate and store an uploaded verification evidence file in private storage.
 *
 * @param array<string, mixed> $file Entry from $_FILES
 * @return array{success: bool, stored_name: ?string, error: ?string}
 */
function sb_store_verification_evidence(array $file, int $listingId): array
{
    if (!isset($file['error']) || !is_int($file['error'])) {
        return ['success' => false, 'stored_name' => null, 'error' => 'No evidence file was uploaded.'];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'stored_name' => null, 'error' => sb_upload_error_message($file['error'])];
    }

    $tmpName = $file['tmp_name'] ?? '';
    if (!is_string($tmpName) || $tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Invalid file upload source.'];
    }

    $fileSize = isset($file['size']) ? (int) $file['size'] : 0;
    if ($fileSize <= 0) {
        return ['success' => false, 'stored_name' => null, 'error' => 'The uploaded file is empty.'];
    }
    if ($fileSize > MAX_UPLOAD_BYTES) {
        return [
            'success' => false,
            'stored_name' => null,
            'error' => sprintf('File size exceeds the maximum allowed limit of %d MB.', (int) ceil(MAX_UPLOAD_BYTES / 1048576)),
        ];
    }

    $originalName = is_string($file['name'] ?? null) ? $file['name'] : '';
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png'];
    if (!in_array($ext, $allowedExtensions, true)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Unsupported file extension. Only PDF, JPG, JPEG, and PNG files are allowed.'];
    }

    if (!class_exists('finfo')) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Server fileinfo extension is required to verify file types.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo->file($tmpName);
    if (!is_string($detectedMime)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Unable to inspect uploaded file contents.'];
    }

    $mimeToExpectedExts = [
        'application/pdf' => ['pdf'],
        'image/jpeg'      => ['jpg', 'jpeg'],
        'image/png'       => ['png'],
    ];

    if (!array_key_exists($detectedMime, $mimeToExpectedExts)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Invalid file content detected. Only genuine PDF, JPG, or PNG files are accepted.'];
    }

    if (!in_array($ext, $mimeToExpectedExts[$detectedMime], true)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'The file extension does not match the actual file format.'];
    }

    if ($detectedMime === 'image/jpeg' || $detectedMime === 'image/png') {
        $imgInfo = @getimagesize($tmpName);
        $expectedType = $detectedMime === 'image/jpeg' ? IMAGETYPE_JPEG : IMAGETYPE_PNG;
        if ($imgInfo === false || ($imgInfo[2] ?? null) !== $expectedType) {
            return ['success' => false, 'stored_name' => null, 'error' => 'Uploaded image appears corrupted or invalid.'];
        }
    }

    $canonicalExt = match ($detectedMime) {
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
    };

    $storageNorm = sb_normalize_path(VERIFICATION_STORAGE_PATH);
    $publicNorm = sb_normalize_path(SB_PUBLIC_PATH);
    if ($storageNorm === $publicNorm || str_starts_with($storageNorm . '/', $publicNorm . '/')) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Verification storage directory is misconfigured.'];
    }

    if (!is_dir(VERIFICATION_STORAGE_PATH) || !is_writable(VERIFICATION_STORAGE_PATH)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Private verification storage is not writable.'];
    }

    $storedName = sprintf('ver_%d_%s.%s', $listingId, bin2hex(random_bytes(16)), $canonicalExt);
    $destination = VERIFICATION_STORAGE_PATH . DIRECTORY_SEPARATOR . $storedName;

    if (!move_uploaded_file($tmpName, $destination)) {
        return ['success' => false, 'stored_name' => null, 'error' => 'Failed to save the uploaded evidence file.'];
    }

    @chmod($destination, 0640);

    return ['success' => true, 'stored_name' => $storedName, 'error' => null];
}

/**
 * Resolve a stored verification evidence filename strictly within VERIFICATION_STORAGE_PATH.
 *
 * @return array{path: string, mime: string, filename: string, size: int}|null
 */
function sb_resolve_verification_evidence(string $storedName): ?array
{
    $clean = trim($storedName);
    if ($clean === '' || basename($clean) !== $clean || preg_match('/^[A-Za-z0-9._-]+$/', $clean) !== 1) {
        return null;
    }

    $storageReal = realpath(VERIFICATION_STORAGE_PATH);
    if ($storageReal === false) {
        return null;
    }

    $candidateReal = realpath($storageReal . DIRECTORY_SEPARATOR . $clean);
    if ($candidateReal === false || !is_file($candidateReal) || !is_readable($candidateReal)) {
        return null;
    }

    $storageNorm = sb_normalize_path($storageReal);
    $fileNorm = sb_normalize_path($candidateReal);
    if (!str_starts_with($fileNorm, $storageNorm . '/')) {
        return null;
    }

    if (!class_exists('finfo')) {
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($candidateReal);
    if (!is_string($mime) || !in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
        return null;
    }

    $size = filesize($candidateReal);
    if ($size === false || $size <= 0) {
        return null;
    }

    return [
        'path'     => $candidateReal,
        'mime'     => $mime,
        'filename' => $clean,
        'size'     => (int) $size,
    ];
}

/**
 * Safely delete a verification evidence file (used for rollback cleanup).
 */
function sb_delete_verification_evidence(?string $storedName): void
{
    if ($storedName === null || trim($storedName) === '') {
        return;
    }

    $resolved = sb_resolve_verification_evidence($storedName);
    if ($resolved !== null && is_file($resolved['path'])) {
        @unlink($resolved['path']);
    }
}
