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
    <title>Bulk Index Checker | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta content="35DollarSeo Indexer Dashboard" name="description" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />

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
        .soft-card {
            border: 0;
            border-radius: 18px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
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
        .paddingmode {
            padding: 65px 40px;
        }
        .topbar-avatar-circle {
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
        .checker-textarea {
            min-height: 220px;
            resize: vertical;
            border-radius: 16px;
            border: 1px solid #dbe2ea;
            padding: 16px;
        }
        .checker-textarea:focus {
            border-color: #1d4ed8;
            box-shadow: none;
        }
        .metric-box {
            border-radius: 18px;
            border: 0;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
        }
        .metric-icon-wrap {
            width: 46px;
            height: 46px;
            border-radius: 14px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
        }
        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 120px;
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .status-waiting {
            background: #f3f4f6;
            color: #374151;
        }
        .status-checking {
            background: #dbeafe;
            color: #1d4ed8;
        }
        .status-indexed {
            background: #d1e7dd;
            color: #0f5132;
        }
        .status-not-indexed {
            background: #f8d7da;
            color: #842029;
        }
        .status-error {
            background: #ffe5d0;
            color: #9a3412;
        }
        .progress-shell {
            width: 100%;
            height: 14px;
            background: #fff;
            border-radius: 999px;
            overflow: hidden;
        }
        .progress-fill {
            height: 100%;
            width: 0%;
            background: #2fb92fbd;
            transition: width .3s ease;
        }
        .table thead th {
            white-space: nowrap;
        }
        .small-muted {
            font-size: 13px;
            color: #6b7280;
        }
        .live-note {
            font-size: 12px;
            color: #64748b;
        }
        .export-btns .btn {
            margin-right: 8px;
            margin-bottom: 8px;
        }
        @media (max-width: 991px) {
            .metric-col {
                width: 50% !important;
            }
        }
        @media (max-width: 575px) {
            .metric-col {
                width: 100% !important;
            }
        }
    </style>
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
                            <h4 class="page-title">Bulk Index Checker</h4>
                            <div>
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="#">35DollarSeo</a></li>
                                    <li class="breadcrumb-item active">Index Checker</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card soft-card indexer-hero mb-4">
                    <div class="card-body paddingmode position-relative">
                        <div class="row align-items-center">
                            <div class="col-lg-8">
                                <h3 class="text-white fw-semibold fs-20 lh-base mb-2">
                                    Check bulk URLs and export the final results
                                </h3>
                                <p class="text-white-50 mb-3">
                                    URLs table me load hongi, live check hongi, aur phir tum CSV export kar sakte ho.
                                </p>
                                <div class="d-flex flex-wrap gap-2">
                                    <button class="btn btn-primary" id="startBtnTop" type="button">Start Checking</button>
                                    <button class="btn btn-light" id="clearBtnTop" type="button">Clear List</button>
                                </div>
                            </div>
                            <div class="col-lg-4 mt-4 mt-lg-0">
                                <div class="bg-white bg-opacity-10 rounded-4 p-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="text-white-50">Progress</span>
                                        <span class="text-white fw-semibold" id="progressPercentText">0%</span>
                                    </div>
                                    <div class="progress-shell">
                                        <div class="progress-fill" id="progressFill"></div>
                                    </div>
                                    <div class="small text-white-50 mt-2" id="progressText">0 / 0 checked</div>
                                </div>
                            </div>
                        </div>
                    </div>
					
                </div>

                <div class="row mt-1">
                    <div class="col-md-6 metric-col" style="width:20%;">
                        <div class="card metric-box">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Total URLs</p>
                                        <h4 class="mt-2 mb-0 fw-medium" id="totalCount">0</h4>
                                    </div>
                                    <div class="metric-icon-wrap bg-primary-subtle text-primary">
                                        <i class="iconoir-link"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 metric-col" style="width:20%;">
                        <div class="card metric-box">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Checked</p>
                                        <h4 class="mt-2 mb-0 fw-medium" id="checkedCount">0</h4>
                                    </div>
                                    <div class="metric-icon-wrap bg-info-subtle text-info">
                                        <i class="iconoir-eye"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 metric-col" style="width:20%;">
                        <div class="card metric-box">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Indexed</p>
                                        <h4 class="mt-2 mb-0 fw-medium" id="indexedCount">0</h4>
                                    </div>
                                    <div class="metric-icon-wrap bg-success-subtle text-success">
                                        <i class="iconoir-check-circle"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 metric-col" style="width:20%;">
                        <div class="card metric-box">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Not Indexed</p>
                                        <h4 class="mt-2 mb-0 fw-medium" id="notIndexedCount">0</h4>
                                    </div>
                                    <div class="metric-icon-wrap bg-danger-subtle text-danger">
                                        <i class="iconoir-xmark-circle"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6 metric-col" style="width:20%;">
                        <div class="card metric-box">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <p class="text-muted text-uppercase mb-0 fw-normal fs-13">Errors</p>
                                        <h4 class="mt-2 mb-0 fw-medium" id="errorCount">0</h4>
                                    </div>
                                    <div class="metric-icon-wrap" style="background:#fff4e5;color:#9a3412;">
                                        <i class="iconoir-warning-triangle"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
<div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Paste URLs</h4>
                            </div>
                            <div class="card-body pt-3">
                                <textarea id="urlsInput" class="form-control checker-textarea" placeholder="https://example.com/page-1
https://example.com/page-2
https://example.com/page-3"></textarea>

                                <div class="gap-2 mt-3" style="display:flex;">
                                    <button class="btn btn-primary" id="startBtn" type="button">
                                        <i class="iconoir-play-solid me-1"></i> Start Checking
                                    </button>
                                    <button class="btn btn-outline-secondary" id="clearBtn" type="button">
                                        <i class="iconoir-trash me-1"></i> Clear
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="card soft-card">
                            <div class="card-header">
                                <div class="row align-items-center">
                                    <div class="col">
                                        <h4 class="card-title mb-0">Live Results</h4>
                                    </div>
                                </div>
                            </div>

                            <div class="card-body pt-3">
                                <div class="export-btns mb-3">
                                    <button class="btn btn-outline-primary btn-sm" id="exportAllBtn" type="button">Export All CSV</button>
                                    <button class="btn btn-outline-success btn-sm" id="exportIndexedBtn" type="button">Export Indexed CSV</button>
                                    <button class="btn btn-outline-danger btn-sm" id="exportNotIndexedBtn" type="button">Export Not Indexed CSV</button>
                                    <button class="btn btn-outline-warning btn-sm" id="exportErrorsBtn" type="button">Export Errors CSV</button>
                                </div>

                                <div class="table-responsive">
                                    <table class="table mb-0 align-middle">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width:70px;">#</th>
                                                <th>URL</th>
                                                <th style="width:170px;">Live Status</th>
                                                <th style="width:260px;">Details</th>
                                            </tr>
                                        </thead>
                                        <tbody id="resultsBody">
                                            <tr>
                                                <td colspan="4" class="text-center text-muted py-4">No URLs loaded yet.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
							</div>
                <div class="row mt-3">
                    <div class="col-lg-4">
                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Live Monitor</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="text-muted">Current Action</span>
                                    <span class="fw-semibold" id="currentAction">Idle</span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="text-muted">Current Row</span>
                                    <span class="fw-semibold" id="currentRow">-</span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="text-muted">State</span>
                                    <span class="badge bg-secondary-subtle text-secondary" id="runState">Ready</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-8">
                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Usage Tips</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <div class="border rounded-3 p-3 h-100">
                                            <h6 class="mb-2">1. Paste Full URLs</h6>
                                            <p class="text-muted mb-0">Best accuracy ke liye full page URLs hi use karo.</p>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="border rounded-3 p-3 h-100">
                                            <h6 class="mb-2">2. Watch Live Status</h6>
                                            <p class="text-muted mb-0">Har row ka result clearly alag status badge me dikhega.</p>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="border rounded-3 p-3 h-100">
                                            <h6 class="mb-2">3. Export Results</h6>
                                            <p class="text-muted mb-0">Check hone ke baad filtered CSV export kar sakte ho.</p>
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
                                        <span class="text-muted d-none d-sm-inline-block float-end">Bulk Index Checker</span>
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
        const urlsInput = document.getElementById('urlsInput');
        const resultsBody = document.getElementById('resultsBody');
        const startBtn = document.getElementById('startBtn');
        const startBtnTop = document.getElementById('startBtnTop');
        const clearBtn = document.getElementById('clearBtn');
        const clearBtnTop = document.getElementById('clearBtnTop');

        const exportAllBtn = document.getElementById('exportAllBtn');
        const exportIndexedBtn = document.getElementById('exportIndexedBtn');
        const exportNotIndexedBtn = document.getElementById('exportNotIndexedBtn');
        const exportErrorsBtn = document.getElementById('exportErrorsBtn');

        const totalCount = document.getElementById('totalCount');
        const checkedCount = document.getElementById('checkedCount');
        const indexedCount = document.getElementById('indexedCount');
        const notIndexedCount = document.getElementById('notIndexedCount');
        const errorCount = document.getElementById('errorCount');
        const currentAction = document.getElementById('currentAction');
        const currentRow = document.getElementById('currentRow');
        const runState = document.getElementById('runState');
        const progressFill = document.getElementById('progressFill');
        const progressText = document.getElementById('progressText');
        const progressPercentText = document.getElementById('progressPercentText');

        let counters = {
            total: 0,
            checked: 0,
            indexed: 0,
            notIndexed: 0,
            errors: 0
        };

        let isRunning = false;
        let checkedResults = [];

        function escapeHtml(str) {
            return String(str)
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        }

        function resetCounters() {
            counters = {
                total: 0,
                checked: 0,
                indexed: 0,
                notIndexed: 0,
                errors: 0
            };
            checkedResults = [];
            renderSummary();
        }

        function renderSummary() {
            totalCount.textContent = counters.total;
            checkedCount.textContent = counters.checked;
            indexedCount.textContent = counters.indexed;
            notIndexedCount.textContent = counters.notIndexed;
            errorCount.textContent = counters.errors;

            const percent = counters.total > 0
                ? Math.round((counters.checked / counters.total) * 100)
                : 0;

            progressFill.style.width = percent + '%';
            progressText.textContent = `${counters.checked} / ${counters.total} checked`;
            progressPercentText.textContent = percent + '%';
        }

        function setRunState(text, type) {
            runState.textContent = text;
            runState.className = 'badge';

            if (type === 'running') {
                runState.classList.add('bg-primary-subtle', 'text-primary');
            } else if (type === 'done') {
                runState.classList.add('bg-success-subtle', 'text-success');
            } else {
                runState.classList.add('bg-secondary-subtle', 'text-secondary');
            }
        }

        function buildTable(urls) {
            counters.total = urls.length;
            renderSummary();

            let rows = '';

            urls.forEach((url, index) => {
                rows += `
                    <tr id="row-${index}">
                        <td>${index + 1}</td>
                        <td class="fw-medium">${escapeHtml(url)}</td>
                        <td id="status-${index}">
                            <span class="status-badge status-waiting">Queued</span>
                        </td>
                        <td id="message-${index}" class="text-muted">Waiting to start...</td>
                    </tr>
                `;
            });

            resultsBody.innerHTML = rows;
        }

        function setRowStatus(index, label, className) {
            const statusCell = document.getElementById('status-' + index);
            if (!statusCell) return;
            statusCell.innerHTML = `<span class="status-badge ${className}">${escapeHtml(label)}</span>`;
        }

        function setRowMessage(index, message) {
            const messageCell = document.getElementById('message-' + index);
            if (!messageCell) return;
            messageCell.textContent = message;
        }

        function setButtonsDisabled(disabled) {
            startBtn.disabled = disabled;
            startBtnTop.disabled = disabled;
        }

        function pushOrUpdateResult(index, url, status, details) {
            const existingIndex = checkedResults.findIndex(item => item.index === index);

            const rowData = {
                index: index,
                url: url,
                status: status,
                details: details
            };

            if (existingIndex !== -1) {
                checkedResults[existingIndex] = rowData;
            } else {
                checkedResults.push(rowData);
            }
        }

        async function checkSingleUrl(url, index) {
            currentAction.textContent = 'Checking';
            currentRow.textContent = '#' + (index + 1);
            setRowStatus(index, 'Checking...', 'status-checking');
            setRowMessage(index, 'Checking index status...');

            const formData = new FormData();
            formData.append('url', url);

            try {
                const response = await fetch('single-check.php', {
                    method: 'POST',
                    body: formData
                });

                const data = await response.json();
                counters.checked++;

                if (!data.success || !data.result) {
                    counters.errors++;
                    setRowStatus(index, 'Error', 'status-error');
                    setRowMessage(index, data.message || 'Unknown error');
                    pushOrUpdateResult(index, url, 'Error', data.message || 'Unknown error');
                    renderSummary();
                    return;
                }

                const result = data.result;
                const status = result.status || 'Error';
                const details = result.message || '-';

                if (status === 'Indexed') {
                    counters.indexed++;
                    setRowStatus(index, 'Indexed', 'status-indexed');
                } else if (status === 'Not Indexed') {
                    counters.notIndexed++;
                    setRowStatus(index, 'Not Indexed', 'status-not-indexed');
                } else {
                    counters.errors++;
                    setRowStatus(index, 'Error', 'status-error');
                }

                setRowMessage(index, details);
                pushOrUpdateResult(index, url, status, details);
                renderSummary();

            } catch (error) {
                counters.checked++;
                counters.errors++;
                const errMsg = 'Request failed: ' + error.message;
                setRowStatus(index, 'Error', 'status-error');
                setRowMessage(index, errMsg);
                pushOrUpdateResult(index, url, 'Error', errMsg);
                renderSummary();
            }
        }

        async function startChecking() {
            if (isRunning) return;

            const rawUrls = urlsInput.value.trim();

            if (!rawUrls) {
                alert('Please enter at least one URL');
                return;
            }

            const urls = rawUrls
                .split(/\r\n|\r|\n/)
                .map(item => item.trim())
                .filter(item => item !== '');

            const uniqueUrls = [...new Set(urls)];

            if (uniqueUrls.length === 0) {
                alert('Please enter valid URLs');
                return;
            }

            isRunning = true;
            setButtonsDisabled(true);
            resetCounters();
            buildTable(uniqueUrls);
            currentAction.textContent = 'Starting';
            currentRow.textContent = '-';
            setRunState('Running', 'running');

            for (let i = 0; i < uniqueUrls.length; i++) {
                await checkSingleUrl(uniqueUrls[i], i);
            }

            currentAction.textContent = 'Completed';
            currentRow.textContent = '-';
            setRunState('Completed', 'done');
            setButtonsDisabled(false);
            isRunning = false;
        }

        function clearAll() {
            if (isRunning) return;

            urlsInput.value = '';
            resultsBody.innerHTML = `
                <tr>
                    <td colspan="4" class="text-center text-muted py-4">No URLs loaded yet.</td>
                </tr>
            `;
            resetCounters();
            currentAction.textContent = 'Idle';
            currentRow.textContent = '-';
            setRunState('Ready', 'idle');
        }

        function convertToCsv(rows) {
            const headers = ['URL', 'Status', 'Details'];
            const csvRows = [headers];

            rows.forEach(item => {
                csvRows.push([
                    item.url || '',
                    item.status || '',
                    item.details || ''
                ]);
            });

            return csvRows.map(row =>
                row.map(value => {
                    const str = String(value).replace(/"/g, '""');
                    return `"${str}"`;
                }).join(',')
            ).join('\n');
        }

        function downloadCsv(filename, rows) {
            if (!rows || rows.length === 0) {
                alert('No data available for export');
                return;
            }

            const csvContent = convertToCsv(rows);
            const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);

            const link = document.createElement('a');
            link.href = url;
            link.setAttribute('download', filename);
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);

            URL.revokeObjectURL(url);
        }

        exportAllBtn.addEventListener('click', function() {
            downloadCsv('all-results.csv', checkedResults);
        });

        exportIndexedBtn.addEventListener('click', function() {
            const filtered = checkedResults.filter(item => item.status === 'Indexed');
            downloadCsv('indexed-results.csv', filtered);
        });

        exportNotIndexedBtn.addEventListener('click', function() {
            const filtered = checkedResults.filter(item => item.status === 'Not Indexed');
            downloadCsv('not-indexed-results.csv', filtered);
        });

        exportErrorsBtn.addEventListener('click', function() {
            const filtered = checkedResults.filter(item => item.status === 'Error');
            downloadCsv('error-results.csv', filtered);
        });

        startBtn.addEventListener('click', startChecking);
        startBtnTop.addEventListener('click', startChecking);
        clearBtn.addEventListener('click', clearAll);
        clearBtnTop.addEventListener('click', clearAll);

        resetCounters();
        setRunState('Ready', 'idle');
    </script>
</body>
</html>