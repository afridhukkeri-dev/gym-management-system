<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';

requireRole('admin');

$reportTypes = [
    'members' => 'Members',
    'memberships' => 'Memberships',
    'payments' => 'Payments',
    'attendance' => 'Attendance',
    'progress' => 'Progress',
];
$memberStatuses = ['all', 'active', 'inactive', 'paused'];
$genders = ['all', 'male', 'female', 'other'];
$membershipStatuses = ['all', 'active', 'expired', 'pending', 'cancelled'];
$paymentStatuses = ['all', 'paid', 'pending', 'failed', 'refunded'];
$paymentMethods = ['all', 'cash', 'card', 'bank_transfer', 'upi', 'wallet'];

$reportInput = $_GET['report'] ?? 'members';
$reportType = is_string($reportInput) && array_key_exists($reportInput, $reportTypes) ? $reportInput : 'members';
$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput) ? sanitizeString(substr($searchInput, 0, 100)) : '';
$statusInput = $_GET['status'] ?? 'all';
$statusFilter = is_string($statusInput) ? $statusInput : 'all';
$genderInput = $_GET['gender'] ?? 'all';
$genderFilter = is_string($genderInput) ? $genderInput : 'all';
$methodInput = $_GET['method'] ?? 'all';
$methodFilter = is_string($methodInput) ? $methodInput : 'all';
$dateFromInput = $_GET['date_from'] ?? '';
$dateToInput = $_GET['date_to'] ?? '';
$dateFrom = is_string($dateFromInput) ? trim($dateFromInput) : '';
$dateTo = is_string($dateToInput) ? trim($dateToInput) : '';
$exportMode = ($_GET['export'] ?? '') === 'csv';

function validReportDate(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(APP_TIMEZONE));
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

function csvSafe(mixed $value): string
{
    $text = (string) $value;
    if (preg_match('/^[\s]*[=+\-@]/u', $text) === 1) {
        return "'" . $text;
    }
    return $text;
}

$filterErrors = [];
if ($dateFrom !== '' && !validReportDate($dateFrom)) {
    $filterErrors[] = 'Enter a valid start date.';
}
if ($dateTo !== '' && !validReportDate($dateTo)) {
    $filterErrors[] = 'Enter a valid end date.';
}
$dateFromFilter = $dateFrom !== '' && validReportDate($dateFrom) ? $dateFrom : '';
$dateToFilter = $dateTo !== '' && validReportDate($dateTo) ? $dateTo : '';
if ($dateFromFilter !== '' && $dateToFilter !== '' && $dateFromFilter > $dateToFilter) {
    $filterErrors[] = 'The start date must be on or before the end date.';
    $dateFromFilter = '';
    $dateToFilter = '';
}

if (($reportType === 'members' && !in_array($statusFilter, $memberStatuses, true))
    || ($reportType === 'memberships' && !in_array($statusFilter, $membershipStatuses, true))
    || ($reportType === 'payments' && !in_array($statusFilter, $paymentStatuses, true))
    || (!in_array($reportType, ['members', 'memberships', 'payments'], true))) {
    $statusFilter = 'all';
}
if (!in_array($genderFilter, $genders, true)) {
    $genderFilter = 'all';
}
if (!in_array($methodFilter, $paymentMethods, true)) {
    $methodFilter = 'all';
}

$pageInput = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $pageInput === false ? 1 : $pageInput;
$perPage = 15;
$records = [];
$totalRecords = 0;
$totalPages = 1;
$loadError = false;
$errorMessage = null;
$summary = [
    'total_members' => 0,
    'active_members' => 0,
    'active_memberships' => 0,
    'paid_revenue' => 0.0,
    'attendance_visits' => 0,
    'workout_plans' => 0,
];
$paymentTotals = ['paid' => 0.0, 'pending' => 0.0, 'failed' => 0.0, 'refunded' => 0.0];
$today = (new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d');

try {
    $pdo = getDatabaseConnection();

    $summaryQueries = [
        'total_members' => 'SELECT COUNT(*) FROM members',
        'active_members' => "SELECT COUNT(*) FROM members WHERE status = 'active'",
        'active_memberships' => 'SELECT COUNT(*) FROM memberships WHERE status = :status AND start_date <= :today_start AND end_date >= :today_end',
        'paid_revenue' => "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid'",
        'attendance_visits' => 'SELECT COUNT(*) FROM attendance',
        'workout_plans' => 'SELECT COUNT(*) FROM workout_plans',
    ];
    foreach ($summaryQueries as $key => $sql) {
        $stmt = $pdo->prepare($sql);
        if ($key === 'active_memberships') {
            $stmt->execute([':status' => 'active', ':today_start' => $today, ':today_end' => $today]);
        } else {
            $stmt->execute();
        }
        $summary[$key] = $key === 'paid_revenue' ? (float) $stmt->fetchColumn() : (int) $stmt->fetchColumn();
    }

    $whereSql = ' WHERE 1 = 1';
    $params = [];
    $fromSql = '';
    $selectSql = '';
    $orderSql = '';
    $countSql = '';

    if ($reportType === 'members') {
        $fromSql = ' FROM members m INNER JOIN users u ON u.id = m.user_id';
        $selectSql = 'SELECT m.id AS member_id, u.full_name AS member_name, u.email, u.phone, m.gender, m.join_date, m.status';
        $countSql = 'SELECT COUNT(*)';
        $orderSql = ' ORDER BY m.join_date DESC, m.id DESC';
        if ($statusFilter !== 'all') {
            $whereSql .= ' AND m.status = :status';
            $params[':status'] = $statusFilter;
        }
        if ($genderFilter !== 'all') {
            $whereSql .= ' AND m.gender = :gender';
            $params[':gender'] = $genderFilter;
        }
        if ($dateFromFilter !== '') {
            $whereSql .= ' AND m.join_date >= :date_from';
            $params[':date_from'] = $dateFromFilter;
        }
        if ($dateToFilter !== '') {
            $whereSql .= ' AND m.join_date <= :date_to';
            $params[':date_to'] = $dateToFilter;
        }
        if ($search !== '') {
            $whereSql .= ' AND (u.full_name LIKE :search_name OR u.email LIKE :search_email OR COALESCE(u.phone, \'\') LIKE :search_phone)';
            $params[':search_name'] = '%' . $search . '%';
            $params[':search_email'] = '%' . $search . '%';
            $params[':search_phone'] = '%' . $search . '%';
        }
    } elseif ($reportType === 'memberships') {
        $fromSql = ' FROM memberships m
            INNER JOIN members mem ON mem.id = m.member_id
            INNER JOIN users u ON u.id = mem.user_id
            INNER JOIN membership_plans mp ON mp.id = m.plan_id';
        $selectSql = 'SELECT m.id AS membership_id, u.full_name AS member_name, mp.name AS plan_name,
            m.start_date, m.end_date, m.status AS stored_status,
            CASE
                WHEN m.status = \'cancelled\' THEN \'cancelled\'
                WHEN m.status = \'pending\' THEN \'pending\'
                WHEN m.end_date < :effective_today THEN \'expired\'
                WHEN m.start_date > :effective_today_start THEN \'pending\'
                ELSE \'active\'
            END AS effective_status';
        $countSql = 'SELECT COUNT(*)';
        $orderSql = ' ORDER BY m.start_date DESC, m.id DESC';
        $params[':effective_today'] = $today;
        $params[':effective_today_start'] = $today;
        if ($statusFilter !== 'all') {
            $whereSql .= ' AND CASE
                WHEN m.status = \'cancelled\' THEN \'cancelled\'
                WHEN m.status = \'pending\' THEN \'pending\'
                WHEN m.end_date < :effective_status_today THEN \'expired\'
                WHEN m.start_date > :effective_status_today_start THEN \'pending\'
                ELSE \'active\'
            END = :status';
            $params[':effective_status_today'] = $today;
            $params[':effective_status_today_start'] = $today;
            $params[':status'] = $statusFilter;
        }
        if ($dateFromFilter !== '') {
            $whereSql .= ' AND m.start_date >= :date_from';
            $params[':date_from'] = $dateFromFilter;
        }
        if ($dateToFilter !== '') {
            $whereSql .= ' AND m.start_date <= :date_to';
            $params[':date_to'] = $dateToFilter;
        }
        if ($search !== '') {
            $whereSql .= ' AND (u.full_name LIKE :search_name OR mp.name LIKE :search_plan)';
            $params[':search_name'] = '%' . $search . '%';
            $params[':search_plan'] = '%' . $search . '%';
        }
    } elseif ($reportType === 'payments') {
        $fromSql = ' FROM payments p
            INNER JOIN memberships m ON m.id = p.membership_id
            INNER JOIN members mem ON mem.id = m.member_id
            INNER JOIN users u ON u.id = mem.user_id';
        $selectSql = 'SELECT p.id AS payment_id, u.full_name AS member_name, p.amount, p.payment_method,
            p.payment_date, p.status';
        $countSql = 'SELECT COUNT(*)';
        $orderSql = ' ORDER BY p.payment_date DESC, p.id DESC';
        if ($statusFilter !== 'all') {
            $whereSql .= ' AND p.status = :status';
            $params[':status'] = $statusFilter;
        }
        if ($methodFilter !== 'all') {
            $whereSql .= ' AND p.payment_method = :method';
            $params[':method'] = $methodFilter;
        }
        if ($dateFromFilter !== '') {
            $whereSql .= ' AND p.payment_date >= :date_from';
            $params[':date_from'] = $dateFromFilter . ' 00:00:00';
        }
        if ($dateToFilter !== '') {
            $whereSql .= ' AND p.payment_date <= :date_to';
            $params[':date_to'] = $dateToFilter . ' 23:59:59';
        }
        if ($search !== '') {
            $whereSql .= ' AND (u.full_name LIKE :search_name OR COALESCE(p.transaction_reference, \'\') LIKE :search_reference)';
            $params[':search_name'] = '%' . $search . '%';
            $params[':search_reference'] = '%' . $search . '%';
        }
    } elseif ($reportType === 'attendance') {
        $fromSql = ' FROM attendance a
            INNER JOIN members mem ON mem.id = a.member_id
            INNER JOIN users u ON u.id = mem.user_id';
        $selectSql = 'SELECT a.id AS attendance_id, u.full_name AS member_name, a.check_in, a.check_out,
            COUNT(*) OVER (PARTITION BY a.member_id) AS visit_count';
        $countSql = 'SELECT COUNT(*)';
        $orderSql = ' ORDER BY a.check_in DESC, a.id DESC';
        if ($dateFromFilter !== '') {
            $whereSql .= ' AND a.check_in >= :date_from';
            $params[':date_from'] = $dateFromFilter . ' 00:00:00';
        }
        if ($dateToFilter !== '') {
            $whereSql .= ' AND a.check_in <= :date_to';
            $params[':date_to'] = $dateToFilter . ' 23:59:59';
        }
        if ($search !== '') {
            $whereSql .= ' AND u.full_name LIKE :search_name';
            $params[':search_name'] = '%' . $search . '%';
        }
    } else {
        $fromSql = ' FROM members mem
            INNER JOIN users u ON u.id = mem.user_id
            LEFT JOIN progress lp ON lp.id = (
                SELECT p.id FROM progress p
                WHERE p.member_id = mem.id
                ORDER BY p.recorded_at DESC, p.id DESC
                LIMIT 1
            )';
        $selectSql = 'SELECT mem.id AS member_id, u.full_name AS member_name,
            lp.weight AS latest_weight, lp.body_fat_percentage, lp.recorded_at AS latest_recorded_date';
        $countSql = 'SELECT COUNT(*)';
        $orderSql = ' ORDER BY lp.recorded_at DESC, mem.id DESC';
        if ($dateFromFilter !== '') {
            $whereSql .= ' AND lp.recorded_at >= :date_from';
            $params[':date_from'] = $dateFromFilter . ' 00:00:00';
        }
        if ($dateToFilter !== '') {
            $whereSql .= ' AND lp.recorded_at <= :date_to';
            $params[':date_to'] = $dateToFilter . ' 23:59:59';
        }
        if ($search !== '') {
            $whereSql .= ' AND u.full_name LIKE :search_name';
            $params[':search_name'] = '%' . $search . '%';
        }
    }

    $countParams = $params;
    if ($reportType === 'memberships') {
        unset($countParams[':effective_today'], $countParams[':effective_today_start']);
    }
    $countStmt = $pdo->prepare($countSql . $fromSql . $whereSql);
    $countStmt->execute($countParams);
    $totalRecords = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRecords / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listSql = $selectSql . $fromSql . $whereSql . $orderSql;
    if (!$exportMode) {
        $listSql .= ' LIMIT :limit OFFSET :offset';
    }
    $listStmt = $pdo->prepare($listSql);
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    if (!$exportMode) {
        $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    }
    $listStmt->execute();
    $records = $listStmt->fetchAll();

    if ($reportType === 'payments') {
        $totalsSql = 'SELECT
            COALESCE(SUM(CASE WHEN p.status = \'paid\' THEN p.amount ELSE 0 END), 0) AS paid,
            COALESCE(SUM(CASE WHEN p.status = \'pending\' THEN p.amount ELSE 0 END), 0) AS pending,
            COALESCE(SUM(CASE WHEN p.status = \'failed\' THEN p.amount ELSE 0 END), 0) AS failed,
            COALESCE(SUM(CASE WHEN p.status = \'refunded\' THEN p.amount ELSE 0 END), 0) AS refunded'
            . $fromSql . $whereSql;
        $totalsStmt = $pdo->prepare($totalsSql);
        $totalsStmt->execute($params);
        $paymentTotalsRow = $totalsStmt->fetch();
        foreach ($paymentTotals as $status => $_) {
            $paymentTotals[$status] = (float) ($paymentTotalsRow[$status] ?? 0);
        }
    }
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Admin reports query error: ' . $e->getMessage());
    }
    $loadError = true;
    $errorMessage = 'Reports are temporarily unavailable. Please try again later.';
}

if ($exportMode) {
    $csvHeaders = [
        'members' => ['Member name', 'Email', 'Phone', 'Gender', 'Join date', 'Member status'],
        'memberships' => ['Member name', 'Membership plan', 'Start date', 'End date', 'Stored status', 'Effective status'],
        'payments' => ['Member name', 'Amount', 'Payment method', 'Payment date', 'Payment status'],
        'attendance' => ['Member name', 'Check-in', 'Check-out', 'Visit count'],
        'progress' => ['Member name', 'Latest weight (kg)', 'Body-fat percentage', 'Latest recorded date'],
    ];
    $csvRows = [];
    foreach ($records as $record) {
        if ($reportType === 'members') {
            $csvRows[] = [$record['member_name'], $record['email'], $record['phone'], $record['gender'], $record['join_date'], $record['status']];
        } elseif ($reportType === 'memberships') {
            $csvRows[] = [$record['member_name'], $record['plan_name'], $record['start_date'], $record['end_date'], $record['stored_status'], $record['effective_status']];
        } elseif ($reportType === 'payments') {
            $csvRows[] = [$record['member_name'], $record['amount'], $record['payment_method'], $record['payment_date'], $record['status']];
        } elseif ($reportType === 'attendance') {
            $csvRows[] = [$record['member_name'], $record['check_in'], $record['check_out'], $record['visit_count']];
        } else {
            $csvRows[] = [$record['member_name'], $record['latest_weight'], $record['body_fat_percentage'], $record['latest_recorded_date']];
        }
    }

    $filename = 'mm-fitness-' . $reportType . '-report-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'w');
    fputcsv($output, array_map('csvSafe', $csvHeaders[$reportType]));
    foreach ($csvRows as $row) {
        fputcsv($output, array_map('csvSafe', $row));
    }
    fclose($output);
    exit;
}

$exportQuery = http_build_query([
    'report' => $reportType,
    'q' => $search,
    'status' => $statusFilter,
    'gender' => $genderFilter,
    'method' => $methodFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'export' => 'csv',
]);
$paginationQuery = http_build_query([
    'report' => $reportType,
    'q' => $search,
    'status' => $statusFilter,
    'gender' => $genderFilter,
    'method' => $methodFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
]);
$clearUrl = BASE_URL . '/admin/reports/index.php?report=' . urlencode($reportType);
$user = currentUser();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Admin Reports</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
    <style>
        body { background:#f4f7fb; min-height:100vh; }
        .report-sidebar { min-height:100vh; background:#0f172a; color:#fff; }
        .report-sidebar .nav-link { color:rgba(255,255,255,.68); border-radius:.5rem; margin-bottom:.25rem; }
        .report-sidebar .nav-link:hover, .report-sidebar .nav-link.active { color:#fff; background:rgba(255,255,255,.12); }
        .summary-card { border:1px solid #e5e7eb; border-radius:1rem; background:#fff; padding:1.15rem; height:100%; box-shadow:0 8px 24px rgba(15,23,42,.04); }
        .summary-value { font-size:1.55rem; font-weight:700; }
        .summary-label { color:#64748b; font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; font-weight:700; }
        .report-panel { border:1px solid #e5e7eb; border-radius:1rem; background:#fff; box-shadow:0 8px 24px rgba(15,23,42,.04); overflow:hidden; }
        .filter-panel { border:1px solid #e5e7eb; border-radius:1rem; background:#fff; padding:1.25rem; }
        @media print {
            .report-sidebar, .filter-panel, .report-actions, .pagination, .no-print { display:none !important; }
            body, main { background:#fff !important; padding:0 !important; }
            .container-fluid, .row, main { width:100% !important; max-width:none !important; margin:0 !important; }
            .report-panel, .summary-card { box-shadow:none !important; break-inside:avoid; }
            .table-responsive { overflow:visible !important; }
            .table { font-size:.72rem; }
        }
    </style>
</head>
<body>
<div class="container-fluid p-0">
    <div class="row g-0">
        <aside class="col-lg-2 p-3 report-sidebar no-print">
            <div class="d-flex align-items-center gap-2 mb-4"><span class="px-2 py-1 rounded bg-warning text-dark fw-bold">GM</span><span class="fw-bold">Gym Management</span></div>
            <nav class="nav flex-column" aria-label="Admin navigation">
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/dashboard.php">Dashboard</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/members/index.php">Members</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/trainers/index.php">Trainers</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/membership-plans/index.php">Membership Plans</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Memberships</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Payments</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Attendance</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Workout Plans</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                <a class="nav-link active" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php" aria-current="page">Reports</a>
                <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
            </nav>
        </aside>
        <main class="col-lg-10 px-3 px-md-4 py-4">
            <header class="d-flex flex-column flex-md-row justify-content-between align-md-items-center gap-3 mb-4">
                <div><span class="text-muted small text-uppercase fw-bold">Admin Panel</span><h1 class="h3 mb-0">Reports</h1></div>
                <div class="d-flex gap-2 report-actions">
                    <a class="btn btn-outline-success btn-sm" href="?<?php echo e($exportQuery); ?>">Export CSV</a>
                    <button class="btn btn-outline-secondary btn-sm" type="button" onclick="window.print()">Print</button>
                </div>
            </header>

            <?php if ($errorMessage !== null): ?><div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>
            <?php if ($filterErrors !== []): ?>
                <div class="alert alert-warning" role="alert"><ul class="mb-0"><?php foreach ($filterErrors as $filterError): ?><li><?php echo e($filterError); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>

            <section class="row g-3 mb-4" aria-label="Dashboard report summary">
                <?php
                $summaryCards = [
                    ['Total members', number_format($summary['total_members'])],
                    ['Active members', number_format($summary['active_members'])],
                    ['Active memberships', number_format($summary['active_memberships'])],
                    ['Paid revenue', '₹' . number_format($summary['paid_revenue'], 2)],
                    ['Attendance visits', number_format($summary['attendance_visits'])],
                    ['Workout plans', number_format($summary['workout_plans'])],
                ];
                foreach ($summaryCards as [$label, $value]): ?>
                    <div class="col-sm-6 col-xl-4"><div class="summary-card"><div class="summary-label"><?php echo e($label); ?></div><div class="summary-value"><?php echo e($value); ?></div></div></div>
                <?php endforeach; ?>
            </section>

            <section class="filter-panel mb-4 no-print">
                <form id="reportFilterForm" method="get" class="row g-3 align-items-end" aria-busy="false">
                    <div class="col-md-3">
                        <label class="form-label" for="report">Report type</label>
                        <select class="form-select" id="report" name="report">
                            <?php foreach ($reportTypes as $value => $label): ?><option value="<?php echo e($value); ?>" <?php echo $reportType === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="q">Search</label>
                        <input class="form-control" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Search report records">
                    </div>
                    <?php if ($reportType === 'members'): ?>
                        <div class="col-md-2">
                            <label class="form-label" for="status">Member status</label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach ($memberStatuses as $value): ?><option value="<?php echo e($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo e(ucfirst($value)); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="gender">Gender</label>
                            <select class="form-select" id="gender" name="gender">
                                <?php foreach ($genders as $value): ?><option value="<?php echo e($value); ?>" <?php echo $genderFilter === $value ? 'selected' : ''; ?>><?php echo e(ucfirst($value)); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php elseif ($reportType === 'memberships'): ?>
                        <div class="col-md-3">
                            <label class="form-label" for="status">Membership status</label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach ($membershipStatuses as $value): ?><option value="<?php echo e($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo e(ucfirst($value)); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php elseif ($reportType === 'payments'): ?>
                        <div class="col-md-2">
                            <label class="form-label" for="status">Payment status</label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach ($paymentStatuses as $value): ?><option value="<?php echo e($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo e(ucfirst($value)); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="method">Method</label>
                            <select class="form-select" id="method" name="method">
                                <?php foreach ($paymentMethods as $value): ?><option value="<?php echo e($value); ?>" <?php echo $methodFilter === $value ? 'selected' : ''; ?>><?php echo e(ucwords(str_replace('_', ' ', $value))); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-2">
                        <label class="form-label" for="date_from">From date</label>
                        <input class="form-control" type="date" id="date_from" name="date_from" value="<?php echo e($dateFrom); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="date_to">To date</label>
                        <input class="form-control" type="date" id="date_to" name="date_to" value="<?php echo e($dateTo); ?>">
                    </div>
                    <div class="col-12 d-flex gap-2">
                        <button class="btn btn-primary" type="submit">Filter Results</button>
                        <a class="btn btn-outline-secondary" href="<?php echo e($clearUrl); ?>">Clear filters</a>
                    </div>
                </form>
                <div id="reportLoading" class="d-none mt-3 small text-muted" role="status">Loading report…</div>
            </section>

            <?php if ($reportType === 'payments'): ?>
                <section class="row g-3 mb-4" aria-label="Filtered payment totals">
                    <?php foreach (['paid' => 'Paid revenue', 'pending' => 'Pending', 'failed' => 'Failed', 'refunded' => 'Refunded'] as $status => $label): ?>
                        <div class="col-sm-6 col-xl-3"><div class="summary-card"><div class="summary-label"><?php echo e($label); ?></div><div class="summary-value">₹<?php echo e(number_format($paymentTotals[$status], 2)); ?></div></div></div>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>

            <section class="report-panel">
                <?php if ($loadError): ?>
                    <div class="p-4 text-muted">The selected report could not be loaded.</div>
                <?php elseif ($records === []): ?>
                    <div class="p-5 text-center"><h2 class="h5">No report records found</h2><p class="text-muted mb-0">Try changing or clearing the selected filters.</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                            <?php if ($reportType === 'members'): ?>
                                <tr><th>Member name</th><th>Email</th><th>Phone</th><th>Gender</th><th>Join date</th><th>Status</th></tr>
                            <?php elseif ($reportType === 'memberships'): ?>
                                <tr><th>Member name</th><th>Membership plan</th><th>Start date</th><th>End date</th><th>Stored status</th><th>Effective status</th></tr>
                            <?php elseif ($reportType === 'payments'): ?>
                                <tr><th>Member name</th><th>Amount</th><th>Payment method</th><th>Payment date</th><th>Status</th></tr>
                            <?php elseif ($reportType === 'attendance'): ?>
                                <tr><th>Member name</th><th>Check-in</th><th>Check-out</th><th>Visit count</th></tr>
                            <?php else: ?>
                                <tr><th>Member name</th><th>Latest weight</th><th>Body-fat</th><th>Latest recorded date</th></tr>
                            <?php endif; ?>
                            </thead>
                            <tbody>
                            <?php foreach ($records as $record): ?>
                                <tr>
                                <?php if ($reportType === 'members'): ?>
                                    <td class="fw-semibold"><?php echo e($record['member_name']); ?></td>
                                    <td><?php echo e($record['email']); ?></td>
                                    <td><?php echo e($record['phone'] !== null ? $record['phone'] : 'N/A'); ?></td>
                                    <td><?php echo e($record['gender'] !== null ? ucfirst((string) $record['gender']) : 'N/A'); ?></td>
                                    <td><?php echo e(date('d M Y', strtotime((string) $record['join_date']))); ?></td>
                                    <td><?php echo e(ucfirst((string) $record['status'])); ?></td>
                                <?php elseif ($reportType === 'memberships'): ?>
                                    <td class="fw-semibold"><?php echo e($record['member_name']); ?></td>
                                    <td><?php echo e($record['plan_name']); ?></td>
                                    <td><?php echo e(date('d M Y', strtotime((string) $record['start_date']))); ?></td>
                                    <td><?php echo e(date('d M Y', strtotime((string) $record['end_date']))); ?></td>
                                    <td><?php echo e(ucfirst((string) $record['stored_status'])); ?></td>
                                    <td><span class="badge text-bg-secondary"><?php echo e(ucfirst((string) $record['effective_status'])); ?></span></td>
                                <?php elseif ($reportType === 'payments'): ?>
                                    <td class="fw-semibold"><?php echo e($record['member_name']); ?></td>
                                    <td>₹<?php echo e(number_format((float) $record['amount'], 2)); ?></td>
                                    <td><?php echo e(ucwords(str_replace('_', ' ', (string) $record['payment_method']))); ?></td>
                                    <td><?php echo e(date('d M Y, h:i A', strtotime((string) $record['payment_date']))); ?></td>
                                    <td><?php echo e(ucfirst((string) $record['status'])); ?></td>
                                <?php elseif ($reportType === 'attendance'): ?>
                                    <td class="fw-semibold"><?php echo e($record['member_name']); ?></td>
                                    <td><?php echo e(date('d M Y, h:i A', strtotime((string) $record['check_in']))); ?></td>
                                    <td><?php echo $record['check_out'] !== null ? e(date('d M Y, h:i A', strtotime((string) $record['check_out']))) : '<span class="text-muted">Not checked out</span>'; ?></td>
                                    <td><?php echo (int) $record['visit_count']; ?></td>
                                <?php else: ?>
                                    <td class="fw-semibold"><?php echo e($record['member_name']); ?></td>
                                    <td><?php echo $record['latest_weight'] !== null ? e(number_format((float) $record['latest_weight'], 2) . ' kg') : '<span class="text-muted">N/A</span>'; ?></td>
                                    <td><?php echo $record['body_fat_percentage'] !== null ? e(number_format((float) $record['body_fat_percentage'], 2) . '%') : '<span class="text-muted">N/A</span>'; ?></td>
                                    <td><?php echo $record['latest_recorded_date'] !== null ? e(date('d M Y, h:i A', strtotime((string) $record['latest_recorded_date']))) : '<span class="text-muted">No progress record</span>'; ?></td>
                                <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 border-top no-print">
                        <span class="small text-muted"><?php echo (int) $totalRecords; ?> record<?php echo $totalRecords === 1 ? '' : 's'; ?> found</span>
                        <?php if ($totalPages > 1): ?>
                            <nav aria-label="Report pages"><ul class="pagination pagination-sm mb-0">
                                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo max(1, $page - 1); ?>">Previous</a></li>
                                <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?><li class="page-item <?php echo $pageNumber === $page ? 'active' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo $pageNumber; ?>"><?php echo $pageNumber; ?></a></li><?php endfor; ?>
                                <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo min($totalPages, $page + 1); ?>">Next</a></li>
                            </ul></nav>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
            <div class="small text-muted mt-3">Dates and effective membership status use <?php echo e(APP_TIMEZONE); ?> (<?php echo e($today); ?>).</div>
        </main>
    </div>
</div>
<script>
    document.getElementById('reportFilterForm')?.addEventListener('submit', function () {
        this.setAttribute('aria-busy', 'true');
        document.getElementById('reportLoading')?.classList.remove('d-none');
    });
</script>
</body>
</html>
