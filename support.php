<?php
require_once 'config.php';
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

error_reporting(E_ALL);
ini_set('display_errors', 1);

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$conn = getDBConnection();

$user_id = (int) $_SESSION['user_id'];
$user_name = $_SESSION['username'] ?? 'User';
$admin_email = defined('ADMIN_EMAIL') ? ADMIN_EMAIL : 'aman.lifea5@outlook.com';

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
    'credits' => 0,
    'profile_photo' => ''
];

$total_credits = 0;
$user_email = '';
$tickets = [];
$selected_ticket = null;
$ticket_replies = [];
$selected_ticket_id = (int)($_GET['ticket_id'] ?? 0);

$priority_filter = trim($_GET['priority'] ?? '');
$date_filter = trim($_GET['date'] ?? '');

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

function getTicketBadgeClass($status) {
    $status = strtolower(trim((string)$status));
    switch ($status) {
        case 'open': return 'warning';
        case 'in progress':
        case 'under review': return 'info';
        case 'resolved': return 'success';
        case 'closed': return 'secondary';
        default: return 'secondary';
    }
}

function getPriorityMeta($priority) {
    $priority = strtolower(trim((string)$priority));
    switch ($priority) {
        case 'low':
            return ['badge' => 'success', 'soft_bg' => '#ecfdf5', 'soft_text' => '#047857', 'border' => '#a7f3d0'];
        case 'medium':
            return ['badge' => 'primary', 'soft_bg' => '#eff6ff', 'soft_text' => '#1d4ed8', 'border' => '#bfdbfe'];
        case 'high':
            return ['badge' => 'warning', 'soft_bg' => '#fff7ed', 'soft_text' => '#c2410c', 'border' => '#fdba74'];
        case 'urgent':
            return ['badge' => 'danger', 'soft_bg' => '#fef2f2', 'soft_text' => '#dc2626', 'border' => '#fca5a5'];
        default:
            return ['badge' => 'secondary', 'soft_bg' => '#f8fafc', 'soft_text' => '#475569', 'border' => '#cbd5e1'];
    }
}

function ensureUploadDir($path) {
    if (!is_dir($path)) {
        mkdir($path, 0777, true);
    }
}

function uploadSupportAttachment($file, $user_id) {
    if (empty($file['name']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['success' => true, 'path' => null, 'error' => ''];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'path' => null, 'error' => 'File upload failed.'];
    }

    $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'txt'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (!in_array($ext, $allowed_extensions, true)) {
        return ['success' => false, 'path' => null, 'error' => 'Only jpg, jpeg, png, webp, gif, pdf, txt files are allowed.'];
    }

    if ($file['size'] > 5 * 1024 * 1024) {
        return ['success' => false, 'path' => null, 'error' => 'File size must be below 5MB.'];
    }

    $upload_dir = __DIR__ . '/uploads/support/' . $user_id;
    ensureUploadDir($upload_dir);

    $file_name = 'att_' . date('Ymd_His') . '_' . rand(1000, 9999) . '.' . $ext;
    $full_path = $upload_dir . '/' . $file_name;
    $db_path = 'uploads/support/' . $user_id . '/' . $file_name;

    if (!move_uploaded_file($file['tmp_name'], $full_path)) {
        return ['success' => false, 'path' => null, 'error' => 'Unable to save uploaded file.'];
    }

    return ['success' => true, 'path' => $db_path, 'error' => ''];
}

function sendSupportMailToAdmin($admin_email, $user_name, $user_email, $subject_line, $body_html) {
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
        $mail->addAddress($admin_email, 'Admin');
        if (!empty($user_email) && filter_var($user_email, FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo($user_email, $user_name);
        }
        $mail->isHTML(true);
        $mail->Subject = $subject_line;
        $mail->Body = $body_html;
        $mail->send();
        return ['sent' => true, 'error' => ''];
    } catch (Exception $e) {
        return ['sent' => false, 'error' => $e->getMessage()];
    }
}

/* FETCH USER WITH PROFILE PHOTO */
$has_profile_photo = columnExists($conn, 'users', 'profile_photo');

$select_user_fields = "name, credits, email";
if ($has_profile_photo) {
    $select_user_fields .= ", profile_photo";
}

$stmt = $conn->prepare("SELECT {$select_user_fields} FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();

if ($has_profile_photo) {
    $stmt->bind_result($db_name, $db_credits, $db_email, $db_profile_photo);
    if ($stmt->fetch()) {
        $user_name = !empty($db_name) ? $db_name : $user_name;
        $total_credits = (float)($db_credits ?? 0);
        $user_email = $db_email ?? '';

        $user['name'] = $db_name ?? '';
        $user['email'] = $db_email ?? '';
        $user['credits'] = (float)($db_credits ?? 0);
        $user['profile_photo'] = $db_profile_photo ?? '';
    }
} else {
    $stmt->bind_result($db_name, $db_credits, $db_email);
    if ($stmt->fetch()) {
        $user_name = !empty($db_name) ? $db_name : $user_name;
        $total_credits = (float)($db_credits ?? 0);
        $user_email = $db_email ?? '';

        $user['name'] = $db_name ?? '';
        $user['email'] = $db_email ?? '';
        $user['credits'] = (float)($db_credits ?? 0);
    }
}
$stmt->close();

/* create ticket */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_ticket') {
    $subject = trim($_POST['subject'] ?? '');
    $priority = trim($_POST['priority'] ?? 'Medium');
    $ticket_message = trim($_POST['message'] ?? '');

    $allowed_priorities = ['Low', 'Medium', 'High', 'Urgent'];
    if (!in_array($priority, $allowed_priorities, true)) {
        $priority = 'Medium';
    }

    if ($subject === '' || $ticket_message === '') {
        $_SESSION['flash_message'] = 'Subject and message are required.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php");
        exit;
    }

    $upload = uploadSupportAttachment($_FILES['attachment'] ?? [], $user_id);
    if (!$upload['success']) {
        $_SESSION['flash_message'] = $upload['error'];
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php");
        exit;
    }

    $ticket_number = 'SUP' . date('YmdHis') . rand(10, 99);
    $status = 'Open';
    $attachment = $upload['path'];

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            INSERT INTO support_tickets
            (user_id, ticket_number, subject, priority, message, attachment, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        $stmt->bind_param("issssss", $user_id, $ticket_number, $subject, $priority, $ticket_message, $attachment, $status);
        $stmt->execute();
        $ticket_id = $stmt->insert_id;
        $stmt->close();

        $stmt = $conn->prepare("
            INSERT INTO support_ticket_replies
            (ticket_id, user_id, admin_id, sender_type, message, attachment, created_at)
            VALUES (?, ?, NULL, 'user', ?, ?, NOW())
        ");
        $stmt->bind_param("iiss", $ticket_id, $user_id, $ticket_message, $attachment);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        sendSupportMailToAdmin(
            $admin_email,
            $user_name,
            $user_email,
            "New Support Ticket - {$ticket_number}",
            "
            <h2>New Support Ticket</h2>
            <p><strong>Ticket:</strong> {$ticket_number}</p>
            <p><strong>User:</strong> " . htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Email:</strong> " . htmlspecialchars($user_email, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Subject:</strong> " . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Priority:</strong> " . htmlspecialchars($priority, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Message:</strong><br>" . nl2br(htmlspecialchars($ticket_message, ENT_QUOTES, 'UTF-8')) . "</p>
            "
        );

        $_SESSION['flash_message'] = 'Support ticket created successfully.';
        $_SESSION['flash_message_type'] = 'success';
        header("Location: support.php?ticket_id=" . $ticket_id);
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        $_SESSION['flash_message'] = 'Failed to create support ticket: ' . $e->getMessage();
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php");
        exit;
    }
}

/* reply ticket */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reply_ticket') {
    $ticket_id = (int)($_POST['ticket_id'] ?? 0);
    $reply_message = trim($_POST['reply_message'] ?? '');

    if ($ticket_id <= 0 || $reply_message === '') {
        $_SESSION['flash_message'] = 'Reply message is required.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php?ticket_id=" . $ticket_id);
        exit;
    }

    $stmt = $conn->prepare("SELECT id, ticket_number, subject, status FROM support_tickets WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $ticket_id, $user_id);
    $stmt->execute();
    $ticket_result = $stmt->get_result();
    $ticket_row = $ticket_result->fetch_assoc();
    $stmt->close();

    if (!$ticket_row) {
        $_SESSION['flash_message'] = 'Ticket not found.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php");
        exit;
    }

    if ($ticket_row['status'] === 'Closed') {
        $_SESSION['flash_message'] = 'Closed ticket cannot be replied to.';
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php?ticket_id=" . $ticket_id);
        exit;
    }

    $upload = uploadSupportAttachment($_FILES['reply_attachment'] ?? [], $user_id);
    if (!$upload['success']) {
        $_SESSION['flash_message'] = $upload['error'];
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php?ticket_id=" . $ticket_id);
        exit;
    }

    $attachment = $upload['path'];

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            INSERT INTO support_ticket_replies
            (ticket_id, user_id, admin_id, sender_type, message, attachment, created_at)
            VALUES (?, ?, NULL, 'user', ?, ?, NOW())
        ");
        $stmt->bind_param("iiss", $ticket_id, $user_id, $reply_message, $attachment);
        $stmt->execute();
        $stmt->close();

        $new_status = ($ticket_row['status'] === 'Resolved') ? 'Open' : $ticket_row['status'];
        $stmt = $conn->prepare("UPDATE support_tickets SET status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("si", $new_status, $ticket_id);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        sendSupportMailToAdmin(
            $admin_email,
            $user_name,
            $user_email,
            "New Reply on Ticket - " . $ticket_row['ticket_number'],
            "
            <h2>New Ticket Reply</h2>
            <p><strong>Ticket:</strong> " . htmlspecialchars($ticket_row['ticket_number'], ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>User:</strong> " . htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Subject:</strong> " . htmlspecialchars($ticket_row['subject'], ENT_QUOTES, 'UTF-8') . "</p>
            <p><strong>Reply:</strong><br>" . nl2br(htmlspecialchars($reply_message, ENT_QUOTES, 'UTF-8')) . "</p>
            "
        );

        $_SESSION['flash_message'] = 'Reply sent successfully.';
        $_SESSION['flash_message_type'] = 'success';
        header("Location: support.php?ticket_id=" . $ticket_id);
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        $_SESSION['flash_message'] = 'Failed to send reply: ' . $e->getMessage();
        $_SESSION['flash_message_type'] = 'danger';
        header("Location: support.php?ticket_id=" . $ticket_id);
        exit;
    }
}

/* close ticket by user */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'close_ticket') {
    $ticket_id = (int)($_POST['ticket_id'] ?? 0);

    $stmt = $conn->prepare("UPDATE support_tickets SET status = 'Closed', updated_at = NOW() WHERE id = ? AND user_id = ?");
    $stmt->bind_param("ii", $ticket_id, $user_id);
    if ($stmt->execute()) {
        $_SESSION['flash_message'] = 'Ticket closed successfully.';
        $_SESSION['flash_message_type'] = 'success';
    } else {
        $_SESSION['flash_message'] = 'Failed to close ticket.';
        $_SESSION['flash_message_type'] = 'danger';
    }
    $stmt->close();

    header("Location: support.php?ticket_id=" . $ticket_id);
    exit;
}

/* fetch tickets with filter */
$sql = "
    SELECT id, ticket_number, subject, priority, status, created_at, updated_at
    FROM support_tickets
    WHERE user_id = ?
";
$types = "i";
$params = [$user_id];

if ($priority_filter !== '') {
    $sql .= " AND priority = ?";
    $types .= "s";
    $params[] = $priority_filter;
}
if ($date_filter !== '') {
    $sql .= " AND DATE(created_at) = ?";
    $types .= "s";
    $params[] = $date_filter;
}
$sql .= " ORDER BY updated_at DESC, id DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $tickets[] = $row;
}
$stmt->close();

if ($selected_ticket_id <= 0 && !empty($tickets)) {
    $selected_ticket_id = (int)$tickets[0]['id'];
}

if ($selected_ticket_id > 0) {
    $stmt = $conn->prepare("
        SELECT id, ticket_number, subject, priority, message, attachment, status, created_at, updated_at
        FROM support_tickets
        WHERE id = ? AND user_id = ?
    ");
    $stmt->bind_param("ii", $selected_ticket_id, $user_id);
    $stmt->execute();
    $ticket_result = $stmt->get_result();
    $selected_ticket = $ticket_result->fetch_assoc();
    $stmt->close();

    if ($selected_ticket) {
        $stmt = $conn->prepare("
            SELECT id, ticket_id, user_id, admin_id, sender_type, message, attachment, created_at
            FROM support_ticket_replies
            WHERE ticket_id = ?
            ORDER BY id ASC
        ");
        $stmt->bind_param("i", $selected_ticket_id);
        $stmt->execute();
        $replies_result = $stmt->get_result();
        while ($row = $replies_result->fetch_assoc()) {
            $ticket_replies[] = $row;
        }
        $stmt->close();
    }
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
    <title>Support | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/icons.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/app.min.css" rel="stylesheet" type="text/css" />

    <style>
        .startbar .brand .logo-lg { transition:.3s; margin-left:0; height:auto; width:80%; margin-top:26px; }
        body[data-sidebar-size=collapsed] .startbar:not(:hover) .brand { padding:15px !important; width:100px !important; }
        body[data-sidebar-size=collapsed] .startbar:not(:hover) .brand .logo .logo-sm { display:inline-block; height:50px; }
        .soft-card { border:0; border-radius:20px; box-shadow:0 12px 28px rgba(15,23,42,0.07); }
        .metric-icon { width:52px; height:52px; display:inline-flex; align-items:center; justify-content:center; border-radius:14px; font-size:22px; }
        .ticket-list { max-height:760px; overflow-y:auto; }
        .ticket-item { display:block; text-decoration:none; color:inherit; padding:14px; border-radius:16px; border:1px solid #edf2f7; margin-bottom:10px; transition:.2s; }
        .ticket-item:hover, .ticket-item.active { transform:translateY(-1px); box-shadow:0 8px 20px rgba(15,23,42,.06); }
        .ticket-subject { font-weight:700; color:#111827; }
        .chat-wrap { background:#f8fafc; border:1px solid #e5e7eb; border-radius:18px; padding:14px; }
        .chat-header-note { background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; padding:10px 14px; border-radius:14px; font-weight:600; margin-bottom:14px; }
        .chat-box { max-height:420px; overflow-y:auto; padding-right:4px; }
        .chat-msg { max-width:80%; padding:14px 16px; border-radius:18px; margin-bottom:14px; position:relative; }
        .chat-user { background:linear-gradient(135deg,#2563eb 0%,#1d4ed8 100%); color:#fff; margin-left:auto; border-bottom-right-radius:6px; }
        .chat-admin { background:#fff; color:#111827; border:1px solid #e5e7eb; margin-right:auto; border-bottom-left-radius:6px; }
        .attach-link { font-size:13px; display:inline-block; margin-top:8px; text-decoration:underline; }
        .reply-card { background:#fff; border:1px solid #e5e7eb; border-radius:18px; padding:16px; }
        textarea.form-control { min-height:120px; }
        .priority-pill { display:inline-flex; align-items:center; padding:6px 10px; border-radius:999px; font-size:12px; font-weight:700; border:1px solid transparent; }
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
        @media (max-width:1199.98px) {
            body[data-sidebar-size=default] .brand .logo .logo-lg { width:100%; }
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
                        <h4 class="page-title">Support Center</h4>
                        <div>
                            <ol class="breadcrumb mb-0">
                                <li class="breadcrumb-item"><a href="#">35DollarSeo</a></li>
                                <li class="breadcrumb-item"><a href="dashboard.php">Indexer Dashboard</a></li>
                                <li class="breadcrumb-item active">Support</li>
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
                <div class="col-lg-4">
                    <div class="card soft-card mb-3">
                        <div class="card-header">
                            <h4 class="card-title mb-0">Create New Ticket</h4>
                        </div>
                        <div class="card-body pt-3">
                            <form method="POST" action="support.php" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="create_ticket">

                                <div class="mb-3">
                                    <label class="form-label">Subject</label>
                                    <input type="text" name="subject" class="form-control" required>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Priority</label>
                                    <select name="priority" class="form-select">
                                        <option value="Low">Low</option>
                                        <option value="Medium" selected>Medium</option>
                                        <option value="High">High</option>
                                        <option value="Urgent">Urgent</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Message</label>
                                    <textarea name="message" class="form-control" required></textarea>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Screenshot / Attachment</label>
                                    <input type="file" name="attachment" class="form-control" accept=".jpg,.jpeg,.png,.webp,.gif,.pdf,.txt">
                                    <small class="text-muted">Allowed: jpg, png, webp, gif, pdf, txt. Max 5MB</small>
                                </div>

                                <button type="submit" class="btn btn-primary">
                                    <i class="iconoir-send-mail me-1"></i> Create Ticket
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="card soft-card">
                        <div class="card-header">
                            <form method="GET" action="support.php">
                                <div class="row g-2">
                                    <div class="col-6">
                                        <label class="form-label mb-1">Priority</label>
                                        <select name="priority" class="form-select form-select-sm">
                                            <option value="">All</option>
                                            <option value="Low" <?php echo ($priority_filter === 'Low') ? 'selected' : ''; ?>>Low</option>
                                            <option value="Medium" <?php echo ($priority_filter === 'Medium') ? 'selected' : ''; ?>>Medium</option>
                                            <option value="High" <?php echo ($priority_filter === 'High') ? 'selected' : ''; ?>>High</option>
                                            <option value="Urgent" <?php echo ($priority_filter === 'Urgent') ? 'selected' : ''; ?>>Urgent</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label mb-1">Date</label>
                                        <input type="date" name="date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($date_filter); ?>">
                                    </div>
                                    <div class="col-12 d-flex gap-2 mt-2">
                                        <button type="submit" class="btn btn-primary btn-sm w-100">Filter</button>
                                        <a href="support.php" class="btn btn-outline-secondary btn-sm">Reset</a>
                                    </div>
                                </div>
                            </form>
                        </div>
                        <div class="card-body p-2 ticket-list">
                            <?php if (!empty($tickets)): ?>
                                <?php foreach ($tickets as $ticket): ?>
                                    <?php $priorityMeta = getPriorityMeta($ticket['priority']); ?>
                                    <a href="support.php?ticket_id=<?php echo (int)$ticket['id']; ?>&priority=<?php echo urlencode($priority_filter); ?>&date=<?php echo urlencode($date_filter); ?>"
                                       class="ticket-item <?php echo ($selected_ticket_id === (int)$ticket['id']) ? 'active' : ''; ?>"
                                       style="background:<?php echo $priorityMeta['soft_bg']; ?>; border-color:<?php echo $priorityMeta['border']; ?>;">
                                        <div class="d-flex justify-content-between align-items-start gap-2">
                                            <div>
                                                <div class="ticket-subject"><?php echo htmlspecialchars($ticket['subject']); ?></div>
                                                <div class="text-muted fs-12"><?php echo htmlspecialchars($ticket['ticket_number']); ?></div>
                                            </div>
                                            <span class="badge bg-<?php echo getTicketBadgeClass($ticket['status']); ?>-subtle text-<?php echo getTicketBadgeClass($ticket['status']); ?>">
                                                <?php echo htmlspecialchars($ticket['status']); ?>
                                            </span>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center mt-2">
                                            <span class="priority-pill"
                                                  style="background:<?php echo $priorityMeta['soft_bg']; ?>; color:<?php echo $priorityMeta['soft_text']; ?>; border-color:<?php echo $priorityMeta['border']; ?>;">
                                                <?php echo htmlspecialchars($ticket['priority']); ?>
                                            </span>
                                            <small class="text-muted"><?php echo date("d M Y", strtotime($ticket['updated_at'])); ?></small>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="p-3 text-muted">No tickets found.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="col-lg-8">
                    <?php if ($selected_ticket): ?>
                        <?php $priorityMeta = getPriorityMeta($selected_ticket['priority']); ?>
                        <div class="card soft-card">
                            <div class="card-header">
                                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                                    <div>
                                        <h4 class="card-title mb-1"><?php echo htmlspecialchars($selected_ticket['subject']); ?></h4>
                                        <div class="text-muted">
                                            <?php echo htmlspecialchars($selected_ticket['ticket_number']); ?> •
                                            Priority:
                                            <span class="priority-pill"
                                                  style="background:<?php echo $priorityMeta['soft_bg']; ?>; color:<?php echo $priorityMeta['soft_text']; ?>; border-color:<?php echo $priorityMeta['border']; ?>;">
                                                <?php echo htmlspecialchars($selected_ticket['priority']); ?>
                                            </span>
                                            • Created: <?php echo date("d M Y, h:i A", strtotime($selected_ticket['created_at'])); ?>
                                        </div>
                                    </div>

                                    <div class="d-flex gap-2">
                                        <span class="badge bg-<?php echo getTicketBadgeClass($selected_ticket['status']); ?>-subtle text-<?php echo getTicketBadgeClass($selected_ticket['status']); ?> fs-13 px-3 py-2">
                                            <?php echo htmlspecialchars($selected_ticket['status']); ?>
                                        </span>

                                        <?php if ($selected_ticket['status'] !== 'Closed'): ?>
                                            <form method="POST" action="support.php?ticket_id=<?php echo (int)$selected_ticket['id']; ?>">
                                                <input type="hidden" name="action" value="close_ticket">
                                                <input type="hidden" name="ticket_id" value="<?php echo (int)$selected_ticket['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm">Close Ticket</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>

                            <div class="card-body">
                                <div class="chat-wrap">
                                    <div class="chat-header-note">
                                        We will resolve your ticket in 24h
                                    </div>

                                    <div class="chat-box mb-3">
                                        <?php if (!empty($ticket_replies)): ?>
                                            <?php foreach ($ticket_replies as $reply): ?>
                                                <?php $is_user = ($reply['sender_type'] === 'user'); ?>
                                                <div class="chat-msg <?php echo $is_user ? 'chat-user' : 'chat-admin'; ?>">
                                                    <div class="fw-semibold mb-1"><?php echo $is_user ? 'You' : 'Admin'; ?></div>
                                                    <div><?php echo nl2br(htmlspecialchars($reply['message'])); ?></div>

                                                    <?php if (!empty($reply['attachment']) && file_exists(__DIR__ . '/' . $reply['attachment'])): ?>
                                                        <a class="attach-link <?php echo $is_user ? 'text-white' : ''; ?>" href="<?php echo htmlspecialchars($reply['attachment']); ?>" target="_blank">
                                                            View Attachment
                                                        </a>
                                                    <?php endif; ?>

                                                    <div class="mt-2 fs-12 <?php echo $is_user ? 'text-white-50' : 'text-muted'; ?>">
                                                        <?php echo date("d M Y, h:i A", strtotime($reply['created_at'])); ?>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div class="text-muted">No conversation found.</div>
                                        <?php endif; ?>
                                    </div>

                                    <?php if ($selected_ticket['status'] !== 'Closed'): ?>
                                        <div class="reply-card">
                                            <form method="POST" action="support.php?ticket_id=<?php echo (int)$selected_ticket['id']; ?>" enctype="multipart/form-data">
                                                <input type="hidden" name="action" value="reply_ticket">
                                                <input type="hidden" name="ticket_id" value="<?php echo (int)$selected_ticket['id']; ?>">

                                                <div class="mb-3">
                                                    <label class="form-label">Reply</label>
                                                    <textarea name="reply_message" class="form-control" placeholder="Write your reply..." required></textarea>
                                                </div>

                                                <div class="mb-3">
                                                    <label class="form-label">Screenshot / Attachment</label>
                                                    <input type="file" name="reply_attachment" class="form-control" accept=".jpg,.jpeg,.png,.webp,.gif,.pdf,.txt">
                                                </div>

                                                <button type="submit" class="btn btn-primary">
                                                    <i class="iconoir-send-mail me-1"></i> Send Reply
                                                </button>
                                            </form>
                                        </div>
                                    <?php else: ?>
                                        <div class="alert alert-secondary mb-0">This ticket is closed. You cannot reply now.</div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="card soft-card">
                            <div class="card-body p-5 text-center text-muted">
                                Select a ticket from the left side or create a new one.
                            </div>
                        </div>
                    <?php endif; ?>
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
                                        Developed <i class="iconoir-heart-solid text-danger align-middle"></i> by Aman Srivastava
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
</body>
</html>