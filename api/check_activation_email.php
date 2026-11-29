<?php

require_once 'masterlist_common.php';
require_once __DIR__ . '/security_helpers.php';
require_once __DIR__ . '/db_connect.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    masterlistJsonResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

securityStartSession();
securityRequireCsrf();
$masterlistId = (int)($_SESSION['activation_masterlist_id'] ?? 0);
if ($masterlistId <= 0
    || !is_string($_SESSION['verified_activation_challenge_id'] ?? null)
    || !is_string($_SESSION['verified_phone'] ?? null)
    || time() - (int)($_SESSION['verified_phone_at'] ?? 0) > 600) {
    masterlistJsonResponse([
        'success' => false,
        'message' => 'Verify your mobile number before checking an email address.'
    ], 403);
}

$email = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    masterlistJsonResponse(['success' => false, 'message' => 'Enter a valid email address.'], 400);
}

try {
    enforceMasterlistRateLimit($pdo, 'activation_email_check', 20);

    $record = $pdo->prepare(
        'SELECT id FROM kk_masterlist WHERE id = ? AND is_claimed = FALSE LIMIT 1'
    );
    $record->execute([$masterlistId]);
    if (!$record->fetchColumn()) {
        masterlistJsonResponse([
            'success' => false,
            'message' => 'This youth record is no longer available for activation.'
        ], 409);
    }

    $inUse = masterlistEmailInUse($pdo, $email);
    echo json_encode([
        'success' => true,
        'available' => !$inUse,
        'message' => $inUse
            ? 'This email is already in use. Please use another email address.'
            : 'Email is available.'
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    $reference = securityLogException('Activation Email Check Error', $exception, [$email]);
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to check this email right now. Please try again. Reference: ' . $reference,
        'reference' => $reference
    ], JSON_UNESCAPED_UNICODE);
}
