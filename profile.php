<?php
require_once 'config.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$conn = getDBConnection();

$user_id = (int) $_SESSION['user_id'];
$user_name = $_SESSION['username'] ?? 'User';

$message = '';
$message_type = 'success';

if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $message_type = $_SESSION['flash_message_type'] ?? 'success';
    unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
}

$user = [
    'name' => '',
    'email' => '',
    'phone' => '',
    'company' => '',
    'credits' => 0,
    'created_at' => '',
    'profile_photo' => ''
];

function columnExists($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $sql = "SHOW COLUMNS FROM `$table` LIKE '$column'";
    $res = $conn->query($sql);
    return $res && $res->num_rows > 0;
}

function cleanFileName($name) {
    $name = preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);
    return trim($name, '_');
}

function getInitials($name) {
    $name = trim($name);
    if ($name === '') return 'U';

    $parts = preg_split('/\s+/', $name);
    $initials = '';

    foreach ($parts as $part) {
        if ($part !== '') {
            $initials .= strtoupper(substr($part, 0, 1));
        }
        if (strlen($initials) >= 2) break;
    }

    return $initials ?: 'U';
}

$has_phone = columnExists($conn, 'users', 'phone');
$has_company = columnExists($conn, 'users', 'company');
$has_created_at = columnExists($conn, 'users', 'created_at');
$has_password = columnExists($conn, 'users', 'password');
$has_profile_photo = columnExists($conn, 'users', 'profile_photo');

$select_fields = "name, email, credits";
if ($has_phone) {
    $select_fields .= ", phone";
}
if ($has_company) {
    $select_fields .= ", company";
}
if ($has_created_at) {
    $select_fields .= ", created_at";
}
if ($has_profile_photo) {
    $select_fields .= ", profile_photo";
}

$sql = "SELECT $select_fields FROM users WHERE id = ?";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

if ($row = $result->fetch_assoc()) {
    $user['name'] = $row['name'] ?? '';
    $user['email'] = $row['email'] ?? '';
    $user['phone'] = $row['phone'] ?? '';
    $user['company'] = $row['company'] ?? '';
    $user['credits'] = (float)($row['credits'] ?? 0);
    $user['created_at'] = $row['created_at'] ?? '';
    $user['profile_photo'] = $row['profile_photo'] ?? '';
    $user_name = !empty($user['name']) ? $user['name'] : $user_name;
}
$stmt->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $company = trim($_POST['company'] ?? '');
    $new_password = trim($_POST['new_password'] ?? '');
    $confirm_password = trim($_POST['confirm_password'] ?? '');

    if ($name === '') {
        $_SESSION['flash_message'] = 'Name is required.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: profile.php");
        exit;
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['flash_message'] = 'Please enter a valid email address.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: profile.php");
        exit;
    }

    $stmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
    $stmt->bind_param("si", $email, $user_id);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows > 0) {
        $stmt->close();
        $_SESSION['flash_message'] = 'This email is already in use by another account.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: profile.php");
        exit;
    }
    $stmt->close();

    if ($new_password !== '' || $confirm_password !== '') {
        if (strlen($new_password) < 6) {
            $_SESSION['flash_message'] = 'Password must be at least 6 characters.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }

        if ($new_password !== $confirm_password) {
            $_SESSION['flash_message'] = 'New password and confirm password do not match.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }
    }

    $new_profile_photo_path = $user['profile_photo'];

    if ($has_profile_photo && isset($_FILES['profile_photo']) && !empty($_FILES['profile_photo']['name'])) {
        if ($_FILES['profile_photo']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash_message'] = 'Photo upload failed.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }

        $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];
        $max_file_size = 2 * 1024 * 1024;

        $original_name = $_FILES['profile_photo']['name'];
        $tmp_name = $_FILES['profile_photo']['tmp_name'];
        $file_size = (int)$_FILES['profile_photo']['size'];
        $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

        if (!in_array($extension, $allowed_extensions, true)) {
            $_SESSION['flash_message'] = 'Only JPG, JPEG, PNG, and WEBP files are allowed.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }

        if ($file_size > $max_file_size) {
            $_SESSION['flash_message'] = 'Profile photo size must be less than 2MB.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $tmp_name);
        finfo_close($finfo);

        $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mime_type, $allowed_mimes, true)) {
            $_SESSION['flash_message'] = 'Invalid image file.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }

        $upload_dir = __DIR__ . '/uploads/profile_photos/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }

        $safe_name = cleanFileName($name ?: ('user_' . $user_id));
        $new_file_name = 'profile_' . $user_id . '_' . $safe_name . '_' . time() . '.' . $extension;
        $destination = $upload_dir . $new_file_name;
        $db_path = 'uploads/profile_photos/' . $new_file_name;

        if (!move_uploaded_file($tmp_name, $destination)) {
            $_SESSION['flash_message'] = 'Failed to save uploaded photo.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: profile.php");
            exit;
        }

        if (!empty($user['profile_photo'])) {
            $old_file = __DIR__ . '/' . $user['profile_photo'];
            if (file_exists($old_file) && is_file($old_file)) {
                @unlink($old_file);
            }
        }

        $new_profile_photo_path = $db_path;
    }

    $update_parts = ["name = ?", "email = ?"];
    $types = "ss";
    $params = [$name, $email];

    if ($has_phone) {
        $update_parts[] = "phone = ?";
        $types .= "s";
        $params[] = $phone;
    }

    if ($has_company) {
        $update_parts[] = "company = ?";
        $types .= "s";
        $params[] = $company;
    }

    if ($new_password !== '' && $has_password) {
        $password_hash = password_hash($new_password, PASSWORD_DEFAULT);
        $update_parts[] = "password = ?";
        $types .= "s";
        $params[] = $password_hash;
    }

    if ($has_profile_photo) {
        $update_parts[] = "profile_photo = ?";
        $types .= "s";
        $params[] = $new_profile_photo_path;
    }

    $types .= "i";
    $params[] = $user_id;

    $sql = "UPDATE users SET " . implode(', ', $update_parts) . " WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);

    if ($stmt->execute()) {
        $_SESSION['username'] = $name;
        $_SESSION['flash_message'] = 'Profile updated successfully.';
        $_SESSION['flash_message_type'] = 'success';
    } else {
        $_SESSION['flash_message'] = 'Failed to update profile.';
        $_SESSION['flash_message_type'] = 'danger';
    }
    $stmt->close();

    header("Location: profile.php");
    exit;
}

$profile_photo_url = '';
if (!empty($user['profile_photo']) && file_exists(__DIR__ . '/' . $user['profile_photo'])) {
    $profile_photo_url = $user['profile_photo'];
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">
<head>
    <meta charset="utf-8" />
    <title>Profile | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/icons.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/app.min.css" rel="stylesheet" type="text/css" />

    <style>
        .startbar .brand .logo-lg {
            transition: .3s;
            margin-left: 0;
            height: auto;
            width: 80%;
            margin-top: 26px;
        }
        body[data-sidebar-size=collapsed] .startbar:not(:hover) .brand {
            padding: 15px !important;
            width: 100px !important;
        }
        body[data-sidebar-size=collapsed] .startbar:not(:hover) .brand .logo .logo-sm {
            display: inline-block;
            height: 50px;
        }
        .soft-card {
            border: 0;
            border-radius: 18px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
        }
        .highlight-box {
            background: linear-gradient(135deg, #111827 0%, #1d4ed8 100%);
            border-radius: 18px;
            color: #fff;
            overflow: hidden;
        }
        .paddingmode {
            padding: 40px;
        }
        .metric-icon {
            width: 52px;
            height: 52px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 14px;
            font-size: 22px;
        }
        .profile-avatar {
            width: 90px;
            height: 90px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 34px;
            font-weight: 700;
            background: rgba(255,255,255,0.15);
            border: 2px solid rgba(255,255,255,0.2);
            color: #fff;
            overflow: hidden;
        }
        .profile-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .topbar-avatar {
            width: 36px;
            height: 36px;
            object-fit: cover;
            border-radius: 50%;
        }
        .profile-photo-preview-wrap {
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
        }
        .profile-photo-preview {
            width: 90px;
            height: 90px;
            border-radius: 50%;
            overflow: hidden;
            background: #f3f4f6;
            border: 1px solid #e5e7eb;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .profile-photo-preview img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .profile-photo-preview .fallback-text {
            font-size: 28px;
            font-weight: 700;
            color: #111827;
        }
        .info-label {
            font-size: 12px;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: .4px;
            margin-bottom: 5px;
        }
        .info-value {
            font-size: 15px;
            font-weight: 600;
            color: #111827;
        }
        .password-wrap {
            position: relative;
        }
        .password-wrap .form-control {
            padding-right: 46px;
        }
        .toggle-password {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            padding: 0;
            line-height: 1;
            color: #6b7280;
            cursor: pointer;
        }
        .toggle-password:hover {
            color: #111827;
        }
        .upload-note {
            font-size: 12px;
            color: #6b7280;
            margin-top: 6px;
        }
        @media (max-width: 1199.98px) {
            body[data-sidebar-size=default] .brand .logo .logo-lg {
                width: 100%;
            }
        }
    </style>
</head>
<body>

    <div class="topbar d-print-none">
        <div class="container-fluid">
            <nav class="topbar-custom d-flex justify-content-between" id="topbar-custom">
                <ul class="topbar-item list-unstyled d-inline-flex align-items-center mb-0">
                    <li>
                        <button class="nav-link mobile-menu-btn nav-icon" id="togglemenu">
                            <i class="iconoir-menu"></i>
                        </button>
                    </li>
                    <li class="hide-phone app-search">
                        <form role="search" action="#" method="get">
                            <input type="search" name="search" class="form-control top-search mb-0" placeholder="Search here...">
                            <button type="submit"><i class="iconoir-search"></i></button>
                        </form>
                    </li>
                </ul>

                <ul class="topbar-item list-unstyled d-inline-flex align-items-center mb-0">
                    <li class="topbar-item me-2 d-none d-md-block">
                        <a href="buy-credits.php" class="btn btn-primary btn-sm">
                            <i class="iconoir-hand-cash me-1"></i> Buy Credits
                        </a>
                    </li>

                    <li class="topbar-item">
                        <a class="nav-link nav-icon" href="javascript:void(0);" id="light-dark-mode">
                            <i class="iconoir-half-moon dark-mode"></i>
                            <i class="iconoir-sun-light light-mode"></i>
                        </a>
                    </li>

                    <li class="dropdown topbar-item">
                        <a class="nav-link dropdown-toggle arrow-none nav-icon" data-bs-toggle="dropdown" href="#" role="button">
                            <?php if ($profile_photo_url): ?>
                                <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo" class="topbar-avatar">
                            <?php else: ?>
                                <img src="assets/images/users/avatar-1.jpg" alt="" class="thumb-md rounded-circle">
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-menu-end py-0">
                            <div class="d-flex align-items-center dropdown-item py-2 bg-secondary-subtle">
                                <div class="flex-shrink-0">
                                    <?php if ($profile_photo_url): ?>
                                        <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo" class="thumb-md rounded-circle topbar-avatar" style="width:48px;height:48px;">
                                    <?php else: ?>
                                        <img src="assets/images/users/avatar-1.jpg" alt="" class="thumb-md rounded-circle">
                                    <?php endif; ?>
                                </div>
                                <div class="flex-grow-1 ms-2 text-truncate align-self-center">
                                    <h6 class="my-0 fw-medium text-dark fs-13"><?php echo htmlspecialchars($user_name); ?></h6>
                                    <small class="text-muted mb-0">Indexer User</small>
                                </div>
                            </div>
                            <div class="dropdown-divider mt-0"></div>
                            <a class="dropdown-item active" href="profile.php"><i class="las la-user fs-18 me-1 align-text-bottom"></i> Profile</a>
                            <a class="dropdown-item" href="buy-credits.php"><i class="las la-wallet fs-18 me-1 align-text-bottom"></i> Buy Credits</a>
                            <div class="dropdown-divider mb-0"></div>
                            <a class="dropdown-item text-danger" href="logout.php"><i class="las la-power-off fs-18 me-1 align-text-bottom"></i> Logout</a>
                        </div>
                    </li>
                </ul>
            </nav>
        </div>
    </div>

    <div class="startbar d-print-none">
    <div class="brand">
        <a href="dashboard.php" class="logo">
            <span>
                <img src="assets/images/indexerfev.png" alt="logo-small" class="logo-sm">
            </span>
            <span>
                <img src="assets/images/indexerlogo.png" alt="logo-large" class="logo-lg logo-light">
                <img src="assets/images/logo-dark.png" alt="logo-large" class="logo-lg logo-dark">
            </span>
        </a>
    </div>

    <div class="startbar-menu">
        <div class="startbar-collapse" id="startbarCollapse" data-simplebar>
            <div class="d-flex align-items-start flex-column w-100">
                <ul class="navbar-nav mb-auto w-100">

                    <li class="menu-label mt-2"><span>Main</span></li>

                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">
                            <i class="iconoir-report-columns menu-icon"></i>
                            <span>Dashboard</span>
                        </a>
                    </li>
					 <li class="menu-label mt-2"><span>Index Checker</span></li>

                    <li class="nav-item">
                        <a class="nav-link" href="bulk-index-checker.php">
							<i class="iconoir-search menu-icon"></i>
							<span>Bulk Index Checker</span>
						</a>
                    </li>

                    <li class="menu-label mt-2"><span>Orders</span></li>

                    <li class="nav-item">
                        <a class="nav-link" href="#sidebarOrders" data-bs-toggle="collapse" role="button"
                           aria-expanded="true" aria-controls="sidebarOrders">
                            <i class="iconoir-task-list menu-icon"></i>
                            <span>Order Management</span>
                        </a>
                        <div class="collapse show" id="sidebarOrders">
                            <ul class="nav flex-column">
                                <li class="nav-item">
                                    <a class="nav-link" href="new-order.php">New Order</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" href="order-history.php">Order History</a>
                                </li>
                            </ul>
                        </div>
                    </li>

                    <li class="menu-label mt-2"><span>Credits</span></li>

                    <li class="nav-item">
                        <a class="nav-link" href="#sidebarCredits" data-bs-toggle="collapse" role="button"
                           aria-expanded="true" aria-controls="sidebarCredits">
                            <i class="iconoir-hand-cash menu-icon"></i>
                            <span>Credits & Billing</span>
                        </a>
                        <div class="collapse show" id="sidebarCredits">
                            <ul class="nav flex-column">
                                <li class="nav-item">
                                    <a class="nav-link" href="buy-credits.php">Buy Credits</a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" href="credit-history.php">Credit History</a>
                                </li>
                            </ul>
                        </div>
                    </li>

                    <li class="menu-label mt-2"><span>Account</span></li>

                    <li class="nav-item">
                        <a class="nav-link active" href="profile.php">
                            <i class="iconoir-user menu-icon"></i>
                            <span>Profile</span>
                        </a>
                    </li>

                    <li class="menu-label mt-2"><span>Support</span></li>

                    <li class="nav-item">
                        <a class="nav-link" href="support.php">
                            <i class="iconoir-chat-bubble menu-icon"></i>
                            <span>Support</span>
                        </a>
                    </li>

                    <li class="nav-item">
                        <a class="nav-link text-danger" href="logout.php">
                            <i class="iconoir-log-out menu-icon"></i>
                            <span>Logout</span>
                        </a>
                    </li>
                </ul>

                <div class="update-msg text-center">
                    <div class="d-flex justify-content-center align-items-center thumb-lg update-icon-box rounded-circle mx-auto">
                        <img src="assets/images/extra/gold.png" alt="" height="45">
                    </div>
                    <h5 class="mt-3">Available <span class="text-white"><?php echo number_format($user['credits'], 2); ?></span></h5>
                    <p class="mb-3 text-muted">Manage your profile and account information here.</p>
                    <a href="buy-credits.php" class="btn text-primary shadow-sm rounded-pill px-3">Buy Now</a>
                </div>
            </div>
        </div>
    </div>
</div>

    <div class="startbar-overlay d-print-none"></div>

    <div class="page-wrapper">
        <div class="page-content">
            <div class="container-fluid">

                <div class="row">
                    <div class="col-sm-12">
                        <div class="page-title-box d-md-flex justify-content-md-between align-items-center">
                            <h4 class="page-title">Profile</h4>
                            <div>
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="#">35DollarSeo</a></li>
                                    <li class="breadcrumb-item"><a href="dashboard.php">Indexer Dashboard</a></li>
                                    <li class="breadcrumb-item active">Profile</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($message): ?>
                    <div class="alert alert-<?php echo htmlspecialchars($message_type); ?>">
                        <?php echo htmlspecialchars($message); ?>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-lg-12">
                        <div class="card highlight-box">
                            <div class="card-body paddingmode">
                                <div class="d-flex align-items-center gap-3 flex-wrap">
                                    <div class="profile-avatar">
                                        <?php if ($profile_photo_url): ?>
                                            <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo">
                                        <?php else: ?>
                                            <?php echo htmlspecialchars(getInitials($user_name)); ?>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <h3 class="text-white fw-semibold fs-20 lh-base mb-1">
                                            <?php echo htmlspecialchars($user['name'] ?: 'User Profile'); ?>
                                        </h3>
                                        <p class="text-white-50 mb-2">
                                            Manage your account details, email, password, business information, and profile photo.
                                        </p>
                                        <div class="d-flex flex-wrap gap-2">
                                            <span class="badge bg-light text-dark fs-14 px-3 py-2">Credits: <?php echo number_format($user['credits'], 2); ?></span>
                                            <span class="badge bg-light text-dark fs-14 px-3 py-2">Email: <?php echo htmlspecialchars($user['email'] ?: 'N/A'); ?></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mt-1">
                    <div class="col-lg-4">
                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Account Overview</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="mb-4">
                                    <div class="info-label">Profile Photo</div>
                                    <div class="profile-photo-preview">
                                        <?php if ($profile_photo_url): ?>
                                            <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo">
                                        <?php else: ?>
                                            <span class="fallback-text"><?php echo htmlspecialchars(getInitials($user_name)); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <div class="info-label">Full Name</div>
                                    <div class="info-value"><?php echo htmlspecialchars($user['name'] ?: 'N/A'); ?></div>
                                </div>

                                <div class="mb-3">
                                    <div class="info-label">Email Address</div>
                                    <div class="info-value"><?php echo htmlspecialchars($user['email'] ?: 'N/A'); ?></div>
                                </div>

                                <div class="mb-3">
                                    <div class="info-label">Phone</div>
                                    <div class="info-value"><?php echo htmlspecialchars($user['phone'] ?: 'N/A'); ?></div>
                                </div>

                                <div class="mb-3">
                                    <div class="info-label">Company</div>
                                    <div class="info-value"><?php echo htmlspecialchars($user['company'] ?: 'N/A'); ?></div>
                                </div>

                                <div>
                                    <div class="info-label">Member Since</div>
                                    <div class="info-value">
                                        <?php echo !empty($user['created_at']) ? date("d M Y", strtotime($user['created_at'])) : 'N/A'; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-8">
                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Update Profile</h4>
                            </div>
                            <div class="card-body pt-3">
                                <form method="POST" action="profile.php" enctype="multipart/form-data">
                                    <div class="row">
                                        <div class="col-12 mb-4">
                                            <label class="form-label">Profile Photo</label>
                                            <div class="profile-photo-preview-wrap">
                                                <div class="profile-photo-preview" id="photoPreviewBox">
                                                    <?php if ($profile_photo_url): ?>
                                                        <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo" id="photoPreviewImage">
                                                    <?php else: ?>
                                                        <span class="fallback-text" id="photoPreviewFallback"><?php echo htmlspecialchars(getInitials($user_name)); ?></span>
                                                        <img src="" alt="Profile Preview" id="photoPreviewImage" style="display:none;">
                                                    <?php endif; ?>
                                                </div>
                                                <div>
                                                    <input type="file" name="profile_photo" id="profile_photo" class="form-control" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                                    <div class="upload-note">Allowed: JPG, JPEG, PNG, WEBP. Max size: 2MB.</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Full Name</label>
                                            <input type="text" name="name" class="form-control" value="<?php echo htmlspecialchars($user['name']); ?>" required>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Email Address</label>
                                            <input type="email" name="email" class="form-control" value="<?php echo htmlspecialchars($user['email']); ?>" required>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Phone</label>
                                            <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($user['phone']); ?>" placeholder="Enter phone number">
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Company</label>
                                            <input type="text" name="company" class="form-control" value="<?php echo htmlspecialchars($user['company']); ?>" placeholder="Enter company name">
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">New Password</label>
                                            <div class="password-wrap">
                                                <input type="password" name="new_password" id="new_password" class="form-control" placeholder="Leave blank to keep current password">
                                                <button type="button" class="toggle-password" data-target="new_password" aria-label="Show password">
                                                    <i class="iconoir-eye"></i>
                                                </button>
                                            </div>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Confirm New Password</label>
                                            <div class="password-wrap">
                                                <input type="password" name="confirm_password" id="confirm_password" class="form-control" placeholder="Re-enter new password">
                                                <button type="button" class="toggle-password" data-target="confirm_password" aria-label="Show password">
                                                    <i class="iconoir-eye"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>

                                    <button type="submit" class="btn btn-primary">
                                        <i class="iconoir-check-circle me-1"></i> Save Changes
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            <footer class="footer text-center text-sm-start d-print-none">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col-12">
                            <div class="card mb-0 rounded-bottom-0">
                                <div class="card-body">
                                    <p class="text-muted mb-0">
                                        © <?php echo date('Y'); ?> 35DollarSeo - Indexer
                                        <span class="text-muted d-none d-sm-inline-block float-end">
                                            Developed 
                                            <i class="iconoir-heart-solid text-danger align-middle"></i>
                                            by Aman Srivastava
                                        </span>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </footer>
        </div>
    </div>

    <script src="assets/libs/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="assets/libs/simplebar/simplebar.min.js"></script>
    <script src="assets/js/app.js"></script>
    <script>
        document.querySelectorAll('.toggle-password').forEach(function(button) {
            button.addEventListener('click', function() {
                const targetId = this.getAttribute('data-target');
                const input = document.getElementById(targetId);
                const icon = this.querySelector('i');

                if (!input) return;

                if (input.type === 'password') {
                    input.type = 'text';
                    icon.className = 'iconoir-eye-closed';
                } else {
                    input.type = 'password';
                    icon.className = 'iconoir-eye';
                }
            });
        });

        const profilePhotoInput = document.getElementById('profile_photo');
        const photoPreviewImage = document.getElementById('photoPreviewImage');
        const photoPreviewFallback = document.getElementById('photoPreviewFallback');

        if (profilePhotoInput) {
            profilePhotoInput.addEventListener('change', function(e) {
                const file = e.target.files && e.target.files[0];
                if (!file) return;

                const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
                if (!allowedTypes.includes(file.type)) {
                    alert('Only JPG, JPEG, PNG, and WEBP files are allowed.');
                    profilePhotoInput.value = '';
                    return;
                }

                if (file.size > 2 * 1024 * 1024) {
                    alert('Profile photo size must be less than 2MB.');
                    profilePhotoInput.value = '';
                    return;
                }

                const reader = new FileReader();
                reader.onload = function(event) {
                    if (photoPreviewImage) {
                        photoPreviewImage.src = event.target.result;
                        photoPreviewImage.style.display = 'block';
                    }
                    if (photoPreviewFallback) {
                        photoPreviewFallback.style.display = 'none';
                    }
                };
                reader.readAsDataURL(file);
            });
        }
    </script>
</body>
</html>