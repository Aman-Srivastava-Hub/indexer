<?php
session_start();
require_once 'config.php';

$conn = getDBConnection();
$message = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {

    $email = trim($_POST['email']);
    $password = trim($_POST['password']);

    if (empty($email) || empty($password)) {
        $message = 'All fields are required.';
    } else {

        $stmt = $conn->prepare("SELECT id, password FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $stmt->store_result();

        if ($stmt->num_rows == 1) {

            $stmt->bind_result($id, $hashed_password);
            $stmt->fetch();

            if (password_verify($password, $hashed_password)) {

                $_SESSION['user_id'] = $id;
                $_SESSION['email'] = $email;

                header("Location: dashboard.php");
                exit;

            } else {
                $message = 'Invalid email or password.';
            }

        } else {
            $message = 'Invalid email or password.';
        }

        $stmt->close();
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">

<head>
    <meta charset="utf-8" />
    <title>Login | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/icons.min.css" rel="stylesheet">
    <link href="assets/css/app.min.css" rel="stylesheet">
</head>

<body style="background: url('assets/images/loginbg2.jpg');background-size: cover; background-position: center; background-repeat: no-repeat;">
<div class="container-xxl">
    <div class="row vh-100 d-flex justify-content-center">
        <div class="col-12 align-self-center">
            <div class="row">
                <div class="col-lg-4 mx-auto">
                    <div class="card">
                        
                        <!-- Header -->
                        <div class="card-body p-0 bg-black auth-header-box rounded-top">
                            <div class="text-center p-3">
                                <img src="assets/images/indexerlogo.png" height="50" class="auth-logo">
                                <h4 class="mt-3 mb-1 fw-semibold text-white fs-18">
                                    Let's Get Started
                                </h4>
                                <p class="text-muted fw-medium mb-0">
                                    Sign in to continue.
                                </p>
                            </div>
                        </div>

                        <!-- Login Form -->
                        <div class="card-body pt-0">
                            
		<?php if ($message): ?>
            <div class="alert alert-danger" style="margin-top:var(--bs-alert-margin-bottom);"><?php echo $message; ?></div>
        <?php endif; ?>
                            <form class="my-4" method="POST">
                                
                                <div class="form-group mb-3">
                                    <label class="form-label">Email Id</label>
                                    <input type="text" class="form-control" 
                                           name="email" required>
                                </div>

                                <div class="form-group mb-3">
                                    <label class="form-label">Password</label>
                                    <input type="password" class="form-control mb-3" 
                                           name="password" required>
									<div style="text-align:right;">
									<a href="reset-password.php" class="text-primary" style="">
                                        Forgot Password
                                    </a>
									<div>
                                </div>
								

                                <div class="d-grid mt-3">
                                    <button class="btn btn-primary" type="submit">
                                        Log In
                                    </button>
                                </div>

                            </form>

                            <div class="text-center mt-3">
                                <p class="text-muted">
                                    Don't have an account? 
                                    <a href="register.php" class="text-primary">
                                        Register
                                    </a>
                                </p>
                            </div>

                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

</body>
</html>
