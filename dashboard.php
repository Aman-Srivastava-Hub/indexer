<?php
require_once 'config.php';

// Development only
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Login check
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$conn = getDBConnection();

$user_id = (int) $_SESSION['user_id'];
$user_name = $_SESSION['username'] ?? 'User';

$total_credits = 0;
$total_orders = 0;
$error_message = '';

$pending_orders = 0;
$completed_orders = 0;
$failed_orders = 0;
$under_processing_orders = 0;

$user_email = '';
$recent_orders = [];

$credits_per_url = 1;
$admin_email = defined('ADMIN_EMAIL') ? ADMIN_EMAIL : 'aman.lifea5@outlook.com';

$user = [
    'name' => '',
    'email' => '',
    'credits' => 0,
    'profile_photo' => ''
];

if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $message_type = $_SESSION['flash_message_type'] ?? 'success';
    unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
}

function columnExists($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $sql = "SHOW COLUMNS FROM `$table` LIKE '$column'";
    $res = $conn->query($sql);
    return $res && $res->num_rows > 0;
}

function getInitials($name) {
    $name = trim((string)$name);
    if ($name === '') {
        return 'U';
    }

    $parts = preg_split('/\s+/', $name);
    $initials = '';

    foreach ($parts as $part) {
        if ($part !== '') {
            $initials .= strtoupper(substr($part, 0, 1));
        }
        if (strlen($initials) >= 2) {
            break;
        }
    }

    return $initials ?: 'U';
}

function cleanFolderName($name) {
    $name = preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);
    return trim($name, '_');
}

function parseUrls($text) {
    $lines = preg_split('/\r\n|\r|\n/', $text);
    $urls = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }

        if (filter_var($line, FILTER_VALIDATE_URL)) {
            $urls[] = $line;
        }
    }

    return array_values(array_unique($urls));
}

function estimateMinutes($count) {
    if ($count <= 10) return 15;
    if ($count <= 50) return 30;
    if ($count <= 100) return 60;
    if ($count <= 250) return 120;
    return 240;
}

function normalizeOrderStatus($status) {
    $status = strtolower(trim((string)$status));

    switch ($status) {
        case 'pending':
            return 'Pending';

        case 'under processing':
        case 'processing':
        case 'in progress':
        case 'under_process':
            return 'Under Processing';

        case 'complete':
        case 'completed':
        case 'success':
        case 'done':
            return 'Complete';

        default:
            return 'Pending';
    }
}

function getStatusBadgeClass($status) {
    $status = normalizeOrderStatus($status);

    switch ($status) {
        case 'Complete':
            return 'success';

        case 'Pending':
            return 'warning';

        case 'Under Processing':
            return 'info';

        default:
            return 'secondary';
    }
}

function getEtaText($status, $estimated_complete_at, $completed_at = null) {
    $status = normalizeOrderStatus($status);

    if ($status === 'Complete') {
        if (!empty($completed_at)) {
            return 'Completed on ' . date("d M Y, h:i A", strtotime($completed_at));
        }
        return 'Completed';
    }

    if (empty($estimated_complete_at)) {
        return 'N/A';
    }

    $eta = strtotime($estimated_complete_at);
    $now = time();

    if ($eta <= $now) {
        return 'ETA passed, waiting admin update';
    }

    $diff = $eta - $now;
    $hours = floor($diff / 3600);
    $minutes = floor(($diff % 3600) / 60);

    if ($hours > 0) {
        return $hours . 'h ' . $minutes . 'm remaining';
    }

    return $minutes . 'm remaining';
}

function sendOrderEmails($user_email, $user_name, $admin_email, $order_number, $batch_name, $urls_count, $required_credits, $amount, $estimated_minutes, $full_file_path, $file_name) {
    $result = [
        'user_sent' => false,
        'admin_sent' => false,
        'error' => ''
    ];

    $safe_user_name = htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8');
    $safe_order_number = htmlspecialchars($order_number, ENT_QUOTES, 'UTF-8');
    $safe_batch_name = htmlspecialchars($batch_name, ENT_QUOTES, 'UTF-8');
    $safe_user_email = htmlspecialchars($user_email, ENT_QUOTES, 'UTF-8');

    $user_subject = "Order Received - {$order_number}";
    $user_body = "
        <html>
        <body style='font-family: Arial, sans-serif; color: #222;'>
            <h2>Order Placed Successfully</h2>
            <p>Hello <strong>{$safe_user_name}</strong>,</p>
            <p>Your indexing order has been placed successfully.</p>
            <table cellpadding='8' cellspacing='0' border='1' style='border-collapse: collapse;'>
                <tr><td><strong>Order Number</strong></td><td>{$safe_order_number}</td></tr>
                <tr><td><strong>Batch Name</strong></td><td>{$safe_batch_name}</td></tr>
                <tr><td><strong>Total URLs</strong></td><td>{$urls_count}</td></tr>
                <tr><td><strong>Credits Used</strong></td><td>{$required_credits}</td></tr>
                <tr><td><strong>Amount</strong></td><td>$" . number_format((float)$amount, 2) . "</td></tr>
                <tr><td><strong>Estimated Time</strong></td><td>{$estimated_minutes} minutes</td></tr>
            </table>
            <p style='margin-top: 15px;'>Your CSV file is attached with this email.</p>
            <p>Thanks,<br><strong>35DollarSeo Indexer</strong></p>
        </body>
        </html>
    ";

    $admin_subject = "New Order Placed - {$order_number}";
    $admin_body = "
        <html>
        <body style='font-family: Arial, sans-serif; color: #222;'>
            <h2>New Order Received</h2>
            <p>A new order has been placed on the indexer panel.</p>
            <table cellpadding='8' cellspacing='0' border='1' style='border-collapse: collapse;'>
                <tr><td><strong>User Name</strong></td><td>{$safe_user_name}</td></tr>
                <tr><td><strong>User Email</strong></td><td>{$safe_user_email}</td></tr>
                <tr><td><strong>Order Number</strong></td><td>{$safe_order_number}</td></tr>
                <tr><td><strong>Batch Name</strong></td><td>{$safe_batch_name}</td></tr>
                <tr><td><strong>Total URLs</strong></td><td>{$urls_count}</td></tr>
                <tr><td><strong>Credits Used</strong></td><td>{$required_credits}</td></tr>
                <tr><td><strong>Amount</strong></td><td>$" . number_format((float)$amount, 2) . "</td></tr>
                <tr><td><strong>Estimated Time</strong></td><td>{$estimated_minutes} minutes</td></tr>
            </table>
            <p style='margin-top: 15px;'>CSV file is attached for review.</p>
        </body>
        </html>
    ";

    try {
        if (!empty($user_email)) {
            $mailUser = new PHPMailer(true);
            $mailUser->isSMTP();
            $mailUser->Host = SMTP_HOST;
            $mailUser->SMTPAuth = true;
            $mailUser->Username = SMTP_USERNAME;
            $mailUser->Password = SMTP_PASSWORD;
            $mailUser->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mailUser->Port = SMTP_PORT;
            $mailUser->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
            $mailUser->addAddress($user_email, $user_name);
            $mailUser->isHTML(true);
            $mailUser->Subject = $user_subject;
            $mailUser->Body = $user_body;

            if (!empty($full_file_path) && file_exists($full_file_path)) {
                $mailUser->addAttachment($full_file_path, $file_name);
            }

            $mailUser->send();
            $result['user_sent'] = true;
        }

        if (!empty($admin_email)) {
            $mailAdmin = new PHPMailer(true);
            $mailAdmin->isSMTP();
            $mailAdmin->Host = SMTP_HOST;
            $mailAdmin->SMTPAuth = true;
            $mailAdmin->Username = SMTP_USERNAME;
            $mailAdmin->Password = SMTP_PASSWORD;
            $mailAdmin->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mailAdmin->Port = SMTP_PORT;
            $mailAdmin->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
            $mailAdmin->addAddress($admin_email, 'Admin');
            $mailAdmin->isHTML(true);
            $mailAdmin->Subject = $admin_subject;
            $mailAdmin->Body = $admin_body;

            if (!empty($full_file_path) && file_exists($full_file_path)) {
                $mailAdmin->addAttachment($full_file_path, $file_name);
            }

            $mailAdmin->send();
            $result['admin_sent'] = true;
        }
    } catch (Exception $e) {
        $result['error'] = $e->getMessage();
    }

    return $result;
}

// Get user data
$has_profile_photo = columnExists($conn, 'users', 'profile_photo');
$select_user_fields = "name, credits, email";
if ($has_profile_photo) {
    $select_user_fields .= ", profile_photo";
}

$stmt = $conn->prepare("SELECT {$select_user_fields} FROM users WHERE id = ?");
if ($stmt) {
    $stmt->bind_param("i", $user_id);
    $stmt->execute();

    if ($has_profile_photo) {
        $stmt->bind_result($db_name, $db_credits, $db_email, $db_profile_photo);
        if ($stmt->fetch()) {
            $user_name = !empty($db_name) ? $db_name : $user_name;
            $total_credits = (float) ($db_credits ?? 0);
            $user_email = $db_email ?? '';

            $user['name'] = $db_name ?? '';
            $user['email'] = $db_email ?? '';
            $user['credits'] = (float)($db_credits ?? 0);
            $user['profile_photo'] = $db_profile_photo ?? '';
        } else {
            $error_message = "User not found.";
        }
    } else {
        $stmt->bind_result($db_name, $db_credits, $db_email);
        if ($stmt->fetch()) {
            $user_name = !empty($db_name) ? $db_name : $user_name;
            $total_credits = (float) ($db_credits ?? 0);
            $user_email = $db_email ?? '';

            $user['name'] = $db_name ?? '';
            $user['email'] = $db_email ?? '';
            $user['credits'] = (float)($db_credits ?? 0);
        } else {
            $error_message = "User not found.";
        }
    }
    $stmt->close();
} else {
    $error_message = "Failed to load user data.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $batch_name = trim($_POST['batch_name'] ?? '');
    $urls_text = trim($_POST['urls_text'] ?? '');

    if ($batch_name === '') {
        $_SESSION['flash_message'] = 'Batch name is required.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: new-order.php");
        exit;
    } elseif ($urls_text === '') {
        $_SESSION['flash_message'] = 'Please enter URLs.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: new-order.php");
        exit;
    } else {
        $valid_urls = parseUrls($urls_text);
        $urls_count = count($valid_urls);

        if ($urls_count === 0) {
            $_SESSION['flash_message'] = 'No valid URLs found.';
            $_SESSION['flash_message_type'] = 'danger';
            header("Location: new-order.php");
            exit;
        } else {
            $required_credits = $urls_count * $credits_per_url;
            $amount_usd = $required_credits / 5;
            $estimated_minutes = estimateMinutes($urls_count);
            $estimated_complete_at = date('Y-m-d H:i:s', strtotime("+{$estimated_minutes} minutes"));

            if ($total_credits < $required_credits) {
                $_SESSION['flash_message'] = 'Insufficient credits. Required: ' . $required_credits . ', Available: ' . number_format($total_credits, 2);
                $_SESSION['flash_message_type'] = 'danger';
                header("Location: new-order.php");
                exit;
            } else {
                $safe_user_folder = cleanFolderName($user_name ?: ('user_' . $user_id));
                $safe_batch_name = cleanFolderName($batch_name);
                $base_dir = __DIR__ . '/uploads/orders/' . $safe_user_folder;

                if (!is_dir($base_dir)) {
                    mkdir($base_dir, 0777, true);
                }

                $file_name = $safe_batch_name . '_' . date('Ymd_His') . '.csv';
                $full_file_path = $base_dir . '/' . $file_name;
                $db_file_path = 'uploads/orders/' . $safe_user_folder . '/' . $file_name;

                $order_number = 'ORD' . date('YmdHis') . rand(10, 99);
                $service_name = 'Bulk URL Indexing';
                $status = 'Pending';
                $quantity = $urls_count;
                $amount = $amount_usd;

                $conn->begin_transaction();

                try {
                    $file = fopen($full_file_path, 'w');

                    if ($file === false) {
                        throw new Exception('Unable to create CSV file.');
                    }

                    fputcsv($file, ['URL', 'Status', 'Created At', 'Batch Name']);

                    foreach ($valid_urls as $url) {
                        fputcsv($file, [$url, 'Pending', date('Y-m-d H:i:s'), $batch_name]);
                    }

                    fclose($file);

                    $stmt = $conn->prepare("
                        INSERT INTO orders
                        (user_id, order_number, batch_name, service_name, quantity, urls_count, amount, status, file_path, required_credits, estimated_minutes, estimated_complete_at, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ");

                    $stmt->bind_param(
                        "isssiidssiis",
                        $user_id,
                        $order_number,
                        $batch_name,
                        $service_name,
                        $quantity,
                        $urls_count,
                        $amount,
                        $status,
                        $db_file_path,
                        $required_credits,
                        $estimated_minutes,
                        $estimated_complete_at
                    );
                    $stmt->execute();
                    $stmt->close();

                    $stmt = $conn->prepare("UPDATE users SET credits = credits - ? WHERE id = ?");
                    $stmt->bind_param("ii", $required_credits, $user_id);
                    $stmt->execute();
                    $stmt->close();

                    $conn->commit();

                    $mail_result = sendOrderEmails(
                        $user_email,
                        $user_name,
                        $admin_email,
                        $order_number,
                        $batch_name,
                        $urls_count,
                        $required_credits,
                        $amount,
                        $estimated_minutes,
                        $full_file_path,
                        $file_name
                    );

                    $success_message = 'Order created successfully. CSV file saved on server.';

                    if (!$mail_result['user_sent'] || !$mail_result['admin_sent']) {
                        $success_message .= ' Email sending failed: ' . (!empty($mail_result['error']) ? $mail_result['error'] : 'unknown error');
                    }

                    $_SESSION['flash_message'] = $success_message;
                    $_SESSION['flash_message_type'] = 'success';

                    header("Location: new-order.php");
                    exit;
                } catch (Throwable $e) {
                    $conn->rollback();

                    if (file_exists($full_file_path)) {
                        unlink($full_file_path);
                    }

                    $_SESSION['flash_message'] = 'Failed to create order: ' . $e->getMessage();
                    $_SESSION['flash_message_type'] = 'danger';

                    header("Location: new-order.php");
                    exit;
                }
            }
        }
    }
}

/* STATUS CARDS LOGIC */
$stmt = $conn->prepare("
    SELECT
        COUNT(*) AS total_orders,
        SUM(CASE WHEN normalized_status = 'Pending' THEN 1 ELSE 0 END) AS pending_orders,
        SUM(CASE WHEN normalized_status = 'Under Processing' THEN 1 ELSE 0 END) AS under_processing_orders,
        SUM(CASE WHEN normalized_status = 'Complete' THEN 1 ELSE 0 END) AS completed_orders
    FROM (
        SELECT
            CASE
                WHEN LOWER(TRIM(COALESCE(status, ''))) = 'pending' THEN 'Pending'
                WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('under processing', 'processing', 'in progress', 'under_process') THEN 'Under Processing'
                WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('complete', 'completed', 'success', 'done') THEN 'Complete'
                ELSE 'Pending'
            END AS normalized_status
        FROM orders
        WHERE user_id = ?
    ) AS status_summary
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($total_orders, $pending_orders, $under_processing_orders, $completed_orders);
$stmt->fetch();
$stmt->close();

$total_orders = (int)($total_orders ?? 0);
$pending_orders = (int)($pending_orders ?? 0);
$under_processing_orders = (int)($under_processing_orders ?? 0);
$completed_orders = (int)($completed_orders ?? 0);

/* FIXED LATEST 10 ORDERS */
$stmt = $conn->prepare("
    SELECT id, order_number, batch_name, service_name, quantity, urls_count, required_credits, amount, status, estimated_complete_at, completed_at, created_at, file_path
    FROM orders
    WHERE user_id = ?
    ORDER BY id DESC
    LIMIT 10
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $row['status'] = normalizeOrderStatus($row['status'] ?? 'Pending');
    $recent_orders[] = $row;
}
$stmt->close();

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
    <title>Dashboard | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta content="35DollarSeo Indexer Dashboard" name="description" />
    <meta content="" name="author" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/icons.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/app.min.css" rel="stylesheet" type="text/css" />

    <style>
        .startbar .brand .logo-lg {
            -webkit-transition: .3s;
            transition: .3s;
            margin-left: 0;
            height: auto;
            width: 80%;
            margin-top: 26px;
        }
        .indexer-hero {
            background: linear-gradient(135deg, #111827 0%, #1d4ed8 100%);
            border-radius: 18px;
            overflow: hidden;
            position: relative;
        }
        .indexer-hero:before {
            content: "";
            position: absolute;
            right: -40px;
            top: -40px;
            width: 160px;
            height: 160px;
            background: rgba(255,255,255,0.08);
            border-radius: 50%;
        }
        .soft-card {
            border: 0;
            border-radius: 18px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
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
        .quick-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 14px 16px;
            border: 1px dashed rgba(0,0,0,0.12);
            border-radius: 14px;
            text-decoration: none;
            color: inherit;
            transition: .2s ease;
        }
        .quick-link:hover {
            border-color: var(--bs-primary);
            transform: translateY(-2px);
        }
        .status-pill {
            min-width: 90px;
            display: inline-block;
            text-align: center;
        }
        .table thead th {
            white-space: nowrap;
        }
        body[data-sidebar-size=collapsed] .startbar:not(:hover) .brand {
            padding: 15px !important;
            width: 100px !important;
        }
        body[data-sidebar-size=collapsed] .startbar:not(:hover) .brand .logo .logo-sm {
            display: inline-block;
            height: 50px;
        }
        .paddingmode {
            padding: 65px 40px;
        }
        .topbar-avatar {
            width: 36px;
            height: 36px;
            object-fit: cover;
            border-radius: 50%;
        }
        .avatar-fallback {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 700;
            background: #1d4ed8;
            color: #fff;
        }
        .avatar-fallback-lg {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            font-weight: 700;
            background: #1d4ed8;
            color: #fff;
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
                            <input type="search" name="search" class="form-control top-search mb-0" placeholder="Search orders or services...">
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
                        <a class="nav-link dropdown-toggle arrow-none nav-icon" data-bs-toggle="dropdown" href="#" role="button"
                           aria-haspopup="false" aria-expanded="true" data-bs-offset="0,19">
                            <?php if ($profile_photo_url): ?>
                                <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo" class="topbar-avatar">
                            <?php else: ?>
                                <span class="avatar-fallback"><?php echo htmlspecialchars(getInitials($user_name)); ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-menu-end py-0">
                            <div class="d-flex align-items-center dropdown-item py-2 bg-secondary-subtle">
                                <div class="flex-shrink-0">
                                    <?php if ($profile_photo_url): ?>
                                        <img src="<?php echo htmlspecialchars($profile_photo_url); ?>" alt="Profile Photo" class="topbar-avatar" style="width:48px;height:48px;">
                                    <?php else: ?>
                                        <span class="avatar-fallback-lg"><?php echo htmlspecialchars(getInitials($user_name)); ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="flex-grow-1 ms-2 text-truncate align-self-center">
                                    <h6 class="my-0 fw-medium text-dark fs-13"><?php echo htmlspecialchars($user_name); ?></h6>
                                    <small class="text-muted mb-0">Indexer User</small>
                                </div>
                            </div>
                            <div class="dropdown-divider mt-0"></div>
                            <a class="dropdown-item" href="profile.php"><i class="las la-user fs-18 me-1 align-text-bottom"></i> Profile</a>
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
                        <a class="nav-link" href="profile.php">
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
                            <h4 class="page-title">Dashboard</h4>
                            <div>
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="#">35DollarSeo</a></li>
                                    <li class="breadcrumb-item active">Indexer Dashboard</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (!empty($error_message)): ?>
                    <div class="alert alert-danger">
                        <?php echo htmlspecialchars($error_message); ?>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-lg-8">
                        <div class="card soft-card indexer-hero">
                            <div class="card-body paddingmode position-relative">
                                <div class="row align-items-center">
                                    <div class="col-lg-12">
                                        <h3 class="text-white fw-semibold fs-20 lh-base mb-2">
                                            Welcome back, <?php echo htmlspecialchars($user_name); ?>
                                        </h3>
                                        <p class="text-white-50 mb-3">
                                            Manage URL indexing orders, track credits, and monitor recent submissions from one place.
                                        </p>
                                        <div class="d-flex flex-wrap gap-2">
                                            <a href="new-order.php" class="btn btn-primary">Create New Order</a>
                                            <a href="buy-credits.php" class="btn btn-light">Buy Credits</a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="card bg-globe-img h-70">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <span class="fs-16 fw-semibold">Credits Balance</span>
                                        <h2 class="my-2 fs-24 fw-semibold"><?php echo number_format($total_credits, 2); ?></h2>
                                        <p class="mb-3 text-muted fw-semibold">
                                            Use credits to submit and process indexing orders.
                                        </p>
                                    </div>
                                    <div class="metric-icon bg-primary-subtle text-primary">
                                        <i class="iconoir-wallet"></i>
                                    </div>
                                </div>
                                <a href="buy-credits.php" class="btn btn-soft-primary me-2">Buy Credits</a>
                                <a href="credit-history.php" class="btn btn-soft-success">History</a>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mt-1">
                    <div class="col-md-6 col-lg-3">
                        <div class="card soft-card">
                            <div class="card-body">
                                <div class="row d-flex justify-content-center">
                                    <div class="col-9">
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Total Orders</p>
                                        <h4 class="mt-1 mb-0 fw-medium"><?php echo number_format($total_orders); ?></h4>
                                    </div>
                                    <div class="col-3 align-self-center">
                                        <div class="d-flex justify-content-center align-items-center thumb-md border-dashed border-primary rounded mx-auto">
                                            <i class="iconoir-cart fs-22 text-primary"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 col-lg-3">
                        <div class="card soft-card">
                            <div class="card-body">
                                <div class="row d-flex justify-content-center">
                                    <div class="col-9">
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Pending</p>
                                        <h4 class="mt-1 mb-0 fw-medium"><?php echo number_format($pending_orders); ?></h4>
                                    </div>
                                    <div class="col-3 align-self-center">
                                        <div class="d-flex justify-content-center align-items-center thumb-md border-dashed border-warning rounded mx-auto">
                                            <i class="iconoir-clock fs-22 text-warning"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 col-lg-3">
                        <div class="card soft-card">
                            <div class="card-body">
                                <div class="row d-flex justify-content-center">
                                    <div class="col-9">
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Under Processing</p>
                                        <h4 class="mt-1 mb-0 fw-medium"><?php echo number_format($under_processing_orders); ?></h4>
                                    </div>
                                    <div class="col-3 align-self-center">
                                        <div class="d-flex justify-content-center align-items-center thumb-md border-dashed border-info rounded mx-auto">
                                            <i class="iconoir-refresh-circle fs-22 text-info"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 col-lg-3">
                        <div class="card soft-card">
                            <div class="card-body">
                                <div class="row d-flex justify-content-center">
                                    <div class="col-9">
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Completed</p>
                                        <h4 class="mt-1 mb-0 fw-medium"><?php echo number_format($completed_orders); ?></h4>
                                    </div>
                                    <div class="col-3 align-self-center">
                                        <div class="d-flex justify-content-center align-items-center thumb-md border-dashed border-success rounded mx-auto">
                                            <i class="iconoir-check-circle fs-22 text-success"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-4">
                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Quick Actions</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="d-grid gap-3">
                                    <a href="new-order.php" class="quick-link">
                                        <div>
                                            <h6 class="mb-1">Create New Order</h6>
                                            <small class="text-muted">Submit a fresh indexing request</small>
                                        </div>
                                        <i class="iconoir-arrow-right"></i>
                                    </a>


                                    <a href="buy-credits.php" class="quick-link">
                                        <div>
                                            <h6 class="mb-1">Buy Credits</h6>
                                            <small class="text-muted">Recharge your account balance</small>
                                        </div>
                                        <i class="iconoir-arrow-right"></i>
                                    </a>

                                    <a href="order-history.php" class="quick-link">
                                        <div>
                                            <h6 class="mb-1">View Order History</h6>
                                            <small class="text-muted">Check all previous submissions</small>
                                        </div>
                                        <i class="iconoir-arrow-right"></i>
                                    </a>
                                </div>
                            </div>
                        </div>

                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Account Snapshot</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="text-muted">User</span>
                                    <span class="fw-semibold"><?php echo htmlspecialchars($user_name); ?></span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="text-muted">Credits</span>
                                    <span class="fw-semibold"><?php echo number_format($total_credits, 2); ?></span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="text-muted">Orders</span>
                                    <span class="fw-semibold"><?php echo number_format($total_orders); ?></span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="text-muted">Status</span>
                                    <span class="badge bg-success-subtle text-success">Active</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-8">
                        <div class="card soft-card">
                            <div class="card-header">
                                <div class="row align-items-center">
                                    <div class="col">
                                        <h4 class="card-title mb-0">Latest 10 Orders</h4>
                                    </div>
                                    <div class="col-auto">
                                        <a href="order-history.php" class="btn btn-sm btn-outline-primary">View All</a>
                                    </div>
                                </div>
                            </div>

                            <div class="card-body pt-0">
                                <div class="table-responsive">
                                    <table class="table mb-0 align-middle">
                                        <thead class="table-light">
                                            <tr>
                                                <th>ID</th>
                                                <th>Order No.</th>
                                                <th>Service</th>
                                                <th>Qty</th>
                                                <th>Amount</th>
                                                <th>Status</th>
                                                <th>Date</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($recent_orders)): ?>
                                                <?php foreach ($recent_orders as $order): ?>
                                                    <tr>
                                                        <td><?php echo (int) $order['id']; ?></td>
                                                        <td>
                                                            <span class="fw-medium">
                                                                <?php echo htmlspecialchars($order['order_number'] ?? 'N/A'); ?>
                                                            </span>
                                                        </td>
                                                        <td><?php echo htmlspecialchars($order['service_name'] ?? 'N/A'); ?></td>
                                                        <td><?php echo (int) ($order['quantity'] ?? 0); ?></td>
                                                        <td>$<?php echo number_format((float)($order['amount'] ?? 0), 2); ?></td>
                                                        <td>
                                                            <span class="badge bg-<?php echo getStatusBadgeClass($order['status'] ?? ''); ?>-subtle text-<?php echo getStatusBadgeClass($order['status'] ?? ''); ?>">
                                                                <?php echo htmlspecialchars(normalizeOrderStatus($order['status'] ?? 'Pending')); ?>
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <?php
                                                            echo !empty($order['created_at'])
                                                                ? date("d M Y, h:i A", strtotime($order['created_at']))
                                                                : 'N/A';
                                                            ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="7" class="text-center text-muted py-4">No orders found.</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">How to Use</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <div class="border rounded-3 p-3 h-100">
                                            <h6 class="mb-2">1. Buy Credits</h6>
                                            <p class="text-muted mb-0">Recharge your account before submitting a large batch of URLs.</p>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="border rounded-3 p-3 h-100">
                                            <h6 class="mb-2">2. Create Order</h6>
                                            <p class="text-muted mb-0">Use New Order or Bulk Submit to send URLs for indexing.</p>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="border rounded-3 p-3 h-100">
                                            <h6 class="mb-2">3. Track Status</h6>
                                            <p class="text-muted mb-0">Check order history and monitor completed or failed submissions.</p>
                                        </div>
                                    </div>
                                </div>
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

    <script src="assets/libs/apexcharts/apexcharts.min.js"></script>
    <script src="https://apexcharts.com/samples/assets/stock-prices.js"></script>
    <script src="assets/js/pages/index.init.js"></script>
    <script src="assets/js/DynamicSelect.js"></script>
    <script src="assets/js/app.js"></script>
</body>
</html>