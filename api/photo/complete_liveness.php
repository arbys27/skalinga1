<?php

declare(strict_types=1);

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../security_helpers.php';
require_once __DIR__ . '/../../includes/liveness_provider.php';
require_once __DIR__ . '/../../includes/supabase_storage.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function photoCompleteResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function removePhotoTemporaryFile(?string &$path): void
{
    if (is_string($path) && is_file($path)) {
        unlink($path);
    }
    $path = null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    photoCompleteResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$auth = requireAuth(['youth']);
securityRequireCsrf();
$body = file_get_contents('php://input');
$input = is_string($body) ? json_decode($body, true) : null;
$sessionId = is_array($input) && is_string($input['session_id'] ?? null)
    ? trim($input['session_id'])
    : '';
if ($sessionId === '' || strlen($sessionId) > 200) {
    photoCompleteResponse(['success' => false, 'message' => 'A valid liveness session is required.'], 400);
}

$temporaryPath = null;
$newObjectPath = null;
$uploaded = false;
try {
    $pdo->beginTransaction();
    $profileQuery = $pdo->prepare(
        'SELECT avatar_path, photo_status, photo_liveness_session_id
         FROM youth_profiles
         WHERE user_id = ?
         FOR UPDATE'
    );
    $profileQuery->execute([$auth['id']]);
    $profile = $profileQuery->fetch(PDO::FETCH_ASSOC);
    if (!$profile) {
        $pdo->rollBack();
        photoCompleteResponse(['success' => false, 'message' => 'Youth profile was not found.'], 404);
    }
    if ($profile['photo_status'] !== 'pending'
        || !is_string($profile['photo_liveness_session_id'])
        || !hash_equals($profile['photo_liveness_session_id'], $sessionId)) {
        $pdo->rollBack();
        photoCompleteResponse(['success' => false, 'message' => 'This liveness session is no longer active.'], 409);
    }

    $provider = new AwsRekognitionLivenessProvider();
    $verification = $provider->verifyAndGetImage($sessionId);
    if (empty($verification['passed'])) {
        $failed = $pdo->prepare(
            'UPDATE youth_profiles
             SET photo_status = \'failed\', photo_verified_at = NULL
             WHERE user_id = ?'
        );
        $failed->execute([$auth['id']]);
        $pdo->commit();
        photoCompleteResponse([
            'success' => false,
            'photo_status' => 'failed',
            'message' => (string)($verification['message'] ?? 'Liveness could not be verified. Please try again.')
        ], 422);
    }

    $imageBytes = $verification['image_bytes'] ?? null;
    if (!is_string($imageBytes) || $imageBytes === '' || strlen($imageBytes) > 5 * 1024 * 1024) {
        throw new LivenessProviderException('The verified selfie is empty or exceeds the 5 MB limit.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($imageBytes);
    $supportedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!is_string($mime) || !in_array($mime, $supportedMimes, true)) {
        throw new LivenessProviderException('The verified selfie must be a JPEG, PNG, or WebP image.');
    }
    $imageInfo = getimagesizefromstring($imageBytes);
    if (!is_array($imageInfo) || !in_array($imageInfo[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        throw new LivenessProviderException('The verified selfie is not a valid image.');
    }

    $temporaryPath = tempnam(sys_get_temp_dir(), 'skalinga-avatar-');
    if ($temporaryPath === false || file_put_contents($temporaryPath, $imageBytes, LOCK_EX) !== strlen($imageBytes)) {
        throw new RuntimeException('Unable to prepare the verified selfie for storage.');
    }
    $extension = $mime === 'image/webp' ? 'webp' : 'jpg';
    $newObjectPath = 'youth/' . $auth['id'] . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
    supabaseStorageUpload($newObjectPath, $temporaryPath, $mime, supabaseAvatarsBucket());
    $uploaded = true;

    $update = $pdo->prepare(
        'UPDATE youth_profiles
         SET avatar_path = ?, photo_status = \'verified\',
             photo_verified_at = CURRENT_TIMESTAMP
         WHERE user_id = ? AND photo_status = \'pending\'
           AND photo_liveness_session_id = ?'
    );
    $update->execute([$newObjectPath, $auth['id'], $sessionId]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('The verified photo could not be attached to the youth profile.');
    }
    $oldObjectPath = is_string($profile['avatar_path'] ?? null) ? $profile['avatar_path'] : '';
    $pdo->commit();

    if ($oldObjectPath !== '' && $oldObjectPath !== $newObjectPath) {
        try {
            supabaseStorageDelete($oldObjectPath, supabaseAvatarsBucket());
        } catch (Throwable $cleanupException) {
            error_log('[Photo Liveness] Previous avatar cleanup failed: ' . $cleanupException->getMessage());
        }
    }

    removePhotoTemporaryFile($temporaryPath);
    photoCompleteResponse([
        'success' => true,
        'photo_status' => 'verified',
        'redirect' => 'youth-portal.html'
    ]);
} catch (LivenessProviderConfigurationException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    removePhotoTemporaryFile($temporaryPath);
    photoCompleteResponse(['success' => false, 'message' => $exception->getMessage()], 503);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($uploaded && is_string($newObjectPath)) {
        try {
            supabaseStorageDelete($newObjectPath, supabaseAvatarsBucket());
        } catch (Throwable $cleanupException) {
            error_log('[Photo Liveness] Uncommitted avatar cleanup failed: ' . $cleanupException->getMessage());
        }
    }
    removePhotoTemporaryFile($temporaryPath);
    $reference = securityLogException('Photo Liveness Completion Error', $exception);
    photoCompleteResponse([
        'success' => false,
        'message' => 'Unable to save the verified photo. Please retry verification. Reference: ' . $reference
    ], 502);
} finally {
    removePhotoTemporaryFile($temporaryPath);
}
