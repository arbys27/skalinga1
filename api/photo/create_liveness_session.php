<?php

declare(strict_types=1);

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../security_helpers.php';
require_once __DIR__ . '/../../includes/liveness_provider.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function photoSessionResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    photoSessionResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$auth = requireAuth(['youth']);
securityRequireCsrf();
$consent = $_POST['photo_consent'] ?? '';
if (!is_string($consent) || $consent !== '1') {
    photoSessionResponse(['success' => false, 'message' => 'Please consent to photo processing to continue.'], 400);
}

try {
    $provider = new AwsRekognitionLivenessProvider();
    $clientConfig = $provider->clientConfiguration();

    $pdo->beginTransaction();
    $lock = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
    $lock->execute([$auth['id']]);
    if (!$lock->fetchColumn()) {
        $pdo->rollBack();
        photoSessionResponse(['success' => false, 'message' => 'Youth account was not found.'], 404);
    }

    $profile = $pdo->prepare('SELECT photo_status FROM youth_profiles WHERE user_id = ? FOR UPDATE');
    $profile->execute([$auth['id']]);
    $photoStatus = $profile->fetchColumn();
    if ($photoStatus === false) {
        $pdo->rollBack();
        photoSessionResponse(['success' => false, 'message' => 'Youth profile was not found.'], 404);
    }
    if ($photoStatus === 'verified') {
        $pdo->rollBack();
        photoSessionResponse([
            'success' => true,
            'already_verified' => true,
            'redirect' => 'youth-portal.html'
        ]);
    }

    $attempts = $pdo->prepare(
        'SELECT COUNT(*) FROM photo_liveness_attempts
         WHERE user_id = ? AND created_at >= CURRENT_TIMESTAMP - INTERVAL \'1 hour\''
    );
    $attempts->execute([$auth['id']]);
    if ((int)$attempts->fetchColumn() >= 5) {
        $pdo->rollBack();
        photoSessionResponse([
            'success' => false,
            'message' => 'You have reached the liveness retry limit. Please try again in an hour.'
        ], 429);
    }

    $sessionId = $provider->createSession();
    $insertAttempt = $pdo->prepare(
        'INSERT INTO photo_liveness_attempts (user_id, session_id) VALUES (?, ?)'
    );
    $insertAttempt->execute([$auth['id'], $sessionId]);
    $update = $pdo->prepare(
        'UPDATE youth_profiles
         SET photo_status = \'pending\', photo_liveness_session_id = ?
         WHERE user_id = ?'
    );
    $update->execute([$sessionId, $auth['id']]);
    if ($update->rowCount() !== 1) {
        throw new RuntimeException('The youth profile could not be updated for liveness verification.');
    }
    $pdo->commit();

    photoSessionResponse([
        'success' => true,
        'session_id' => $sessionId,
        'region' => $clientConfig['region'],
        'identity_pool_id' => $clientConfig['identity_pool_id'],
    ]);
} catch (LivenessProviderConfigurationException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    photoSessionResponse(['success' => false, 'message' => $exception->getMessage()], 503);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $reference = securityLogException('Photo Liveness Session Error', $exception);
    photoSessionResponse([
        'success' => false,
        'message' => 'Unable to start liveness verification. Please try again. Reference: ' . $reference
    ], 502);
}
