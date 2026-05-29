<?php
header('Content-Type: application/json');

require_once 'config.php';

function normalizeUrl($url)
{
    $url = trim($url);

    if ($url === '') {
        return '';
    }

    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }

    return $url;
}

function cleanComparableUrl($url)
{
    $url = trim(strtolower($url));
    $url = urldecode($url);
    $url = preg_replace('/#.*$/', '', $url);
    $url = rtrim($url, '/');

    return $url;
}

function extractHost($url)
{
    $host = parse_url($url, PHP_URL_HOST);

    return $host ? strtolower($host) : '';
}

function isUrlMatched($targetUrl, $resultUrl)
{
    $target = cleanComparableUrl($targetUrl);
    $result = cleanComparableUrl($resultUrl);

    if ($target === $result) {
        return true;
    }

    $targetParts = parse_url($targetUrl);
    $resultParts = parse_url($resultUrl);

    if (!$targetParts || !$resultParts) {
        return false;
    }

    $targetHost = isset($targetParts['host'])
        ? strtolower($targetParts['host'])
        : '';

    $resultHost = isset($resultParts['host'])
        ? strtolower($resultParts['host'])
        : '';

    $targetPath = isset($targetParts['path'])
        ? rtrim(strtolower($targetParts['path']), '/')
        : '';

    $resultPath = isset($resultParts['path'])
        ? rtrim(strtolower($resultParts['path']), '/')
        : '';

    return (
        $targetHost === $resultHost &&
        $targetPath === $resultPath
    );
}

function serperRequest($query)
{
    $payload = json_encode([
        'q'   => $query,
        'gl'  => 'in',
        'hl'  => 'en',
        'num' => 10
    ]);

    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL            => SERPER_ENDPOINT,
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => REQUEST_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'X-API-KEY: ' . SERPER_API_KEY,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    $response = curl_exec($ch);

    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    $curlError = curl_error($ch);

    curl_close($ch);

    if ($curlError) {

        return [
            'success' => false,
            'error'   => 'cURL Error: ' . $curlError
        ];
    }

    if ($httpCode !== 200) {

        return [
            'success' => false,
            'error'   => 'HTTP Error: ' . $httpCode,
            'raw'     => $response
        ];
    }

    $data = json_decode($response, true);

    if (!is_array($data)) {

        return [
            'success' => false,
            'error'   => 'Invalid JSON response from Serper'
        ];
    }

    if (!empty($data['message'])) {

        return [
            'success' => false,
            'error'   => 'Serper Error: ' . $data['message']
        ];
    }

    return [
        'success' => true,
        'data'    => $data
    ];
}

function findUrlInOrganic($targetUrl, $organicResults)
{
    if (!is_array($organicResults) || empty($organicResults)) {
        return false;
    }

    foreach ($organicResults as $result) {

        $resultLink = isset($result['link'])
            ? $result['link']
            : '';

        if (
            $resultLink !== '' &&
            isUrlMatched($targetUrl, $resultLink)
        ) {
            return true;
        }
    }

    return false;
}

/* =========================================
GET INDEXED PAGE COUNT
========================================= */

function getIndexedPagesCount($host)
{
    $query = 'site:' . $host;

    $response = serperRequest($query);

    if (
        !$response['success'] ||
        empty($response['data'])
    ) {
        return 0;
    }

    $data = $response['data'];

    if (
        isset($data['searchInformation']['totalResults'])
    ) {

        return (int)$data['searchInformation']['totalResults'];
    }

    return 0;
}

function checkIndexStatus($url)
{
    $url = normalizeUrl($url);

    if (
        $url === '' ||
        !filter_var($url, FILTER_VALIDATE_URL)
    ) {

        return [
            'url'            => $url,
            'status'         => 'Error',
            'message'        => 'Invalid URL',
            'indexed_count'  => 0
        ];
    }

    $host = extractHost($url);

    $indexedCount = getIndexedPagesCount($host);

    /* =========================================
    EXACT URL CHECK
    ========================================= */

    $exactQuery = '"' . $url . '"';

    $exactResponse = serperRequest($exactQuery);

    if (!$exactResponse['success']) {

        return [
            'url'           => $url,
            'status'        => 'Error',
            'message'       => $exactResponse['error'],
            'indexed_count' => $indexedCount
        ];
    }

    $exactOrganic = isset($exactResponse['data']['organic'])
        ? $exactResponse['data']['organic']
        : [];

    if (findUrlInOrganic($url, $exactOrganic)) {

        return [
            'url'           => $url,
            'status'        => 'Indexed',
            'message'       => 'Found in exact URL search',
            'indexed_count' => $indexedCount
        ];
    }

    /* =========================================
    FALLBACK SEARCH
    ========================================= */

    if ($host !== '') {

        $fallbackQuery =
            'site:' . $host . ' "' . $url . '"';

        $fallbackResponse =
            serperRequest($fallbackQuery);

        if ($fallbackResponse['success']) {

            $fallbackOrganic =
                isset($fallbackResponse['data']['organic'])
                ? $fallbackResponse['data']['organic']
                : [];

            if (
                findUrlInOrganic(
                    $url,
                    $fallbackOrganic
                )
            ) {

                return [
                    'url'           => $url,
                    'status'        => 'Indexed',
                    'message'       => 'Found in site search',
                    'indexed_count' => $indexedCount
                ];
            }
        }
    }

    return [
        'url'           => $url,
        'status'        => 'Not Indexed',
        'message'       => 'URL not found in Google results',
        'indexed_count' => $indexedCount
    ];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    echo json_encode([
        'success' => false,
        'message' => 'Only POST method allowed'
    ]);

    exit;
}

$url = isset($_POST['url'])
    ? trim($_POST['url'])
    : '';

if ($url === '') {

    echo json_encode([
        'success' => false,
        'message' => 'No URL provided'
    ]);

    exit;
}

$result = checkIndexStatus($url);

echo json_encode([
    'success' => true,
    'result'  => $result
], JSON_PRETTY_PRINT);

exit;
?>