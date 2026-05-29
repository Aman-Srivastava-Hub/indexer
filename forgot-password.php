<?php
require_once 'config.php';
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

error_reporting(E_ALL);
ini_set('display_errors', 1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$message = '';
$message_type = 'success';

if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $message_type = $_SESSION['flash_message_type'] ?? 'success';
    unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
}

$conn = getDBConnection();

function tableExists($conn, $table) {
    $table = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

function sendResetPasswordEmail($to_email, $to_name, $reset_link) {
    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USERNAME;
        $mail->Password = SMTP_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($to_email, $to_name ?: 'User');
        $mail->isHTML(true);
        $mail->Subject = 'Reset Your Password';

        $safe_name = htmlspecialchars($to_name ?: 'User', ENT_QUOTES, 'UTF-8');
        $safe_link = htmlspecialchars($reset_link, ENT_QUOTES, 'UTF-8');

        $mail->Body = "
            <html>
            <body style='font-family: Arial, sans-serif; color: #222;'>
                <h2>Password Reset Request</h2>
                <p>Hello <strong>{$safe_name}</strong>,</p>
                <p>We received a request to reset your password.</p>
                <p>
                    <a href='{$safe_link}' style='display:inline-block;padding:12px 18px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;'>
                        Reset Password
                    </a>
                </p>
                <p>If the button does not work, use this link:</p>
                <p>{$safe_link}</p>
                <p>This link will expire in 1 hour.</p>
            </body>
            </html>
        ";

        $mail->send();
        return ['sent' => true, 'error' => ''];
    } catch (Exception $e) {
        return ['sent' => false, 'error' => $e->getMessage()];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if (!tableExists($conn, 'password_resets')) {
        $_SESSION['flash_message'] = 'password_resets table not found. Please create it first.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: forgot-password.php");
        exit;
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['flash_message'] = 'Please enter a valid email address.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: forgot-password.php");
        exit;
    }

    $stmt = $conn->prepare("SELECT id, name, email FROM users WHERE email = ? LIMIT 1");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    $stmt->close();

    if ($user) {
        $user_id = (int)$user['id'];
        $name = $user['name'] ?? 'User';

        $stmt = $conn->prepare("UPDATE password_resets SET used_at = NOW() WHERE email = ? AND used_at IS NULL");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $stmt->close();

        $raw_token = bin2hex(random_bytes(32));
        $token_hash = hash('sha256', $raw_token);
        $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));

        $stmt = $conn->prepare("
            INSERT INTO password_resets (user_id, email, token, expires_at, used_at, created_at)
            VALUES (?, ?, ?, ?, NULL, NOW())
        ");
        $stmt->bind_param("isss", $user_id, $email, $token_hash, $expires_at);
        $stmt->execute();
        $stmt->close();

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'];
        $base_dir = rtrim(dirname($_SERVER['PHP_SELF']), '/\\');
        $reset_link = $scheme . '://' . $host . $base_dir . '/reset-password.php?token=' . urlencode($raw_token) . '&email=' . urlencode($email);

        $mail_result = sendResetPasswordEmail($email, $name, $reset_link);

        if (!$mail_result['sent']) {
            $_SESSION['flash_message'] = 'Reset token created, but mail failed: ' . $mail_result['error'];
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: forgot-password.php");
            exit;
        }
    }

    $_SESSION['flash_message'] = 'If this email exists in our system, a reset link has been sent.';
    $_SESSION['flash_message_type'] = 'success';
    header("Location: forgot-password.php");
    exit;
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="utf-8" />
    <title>Forgot Password</title>
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <link href="assets/css/bootstrap.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/icons.min.css" rel="stylesheet" type="text/css" />
    <style>
        body {
            min-height: 100vh;
            background: linear-gradient(135deg, #eff6ff 0%, #f8fafc 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .auth-card {
            width: 100%;
            max-width: 460px;
            border: 0;
            border-radius: 22px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.10);
            overflow: hidden;
        }
        .auth-top {
            background: linear-gradient(135deg, #111827 0%, #1d4ed8 100%);
            color: #fff;
            padding: 28px;
        }
        .auth-body {
            padding: 28px;
            background: #fff;
        }
    </style>
</head>
<body>
    <div class="card auth-card">
        <div class="auth-top">
            <h3 class="mb-2">Forgot Password</h3>
            <p class="mb-0 text-white-50">Enter your email and we’ll send you a reset link.</p>
        </div>
        <div class="auth-body">
            <?php if ($message): ?>
                <div class="alert alert-<?php echo htmlspecialchars($message_type); ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="forgot-password.php">
                <div class="mb-3">
                    <label class="form-label">Email Address</label>
                    <input type="email" name="email" class="form-control" required placeholder="Enter your email">
                </div>

                <button type="submit" class="btn btn-primary w-100">
                    Send Reset Link
                </button>
            </form>

            <div class="text-center mt-3">
                <a href="login.php" class="text-decoration-none">Back to Login</a>
            </div>
        </div>
    </div>
</body>
</html>