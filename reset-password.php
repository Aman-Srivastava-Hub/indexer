<?php
session_start();
require_once 'config.php';

$conn = getDBConnection();
$message = '';
$messageType = 'danger';
$step = 'email';

if (isset($_SESSION['reset_step'])) {
    $step = $_SESSION['reset_step'];
}

if (isset($_GET['fresh']) && $_GET['fresh'] == '1') {
    unset($_SESSION['reset_step'], $_SESSION['reset_email'], $_SESSION['reset_user_id'], $_SESSION['otp_verified']);
    $step = 'email';
}

function setMessage($msg, $type = 'danger') {
    global $message, $messageType;
    $message = $msg;
    $messageType = $type;
}

function generateOTP() {
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

// STEP 1: SEND OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_otp'])) {
    $email = trim($_POST['email'] ?? '');

    if (empty($email)) {
        setMessage('Email is required.');
        $step = 'email';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        setMessage('Please enter a valid email address.');
        $step = 'email';
    } else {
        $stmt = $conn->prepare("SELECT id, email FROM users WHERE email = ? LIMIT 1");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result && $result->num_rows === 1) {
            $user = $result->fetch_assoc();
            $userId = (int)$user['id'];

            $otp = generateOTP();
            $expiresAt = date('Y-m-d H:i:s', strtotime('+5 minutes'));

            $invalidate = $conn->prepare("UPDATE password_reset_otps SET is_used = 1 WHERE email = ? AND is_used = 0");
            $invalidate->bind_param("s", $email);
            $invalidate->execute();
            $invalidate->close();

            $insert = $conn->prepare("INSERT INTO password_reset_otps (user_id, email, otp, expires_at, is_used) VALUES (?, ?, ?, ?, 0)");
            $insert->bind_param("isss", $userId, $email, $otp, $expiresAt);

            if ($insert->execute()) {
                if (sendPasswordResetOTPEmail($email, $otp)) {
                    $_SESSION['reset_step'] = 'otp';
                    $_SESSION['reset_email'] = $email;
                    $_SESSION['reset_user_id'] = $userId;
                    $_SESSION['otp_verified'] = false;

                    $step = 'otp';
                    setMessage('OTP sent successfully to your email.', 'success');
                } else {
                    setMessage('OTP generated but email could not be sent.');
                    $step = 'email';
                }
            } else {
                setMessage('Failed to generate OTP. Please try again.');
                $step = 'email';
            }

            $insert->close();
        } else {
            setMessage('Email address not found.');
            $step = 'email';
        }

        $stmt->close();
    }
}

// STEP 2: RESEND OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resend_otp'])) {
    if (!isset($_SESSION['reset_email'], $_SESSION['reset_user_id'])) {
        setMessage('Session expired. Please start again.');
        $step = 'email';
    } else {
        $email = $_SESSION['reset_email'];
        $userId = (int)$_SESSION['reset_user_id'];

        $otp = generateOTP();
        $expiresAt = date('Y-m-d H:i:s', strtotime('+5 minutes'));

        $invalidate = $conn->prepare("UPDATE password_reset_otps SET is_used = 1 WHERE email = ? AND is_used = 0");
        $invalidate->bind_param("s", $email);
        $invalidate->execute();
        $invalidate->close();

        $insert = $conn->prepare("INSERT INTO password_reset_otps (user_id, email, otp, expires_at, is_used) VALUES (?, ?, ?, ?, 0)");
        $insert->bind_param("isss", $userId, $email, $otp, $expiresAt);

        if ($insert->execute()) {
            if (sendPasswordResetOTPEmail($email, $otp)) {
                $_SESSION['reset_step'] = 'otp';
                $_SESSION['otp_verified'] = false;
                $step = 'otp';
                setMessage('New OTP sent successfully.', 'success');
            } else {
                setMessage('Could not send new OTP.');
                $step = 'otp';
            }
        } else {
            setMessage('Could not generate new OTP.');
            $step = 'otp';
        }

        $insert->close();
    }
}

// STEP 3: VERIFY OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_otp'])) {
    $enteredOtp = trim($_POST['otp'] ?? '');

    if (!isset($_SESSION['reset_email'], $_SESSION['reset_user_id'])) {
        setMessage('Session expired. Please start again.');
        $step = 'email';
    } elseif (empty($enteredOtp)) {
        setMessage('Please enter OTP.');
        $step = 'otp';
    } else {
        $email = $_SESSION['reset_email'];

        $stmt = $conn->prepare("
            SELECT id, otp, expires_at
            FROM password_reset_otps
            WHERE email = ? AND otp = ? AND is_used = 0
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->bind_param("ss", $email, $enteredOtp);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result && $result->num_rows === 1) {
            $otpRow = $result->fetch_assoc();

            if (strtotime($otpRow['expires_at']) < time()) {
                setMessage('OTP has expired. Please resend OTP.');
                $step = 'otp';
            } else {
                $otpId = (int)$otpRow['id'];

                $markUsed = $conn->prepare("UPDATE password_reset_otps SET is_used = 1 WHERE id = ?");
                $markUsed->bind_param("i", $otpId);
                $markUsed->execute();
                $markUsed->close();

                $_SESSION['reset_step'] = 'password';
                $_SESSION['otp_verified'] = true;
                $step = 'password';

                setMessage('OTP verified successfully. Now set your new password.', 'success');
            }
        } else {
            setMessage('Invalid OTP.');
            $step = 'otp';
        }

        $stmt->close();
    }
}

// STEP 4: SET PASSWORD
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_password'])) {
    $newPassword = trim($_POST['new_password'] ?? '');
    $confirmPassword = trim($_POST['confirm_password'] ?? '');

    if (
        !isset($_SESSION['reset_email'], $_SESSION['reset_user_id'], $_SESSION['otp_verified']) ||
        $_SESSION['otp_verified'] !== true
    ) {
        setMessage('Unauthorized request. Please verify OTP first.');
        $step = 'email';
    } elseif (empty($newPassword) || empty($confirmPassword)) {
        setMessage('All fields are required.');
        $step = 'password';
    } elseif (strlen($newPassword) < 6) {
        setMessage('Password must be at least 6 characters long.');
        $step = 'password';
    } elseif ($newPassword !== $confirmPassword) {
        setMessage('Passwords do not match.');
        $step = 'password';
    } else {
        $userId = (int)$_SESSION['reset_user_id'];
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
        $stmt->bind_param("si", $hashedPassword, $userId);

        if ($stmt->execute()) {
            unset($_SESSION['reset_step'], $_SESSION['reset_email'], $_SESSION['reset_user_id'], $_SESSION['otp_verified']);
            $step = 'success';
            setMessage('Password reset successfully. You can now log in.', 'success');
        } else {
            setMessage('Failed to update password.');
            $step = 'password';
        }

        $stmt->close();
    }
}

$emailForDisplay = $_SESSION['reset_email'] ?? '';
$otpExpiryTime = '';

if ($step === 'otp' && !empty($emailForDisplay)) {
    $stmt = $conn->prepare("
        SELECT expires_at
        FROM password_reset_otps
        WHERE email = ? AND is_used = 0
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->bind_param("s", $emailForDisplay);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $otpExpiryTime = $row['expires_at'];
    }

    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">

<head>
    <meta charset="utf-8" />
    <title>Reset Password | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/icons.min.css" rel="stylesheet">
    <link href="assets/css/app.min.css" rel="stylesheet">
</head>

<body style="background: url('assets/images/loginbg2.jpg'); background-size: cover; background-position: center; background-repeat: no-repeat;">
<div class="container-xxl">
    <div class="row vh-100 d-flex justify-content-center">
        <div class="col-12 align-self-center">
            <div class="row">
                <div class="col-lg-4 mx-auto">
                    <div class="card">
                        
                        <div class="card-body p-0 bg-black auth-header-box rounded-top">
                            <div class="text-center p-3">
                                <img src="assets/images/indexerlogo.png" height="50" class="auth-logo" alt="Logo">

                                <?php if ($step === 'email'): ?>
                                    <h4 class="mt-3 mb-1 fw-semibold text-white fs-18">Reset Password</h4>
                                    <p class="text-muted fw-medium mb-0">Enter your email to receive OTP.</p>

                                <?php elseif ($step === 'otp'): ?>
                                    <h4 class="mt-3 mb-1 fw-semibold text-white fs-18">Verify OTP</h4>
                                    <p class="text-muted fw-medium mb-0">Enter the OTP sent to your email.</p>

                                <?php elseif ($step === 'password'): ?>
                                    <h4 class="mt-3 mb-1 fw-semibold text-white fs-18">Set New Password</h4>
                                    <p class="text-muted fw-medium mb-0">OTP verified. Create a new password.</p>

                                <?php else: ?>
                                    <h4 class="mt-3 mb-1 fw-semibold text-white fs-18">Password Updated</h4>
                                    <p class="text-muted fw-medium mb-0">Your password has been changed successfully.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="card-body pt-0">

                            <?php if ($message): ?>
                                <div class="alert alert-<?php echo $messageType; ?>" style="margin-top:var(--bs-alert-margin-bottom);">
                                    <?php echo htmlspecialchars($message); ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($step === 'email'): ?>
                                <form class="my-4" method="POST">
                                    <div class="form-group mb-3">
                                        <label class="form-label">Email</label>
                                        <input type="text" class="form-control" name="email" placeholder="Enter your email" required>
                                    </div>

                                    <div class="d-grid mt-3">
                                        <button class="btn btn-primary" type="submit" name="send_otp">
                                            Send OTP
                                        </button>
                                    </div>
                                </form>

                            <?php elseif ($step === 'otp'): ?>
                                <form class="my-4" method="POST">
                                    <div class="form-group mb-3">
                                        <label class="form-label">Email</label>
                                        <input type="text" class="form-control" value="<?php echo htmlspecialchars($emailForDisplay); ?>" readonly>
                                    </div>

                                    <div class="form-group mb-3">
                                        <label class="form-label">OTP</label>
                                        <input type="text" class="form-control" name="otp" maxlength="6" placeholder="Enter OTP" required>
                                    </div>

                                    <div class="mb-3">
                                        <small class="text-muted">OTP expires in: <span id="countdown">05:00</span></small>
                                    </div>

                                    <div class="d-grid mt-3">
                                        <button class="btn btn-primary" type="submit" name="verify_otp">
                                            Verify OTP
                                        </button>
                                    </div>
                                </form>

                                <form method="POST">
                                    <div class="d-grid">
                                        <button class="btn btn-outline-primary" type="submit" name="resend_otp">
                                            Resend OTP
                                        </button>
                                    </div>
                                </form>

                            <?php elseif ($step === 'password'): ?>
                                <form class="my-4" method="POST">
                                    <div class="form-group mb-3">
                                        <label class="form-label">New Password</label>
                                        <input type="password" class="form-control" name="new_password" placeholder="Enter new password" required>
                                    </div>

                                    <div class="form-group mb-3">
                                        <label class="form-label">Confirm Password</label>
                                        <input type="password" class="form-control" name="confirm_password" placeholder="Confirm new password" required>
                                    </div>

                                    <div class="d-grid mt-3">
                                        <button class="btn btn-primary" type="submit" name="set_password">
                                            Update Password
                                        </button>
                                    </div>
                                </form>

                            <?php else: ?>
                                <div class="my-4">
                                    <div class="d-grid">
                                        <a href="login.php" class="btn btn-primary">Back to Login</a>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="text-center">
                                <p class="text-muted">
                                    Remember your password?
                                    <a href="Login.php" class="text-primary">Log In</a>
                                </p>
                            </div>

                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($step === 'otp' && !empty($otpExpiryTime)): ?>
<script>
(function () {
    const expiryTime = new Date("<?php echo date('c', strtotime($otpExpiryTime)); ?>").getTime();
    const countdownEl = document.getElementById('countdown');

    function updateCountdown() {
        const now = new Date().getTime();
        const distance = expiryTime - now;

        if (distance <= 0) {
            countdownEl.innerHTML = "Expired";
            return;
        }

        const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((distance % (1000 * 60)) / 1000);

        countdownEl.innerHTML = String(minutes).padStart(2, '0') + ":" + String(seconds).padStart(2, '0');
    }

    updateCountdown();
    setInterval(updateCountdown, 1000);
})();
</script>
<?php endif; ?>

</body>
</html>