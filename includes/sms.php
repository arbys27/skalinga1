<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

function normalizePhPhone(string $phone): string
{
    $phone = preg_replace('/[\s().-]+/', '', trim($phone)) ?? '';
    if ($phone === '') {
        throw new InvalidArgumentException('Enter a valid Philippine mobile number (09XXXXXXXXX).');
    }
    if (preg_match('/^09\d{9}$/', $phone)) {
        return '+63' . substr($phone, 1);
    }
    if (preg_match('/^9\d{9}$/', $phone)) {
        return '+63' . $phone;
    }
    if (preg_match('/^639\d{9}$/', $phone)) {
        return '+' . $phone;
    }
    if (preg_match('/^\+639\d{9}$/', $phone)) {
        return $phone;
    }

    throw new InvalidArgumentException('Enter a valid Philippine mobile number (09XXXXXXXXX).');
}

function smsUniSmsReferenceId(string $responseBody): ?string
{
    $decoded = json_decode($responseBody, true);
    $message = is_array($decoded) ? ($decoded['message'] ?? null) : null;
    $referenceId = is_array($message) ? ($message['reference_id'] ?? null) : null;
    if (!is_string($referenceId) || trim($referenceId) === '') {
        return null;
    }

    return trim($referenceId);
}

function sendOTP(string $mobile, string $message): array
{
    $config = skalingaConfig();
    $driver = strtolower(trim((string)($config['SMS_DRIVER'] ?? 'unisms')));
    $recipient = normalizePhPhone($mobile);
    if ($message === '' || strlen($message) > 670) {
        throw new InvalidArgumentException('The SMS message must contain 1 to 670 characters.');
    }
    if ($driver === 'log') {
        if (($config['APP_ENV'] ?? '') === 'production') {
            throw new RuntimeException('The SMS log driver is forbidden in production.');
        }
        error_log('[SMS:log] Youth activation SMS delivery is disabled; phone='
            . smsMaskPhone($recipient) . '; OTP was not logged or sent.');
        throw new RuntimeException('SMS log driver cannot deliver activation codes.');
    }
    if ($driver !== 'unisms') {
        throw new RuntimeException('SMS_DRIVER must be unisms or log.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to send OTP messages.');
    }

    $apiKey = trim((string)($config['UNISMS_API_KEY'] ?? ''));
    $senderId = trim((string)($config['UNISMS_SENDER_ID'] ?? ''));
    if ($apiKey === '' || $senderId === '') {
        throw new RuntimeException('UniSMS API secret key and approved sender ID are not configured.');
    }

    $curl = curl_init('https://unismsapi.com/api/sms');
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the UniSMS connection.');
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'content' => $message,
            'sender_id' => $senderId,
            'recipient' => $recipient,
        ], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_USERPWD => $apiKey . ':',
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
    ]);

    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    $responseBody = is_string($response) ? trim($response) : '';
    $safeResponse = smsRedactText($responseBody, [$apiKey, $senderId, $recipient, smsExtractOtp($message)]);
    error_log('[UniSMS] HTTP status=' . $status . '; phone=' . smsMaskPhone($recipient)
        . '; response=' . ($safeResponse !== '' ? $safeResponse : '[empty response]')
        . ($curlError !== '' ? '; cURL error=' . smsRedactText($curlError, [$apiKey]) : ''));

    if (!is_string($response) || $status < 200 || $status >= 300) {
        throw new RuntimeException('We couldn\'t send the code. Please try again.');
    }
    $referenceId = smsUniSmsReferenceId($responseBody);
    if ($referenceId === null) {
        error_log('[UniSMS] Successful HTTP status had an invalid JSON response; phone='
            . smsMaskPhone($recipient));
        throw new RuntimeException('We couldn\'t send the code. Please try again.');
    }

    return ['provider' => 'UniSMS', 'status' => $status, 'reference_id' => $referenceId];
}

function smsMaskPhone(string $phone): string
{
    try {
        $normalized = normalizePhPhone($phone);
        return substr($normalized, 0, 6) . '****' . substr($normalized, -3);
    } catch (InvalidArgumentException) {
        return 'the registered number';
    }
}

function smsExtractOtp(string $message): string
{
    return preg_match('/\b(\d{6})\b/', $message, $matches) ? $matches[1] : '';
}

function smsRedactText(string $text, array $sensitiveValues = []): string
{
    foreach ($sensitiveValues as $value) {
        if (is_string($value) && $value !== '') {
            $text = str_replace($value, '[REDACTED]', $text);
        }
    }
    $text = preg_replace('/\s+/', ' ', $text) ?? '';
    return substr($text, 0, 1500);
}
