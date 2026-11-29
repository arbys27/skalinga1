<?php

require_once 'auth.php';

authStartSession();
if (!empty($_SESSION['otp_reauth_required'])) {
    authJsonResponse([
        'authenticated' => false,
        'otp_required' => true,
        'message' => 'OTP verification is required to continue.'
    ], 401);
}

$auth = currentAuth();
if ($auth === null) {
    authJsonResponse(['authenticated' => false, 'message' => 'Not authenticated'], 401);
}

$photoStatus = null;
if ($auth['role'] === 'youth') {
    require_once __DIR__ . '/db_connect.php';
    $photoQuery = $pdo->prepare('SELECT photo_status FROM youth_profiles WHERE user_id = ? LIMIT 1');
    $photoQuery->execute([$auth['id']]);
    $photoStatus = $photoQuery->fetchColumn();
    $photoStatus = is_string($photoStatus) ? $photoStatus : 'none';
}

$mailUsage = null;
if (in_array($auth['role'], ['admin', 'sk_official'], true)) {
    require_once __DIR__ . '/db_connect.php';
    require_once __DIR__ . '/../includes/mail.php';
    $mailUsage = mailUsageStatus($pdo);
}

authJsonResponse([
    'authenticated' => true,
    'user' => $auth,
    'role' => $auth['role'],
    'photo_status' => $photoStatus,
    'otp_off' => !empty($_SESSION['login_otp_off']),
    'mail_usage' => $mailUsage
]);
