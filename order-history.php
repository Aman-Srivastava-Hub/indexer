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

$total_credits = 0;
$user_email = '';
$order_history = [];

$total_orders = 0;
$pending_orders = 0;
$under_processing_orders = 0;
$completed_orders = 0;

// Filters
$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status'] ?? '');
$date_from = trim($_GET['date_from'] ?? '');
$date_to = trim($_GET['date_to'] ?? '');

$status_options = ['Pending', 'Under Processing', 'Complete'];

$user = [
    'name' => '',
    'email' => '',
    'credits' => 0,
    'profile_photo' => ''
];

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

$profile_photo_url = '';
if (!empty($user['profile_photo']) && file_exists(__DIR__ . '/' . $user['profile_photo'])) {
    $profile_photo_url = $user['profile_photo'];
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

/* SUMMARY CARDS LOGIC */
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

/* MAIN QUERY WITH WORKING FILTERS */
$sql = "
    SELECT id, order_number, batch_name, service_name, quantity, urls_count, required_credits, amount, status, estimated_minutes, estimated_complete_at, completed_at, created_at, updated_at, file_path
    FROM orders
    WHERE user_id = ?
";

$types = "i";
$params = [$user_id];

if ($search !== '') {
    $sql .= " AND (
        order_number LIKE ?
        OR batch_name LIKE ?
        OR service_name LIKE ?
        OR status LIKE ?
    )";
    $like = '%' . $search . '%';
    $types .= "ssss";
    array_push($params, $like, $like, $like, $like);
}

if ($status_filter !== '') {
    $sql .= " AND (
        CASE
            WHEN LOWER(TRIM(COALESCE(status, ''))) = 'pending' THEN 'Pending'
            WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('under processing', 'processing', 'in progress', 'under_process') THEN 'Under Processing'
            WHEN LOWER(TRIM(COALESCE(status, ''))) IN ('complete', 'completed', 'success', 'done') THEN 'Complete'
            ELSE 'Pending'
        END
    ) = ?";
    $types .= "s";
    $params[] = $status_filter;
}

if ($date_from !== '') {
    $sql .= " AND DATE(created_at) >= ?";
    $types .= "s";
    $params[] = $date_from;
}

if ($date_to !== '') {
    $sql .= " AND DATE(created_at) <= ?";
    $types .= "s";
    $params[] = $date_to;
}

$sql .= " ORDER BY id DESC";

$stmt = $conn->prepare($sql);

if ($stmt) {
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $row['status'] = normalizeOrderStatus($row['status'] ?? 'Pending');
        $order_history[] = $row;
    }
    $stmt->close();
} else {
    die("Query prepare failed: " . $conn->error);
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">
<head>
    <meta charset="utf-8" />
    <title>Order History | 35DollarSeo - Indexer</title>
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
            padding:80px 40px;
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
        .table thead th {
            white-space: nowrap;
        }
        @media (max-width: 1199.98px) {
            body[data-sidebar-size=default] .brand .logo .logo-lg {
                width: 100%;
            }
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
                            <h4 class="page-title">Order History</h4>
                            <div>
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="#">35DollarSeo</a></li>
                                    <li class="breadcrumb-item"><a href="dashboard.php">Indexer Dashboard</a></li>
                                    <li class="breadcrumb-item active">Order History</li>
                                </ol>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-8">
                        <div class="card highlight-box">
                            <div class="card-body paddingmode">
                                <h3 class="text-white fw-semibold fs-20 lh-base mb-2">
                                    Track all your indexing orders
                                </h3>
                                <p class="text-white-50 mb-3">
                                    View current status, download CSV files, and monitor ETA for all submitted orders.
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="card soft-card">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <span class="fs-16 fw-semibold">Available Credits</span>
                                        <h2 class="my-2 fs-24 fw-semibold"><?php echo number_format($total_credits, 2); ?></h2>
                                        <p class="mb-3 text-muted fw-semibold">
                                            Create new orders using your available balance.
                                        </p>
                                    </div>
                                    <div class="metric-icon bg-primary-subtle text-primary">
                                        <i class="iconoir-wallet"></i>
                                    </div>
                                </div>
                                <a href="new-order.php" class="btn btn-soft-primary">New Order</a>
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

                <div class="card soft-card">
                    <div class="card-header">
                        <form id="filterForm" method="GET" action="order-history.php">
                            <div class="row g-3 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label mb-1">Search</label>
                                    <input type="text" name="search" class="form-control" placeholder="Order, batch, service, status" value="<?php echo htmlspecialchars($search); ?>">
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label mb-1">Status</label>
                                    <select name="status" class="form-select">
                                        <option value="">All Status</option>
                                        <?php foreach ($status_options as $status_option): ?>
                                            <option value="<?php echo htmlspecialchars($status_option); ?>" <?php echo ($status_filter === $status_option) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($status_option); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-2">
                                    <label class="form-label mb-1">Date From</label>
                                    <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>">
                                </div>

                                <div class="col-md-2">
                                    <label class="form-label mb-1">Date To</label>
                                    <input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>">
                                </div>

                                <div class="col-md-2">
                                    <div class="d-flex gap-2">
                                        <button type="submit" class="btn btn-primary w-100">Filter</button>
                                        <a href="order-history.php" class="btn btn-outline-secondary">Reset</a>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div class="card-body pt-0">
                        <div class="table-responsive">
                            <table class="table mb-0 align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>ID</th>
                                        <th>Order No.</th>
                                        <th>Branch</th>
                                        <th>Service</th>
                                        <th>URLs</th>
                                        <th>Credits</th>
                                        <th>Amount</th>
                                        <th>Status</th>
                                        <th>ETA / Timing</th>
                                        <th>Created</th>
                                        <th>Updated</th>
                                        <th>File</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($order_history)): ?>
                                        <?php foreach ($order_history as $order): ?>
                                            <tr>
                                                <td><?php echo (int)$order['id']; ?></td>
                                                <td><?php echo htmlspecialchars($order['order_number'] ?? 'N/A'); ?></td>
                                                <td><?php echo htmlspecialchars($order['batch_name'] ?? '-'); ?></td>
                                                <td><?php echo htmlspecialchars($order['service_name'] ?? '-'); ?></td>
                                                <td><?php echo (int)($order['urls_count'] ?? 0); ?></td>
                                                <td><?php echo (int)($order['required_credits'] ?? 0); ?></td>
                                                <td>$<?php echo number_format((float)($order['amount'] ?? 0), 2); ?></td>
                                                <td>
                                                    <span class="badge bg-<?php echo getStatusBadgeClass($order['status'] ?? ''); ?>-subtle text-<?php echo getStatusBadgeClass($order['status'] ?? ''); ?>">
                                                        <?php echo htmlspecialchars($order['status'] ?? 'Unknown'); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars(getEtaText($order['status'] ?? '', $order['estimated_complete_at'] ?? null, $order['completed_at'] ?? null)); ?>
                                                </td>
                                                <td>
                                                    <?php
                                                    echo !empty($order['created_at'])
                                                        ? date("d M Y, h:i A", strtotime($order['created_at']))
                                                        : 'N/A';
                                                    ?>
                                                </td>
                                                <td>
                                                    <?php
                                                    echo !empty($order['updated_at'])
                                                        ? date("d M Y, h:i A", strtotime($order['updated_at']))
                                                        : 'N/A';
                                                    ?>
                                                </td>
                                                <td>
                                                    <?php if (!empty($order['file_path']) && file_exists(__DIR__ . '/' . $order['file_path'])): ?>
                                                        <a href="<?php echo htmlspecialchars($order['file_path']); ?>" class="btn btn-sm btn-outline-success" download>
                                                            Download
                                                        </a>
                                                    <?php else: ?>
                                                        <span class="text-muted">N/A</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="12" class="text-center text-muted py-4">No orders found.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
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
window.addEventListener('load', function () {

    fetch('cron/trigger-workers.php')
    .then(response => response.json())
    .then(data => {
        console.log('Workers Triggered');
    })
    .catch(error => {
        console.log(error);
    });

});
</script>
</body>
</html>