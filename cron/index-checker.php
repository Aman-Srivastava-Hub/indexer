<?php

require_once '../config.php';

$conn = getDBConnection();

function getSetting($conn, $key) {
    $stmt = $conn->prepare("SELECT setting_value FROM indexing_settings WHERE setting_key = ? LIMIT 1");
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $stmt->bind_result($value);
    $stmt->fetch();
    $stmt->close();

    return $value;
}

function checkIndexedWithSerper($apiKey, $url) {
    $query = 'site:' . $url;

    $payload = json_encode([
        'q' => $query,
        'num' => 10
    ]);

    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://google.serper.dev/search',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'X-API-KEY: ' . $apiKey,
            'Content-Type: application/json'
        ],
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);

    curl_close($ch);

    if ($response === false || $http_code < 200 || $http_code >= 300) {
        return [
            'status' => 'Error',
            'raw' => $curl_error ?: $response,
            'http_code' => $http_code
        ];
    }

    $data = json_decode($response, true);

    if (!is_array($data)) {
        return [
            'status' => 'Error',
            'raw' => $response,
            'http_code' => $http_code
        ];
    }

    $organic = $data['organic'] ?? [];

    foreach ($organic as $result) {
        $resultLink = $result['link'] ?? '';

        if (rtrim($resultLink, '/') === rtrim($url, '/')) {
            return [
                'status' => 'Indexed',
                'raw' => $response,
                'http_code' => $http_code
            ];
        }
    }

    return [
        'status' => 'Not Indexed',
        'raw' => $response,
        'http_code' => $http_code
    ];
}

$serper_api_key = getSetting($conn, 'serper_api_key');

if (empty($serper_api_key) || $serper_api_key === 'YOUR_SERPER_API_KEY') {
    exit("Serper API key missing in indexing_settings.");
}

$query = "
    SELECT id, batch_id, user_id, url, attempts
    FROM indexing_queue
    WHERE status IN ('Pinged', 'Retry')
    AND (
        last_checked_at IS NULL
        OR last_checked_at <= DATE_SUB(NOW(), INTERVAL 24 HOUR)
    )
    ORDER BY id ASC
    LIMIT 50
";

$result = $conn->query($query);

if (!$result || $result->num_rows === 0) {
    exit("No URLs pending for index check.");
}

while ($row = $result->fetch_assoc()) {
    $queue_id = (int)$row['id'];
    $batch_id = (int)$row['batch_id'];
    $url = $row['url'];
    $attempts = (int)$row['attempts'];

    echo "Checking: {$url}\n";

    $check = checkIndexedWithSerper($serper_api_key, $url);

    $status = $check['status'];
    $raw_response = substr($check['raw'] ?? '', 0, 5000);

    if ($status === 'Indexed') {
        $new_status = 'Indexed';
        $index_status = 'Indexed';
        $next_retry_at = null;
        $error_message = null;
    } elseif ($status === 'Not Indexed') {
        $index_status = 'Not Indexed';

        if ($attempts < 3) {
            $new_status = 'Retry';
            $next_retry_at = date('Y-m-d H:i:s', strtotime('+24 hours'));
            $error_message = 'URL not indexed. Retry scheduled.';
        } else {
            $new_status = 'Not Indexed';
            $next_retry_at = null;
            $error_message = 'Final check completed. URL not indexed.';
        }
    } else {
        $new_status = 'Retry';
        $index_status = 'Unknown';
        $next_retry_at = date('Y-m-d H:i:s', strtotime('+12 hours'));
        $error_message = 'Index check API error.';
    }

    $stmt = $conn->prepare("
        INSERT INTO indexing_check_logs
        (queue_id, batch_id, checked_url, provider, result, raw_response, created_at)
        VALUES (?, ?, ?, 'Serper', ?, ?, NOW())
    ");

    $log_result = ($status === 'Error') ? 'Error' : $status;

    $stmt->bind_param(
        "iisss",
        $queue_id,
        $batch_id,
        $url,
        $log_result,
        $raw_response
    );

    $stmt->execute();
    $stmt->close();

    $attempts++;

    $stmt = $conn->prepare("
        UPDATE indexing_queue
        SET
            status = ?,
            index_status = ?,
            attempts = ?,
            last_checked_at = NOW(),
            next_retry_at = ?,
            error_message = ?
        WHERE id = ?
    ");

    $stmt->bind_param(
        "ssissi",
        $new_status,
        $index_status,
        $attempts,
        $next_retry_at,
        $error_message,
        $queue_id
    );

    $stmt->execute();
    $stmt->close();

    echo "Result: {$new_status}\n";

    sleep(rand(2, 5));
}

/*
Update batch status if all URLs final
*/
$batch_update_query = "
    SELECT DISTINCT batch_id
    FROM indexing_queue
    WHERE status IN ('Indexed', 'Not Indexed', 'Failed')
";

$batch_result = $conn->query($batch_update_query);

while ($batch = $batch_result->fetch_assoc()) {
    $batch_id = (int)$batch['batch_id'];

    $stmt = $conn->prepare("
        SELECT COUNT(*)
        FROM indexing_queue
        WHERE batch_id = ?
        AND status NOT IN ('Indexed', 'Not Indexed', 'Failed')
    ");
    $stmt->bind_param("i", $batch_id);
    $stmt->execute();
    $stmt->bind_result($remaining);
    $stmt->fetch();
    $stmt->close();

    if ((int)$remaining === 0) {
        $stmt = $conn->prepare("
            UPDATE indexing_batches
            SET status = 'Completed'
            WHERE id = ?
        ");
        $stmt->bind_param("i", $batch_id);
        $stmt->execute();
        $stmt->close();
    }
}

$conn->close();

echo "Index check completed.";