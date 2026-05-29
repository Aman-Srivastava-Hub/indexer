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
$message_type = '';

$total_credits = 0;
$user_email = '';
$recent_transactions = [];

$user = [
    'name' => '',
    'email' => '',
    'credits' => 0,
    'profile_photo' => ''
];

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

$credits_to_buy = 50;
$usd_amount = 10.00;
$amount_subunits = 1000;
$razorpay_order_id = '';
$receipt = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $credits_to_buy = (int)($_POST['credits'] ?? 0);

    if ($credits_to_buy < 50) {
        $message = 'Minimum purchase is 50 credits ($10).';
        $message_type = 'danger';
    } elseif ($credits_to_buy % 5 !== 0) {
        $message = 'Credits must be in multiples of 5.';
        $message_type = 'danger';
    } else {
        $usd_amount = $credits_to_buy / 5;
        $amount_subunits = (int) round($usd_amount * 100);
        $receipt = 'cred_' . $user_id . '_' . time();

        $orderPayload = [
            'amount' => $amount_subunits,
            'currency' => 'USD',
            'receipt' => $receipt,
            'notes' => [
                'user_id' => (string)$user_id,
                'credits' => (string)$credits_to_buy,
                'type' => 'credit_purchase'
            ]
        ];

        $ch = curl_init('https://api.razorpay.com/v1/orders');
        curl_setopt($ch, CURLOPT_USERPWD, RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($orderPayload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($curl_error) {
            $message = 'cURL error: ' . $curl_error;
            $message_type = 'danger';
        } else {
            $result = json_decode($response, true);

            if ($http_code === 200 || $http_code === 201) {
                $razorpay_order_id = $result['id'] ?? '';

                $stmt = $conn->prepare("
                    INSERT INTO credit_orders
                    (user_id, receipt, razorpay_order_id, credits, usd_amount, amount_subunits, currency, payment_status)
                    VALUES (?, ?, ?, ?, ?, ?, 'USD', 'created')
                ");
                $stmt->bind_param(
                    "issidi",
                    $user_id,
                    $receipt,
                    $razorpay_order_id,
                    $credits_to_buy,
                    $usd_amount,
                    $amount_subunits
                );
                $stmt->execute();
                $stmt->close();
            } else {
                $message = 'Unable to create Razorpay order.';
                if (!empty($result['error']['description'])) {
                    $message .= ' ' . $result['error']['description'];
                }
                $message_type = 'danger';
            }
        }
    }
}

// recent 10 transactions
$stmt = $conn->prepare("
    SELECT id, receipt, razorpay_order_id, razorpay_payment_id, credits, usd_amount, payment_status, created_at, paid_at
    FROM credit_orders
    WHERE user_id = ?
    ORDER BY id DESC
    LIMIT 10
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $recent_transactions[] = $row;
}
$stmt->close();

$profile_photo_url = '';
if (!empty($user['profile_photo']) && file_exists(__DIR__ . '/' . $user['profile_photo'])) {
    $profile_photo_url = $user['profile_photo'];
}

$conn->close();

function getPaymentBadgeClass($status) {
    $status = strtolower(trim((string)$status));

    switch ($status) {
        case 'captured':
        case 'paid':
        case 'success':
            return 'success';

        case 'created':
        case 'authorized':
        case 'pending':
            return 'warning';

        case 'failed':
        case 'signature_failed':
        case 'cancelled':
            return 'danger';

        default:
            return 'secondary';
    }
}
?>
<!DOCTYPE html>
<html lang="en" dir="ltr" data-startbar="dark" data-bs-theme="light">

<head>
    <meta charset="utf-8" />
    <title>Buy Credits | 35DollarSeo - Indexer</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta content="35DollarSeo Indexer Buy Credits" name="description" />
    <meta content="" name="author" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />

    <link rel="shortcut icon" href="assets/images/favicon.ico">
    <link href="assets/css/bootstrap.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/icons.min.css" rel="stylesheet" type="text/css" />
    <link href="assets/css/app.min.css" rel="stylesheet" type="text/css" />
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>

    <style>
        .startbar .brand .logo-lg {
            -webkit-transition: .3s;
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
        .paddingmode {
            padding: 55px 40px;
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
        .pricing-box {
            border: 1px dashed rgba(0,0,0,0.15);
            border-radius: 16px;
            padding: 20px;
            height: 100%;
            transition: .2s ease;
        }
        .pricing-box:hover {
            transform: translateY(-3px);
            border-color: var(--bs-primary);
        }
        .highlight-box {
            background: linear-gradient(135deg, #111827 0%, #1d4ed8 100%);
            border-radius: 18px;
            color: #fff;
            overflow: hidden;
        }
        .support-box {
            background: linear-gradient(135deg, #0f172a 0%, #334155 100%);
            color: #fff;
            border-radius: 18px;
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
                            <h4 class="page-title">Buy Credits</h4>
                            <div>
                                <ol class="breadcrumb mb-0">
                                    <li class="breadcrumb-item"><a href="#">35DollarSeo</a></li>
                                    <li class="breadcrumb-item"><a href="dashboard.php">Indexer Dashboard</a></li>
                                    <li class="breadcrumb-item active">Buy Credits</li>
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
                    <div class="col-lg-8">
                        <div class="card highlight-box">
                            <div class="card-body paddingmode">
                                <h3 class="text-white fw-semibold fs-20 lh-base mb-2">
                                    Recharge your account instantly
                                </h3>
                                <p class="text-white-50 mb-3">
                                    Buy credits and use them for indexing orders. Minimum purchase starts at 50 credits.
                                </p>
                                <div class="d-flex flex-wrap gap-2">
                                    <span class="badge bg-light text-dark fs-14 px-3 py-2">$1 = 5 Credits</span>
                                    <span class="badge bg-light text-dark fs-14 px-3 py-2">Minimum $10 = 50 Credits</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-4">
                        <div class="card bg-globe-img">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <span class="fs-16 fw-semibold">Current Credits</span>
                                        <h2 class="my-2 fs-24 fw-semibold"><?php echo number_format($total_credits, 2); ?></h2>
                                        <p class="mb-3 text-muted fw-semibold">
                                            Your available balance for indexing orders.
                                        </p>
                                    </div>
                                    <div class="metric-icon bg-primary-subtle text-primary">
                                        <i class="iconoir-wallet"></i>
                                    </div>
                                </div>
                                <a href="credit-history.php" class="btn btn-soft-success">View History</a>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mt-1">
                    <div class="col-lg-8">
                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Create Payment Order</h4>
                            </div>
                            <div class="card-body pt-3">

                                <form method="POST">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Credits to Buy</label>
                                            <input type="number" name="credits" id="credits" class="form-control" min="50" step="5" value="<?php echo (int)$credits_to_buy; ?>" required>
                                            <small class="text-muted">Minimum 50 credits. Multiples of 5 only.</small>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">Amount</label>
                                            <input type="text" class="form-control" id="usd_amount_preview" value="$<?php echo number_format($usd_amount, 2); ?>" readonly>
                                        </div>
                                    </div>

                                    <?php if (!$razorpay_order_id): ?>
                                        <button type="submit" class="btn btn-primary">
                                            <i class="iconoir-credit-card me-1"></i> Create Payment Order
                                        </button>
                                    <?php endif; ?>
                                </form>

                                <?php if ($razorpay_order_id): ?>
                                    <hr>
                                    <div class="alert alert-success">
                                        Payment order created successfully. Click below to continue with Razorpay.
                                    </div>

                                    <button id="rzp-button" class="btn btn-success">
                                        Pay $<?php echo number_format($usd_amount, 2); ?>
                                    </button>

                                    <script>
                                        const options = {
                                            key: "<?php echo htmlspecialchars(RAZORPAY_KEY_ID, ENT_QUOTES); ?>",
                                            amount: "<?php echo (int)$amount_subunits; ?>",
                                            currency: "USD",
                                            name: "35DollarSeo - Indexer",
                                            description: "Buy <?php echo (int)$credits_to_buy; ?> Credits",
                                            order_id: "<?php echo htmlspecialchars($razorpay_order_id, ENT_QUOTES); ?>",
                                            callback_url: "<?php echo htmlspecialchars(SITE_URL, ENT_QUOTES); ?>/verify-credit-payment.php",
                                            redirect: true,
                                            prefill: {
                                                name: "<?php echo htmlspecialchars($user_name, ENT_QUOTES); ?>",
                                                email: "<?php echo htmlspecialchars($user_email, ENT_QUOTES); ?>"
                                            },
                                            notes: {
                                                credits: "<?php echo (int)$credits_to_buy; ?>",
                                                receipt: "<?php echo htmlspecialchars($receipt, ENT_QUOTES); ?>"
                                            },
                                            theme: {
                                                color: "#0d6efd"
                                            }
                                        };

                                        const rzp = new Razorpay(options);
                                        document.getElementById('rzp-button').onclick = function(e) {
                                            rzp.open();
                                            e.preventDefault();
                                        };
                                    </script>
                                <?php endif; ?>

                            </div>
                        </div>

                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">Quick Packages</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="row g-3">
                                    <div class="col-4">
                                        <div class="pricing-box">
                                            <h5 class="mb-1">Starter</h5>
                                            <p class="text-muted mb-2">250 Credits</p>
                                            <h4 class="mb-3">$50</h4>
                                            <button type="button" class="btn btn-outline-primary w-100 package-btn" data-credits="250">Choose</button>
                                        </div>
                                    </div>

                                    <div class="col-4">
                                        <div class="pricing-box">
                                            <h5 class="mb-1">Growth</h5>
                                            <p class="text-muted mb-2">1000 Credits</p>
                                            <h4 class="mb-3">$200</h4>
                                            <button type="button" class="btn btn-outline-primary w-100 package-btn" data-credits="1000">Choose</button>
                                        </div>
                                    </div>

                                    <div class="col-4">
                                        <div class="pricing-box">
                                            <h5 class="mb-1">Pro</h5>
                                            <p class="text-muted mb-2">2500 Credits</p>
                                            <h4 class="mb-3">$500</h4>
                                            <button type="button" class="btn btn-outline-primary w-100 package-btn" data-credits="2500">Choose</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="card soft-card">
                            <div class="card-header">
                                <div class="row align-items-center">
                                    <div class="col">
                                        <h4 class="card-title mb-0">Recent 10 Transactions</h4>
                                    </div>
                                    <div class="col-auto">
                                        <a href="credit-history.php" class="btn btn-sm btn-outline-primary">View All</a>
                                    </div>
                                </div>
                            </div>
                            <div class="card-body pt-0">
                                <div class="table-responsive">
                                    <table class="table mb-0 align-middle">
                                        <thead class="table-light">
                                            <tr>
                                                <th>ID</th>
                                                <th>Receipt</th>
                                                <th>Credits</th>
                                                <th>Amount</th>
                                                <th>Status</th>
                                                <th>Payment ID</th>
                                                <th>Date</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($recent_transactions)): ?>
                                                <?php foreach ($recent_transactions as $txn): ?>
                                                    <tr>
                                                        <td><?php echo (int)$txn['id']; ?></td>
                                                        <td><?php echo htmlspecialchars($txn['receipt'] ?? 'N/A'); ?></td>
                                                        <td><?php echo (int)($txn['credits'] ?? 0); ?></td>
                                                        <td>$<?php echo number_format((float)($txn['usd_amount'] ?? 0), 2); ?></td>
                                                        <td>
                                                            <span class="badge bg-<?php echo getPaymentBadgeClass($txn['payment_status'] ?? ''); ?>-subtle text-<?php echo getPaymentBadgeClass($txn['payment_status'] ?? ''); ?>">
                                                                <?php echo htmlspecialchars($txn['payment_status'] ?? 'Unknown'); ?>
                                                            </span>
                                                        </td>
                                                        <td><?php echo htmlspecialchars($txn['razorpay_payment_id'] ?? '-'); ?></td>
                                                        <td>
                                                            <?php
                                                            echo !empty($txn['created_at'])
                                                                ? date("d M Y, h:i A", strtotime($txn['created_at']))
                                                                : 'N/A';
                                                            ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="7" class="text-center text-muted py-4">No transactions found.</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                    </div>

                    <div class="col-lg-4">

                        <div class="card soft-card support-box">
                            <div class="card-body pt-4">
                                <div class="d-flex align-items-start justify-content-between mb-3">
                                    <div>
                                        <h4 class="text-white mb-1">Need Support?</h4>
                                        <p class="text-white-50 mb-0">Facing payment issues or credits not added yet?</p>
                                    </div>
                                    <div class="metric-icon bg-white text-dark">
                                        <i class="iconoir-chat-bubble"></i>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <small class="d-block text-white-50">Support Email</small>
                                    <span class="text-white fw-semibold">support@35dollarseo.com</span>
                                </div>
                                <div class="mb-3">
                                    <small class="d-block text-white-50">Working Help</small>
                                    <span class="text-white fw-semibold">Payment, Credits, Orders</span>
                                </div>
                                <div class="d-grid gap-2">
                                    <a href="support.php" class="btn btn-light">Contact Support</a>
                                    <a href="mailto:support@35dollarseo.com" class="btn btn-outline-light">Email Support</a>
                                </div>
                            </div>
                        </div>

                        <div class="card soft-card">
                            <div class="card-header">
                                <h4 class="card-title mb-0">How it Works</h4>
                            </div>
                            <div class="card-body pt-3">
                                <div class="mb-3">
                                    <h6 class="mb-1">1. Select Credits</h6>
                                    <p class="text-muted mb-0">Choose how many credits you want to buy.</p>
                                </div>
                                <div class="mb-3">
                                    <h6 class="mb-1">2. Create Payment Order</h6>
                                    <p class="text-muted mb-0">Generate a secure Razorpay payment order.</p>
                                </div>
                                <div>
                                    <h6 class="mb-1">3. Complete Payment</h6>
                                    <p class="text-muted mb-0">After payment success, credits are added to your account.</p>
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
    <script src="assets/js/app.js"></script>

    <script>
        const creditsInput = document.getElementById('credits');
        const preview = document.getElementById('usd_amount_preview');
        const packageButtons = document.querySelectorAll('.package-btn');

        function updateAmount() {
            let credits = parseInt(creditsInput.value || 0, 10);
            let amount = credits > 0 ? credits / 5 : 0;
            preview.value = '$' + amount.toFixed(2);
        }

        if (creditsInput && preview) {
            creditsInput.addEventListener('input', updateAmount);
        }

        packageButtons.forEach(btn => {
            btn.addEventListener('click', function() {
                creditsInput.value = this.getAttribute('data-credits');
                updateAmount();
                creditsInput.focus();
            });
        });
    </script>
</body>
</html>