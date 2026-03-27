<?php
declare(strict_types=1);

require_once 'config.php';

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    http_response_code(400);
    echo 'Invalid request';
    exit;
}

$campaignId = (int)($input['campaign_id'] ?? 0);
$batch = $input['batch'] ?? [];

if ($campaignId <= 0 || !is_array($batch)) {
    http_response_code(400);
    echo 'Invalid data';
    exit;
}

$sql = "
    INSERT IGNORE INTO newsletter_sends (
        subscriber_id,
        campaign_id,
        email,
        provider_family,
        sent_at
    ) VALUES (
        :subscriber_id,
        :campaign_id,
        :email,
        :provider_family,
        NOW()
    )
";

$stmt = $pdo->prepare($sql);

foreach ($batch as $subscriber) {
    $subscriberId = (int)($subscriber['id'] ?? 0);
    $email = (string)($subscriber['email'] ?? '');
    $provider = (string)($subscriber['provider'] ?? '');

    if ($subscriberId <= 0 || $email === '' || $provider === '') {
        continue;
    }

    $stmt->execute([
        'subscriber_id' => $subscriberId,
        'campaign_id' => $campaignId,
        'email' => $email,
        'provider_family' => $provider,
    ]);
}

echo 'OK';