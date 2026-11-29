<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

class LivenessProviderConfigurationException extends RuntimeException
{
}

class LivenessProviderException extends RuntimeException
{
}

final class AwsRekognitionLivenessProvider
{
    private array $config;

    public function __construct()
    {
        $this->config = skalingaConfig();
    }

    public function clientConfiguration(): array
    {
        $region = $this->requiredConfig('AWS_REKOGNITION_REGION');
        $identityPoolId = $this->requiredConfig('AWS_COGNITO_IDENTITY_POOL_ID');

        if (preg_match('/^[a-z]{2}(?:-[a-z0-9]+)+-\d$/', $region) !== 1) {
            throw new LivenessProviderConfigurationException('AWS_REKOGNITION_REGION is invalid.');
        }
        if (preg_match('/^[a-z]{2}(?:-[a-z0-9]+)+-\d:[0-9a-f-]{36}$/i', $identityPoolId) !== 1) {
            throw new LivenessProviderConfigurationException(
                'AWS Cognito identity pool configuration is invalid.'
            );
        }

        return [
            'region' => $region,
            'identity_pool_id' => $identityPoolId,
        ];
    }

    public function createSession(): string
    {
        $this->clientConfiguration();
        $response = $this->request('CreateFaceLivenessSession', [
            'Settings' => ['AuditImagesLimit' => 0],
        ]);
        $sessionId = $response['SessionId'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            throw new LivenessProviderException('AWS Rekognition returned an invalid liveness session.');
        }

        return $sessionId;
    }

    public function verifyAndGetImage(string $sessionId): array
    {
        $response = $this->request('GetFaceLivenessSessionResults', ['SessionId' => $sessionId]);
        if (!is_string($response['SessionId'] ?? null)
            || !hash_equals($sessionId, $response['SessionId'])) {
            throw new LivenessProviderException('AWS Rekognition returned results for a different liveness session.');
        }
        $status = strtoupper((string)($response['Status'] ?? ''));
        $confidence = isset($response['Confidence']) ? (float)$response['Confidence'] : 0.0;
        $thresholdValue = $this->config['AWS_FACE_LIVENESS_MIN_CONFIDENCE'] ?? '';
        if (is_string($thresholdValue) && trim($thresholdValue) === '') {
            $thresholdValue = 70;
        }
        if (!is_numeric($thresholdValue)) {
            throw new LivenessProviderConfigurationException(
                'AWS_FACE_LIVENESS_MIN_CONFIDENCE must be a number between 0 and 100.'
            );
        }
        $threshold = (float)$thresholdValue;
        if (!is_finite($threshold) || $threshold < 0 || $threshold > 100) {
            throw new LivenessProviderConfigurationException(
                'AWS_FACE_LIVENESS_MIN_CONFIDENCE must be between 0 and 100.'
            );
        }

        if ($status !== 'SUCCEEDED' || $confidence < $threshold) {
            return [
                'passed' => false,
                'message' => $status === 'SUCCEEDED'
                    ? 'We could not confidently verify the live capture. Center your face, hold the camera steady at eye level, and follow the on-screen prompts before trying again.'
                    : 'Liveness check did not complete successfully. Please try again.',
                'image_bytes' => null,
            ];
        }

        $encodedImage = $response['ReferenceImage']['Bytes'] ?? null;
        if (!is_string($encodedImage) || $encodedImage === '') {
            throw new LivenessProviderException('AWS Rekognition did not return a verified reference image.');
        }
        $imageBytes = base64_decode($encodedImage, true);
        if (!is_string($imageBytes) || $imageBytes === '') {
            throw new LivenessProviderException('AWS Rekognition returned an invalid reference image.');
        }

        return [
            'passed' => true,
            'message' => 'Liveness verified.',
            'image_bytes' => $imageBytes,
        ];
    }

    private function request(string $operation, array $payload): array
    {
        $region = $this->requiredConfig('AWS_REKOGNITION_REGION');
        $accessKey = $this->requiredConfig('AWS_ACCESS_KEY_ID');
        $secretKey = $this->requiredConfig('AWS_SECRET_ACCESS_KEY');
        if (preg_match('/^[a-z]{2}(?:-[a-z0-9]+)+-\d$/', $region) !== 1) {
            throw new LivenessProviderConfigurationException('AWS_REKOGNITION_REGION is invalid.');
        }

        $host = 'rekognition.' . $region . '.amazonaws.com';
        $endpoint = 'https://' . $host . '/';
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $payloadHash = hash('sha256', $body);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');
        $headers = [
            'content-type' => 'application/x-amz-json-1.1',
            'host' => $host,
            'x-amz-date' => $amzDate,
            'x-amz-target' => 'RekognitionService.' . $operation,
        ];
        $sessionToken = trim((string)($this->config['AWS_SESSION_TOKEN'] ?? ''));
        if ($sessionToken !== '') {
            $headers['x-amz-security-token'] = $sessionToken;
        }
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim($value) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = "POST\n/\n\n" . $canonicalHeaders . "\n"
            . $signedHeaders . "\n" . $payloadHash;
        $scope = $date . '/' . $region . '/rekognition/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n"
            . hash('sha256', $canonicalRequest);
        $dateKey = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 'rekognition', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $requestHeaders = [];
        foreach ($headers as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }

        $curl = curl_init($endpoint);
        if ($curl === false) {
            throw new LivenessProviderException('Unable to initialize the AWS Rekognition request.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $responseBody = curl_exec($curl);
        $error = curl_error($curl);
        $statusCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($responseBody === false || $error !== '') {
            throw new LivenessProviderException('AWS Rekognition could not be reached.');
        }
        $response = json_decode($responseBody, true);
        if (!is_array($response)) {
            throw new LivenessProviderException('AWS Rekognition returned an invalid response.');
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            $message = is_string($response['Message'] ?? null)
                ? trim($response['Message'])
                : 'AWS Rekognition rejected the liveness request.';
            throw new LivenessProviderException($message . ' (HTTP ' . $statusCode . ').');
        }

        return $response;
    }

    private function requiredConfig(string $name): string
    {
        $value = trim((string)($this->config[$name] ?? ''));
        if ($value === '') {
            throw new LivenessProviderConfigurationException(
                'AWS Rekognition Face Liveness is not configured. Set ' . $name . ' in the server environment.'
            );
        }

        return $value;
    }
}
