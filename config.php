<?php
// Database configuration
define('DB_HOST', 'localhost');
define('DB_USER', 'root'); // Replace with your DB username
define('DB_PASS', ''); // Replace with your DB password
define('DB_NAME', 'easyai_indexer');     // Replace with your DB name

// Razorpay
define('RAZORPAY_KEY_ID', 'rzp_test_your_key_id');
define('RAZORPAY_KEY_SECRET', 'your_secret_key');

// Your project base URL
define('SITE_URL', 'http://localhost/indexer');

define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USERNAME', 'aman.lifea544@gmail.com');
define('SMTP_PASSWORD', 'bfit uydt iuul pjgn');
define('SMTP_FROM_EMAIL', 'aman.lifea544@gmail.com');
define('SMTP_FROM_NAME', '35DollarSeo Indexer');
define('ADMIN_EMAIL', 'aman.lifea5@outlook.com');


// Function to get MySQLi connection
function getDBConnection() {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
    return $conn;
}

// Start session on every page that needs it
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
error_reporting(E_ALL);
ini_set('display_errors', 1);

define('SERPER_API_KEY', '1a979d8cf81ef04672f66b2e2a7d7fc94002c2bf');
define('SERPER_ENDPOINT', 'https://google.serper.dev/search');
define('REQUEST_TIMEOUT', 30);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// PHPMailer includes
require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';

function sendPasswordResetOTPEmail($toEmail, $otp) {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USERNAME;
        $mail->Password   = SMTP_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($toEmail);

        $mail->isHTML(true);
        $mail->Subject = 'Password Reset OTP - ' . SMTP_FROM_NAME;
        $mail->Body = '
            <div style="font-family:Arial,sans-serif;font-size:14px;color:#333;line-height:1.6;">
                <h2 style="margin-bottom:10px;">Password Reset Request</h2>
                <p>You requested to reset your password.</p>
                <p>Your OTP is:</p>
                <div style="font-size:30px;font-weight:bold;letter-spacing:6px;color:#0d6efd;margin:15px 0;">' . htmlspecialchars($otp) . '</div>
                <p>This OTP is valid for <strong>5 minutes</strong>.</p>
                <p>If you did not request this, please ignore this email.</p>
                <br>
                <p>Regards,<br>' . htmlspecialchars(SMTP_FROM_NAME) . '</p>
            </div>
        ';

        return $mail->send();
    } catch (Exception $e) {
        return false;
    }
}

?>

