<?php

declare(strict_types=1);

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../../includes/supabase_storage.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

$auth = currentAuth();
if ($auth === null) {
    http_response_code(401);
    exit;
}
if (!in_array($auth['role'], ['youth', 'admin', 'sk_official'], true)) {
    http_response_code(403);
    exit;
}

$memberId = trim((string)($_GET['member_id'] ?? ''));
if ($auth['role'] === 'youth' && $memberId !== '') {
    http_response_code(403);
    exit;
}
if (in_array($auth['role'], ['admin', 'sk_official'], true) && $memberId === '') {
    http_response_code(400);
    exit;
}

try {
    if ($auth['role'] === 'youth') {
        $query = $pdo->prepare(
            'SELECT p.avatar_path
             FROM youth_profiles p
             WHERE p.user_id = ? AND p.photo_status = \'verified\'
             LIMIT 1'
        );
        $query->execute([$auth['id']]);
    } else {
        $query = $pdo->prepare(
            'SELECT p.avatar_path
             FROM youth_profiles p
             JOIN users u ON u.id = p.user_id
             WHERE u.member_id = ? AND p.photo_status = \'verified\'
             LIMIT 1'
        );
        $query->execute([$memberId]);
    }
    $objectPath = $query->fetchColumn();
    if (!is_string($objectPath) || $objectPath === '') {
        http_response_code(404);
        exit;
    }

    $signedUrl = supabaseStorageCreateSignedUrl($objectPath, 600, supabaseAvatarsBucket());
    header('Location: ' . $signedUrl, true, 302);
    exit;
} catch (Throwable $exception) {
    error_log('[Photo Liveness] Avatar URL request failed: ' . $exception->getMessage());
    http_response_code(502);
}
