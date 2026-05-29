<?php
require_once 'config.php';

$conn = getAdminDB();
$message = '';

if (isset($_SESSION['admin_id'])) {
    header("Location: dashboard.php");
    exit;
}

$csrf_token = generateCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = clean($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $posted_token = $_POST['csrf_token'] ?? '';

    if (!verifyCsrfToken($posted_token)) {
        $message = 'Invalid request token.';
    } elseif ($email === '' || $password === '') {
        $message = 'All fields are required.';
    } else {
        $stmt = $conn->prepare("SELECT id, name, email, password, is_active FROM admins WHERE email = ? LIMIT 1");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $stmt->store_result();

        if ($stmt->num_rows === 1) {
            $stmt->bind_result($admin_id, $admin_name, $admin_email, $hashed_password, $is_active);
            $stmt->fetch();

            if ((int)$is_active !== 1) {
                $message = 'Admin account is disabled.';
            } elseif (password_verify($password, $hashed_password)) {
                session_regenerate_id(true);

                $_SESSION['admin_id'] = $admin_id;
                $_SESSION['admin_name'] = $admin_name;
                $_SESSION['admin_email'] = $admin_email;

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
<html lang="en" dir="ltr" data-bs-theme="light">
<head>
    <meta charset="utf-8" />
    <title>Admin Login | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="shortcut icon" href="../assets/images/favicon.ico">
    <link href="../assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/css/icons.min.css" rel="stylesheet">
    <link href="../assets/css/app.min.css" rel="stylesheet">

    <style>
        :root{
            --admin-bg-1:#0f0f12;
            --admin-bg-2:#18181d;
            --admin-red:#dc2626;
            --admin-red-2:#ef4444;
            --admin-red-soft:#fee2e2;
            --admin-text:#ffffff;
            --admin-muted:#a1a1aa;
            --admin-card:#ffffff;
            --admin-border:#e5e7eb;
        }

        *{
            box-sizing:border-box;
        }

        body{
            margin:0;
            background:
                radial-gradient(circle at top left, rgba(239,68,68,0.18), transparent 28%),
                radial-gradient(circle at bottom right, rgba(220,38,38,0.18), transparent 26%),
                linear-gradient(135deg, var(--admin-bg-1) 0%, var(--admin-bg-2) 100%);
            min-height:100vh;
            overflow-x:hidden;
        }

        .login-wrap{
            min-height:100vh;
            padding:32px 0;
        }

        .login-shell{
            position:relative;
        }

        .login-shell::before,
        .login-shell::after{
            content:"";
            position:absolute;
           
            border-radius:50%;
            filter:blur(80px);
            z-index:0;
        }

        .login-shell::before{
            background:rgba(239,68,68,0.16);
            top:-40px;
            left:-40px;
        }

        .login-shell::after{
            background:rgba(220,38,38,0.12);
            bottom:-50px;
            right:-30px;
        }

        .login-card{
            position:relative;
            z-index:1;
            border:1px solid rgba(255,255,255,0.08);
            border-radius:28px;
            overflow:hidden;
            background:rgba(255,255,255,0.04);
            backdrop-filter:blur(14px);
            box-shadow:0 24px 80px rgba(0,0,0,0.28);
        }

        .login-left{
            background:
                linear-gradient(160deg, rgba(127,29,29,0.96) 0%, rgba(220,38,38,0.95) 55%, rgba(239,68,68,0.92) 100%);
            color:var(--admin-text);
            padding:52px 42px;
            min-height:100%;
            position:relative;
            overflow:hidden;
        }

        .login-left::before{
            content:"";
            position:absolute;
            inset:auto -80px -80px auto;
            width:220px;
            height:220px;
            background:rgba(255,255,255,0.08);
            border-radius:50%;
        }

        .login-left::after{
            content:"";
            position:absolute;
            inset:30px auto auto -60px;
            width:160px;
            height:160px;
            background:rgba(255,255,255,0.06);
            border-radius:50%;
        }

        .brand-wrap{
            position:relative;
            z-index:2;
        }

        .brand-wrap img{
            max-width:220px;
            width:100%;
            filter:brightness(0) invert(1);
        }

        .login-left h2{
            font-size:42px;
            line-height:1.1;
            font-weight:700;
            margin:28px 0 14px;
            position:relative;
            z-index:2;
        }

        .login-left p{
            color:rgba(255,255,255,0.82);
            font-size:16px;
            line-height:1.7;
            max-width:420px;
            position:relative;
            z-index:2;
        }

        .info-pills{
            display:flex;
            flex-wrap:wrap;
            gap:10px;
            margin-top:28px;
            position:relative;
            z-index:2;
        }

        .info-pill{
            padding:9px 14px;
            border:1px solid rgba(255,255,255,0.16);
            border-radius:999px;
            color:#fff;
            font-size:13px;
            background:rgba(255,255,255,0.08);
        }

        .login-right{
            background:var(--admin-card);
            padding:52px 42px;
        }

        .panel-badge{
            display:inline-flex;
            align-items:center;
            gap:8px;
            background:var(--admin-red-soft);
            color:var(--admin-red);
            border-radius:999px;
            padding:8px 14px;
            font-size:13px;
            font-weight:600;
            margin-bottom:18px;
        }

        .login-right h3{
            font-size:36px;
            line-height:1.1;
            font-weight:700;
            margin-bottom:10px;
            color:#111827;
        }

        .login-right .subtext{
            color:#6b7280;
            margin-bottom:30px;
            font-size:15px;
        }

        .form-label{
            font-weight:600;
            color:#374151;
            margin-bottom:10px;
        }

        .form-control{
            min-height:54px;
            border-radius:14px;
            border:1px solid var(--admin-border);
            padding:14px 16px;
            font-size:15px;
            box-shadow:none !important;
        }

        .form-control:focus{
            border-color:var(--admin-red);
            box-shadow:0 0 0 4px rgba(220,38,38,0.08) !important;
        }

        .btn-login{
            min-height:54px;
            border-radius:14px;
            font-weight:700;
            font-size:15px;
            border:none;
            background:linear-gradient(135deg, var(--admin-red) 0%, var(--admin-red-2) 100%);
            color:#fff;
            transition:.2s ease;
            box-shadow:0 10px 24px rgba(220,38,38,0.24);
        }

        .btn-login:hover{
            transform:translateY(-1px);
            box-shadow:0 14px 28px rgba(220,38,38,0.28);
            color:#fff;
        }

        .alert{
            border-radius:14px;
            border:none;
            padding:14px 16px;
        }

        .security-note{
            margin-top:28px;
            padding-top:18px;
            border-top:1px solid #f1f5f9;
            color:#6b7280;
            font-size:13px;
        }

        .copyright{
            position:relative;
            z-index:1;
        }

        .copyright small{
            color:rgba(255,255,255,0.82);
            font-weight:500;
        }

        @media (max-width: 991.98px){
            .login-left{
                display:none !important;
            }

            .login-right{
                padding:34px 24px;
            }

            .login-right h3{
                font-size:30px;
            }

            .login-wrap{
                padding:20px 0;
            }
        }
    </style>
</head>
<body>
<div class="container login-shell">
    <div class="row justify-content-center align-items-center login-wrap">
        <div class="col-xl-10 col-lg-11">
            <div class="card login-card">
                <div class="row g-0">
                    <div class="col-lg-5">
                        <div class="login-left d-flex flex-column justify-content-center">
                            <div class="brand-wrap">
                                <img src="../assets/images/indexerlogo.png" alt="Logo" class="mb-2">
                            </div>

                            <h2>Admin Panel</h2>
                            <p>
                                Secure access for order management, users, support, and billing controls.
                            </p>

                            <div class="info-pills">
                                <span class="info-pill">Order Control</span>
                                <span class="info-pill">User Access</span>
                                <span class="info-pill">Support Desk</span>
                                <span class="info-pill">Billing Review</span>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-7">
                        <div class="login-right">
                            <div class="panel-badge">
                                <span>●</span>
                                <span>Restricted Admin Access</span>
                            </div>

                            <h3>Sign In</h3>
                            <p class="subtext">Enter your admin credentials to continue.</p>

                            <?php if ($message): ?>
                                <div class="alert alert-danger"><?php echo htmlspecialchars($message); ?></div>
                            <?php endif; ?>

                            <form method="POST" action="login.php">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">

                                <div class="mb-3">
                                    <label class="form-label">Email Address</label>
                                    <input type="email" name="email" class="form-control" placeholder="Enter admin email" required>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Password</label>
                                    <input type="password" name="password" class="form-control" placeholder="Enter password" required>
                                </div>

                                <div class="d-grid mt-4">
                                    <button type="submit" class="btn btn-login">Login</button>
                                </div>
                            </form>

                            <div class="security-note">
                                Admin registration is disabled for security.
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="text-center mt-3 copyright">
                <small>© <?php echo date('Y'); ?> 35DollarSeo - Indexer Admin</small>
            </div>
        </div>
    </div>
</div>
<script src="../assets/libs/bootstrap/js/bootstrap.bundle.min.js"></script>
</body>
</html>