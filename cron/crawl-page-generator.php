<?php

require_once '../config.php';

$conn = getDBConnection();

$query = "
SELECT *
FROM indexing_batches
WHERE status='Pending'
ORDER BY id ASC
LIMIT 5
";

$result = $conn->query($query);

if ($result->num_rows == 0) {
    exit("No pending batches.");
}

while ($batch = $result->fetch_assoc()) {

    $batch_id = (int)$batch['id'];
    $batch_name = $batch['batch_name'];

    echo "Processing Batch ID: {$batch_id}\n";

    // Fetch URLs
    $stmt = $conn->prepare("
        SELECT *
        FROM indexing_queue
        WHERE batch_id=?
    ");

    $stmt->bind_param("i", $batch_id);
    $stmt->execute();

    $urls_result = $stmt->get_result();

    $urls = [];

    while ($row = $urls_result->fetch_assoc()) {
        $urls[] = $row['url'];
    }

    $stmt->close();

    if (empty($urls)) {
        continue;
    }

    // Safe file names
    $safe_batch = preg_replace('/[^a-zA-Z0-9_-]/', '_', $batch_name);

    $time = time();

    /*
    =====================================
    CREATE HTML CRAWL PAGE
    =====================================
    */

    $crawl_filename = "batch_{$batch_id}_{$time}.html";

    $crawl_path = "../storage/crawl-pages/" . $crawl_filename;

    $html = "<!DOCTYPE html>";
    $html .= "<html><head>";
    $html .= "<title>Batch {$batch_id}</title>";
    $html .= "</head><body>";

    $html .= "<h1>Submitted URLs</h1>";

    foreach ($urls as $url) {

        $safe_url = htmlspecialchars($url);

        $html .= "<p>";
        $html .= "<a href='{$safe_url}' target='_blank'>{$safe_url}</a>";
        $html .= "</p>";
    }

    $html .= "</body></html>";

    file_put_contents($crawl_path, $html);

    /*
    =====================================
    CREATE RSS FEED
    =====================================
    */

    $feed_filename = "batch_{$batch_id}_{$time}.xml";

    $feed_path = "../storage/feeds/" . $feed_filename;

    $rss = '<?xml version="1.0" encoding="UTF-8"?>';
    $rss .= '<rss version="2.0">';
    $rss .= '<channel>';

    $rss .= '<title>Batch Feed</title>';
    $rss .= '<description>Indexing Feed</description>';

    foreach ($urls as $url) {

        $safe_url = htmlspecialchars($url);

        $rss .= '<item>';
        $rss .= '<title>' . $safe_url . '</title>';
        $rss .= '<link>' . $safe_url . '</link>';
        $rss .= '</item>';
    }

    $rss .= '</channel>';
    $rss .= '</rss>';

    file_put_contents($feed_path, $rss);

    /*
    =====================================
    CREATE XML SITEMAP
    =====================================
    */

    $sitemap_filename = "batch_{$batch_id}_{$time}.xml";

    $sitemap_path = "../storage/sitemaps/" . $sitemap_filename;

    $xml = '<?xml version="1.0" encoding="UTF-8"?>';

    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

    foreach ($urls as $url) {

        $safe_url = htmlspecialchars($url);

        $xml .= '<url>';
        $xml .= '<loc>' . $safe_url . '</loc>';
        $xml .= '</url>';
    }

    $xml .= '</urlset>';

    file_put_contents($sitemap_path, $xml);

    /*
    =====================================
    UPDATE DATABASE
    =====================================
    */

    $crawl_db = "storage/crawl-pages/" . $crawl_filename;
    $feed_db = "storage/feeds/" . $feed_filename;
    $sitemap_db = "storage/sitemaps/" . $sitemap_filename;

    $stmt = $conn->prepare("
        UPDATE indexing_batches
        SET
        crawl_page_path=?,
        feed_path=?,
        sitemap_path=?,
        status='Processing'
        WHERE id=?
    ");

    $stmt->bind_param(
        "sssi",
        $crawl_db,
        $feed_db,
        $sitemap_db,
        $batch_id
    );

    $stmt->execute();
    $stmt->close();

    /*
    =====================================
    UPDATE URL STATUS
    =====================================
    */

    $stmt = $conn->prepare("
        UPDATE indexing_queue
        SET status='Crawl Page Created'
        WHERE batch_id=?
    ");

    $stmt->bind_param("i", $batch_id);
    $stmt->execute();
    $stmt->close();

    echo "Batch Completed: {$batch_id}\n";
}

echo "Done.";