<?php

require_once '../config.php';

$conn = getDBConnection();

function pingUrl($url) {

    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);

    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return [
        'status' => $http_code,
        'response' => $response
    ];
}

$query = "
SELECT *
FROM indexing_batches
WHERE status='Processing'
ORDER BY id ASC
LIMIT 5
";

$result = $conn->query($query);

if ($result->num_rows == 0) {
    exit("No processing batches.");
}

while ($batch = $result->fetch_assoc()) {

    $batch_id = (int)$batch['id'];

    echo "Pinging Batch ID: {$batch_id}\n";

    $crawl_page = $batch['crawl_page_path'];
    $feed_path = $batch['feed_path'];
    $sitemap_path = $batch['sitemap_path'];

    /*
    ====================================
    YOUR DOMAIN URL
    ====================================
    */

    $base_url = "http://localhost:8080/indexer/";

    $crawl_url = $base_url . $crawl_page;
    $feed_url = $base_url . $feed_path;
    $sitemap_url = $base_url . $sitemap_path;

    /*
    ====================================
    RSS / Sitemap Pings
    ====================================
    */

    $ping_urls = [

        // Bing sitemap ping
        "https://www.bing.com/ping?sitemap=" . urlencode($sitemap_url),

        // RSS Feed ping
        "https://rpc.pingomatic.com/",

        // Sitemap ping
        "https://www.google.com/ping?sitemap=" . urlencode($sitemap_url),

        // Direct crawl page hit
        $crawl_url,

        // Feed hit
        $feed_url,

        // Sitemap hit
        $sitemap_url
    ];

    foreach ($ping_urls as $ping) {

        $response = pingUrl($ping);

        $status = $response['status'];
        $body = substr($response['response'], 0, 1000);

        echo "Pinged: {$ping}\n";

        // Save logs
        $stmt = $conn->prepare("
            INSERT INTO indexing_ping_logs
            (queue_id, batch_id, ping_type, ping_url, response_status, response_body)
            VALUES (0, ?, 'PING', ?, ?, ?)
        ");

        $stmt->bind_param(
            "isss",
            $batch_id,
            $ping,
            $status,
            $body
        );

        $stmt->execute();
        $stmt->close();

        sleep(rand(2, 5));
    }

    /*
    ====================================
    INDEXNOW SUBMISSION
    ====================================
    */

    $stmt = $conn->prepare("
        SELECT url
        FROM indexing_queue
        WHERE batch_id=?
        LIMIT 100
    ");

    $stmt->bind_param("i", $batch_id);
    $stmt->execute();

    $urls_result = $stmt->get_result();

    $urls = [];

    while ($row = $urls_result->fetch_assoc()) {
        $urls[] = $row['url'];
    }

    $stmt->close();

    if (!empty($urls)) {

        $indexnow_key = "YOUR_INDEXNOW_API_KEY";

        $payload = [
            "host" => parse_url($base_url, PHP_URL_HOST),
            "key" => $indexnow_key,
            "urlList" => $urls
        ];

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, "https://api.indexnow.org/indexnow");

        curl_setopt($ch, CURLOPT_POST, true);

        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));

        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json'
        ]);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $response = curl_exec($ch);

        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        echo "IndexNow Submitted\n";

        $stmt = $conn->prepare("
            INSERT INTO indexing_ping_logs
            (queue_id, batch_id, ping_type, ping_url, response_status, response_body)
            VALUES (0, ?, 'INDEXNOW', 'https://api.indexnow.org/indexnow', ?, ?)
        ");

        $stmt->bind_param(
            "iss",
            $batch_id,
            $status,
            $response
        );

        $stmt->execute();
        $stmt->close();
    }

    /*
    ====================================
    UPDATE URL STATUS
    ====================================
    */

    $stmt = $conn->prepare("
        UPDATE indexing_queue
        SET
        status='Pinged',
        last_pinged_at=NOW()
        WHERE batch_id=?
    ");

    $stmt->bind_param("i", $batch_id);
    $stmt->execute();
    $stmt->close();

    echo "Batch Ping Completed\n";
}

echo "Done.";