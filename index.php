<?php
declare(strict_types=1);

require_once 'config.php';

function normalizeEmail(string $email): string
{
    return strtolower(trim($email));
}

function normalizeProvider(string $email): string
{
    $email = normalizeEmail($email);

    if ($email === '' || !str_contains($email, '@')) {
        return 'invalid';
    }

    [$localPart, $domain] = explode('@', $email, 2);
    $domain = trim($domain);

    if ($domain === '') {
        return 'invalid';
    }

    $domain = preg_replace('/^mail\./', '', $domain);

    if (
        str_contains($domain, 'hotmail.') ||
        str_contains($domain, 'outlook.') ||
        str_contains($domain, 'live.') ||
        str_contains($domain, 'msn.')
    ) {
        return 'hotmail_group';
    }

    if (
        str_contains($domain, 'gmail.') ||
        str_contains($domain, 'googlemail.')
    ) {
        return 'gmail_group';
    }

    if (
        str_contains($domain, 'yahoo.') ||
        str_contains($domain, 'ymail.') ||
        str_contains($domain, 'rocketmail.')
    ) {
        return 'yahoo_group';
    }

    return $domain;
}

function loadUnsentSubscribers(PDO $pdo, int $campaignId): array
{
    $sql = "
        SELECT s.id, s.email
        FROM subscribers s
        LEFT JOIN newsletter_sends ns
            ON ns.subscriber_id = s.id
           AND ns.campaign_id = :campaign_id
        WHERE ns.id IS NULL
          AND s.email IS NOT NULL
          AND s.email <> ''
        ORDER BY s.id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'campaign_id' => $campaignId,
    ]);

    return $stmt->fetchAll();
}

function removeDuplicateSubscribers(array $subscribers): array
{
    $seen = [];
    $unique = [];

    foreach ($subscribers as $subscriber) {
        $email = normalizeEmail((string)($subscriber['email'] ?? ''));

        if ($email === '' || !str_contains($email, '@')) {
            continue;
        }

        if (isset($seen[$email])) {
            continue;
        }

        $seen[$email] = true;

        $unique[] = [
            'id' => (int)$subscriber['id'],
            'email' => $email,
        ];
    }

    return $unique;
}

function buildProviderQueues(array $subscribers): array
{
    $queues = [];

    foreach ($subscribers as $subscriber) {
        $provider = normalizeProvider($subscriber['email']);

        if ($provider === 'invalid') {
            continue;
        }

        if (!isset($queues[$provider])) {
            $queues[$provider] = [];
        }

        $queues[$provider][] = [
            'id' => $subscriber['id'],
            'email' => $subscriber['email'],
            'provider' => $provider,
        ];
    }

    ksort($queues);

    return $queues;
}

function getNextBatch(array &$queues, int $batchSize = 5): array
{
    $batch = [];

    if (empty($queues)) {
        return $batch;
    }

    $providerOrder = array_keys($queues);
    $index = 0;

    while (count($batch) < $batchSize && !empty($providerOrder)) {
        if ($index >= count($providerOrder)) {
            $index = 0;
        }

        $provider = $providerOrder[$index];

        if (!isset($queues[$provider]) || empty($queues[$provider])) {
            unset($providerOrder[$index]);
            $providerOrder = array_values($providerOrder);
            continue;
        }

        $batch[] = array_shift($queues[$provider]);

        if (empty($queues[$provider])) {
            unset($queues[$provider]);
            unset($providerOrder[$index]);
            $providerOrder = array_values($providerOrder);
            continue;
        }

        $index++;
    }

    return $batch;
}

function markBatchAsSent(PDO $pdo, int $campaignId, array $batch): void
{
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
        $stmt->execute([
            'subscriber_id' => $subscriber['id'],
            'campaign_id' => $campaignId,
            'email' => $subscriber['email'],
            'provider_family' => $subscriber['provider'],
        ]);
    }
}

function resetCampaign(PDO $pdo, int $campaignId): void
{
    $sql = "DELETE FROM newsletter_sends WHERE campaign_id = :campaign_id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'campaign_id' => $campaignId,
    ]);
}

$actionMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'reset_demo') {
        resetCampaign($pdo, $campaignId);
        header('Location: index.php?reset=1');
        exit;
    }
}

if (isset($_GET['reset'])) {
    $actionMessage = 'Demo reset successfully.';
}

$subscribers = loadUnsentSubscribers($pdo, $campaignId);
$subscribers = removeDuplicateSubscribers($subscribers);
$queues = buildProviderQueues($subscribers);

$allBatches = [];
$tempQueues = $queues;

while (!empty($tempQueues)) {
    $batch = getNextBatch($tempQueues, 5);

    if (empty($batch)) {
        break;
    }

    $allBatches[] = $batch;
}

$totalUnsent = count($subscribers);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Subscribers Output</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 30px;
            background: #f7f7f7;
            color: #222;
        }

        h1 {
            margin-bottom: 10px;
        }

        .meta {
            margin-bottom: 20px;
            color: #555;
        }

        .message {
            margin-bottom: 20px;
            padding: 12px;
            background: #e8f5e9;
            border: 1px solid #c8e6c9;
        }

        .actions {
            margin-bottom: 20px;
        }

        .actions form {
            display: inline-block;
            margin-right: 10px;
        }

        button {
            padding: 10px 14px;
            cursor: pointer;
        }

        .batch {
            display: none;
            margin-bottom: 20px;
            padding: 15px;
            background: #fff;
            border: 1px solid #ddd;
        }

        .time {
            font-size: 20px;
            font-weight: bold;
            margin-bottom: 10px;
        }

        .subscriber {
            padding: 8px 0;
            border-bottom: 1px solid #eee;
        }

        .subscriber:last-child {
            border-bottom: none;
        }

        .provider {
            color: #666;
            font-size: 14px;
            margin-top: 2px;
        }

        .empty {
            background: #fff;
            border: 1px solid #ddd;
            padding: 15px;
        }
    </style>
</head>
<body>

<h1>SUBSCRIBERS OUTPUT</h1>

<div class="meta">
    Campaign ID: <?php echo (int)$campaignId; ?><br>
    Remaining unsent subscribers: <?php echo $totalUnsent; ?>
</div>

<?php if ($actionMessage !== ''): ?>
    <div class="message">
        <?php echo htmlspecialchars($actionMessage, ENT_QUOTES, 'UTF-8'); ?>
    </div>
<?php endif; ?>

<div class="actions">
    <button type="button" id="startButton">Start</button>

    <form method="post">
        <input type="hidden" name="action" value="reset_demo">
        <button type="submit" onclick="return confirm('Reset this demo?')">Reset Demo</button>
    </form>
</div>

<?php if (empty($allBatches)): ?>
    <div class="empty">
        No unsent subscribers found.
    </div>
<?php else: ?>
    <?php foreach ($allBatches as $batchIndex => $batch): ?>
        <div class="batch" id="batch-<?php echo $batchIndex; ?>" data-batch-index="<?php echo $batchIndex; ?>">
            <div class="time">
                <?php echo date('H:i:s - d/m/Y', time() + ($batchIndex * 5)); ?>
            </div>

            <?php foreach ($batch as $subscriber): ?>
                <div class="subscriber">
                    <div>
                        <?php echo htmlspecialchars($subscriber['email'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <div class="provider">
                        Group: <?php echo htmlspecialchars($subscriber['provider'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <input type="hidden" class="subscriber-id" value="<?php echo (int)$subscriber['id']; ?>">
                    <input type="hidden" class="subscriber-email" value="<?php echo htmlspecialchars($subscriber['email'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" class="subscriber-provider" value="<?php echo htmlspecialchars($subscriber['provider'], ENT_QUOTES, 'UTF-8'); ?>">
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<script>
const startButton = document.getElementById('startButton');
const batches = document.querySelectorAll('.batch');
let currentBatch = 0;
let started = false;

function markBatchAsSent(batchElement) {
    const subscribers = batchElement.querySelectorAll('.subscriber');
    const payload = [];

    subscribers.forEach(function(subscriber) {
        const id = subscriber.querySelector('.subscriber-id').value;
        const email = subscriber.querySelector('.subscriber-email').value;
        const provider = subscriber.querySelector('.subscriber-provider').value;

        payload.push({
            id: id,
            email: email,
            provider: provider
        });
    });

    fetch('mark_batch_sent.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            campaign_id: <?php echo (int)$campaignId; ?>,
            batch: payload
        })
    });
}

function showNextBatch() {
    if (currentBatch >= batches.length) {
        return;
    }

    const batch = batches[currentBatch];
    batch.style.display = 'block';
    markBatchAsSent(batch);
    currentBatch++;

    if (currentBatch < batches.length) {
        setTimeout(showNextBatch, 5000);
    }
}

startButton.addEventListener('click', function() {
    if (started) {
        return;
    }

    started = true;
    startButton.disabled = true;
    showNextBatch();
});
</script>

</body>
</html>