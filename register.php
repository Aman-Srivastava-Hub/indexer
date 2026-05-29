<?php
session_start();
require_once 'config.php';

// Enable error reporting during development
error_reporting(E_ALL);
ini_set('display_errors', 1);

$conn = getDBConnection();

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $confirm  = trim($_POST['confirm_password'] ?? '');

    if (empty($name) || empty($email) || empty($password) || empty($confirm)) {
        $message = 'All fields are required.';
        $message_type = 'danger';
    } elseif ($password !== $confirm) {
        $message = 'Passwords do not match.';
        $message_type = 'danger';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = 'Please enter a valid email address.';
        $message_type = 'danger';
    } else {
        $stmt = $conn->prepare("SELECT id FROM users WHERE name = ? OR email = ?");
        $stmt->bind_param("ss", $name, $email);
        $stmt->execute();
        $stmt->store_result();

        if ($stmt->num_rows > 0) {
            $message = 'Name or email is already taken.';
            $message_type = 'danger';
        } else {
            $stmt->close();

            $hashed_password = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $conn->prepare("INSERT INTO users (name, email, password) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $name, $email, $hashed_password);

            if ($stmt->execute()) {
                $message = 'Registration successful!';
                $message_type = 'success';
            } else {
                $message = 'Database error: ' . $stmt->error;
                $message_type = 'danger';
            }
        }

        if (isset($stmt) && $stmt) {
            $stmt->close();
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">

<head>
    <meta charset="utf-8" />
    <title>Register | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/icons.min.css" rel="stylesheet">
    <link href="assets/css/app.min.css" rel="stylesheet">
</head>

<body style="background: url('assets/images/loginbg2.jpg'); background-size: cover; background-repeat: no-repeat;">
<div class="container-xxl">
    <div class="row vh-100 d-flex justify-content-center">
        <div class="col-12 align-self-center">
            <div class="row">
                <div class="col-lg-4 mx-auto">
                    <div class="card">

                        <div class="card-body p-0 bg-black auth-header-box rounded-top">
                            <div class="text-center p-3">
                                <img src="assets/images/indexerlogo.png" height="50" class="auth-logo" alt="Logo">
                                <h4 class="mt-3 mb-1 fw-semibold text-white fs-18">
                                    Let's Get Started
                                </h4>
                                <p class="text-muted fw-medium mb-0">
                                    Sign Up to continue.
                                </p>
                            </div>
                        </div>

                        <div class="card-body pt-0">

                            <?php if ($message): ?>
                                <div class="alert alert-<?php echo $message_type; ?>" style="margin-top: var(--bs-alert-margin-bottom);">
                                    <?php echo $message; ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($message_type !== 'success'): ?>
                                <form class="my-4" method="POST" novalidate>
                                    <div class="mb-3">
                                        <label for="name" class="form-label">Full Name</label>
                                        <input type="text" class="form-control" id="name" name="name"
                                               value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" required>
                                    </div>

                                    <div class="mb-3">
                                        <label for="email" class="form-label">Email address</label>
                                        <input type="email" class="form-control" id="email" name="email"
                                               value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                                    </div>

                                    <div class="mb-3">
                                        <label for="password" class="form-label">Password</label>
                                        <input type="password" class="form-control" id="password" name="password" required>
                                    </div>

                                    <div class="mb-3">
                                        <label for="confirm_password" class="form-label">Confirm Password</label>
                                        <input type="password" class="form-control" id="confirm_password" name="confirm_password" required>
                                    </div>

                                    <button type="submit" class="btn btn-primary w-100 py-2 mt-2">Register</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($message_type === 'success'): ?>
                                <div class="text-center mt-3">
                                    <a href="login.php" class="btn btn-primary w-100">
                                        Back to Login
                                    </a>
                                </div>
                            <?php else: ?>
                                <div class="text-center">
                                    <p class="text-muted">
                                        Do have an account?
                                        <a href="login.php" class="text-primary">
                                            Login
                                        </a>
                                    </p>
                                </div>
                            <?php endif; ?>

                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

</body>
</html>