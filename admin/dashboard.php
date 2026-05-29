<?php
require_once __DIR__ . '/auth-check.php';

$conn = getAdminDB();

$admin_name  = $_SESSION['admin_name'] ?? 'Admin';
$admin_email = $_SESSION['admin_email'] ?? '';

function tableExists($conn, $table)
{
    $safe = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '{$safe}'");
    return ($res && $res->num_rows > 0);
}

function badgeClass($status)
{
    $status = strtolower(trim((string)$status));

    switch ($status) {
        case 'pending':
            return 'warning';
        case 'under processing':
            return 'danger';
        case 'complete':
            return 'success';
        case 'closed':
            return 'secondary';
        case 'open':
            return 'info';
        default:
            return 'secondary';
    }
}

/* =========================
   DASHBOARD COUNTS
========================= */
$total_users       = 0;
$total_orders      = 0;
$pending_orders    = 0;
$processing_orders = 0;
$complete_orders   = 0;
$total_credits     = 0;
$total_revenue     = 0;

$latest_orders  = [];
$latest_users   = [];
$latest_tickets = [];

/* USERS */
if (tableExists($conn, 'users')) {

    $res = $conn->query("SELECT COUNT(*) total FROM users");
    if ($res) {
        $row = $res->fetch_assoc();
        $total_users = (int)($row['total'] ?? 0);
    }

    $res = $conn->query("SELECT COALESCE(SUM(credits),0) total FROM users");
    if ($res) {
        $row = $res->fetch_assoc();
        $total_credits = (float)($row['total'] ?? 0);
    }

    $res = $conn->query("
        SELECT id,name,email,credits,created_at
        FROM users
        ORDER BY id DESC
        LIMIT 10
    ");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $latest_users[] = $row;
        }
    }
}

/* ORDERS */
if (tableExists($conn, 'orders')) {

    $res = $conn->query("SELECT COUNT(*) total FROM orders");
    if ($res) {
        $row = $res->fetch_assoc();
        $total_orders = (int)($row['total'] ?? 0);
    }

    $res = $conn->query("SELECT COUNT(*) total FROM orders WHERE status='Pending'");
    if ($res) {
        $row = $res->fetch_assoc();
        $pending_orders = (int)($row['total'] ?? 0);
    }

    $res = $conn->query("SELECT COUNT(*) total FROM orders WHERE status='Under Processing'");
    if ($res) {
        $row = $res->fetch_assoc();
        $processing_orders = (int)($row['total'] ?? 0);
    }

    $res = $conn->query("SELECT COUNT(*) total FROM orders WHERE status='Complete'");
    if ($res) {
        $row = $res->fetch_assoc();
        $complete_orders = (int)($row['total'] ?? 0);
    }

    $res = $conn->query("SELECT COALESCE(SUM(amount),0) total FROM orders");
    if ($res) {
        $row = $res->fetch_assoc();
        $total_revenue = (float)($row['total'] ?? 0);
    }

    $res = $conn->query("
        SELECT o.id,o.order_number,o.service_name,o.urls_count,o.amount,o.status,o.created_at,
               u.name user_name
        FROM orders o
        LEFT JOIN users u ON o.user_id=u.id
        ORDER BY o.id DESC
        LIMIT 10
    ");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $latest_orders[] = $row;
        }
    }
}

/* SUPPORT - FIXED TICKET NUMBER */
if (tableExists($conn, 'support_tickets')) {
    $res = $conn->query("
        SELECT 
            COALESCE(NULLIF(st.ticket_id, ''), CONCAT('TKT-', st.id)) AS ticket_id,
            st.subject,
            st.priority,
            st.status,
            u.name AS user_name
        FROM support_tickets st
        LEFT JOIN users u ON st.user_id=u.id
        ORDER BY st.id DESC
        LIMIT 10
    ");

    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $latest_tickets[] = $row;
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <title>Admin Dashboard | 35DollarSeo</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="shortcut icon" href="../assets/images/favicon.ico">
    <link href="../assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="../assets/css/icons.min.css" rel="stylesheet">
    <link href="../assets/css/app.min.css" rel="stylesheet">

    <style>
        :root{
            --admin-bg-1:#0f0f12;
            --admin-bg-2:#18181d;
            --admin-surface:#ffffff;
            --admin-border:#eceff5;
            --admin-shadow:0 18px 45px rgba(15, 23, 42, 0.08);

            --admin-red:#dc2626;
            --admin-red-2:#ef4444;
            --admin-red-dark:#7f1d1d;
            --admin-red-soft:#fee2e2;

            --admin-text:#111827;
            --admin-muted:#6b7280;
        }

        body{
            background:
                radial-gradient(circle at top left, rgba(239,68,68,0.08), transparent 18%),
                radial-gradient(circle at bottom right, rgba(220,38,38,0.08), transparent 20%),
                #f5f7fb;
        }

        .startbar{
            background: linear-gradient(180deg, var(--admin-bg-1) 0%, var(--admin-bg-2) 100%) !important;
            box-shadow: 14px 0 42px rgba(0,0,0,.08);
        }

        .startbar .brand{
            background: transparent !important;
            border-bottom: 1px solid rgba(255,255,255,.06);
        }

        .startbar .brand .logo-lg{
            width:80%;
            margin-top:26px;
        }

        .menu-label span{
            color: rgba(255,255,255,.42) !important;
            letter-spacing: .08em;
            font-size: 11px !important;
        }

        .startbar .navbar-nav .nav-link{
            color: rgba(255,255,255,.78) !important;
            border-radius: 14px;
            margin: 4px 10px;
            transition: .25s ease;
        }

        .startbar .navbar-nav .nav-link:hover{
            background: rgba(220,38,38,.10) !important;
            color: #ffffff !important;
        }

        .nav-link.active{
            background: linear-gradient(135deg, rgba(220,38,38,.18), rgba(127,29,29,.24)) !important;
            color: #ffffff !important;
            box-shadow: inset 0 0 0 1px rgba(220,38,38,.18);
        }

        .topbar{
            background: rgba(255,255,255,.88) !important;
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(15,23,42,.06);
        }

        .top-search{
            border-radius: 999px !important;
            min-height: 46px;
            border: 1px solid var(--admin-border) !important;
            background: #fff !important;
        }

        .top-search:focus{
            border-color: rgba(220,38,38,.35) !important;
            box-shadow: 0 0 0 4px rgba(220,38,38,.08) !important;
        }

        .hero-box{
            background:
                radial-gradient(circle at top right, rgba(255,255,255,.10), transparent 24%),
                linear-gradient(135deg, var(--admin-bg-1) 0%, var(--admin-red-dark) 48%, var(--admin-red) 100%);
            border-radius: 28px;
            border: 0;
            overflow: hidden;
            box-shadow: 0 22px 50px rgba(127,29,29,.22);
        }

        .hero-box .card-body{
            padding: 42px;
        }

        .hero-box h2{
            font-size: 34px;
            line-height: 1.15;
        }

        .soft-card{
            background: var(--admin-surface);
            border: 1px solid rgba(15,23,42,.04);
            border-radius: 22px;
            box-shadow: var(--admin-shadow);
        }

        .metric-icon{
            width: 54px;
            height: 54px;
            border-radius: 16px;
            display:flex;
            align-items:center;
            justify-content:center;
            font-size:22px;
        }

        .metric-red{
            background: linear-gradient(135deg, #fee2e2, #fecaca);
            color:#b91c1c;
        }

        .metric-blue{
            background: linear-gradient(135deg, #f3f4f6, #e5e7eb);
            color:#374151;
        }

        .metric-green{
            background: linear-gradient(135deg, #dcfce7, #bbf7d0);
            color:#15803d;
        }

        .metric-orange{
            background: linear-gradient(135deg, #ffedd5, #fed7aa);
            color:#c2410c;
        }

        .quick-box{
            border: 1px solid var(--admin-border);
            border-radius: 18px;
            padding: 18px;
            transition: .25s ease;
            background: linear-gradient(180deg, #fff, #fcfcfd);
        }

        .quick-box:hover{
            transform: translateY(-2px);
            border-color: rgba(220,38,38,.18);
            box-shadow: 0 14px 30px rgba(15,23,42,.06);
            background: linear-gradient(180deg, #fff, #fff7f7);
        }

        .quick-box h6{
            margin-bottom: 4px;
            font-size: 15px;
            font-weight: 700;
            color: var(--admin-text);
        }

        .quick-box a{
            color: var(--admin-red);
            font-weight: 700;
            text-decoration: none;
        }

        .btn-primary{
            background: linear-gradient(135deg, var(--admin-red), var(--admin-red-dark)) !important;
            border: none !important;
            box-shadow: 0 10px 24px rgba(220,38,38,.18);
        }

        .btn-primary:hover{
            transform: translateY(-1px);
        }

        .btn-outline-primary{
            color: var(--admin-red) !important;
            border-color: rgba(220,38,38,.26) !important;
            background: #fff !important;
        }

        .btn-outline-primary:hover{
            background: var(--admin-red) !important;
            color: #fff !important;
            border-color: var(--admin-red) !important;
        }

        .card-header{
            background: transparent !important;
        }

        .card-title{
            color: var(--admin-text);
            font-weight: 700;
        }

        .table thead th{
            white-space: nowrap;
            background: #f8fafc !important;
            color: #475569;
            font-size: 13px;
            font-weight: 700;
            border-bottom: 1px solid #edf2f7 !important;
        }

        .table tbody td{
            border-color: #f1f5f9 !important;
            vertical-align: middle;
        }

        .table tbody tr:hover{
            background: #fff8f8;
        }

        .badge{
            border-radius: 999px;
            padding: .45rem .7rem;
            font-weight: 600;
        }

        .dropdown-menu{
            border: 1px solid rgba(15,23,42,.06) !important;
            border-radius: 16px !important;
            box-shadow: 0 18px 36px rgba(15,23,42,.12) !important;
        }

        .page-title{
            font-size: 30px;
            font-weight: 800;
            color: var(--admin-text);
        }

        .text-muted{
            color: var(--admin-muted) !important;
        }

        @media(min-width:1200px){
            .col-xl-2-4{width:20%;}
        }

        @media(max-width:991.98px){
            .hero-box .card-body{
                padding: 28px;
            }

            .hero-box h2{
                font-size: 28px;
            }
        }
    </style>
</head>
<body>

<div class="topbar d-print-none">
    <div class="container-fluid">
        <nav class="topbar-custom d-flex justify-content-between">

            <ul class="topbar-item list-unstyled d-inline-flex align-items-center mb-0">
                <li>
                    <button class="nav-link mobile-menu-btn nav-icon" id="togglemenu">
                        <i class="iconoir-menu"></i>
                    </button>
                </li>

                <li class="hide-phone app-search">
                    <form>
                        <input type="search" class="form-control top-search mb-0" placeholder="Search users, orders...">
                        <button type="submit"><i class="iconoir-search"></i></button>
                    </form>
                </li>
            </ul>

            <ul class="topbar-item list-unstyled d-inline-flex align-items-center mb-0">
                <li class="topbar-item me-2 d-none d-md-block">
                    <a href="credit-orders.php" class="btn btn-primary btn-sm">Billing</a>
                </li>

                <li class="dropdown topbar-item">
                    <a class="nav-link dropdown-toggle arrow-none nav-icon" data-bs-toggle="dropdown" href="#">
                        <img src="../assets/images/users/avatar-1.jpg" class="thumb-md rounded-circle" alt="admin">
                    </a>

                    <div class="dropdown-menu dropdown-menu-end py-0">
                        <div class="dropdown-item py-2 bg-secondary-subtle">
                            <h6 class="mb-0"><?php echo htmlspecialchars((string)($admin_name ?? '')); ?></h6>
                            <small>Administrator</small>
                        </div>

                        <div class="dropdown-divider"></div>
                        <a class="dropdown-item" href="profile.php">Profile</a>
                        <a class="dropdown-item text-danger" href="logout.php">Logout</a>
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
                <img src="../assets/images/indexerfev.png" class="logo-sm" alt="logo-sm">
            </span>
            <span>
                <img src="../assets/images/indexerlogo.png" class="logo-lg logo-light" alt="logo-lg">
            </span>
        </a>
    </div>

    <div class="startbar-menu">
        <div class="startbar-collapse" data-simplebar">
            <ul class="navbar-nav mb-auto w-100">

                <li class="menu-label mt-2"><span>Main</span></li>
                <li class="nav-item">
                    <a class="nav-link active" href="dashboard.php">
                        <i class="iconoir-report-columns menu-icon"></i>
                        <span>Dashboard</span>
                    </a>
                </li>

                <li class="menu-label mt-2"><span>Orders</span></li>
                <li class="nav-item">
                    <a class="nav-link" href="orders.php">
                        <i class="iconoir-task-list menu-icon"></i>
                        <span>Order Management</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="order-history.php">
                        <i class="iconoir-book menu-icon"></i>
                        <span>Order History</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="order-view.php">
                        <i class="iconoir-eye menu-icon"></i>
                        <span>Order View / Update</span>
                    </a>
                </li>

                <li class="menu-label mt-2"><span>Users</span></li>
                <li class="nav-item">
                    <a class="nav-link" href="users.php">
                        <i class="iconoir-user menu-icon"></i>
                        <span>Users</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="user-view.php">
                        <i class="iconoir-profile-circle menu-icon"></i>
                        <span>User Details / Edit</span>
                    </a>
                </li>

                <li class="menu-label mt-2"><span>Credits</span></li>
                <li class="nav-item">
                    <a class="nav-link" href="credit-orders.php">
                        <i class="iconoir-hand-cash menu-icon"></i>
                        <span>Credits & Billing</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="credit-history.php">
                        <i class="iconoir-wallet menu-icon"></i>
                        <span>Credit History</span>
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
                    <a class="nav-link" href="ticket-view.php">
                        <i class="iconoir-page-search menu-icon"></i>
                        <span>Ticket View / Reply</span>
                    </a>
                </li>

                <li class="menu-label mt-2"><span>Account</span></li>
                <li class="nav-item">
                    <a class="nav-link" href="profile.php">
                        <i class="iconoir-settings menu-icon"></i>
                        <span>Profile</span>
                    </a>
                </li>

                <li class="nav-item">
                    <a class="nav-link text-danger" href="logout.php">
                        <i class="iconoir-log-out menu-icon"></i>
                        <span>Logout</span>
                    </a>
                </li>

            </ul>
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
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-8">
        <div class="card hero-box">
            <div class="card-body">
                <h2 class="text-white fw-semibold mb-3">
                    Welcome back, <?php echo htmlspecialchars((string)($admin_name ?? '')); ?>
                </h2>

                <p class="text-white-50 mb-4">
                    Control users, orders, billing and support from one secure panel.
                </p>

                <a href="orders.php" class="btn btn-light me-2">Manage Orders</a>
                <a href="users.php" class="btn btn-outline-light">View Users</a>
            </div>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card soft-card h-100">
            <div class="card-body p-4">
                <h5 class="fw-bold mb-2">Total Revenue</h5>
                <h2 class="my-2 fw-bold">$<?php echo number_format((float)$total_revenue, 2); ?></h2>

                <p class="text-muted mb-4">
                    Total collected from all placed orders.
                </p>

                <div class="d-flex gap-2">
                    <a href="credit-orders.php" class="btn btn-primary btn-sm">Billing</a>
                    <a href="credit-history.php" class="btn btn-outline-primary btn-sm">History</a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row mt-1 g-4">

    <div class="col-md-6 col-xl-2-4">
        <div class="card soft-card">
            <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                    <small class="text-muted d-block mb-1">TOTAL USERS</small>
                    <h3 class="mb-0 fw-bold"><?php echo (int)$total_users; ?></h3>
                </div>
                <div class="metric-icon metric-red"><i class="iconoir-user"></i></div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-xl-2-4">
        <div class="card soft-card">
            <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                    <small class="text-muted d-block mb-1">TOTAL ORDERS</small>
                    <h3 class="mb-0 fw-bold"><?php echo (int)$total_orders; ?></h3>
                </div>
                <div class="metric-icon metric-blue"><i class="iconoir-cart"></i></div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-xl-2-4">
        <div class="card soft-card">
            <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                    <small class="text-muted d-block mb-1">PENDING</small>
                    <h3 class="mb-0 fw-bold"><?php echo (int)$pending_orders; ?></h3>
                </div>
                <div class="metric-icon metric-orange"><i class="iconoir-clock"></i></div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-xl-2-4">
        <div class="card soft-card">
            <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                    <small class="text-muted d-block mb-1">PROCESSING</small>
                    <h3 class="mb-0 fw-bold"><?php echo (int)$processing_orders; ?></h3>
                </div>
                <div class="metric-icon metric-red"><i class="iconoir-refresh-circle"></i></div>
            </div>
        </div>
    </div>

    <div class="col-md-6 col-xl-2-4">
        <div class="card soft-card">
            <div class="card-body d-flex justify-content-between align-items-center">
                <div>
                    <small class="text-muted d-block mb-1">COMPLETED</small>
                    <h3 class="mb-0 fw-bold"><?php echo (int)$complete_orders; ?></h3>
                </div>
                <div class="metric-icon metric-green"><i class="iconoir-check-circle"></i></div>
            </div>
        </div>
    </div>

</div>

<div class="row mt-1 g-4">

    <div class="col-xl-4">
        <div class="card soft-card">
            <div class="card-header border-0 pb-0">
                <h4 class="card-title">Quick Actions</h4>
            </div>

            <div class="card-body">
                <div class="quick-box mb-3">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6>Order Management</h6>
                            <small class="text-muted">Update order status</small>
                        </div>
                        <a href="orders.php">Open</a>
                    </div>
                </div>

                <div class="quick-box mb-3">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6>Users</h6>
                            <small class="text-muted">Manage user credits</small>
                        </div>
                        <a href="users.php">Open</a>
                    </div>
                </div>

                <div class="quick-box mb-3">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6>Billing</h6>
                            <small class="text-muted">Check transactions</small>
                        </div>
                        <a href="credit-orders.php">Open</a>
                    </div>
                </div>

                <div class="quick-box">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6>Support</h6>
                            <small class="text-muted">Respond tickets</small>
                        </div>
                        <a href="support.php">Open</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-8">
        <div class="card soft-card">
            <div class="card-header border-0 d-flex justify-content-between align-items-center">
                <h4 class="card-title">Latest 10 Orders</h4>
                <a href="orders.php" class="btn btn-outline-primary btn-sm">View All</a>
            </div>

            <div class="card-body pt-0">
                <div class="table-responsive">
                    <table class="table mb-0 align-middle">
                        <thead class="table-light">
                        <tr>
                            <th>ID</th>
                            <th>Order No.</th>
                            <th>User</th>
                            <th>Service</th>
                            <th>Qty</th>
                            <th>Amount</th>
                            <th>Status</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if (!empty($latest_orders)): ?>
                            <?php foreach ($latest_orders as $row): ?>
                                <tr>
                                    <td><?php echo (int)($row['id'] ?? 0); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['order_number'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['user_name'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['service_name'] ?? '')); ?></td>
                                    <td><?php echo (int)($row['urls_count'] ?? 0); ?></td>
                                    <td>$<?php echo number_format((float)($row['amount'] ?? 0), 2); ?></td>
                                    <td>
                                        <span class="badge bg-<?php echo badgeClass($row['status'] ?? ''); ?>-subtle text-<?php echo badgeClass($row['status'] ?? ''); ?>">
                                            <?php echo htmlspecialchars((string)($row['status'] ?? '')); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">No orders found</td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

<div class="row mt-1 g-4">

    <div class="col-xl-6">
        <div class="card soft-card">
            <div class="card-header border-0 d-flex justify-content-between align-items-center">
                <h4 class="card-title">Latest Users</h4>
                <a href="users.php" class="btn btn-outline-primary btn-sm">View All</a>
            </div>

            <div class="card-body pt-0">
                <div class="table-responsive">
                    <table class="table mb-0">
                        <thead class="table-light">
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Credits</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if (!empty($latest_users)): ?>
                            <?php foreach ($latest_users as $row): ?>
                                <tr>
                                    <td><?php echo (int)($row['id'] ?? 0); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['name'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['email'] ?? '')); ?></td>
                                    <td><?php echo number_format((float)($row['credits'] ?? 0), 2); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center py-4 text-muted">No users found</td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card soft-card">
            <div class="card-header border-0 d-flex justify-content-between align-items-center">
                <h4 class="card-title">Latest Support Tickets</h4>
                <a href="support.php" class="btn btn-outline-primary btn-sm">View All</a>
            </div>

            <div class="card-body pt-0">
                <div class="table-responsive">
                    <table class="table mb-0">
                        <thead class="table-light">
                        <tr>
                            <th>Ticket</th>
                            <th>User</th>
                            <th>Subject</th>
                            <th>Status</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if (!empty($latest_tickets)): ?>
                            <?php foreach ($latest_tickets as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars((string)($row['ticket_id'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['user_name'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars((string)($row['subject'] ?? '')); ?></td>
                                    <td>
                                        <span class="badge bg-<?php echo badgeClass($row['status'] ?? ''); ?>-subtle text-<?php echo badgeClass($row['status'] ?? ''); ?>">
                                            <?php echo htmlspecialchars((string)($row['status'] ?? '')); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="text-center py-4 text-muted">No tickets found</td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

</div>

<footer class="footer text-center text-sm-start d-print-none">
    <div class="container-fluid">
        <div class="card mb-0 rounded-bottom-0">
            <div class="card-body">
                <p class="text-muted mb-0">
                    © <?php echo date('Y'); ?> 35DollarSeo - Admin Panel
                </p>
            </div>
        </div>
    </div>
</footer>

</div>
</div>

<script src="../assets/libs/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="../assets/libs/simplebar/simplebar.min.js"></script>
<script src="../assets/js/app.js"></script>

</body>
</html>