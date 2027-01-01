<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$search = sanitizeString((string) ($_GET['q'] ?? ''));
$statusFilter = isset($_GET['status']) && array_key_exists((string) $_GET['status'], paymentStatuses())
    ? (string) $_GET['status']
    : 'all';
$methodFilter = isset($_GET['method']) && array_key_exists((string) $_GET['method'], paymentMethods())
    ? (string) $_GET['method']
    : 'all';
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$dateFromFilter = $dateFrom !== '' && isValidPaymentDate($dateFrom) ? $dateFrom : '';
$dateToFilter = $dateTo !== '' && isValidPaymentDate($dateTo) ? $dateTo : '';
$filterErrors = [];
if ($dateFrom !== '' && $dateFromFilter === '') {
    $filterErrors[] = 'Enter a valid start date for the date filter.';
}
if ($dateTo !== '' && $dateToFilter === '') {
    $filterErrors[] = 'Enter a valid end date for the date filter.';
}
if ($dateFromFilter !== '' && $dateToFilter !== '' && $dateFromFilter > $dateToFilter) {
    $filterErrors[] = 'The start date must be on or before the end date.';
    $dateFromFilter = '';
    $dateToFilter = '';
}

$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;
$payments = [];
$totalPayments = 0;
$totalPages = 1;
$totals = ['paid' => 0.0, 'pending' => 0.0, 'failed' => 0.0, 'refunded' => 0.0];
$loadError = false;
$successMessage = getFlash('success');
$errorMessage = getFlash('error');

$fromSql = ' FROM payments p
    INNER JOIN memberships m ON m.id = p.membership_id
    INNER JOIN members mem ON mem.id = m.member_id
    INNER JOIN users u ON u.id = mem.user_id
    INNER JOIN membership_plans mp ON mp.id = m.plan_id';
$whereSql = ' WHERE 1 = 1';
$params = [];

if ($search !== '') {
    $searchValue = '%' . $search . '%';
    $whereSql .= ' AND (u.full_name LIKE :member_name OR CAST(p.id AS CHAR) LIKE :payment_id OR COALESCE(p.transaction_reference, \'\') LIKE :reference)';
    $params[':member_name'] = $searchValue;
    $params[':payment_id'] = $searchValue;
    $params[':reference'] = $searchValue;
}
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

try {
    $pdo = getDatabaseConnection();

    $totalsStmt = $pdo->query(
        "SELECT COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) AS paid_total,
                COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END), 0) AS pending_total,
                COALESCE(SUM(CASE WHEN status = 'failed' THEN amount ELSE 0 END), 0) AS failed_total,
                COALESCE(SUM(CASE WHEN status = 'refunded' THEN amount ELSE 0 END), 0) AS refunded_total
         FROM payments"
    );
    $totalsRow = $totalsStmt->fetch();
    foreach (['paid', 'pending', 'failed', 'refunded'] as $status) {
        $totals[$status] = (float) ($totalsRow[$status . '_total'] ?? 0);
    }

    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $whereSql);
    $countStmt->execute($params);
    $totalPayments = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalPayments / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        'SELECT p.id, p.membership_id, p.amount, p.payment_method, p.transaction_reference,
                p.payment_date, p.status, u.full_name AS member_name, u.email, u.phone,
                mp.name AS plan_name, m.start_date, m.end_date'
        . $fromSql . $whereSql . ' ORDER BY p.payment_date DESC, p.id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $payments = $listStmt->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Payment list failed: ' . $e->getMessage());
    }
    $loadError = true;
    $errorMessage = 'Payments are temporarily unavailable. Please try again later.';
}

$paginationQuery = http_build_query([
    'q' => $search,
    'status' => $statusFilter,
    'method' => $methodFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Payments</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <aside class="col-lg-2 p-3 text-white" style="min-height:100vh;background:#0f172a">
                <div class="d-flex align-items-center gap-2 mb-4">
                    <span class="px-2 py-1 rounded bg-warning text-dark fw-bold">GM</span>
                    <span class="fw-bold">MM Fitness Club</span>
                </div>
                <nav class="nav flex-column" aria-label="Admin navigation">
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/dashboard.php">Dashboard</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/members/index.php">Members</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/trainers/index.php">Trainers</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/membership-plans/index.php">Membership Plans</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Memberships</a>
                    <a class="nav-link active bg-white bg-opacity-10 text-white" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php" aria-current="page">Payments</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Attendance</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Workout Plans</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
                </nav>
            </aside>
            <main class="col-lg-10 px-3 px-md-4 py-4 workout-reveal">
                <header class="page-topbar">
                    <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Payments</h1></div>
                    <div class="page-actions"><a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/payments/create.php">Record payment</a></div>
                </header>

                <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>
                <?php if ($filterErrors !== []): ?>
                    <div class="alert alert-warning" role="status"><ul class="mb-0"><?php foreach ($filterErrors as $filterError): ?><li><?php echo e($filterError); ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>

                <section class="row g-3 mb-4" aria-label="Payment totals across all records">
                    <?php foreach (paymentStatuses() as $status => $label): ?>
                        <div class="col-sm-6 col-xl-3">
                            <div class="summary-card h-100">
                                <div class="summary-label">Total <?php echo e($label); ?></div>
                                <div class="summary-value">₹<?php echo e(number_format($totals[$status], 2)); ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>

                <section class="filter-panel">
                    <form method="get" class="row g-3 align-items-end">
                        <div class="col-md-6 col-xl-4">
                            <label class="form-label" for="q">Search payments</label>
                            <input class="form-control" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Member, payment ID, or reference">
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="status">Status</label>
                            <select class="form-select" id="status" name="status">
                                <option value="all">All statuses</option>
                                <?php foreach (paymentStatuses() as $value => $label): ?>
                                    <option value="<?php echo e($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="method">Method</label>
                            <select class="form-select" id="method" name="method">
                                <option value="all">All methods</option>
                                <?php foreach (paymentMethods() as $value => $label): ?>
                                    <option value="<?php echo e($value); ?>" <?php echo $methodFilter === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="date_from">From</label>
                            <input class="form-control" type="date" id="date_from" name="date_from" value="<?php echo e($dateFrom); ?>">
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="date_to">To</label>
                            <input class="form-control" type="date" id="date_to" name="date_to" value="<?php echo e($dateTo); ?>">
                        </div>
                        <div class="col-12 d-flex gap-2">
                            <button class="btn btn-outline-primary" type="submit">Filter Results</button>
                            <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Clear filters</a>
                        </div>
                    </form>
                </section>

                <section class="table-panel">
                    <?php if ($loadError): ?>
                        <div class="p-4 text-muted">The payment list could not be loaded.</div>
                    <?php elseif ($payments === []): ?>
                        <div class="empty-state border-0 shadow-none">
                            <h2 class="h5">No payments found</h2>
                            <p class="text-muted mb-3"><?php echo $search !== '' || $statusFilter !== 'all' || $methodFilter !== 'all' || $dateFrom !== '' || $dateTo !== '' ? 'Try adjusting or clearing the selected filters.' : 'Record a payment against an existing membership to get started.'; ?></p>
                            <?php if ($search === '' && $statusFilter === 'all' && $methodFilter === 'all' && $dateFrom === '' && $dateTo === ''): ?>
                                <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/payments/create.php">Record payment</a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead><tr><th scope="col">Payment</th><th scope="col">Member</th><th scope="col">Membership plan</th><th scope="col">Amount</th><th scope="col">Method</th><th scope="col">Reference</th><th scope="col">Payment date</th><th scope="col">Status</th><th scope="col" class="text-end">Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($payments as $payment): ?>
                                        <tr>
                                            <td class="text-nowrap">#<?php echo (int) $payment['id']; ?></td>
                                            <td><div class="fw-semibold"><?php echo e($payment['member_name']); ?></div><div class="small text-muted"><?php echo e($payment['email']); ?><?php if (!empty($payment['phone'])): ?> · <?php echo e($payment['phone']); ?><?php endif; ?></div></td>
                                            <td><div><?php echo e($payment['plan_name']); ?></div><div class="small text-muted">Membership #<?php echo (int) $payment['membership_id']; ?></div></td>
                                            <td class="text-nowrap">₹<?php echo e(number_format((float) $payment['amount'], 2)); ?></td>
                                            <td><?php echo e(paymentMethods()[$payment['payment_method']] ?? (string) $payment['payment_method']); ?></td>
                                            <td><?php echo e($payment['transaction_reference'] !== null && $payment['transaction_reference'] !== '' ? $payment['transaction_reference'] : '—'); ?></td>
                                            <td class="text-nowrap"><?php echo e(date('d M Y, h:i A', strtotime((string) $payment['payment_date']))); ?></td>
                                            <td><span class="badge text-bg-<?php echo e(paymentStatusBadgeClass((string) $payment['status'])); ?>"><?php echo e(paymentStatuses()[$payment['status']] ?? (string) $payment['status']); ?></span></td>
                                            <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/payments/view.php?id=<?php echo (int) $payment['id']; ?>">View</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 border-top">
                            <span class="small text-muted"><?php echo e($totalPayments); ?> payment<?php echo $totalPayments === 1 ? '' : 's'; ?> found</span>
                            <?php if ($totalPages > 1): ?>
                                <nav aria-label="Payment pages">
                                    <ul class="pagination pagination-sm mb-0">
                                        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo max(1, $page - 1); ?>">Previous</a></li>
                                        <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                                            <li class="page-item <?php echo $pageNumber === $page ? 'active' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo $pageNumber; ?>" <?php echo $pageNumber === $page ? 'aria-current="page"' : ''; ?>><?php echo $pageNumber; ?></a></li>
                                        <?php endfor; ?>
                                        <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo min($totalPages, $page + 1); ?>">Next</a></li>
                                    </ul>
                                </nav>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
