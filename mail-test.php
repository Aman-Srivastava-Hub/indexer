<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

error_reporting(E_ALL);
ini_set('display_errors', 1);

/*
|--------------------------------------------------------------------------
| Database
|--------------------------------------------------------------------------
*/
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'easyai_indexer');

/*
|--------------------------------------------------------------------------
| Razorpay
|--------------------------------------------------------------------------
*/
define('RAZORPAY_KEY_ID', 'rzp_test_your_key_id');
define('RAZORPAY_KEY_SECRET', 'your_secret_key');

/*
|--------------------------------------------------------------------------
| Site URL
|--------------------------------------------------------------------------
| Change this if your local folder name changes.
*/
define('SITE_URL', 'http://localhost/indexer');

/*
|--------------------------------------------------------------------------
| SMTP
|--------------------------------------------------------------------------
| Gmail SMTP
| Port 587 = STARTTLS
| Port 465 = SMTPS
*/
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_SECURE', 'tls');
define('SMTP_USERNAME', 'aman.lifea544@gmail.com');
define('SMTP_PASSWORD', 'bfit uydt iuul pjgn');
define('SMTP_FROM_EMAIL', 'aman.lifea544@gmail.com');
define('SMTP_FROM_NAME', '35DollarSeo Indexer');
define('ADMIN_EMAIL', 'aman.lifea5@outlook.com');

/*
|--------------------------------------------------------------------------
| Serper API
|--------------------------------------------------------------------------
*/
define('SERPER_API_KEY', '1a979d8cf81ef04672f66b2e2a7d7fc94002c2bf');
define('SERPER_ENDPOINT', 'https://google.serper.dev/search');
define('REQUEST_TIMEOUT', 30);

/*
|--------------------------------------------------------------------------
| Database Connection
|--------------------------------------------------------------------------
*/
function getDBConnection() {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);

    if ($conn->connect_error) {
        die('Connection failed: ' . $conn->connect_error);
    }

    $conn->set_charset('utf8mb4');

    return $conn;
}
?>