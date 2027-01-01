<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$search = sanitizeString((string) ($_GET['q'] ?? ''));
$statusFilter = isset($_GET['status']) && in_array($_GET['status'], ['all', 'active', 'expired', 'pending', 'cancelled'], true)
    ? (string) $_GET['status']
    : 'all';
$planFilter = filter_var($_GET['plan_id'] ?? 'all', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$planFilter = $planFilter === false ? 'all' : (string) $planFilter;
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;
$memberships = [];
$plans = [];
$totalMemberships = 0;
$totalPages = 1;
$loadError = false;
$successMessage = getFlash('success');
$errorMessage = getFlash('error');
$today = date('Y-m-d');

$fromSql = ' FROM memberships m
    INNER JOIN members mem ON mem.id = m.member_id
    INNER JOIN users u ON u.id = mem.user_id
    INNER JOIN membership_plans mp ON mp.id = m.plan_id
    LEFT JOIN (
        SELECT membership_id,
               SUM(CASE WHEN status = \'paid\' THEN amount ELSE 0 END) AS paid_total,
               SUM(CASE WHEN status = \'pending\' THEN amount ELSE 0 END) AS pending_total,
               COUNT(*) AS payment_count
        FROM payments
        GROUP BY membership_id
    ) payment_summary ON payment_summary.membership_id = m.id';
$whereSql = ' WHERE 1 = 1';
$params = [];

if ($search !== '') {
    $searchValue = '%' . $search . '%';
    $whereSql .= ' AND (u.full_name LIKE :search_name OR u.email LIKE :search_email OR CAST(m.id AS CHAR) LIKE :search_id)';
    $params[':search_name'] = $searchValue;
    $params[':search_email'] = $searchValue;
    $params[':search_id'] = $searchValue;
}

if ($statusFilter === 'active') {
    $whereSql .= " AND m.status = 'active' AND m.end_date >= :status_date";
    $params[':status_date'] = $today;
} elseif ($statusFilter === 'expired') {
    $whereSql .= " AND (m.status = 'expired' OR (m.status = 'active' AND m.end_date < :status_date))";
    $params[':status_date'] = $today;
} elseif (in_array($statusFilter, ['pending', 'cancelled'], true)) {
    $whereSql .= ' AND m.status = :status';
    $params[':status'] = $statusFilter;
}

if ($planFilter !== 'all') {
    $whereSql .= ' AND m.plan_id = :plan_id';
    $params[':plan_id'] = (int) $planFilter;
}

try {
    $pdo = getDatabaseConnection();
    $plans = $pdo->query('SELECT id, name FROM membership_plans ORDER BY name ASC')->fetchAll();

    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $whereSql);
    $countStmt->execute($params);
    $totalMemberships = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalMemberships / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        'SELECT m.id, m.member_id, m.plan_id, m.start_date, m.end_date,
                CASE WHEN m.status = \'active\' AND m.end_date < :today THEN \'expired\' ELSE m.status END AS display_status,
                u.full_name, u.email, u.phone, mp.name AS plan_name,
                COALESCE(payment_summary.paid_total, 0) AS paid_total,
                COALESCE(payment_summary.pending_total, 0) AS pending_total,
                COALESCE(payment_summary.payment_count, 0) AS payment_count'
        . $fromSql . $whereSql . ' ORDER BY m.created_at DESC, m.id DESC LIMIT :limit OFFSET :offset'
    );
    $listParams = [':today' => $today] + $params;
    foreach ($listParams as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $memberships = $listStmt->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership list failed: ' . $e->getMessage());
    }
    $loadError = true;
    $errorMessage = 'Memberships are temporarily unavailable. Please try again later.';
}

$paginationQuery = http_build_query([
    'q' => $search,
    'status' => $statusFilter,
    'plan_id' => $planFilter,
]);
$statusClasses = [
    'active' => 'success',
    'expired' => 'secondary',
    'pending' => 'warning',
    'cancelled' => 'danger',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Memberships</title>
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
                    <span class="fw-bold">Gym Management</span>
                </div>
                <nav class="nav flex-column" aria-label="Admin navigation">
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/dashboard.php">Dashboard</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/members/index.php">Members</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/trainers/index.php">Trainers</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/membership-plans/index.php">Membership Plans</a>
                    <a class="nav-link active bg-white bg-opacity-10 text-white" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php" aria-current="page">Memberships</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Payments</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Attendance</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Workout Plans</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
                </nav>
            </aside>
            <main class="col-lg-10 px-3 px-md-4 py-4 workout-reveal">
                <header class="page-topbar">
                    <div>
                        <span class="page-kicker">Admin Panel</span>
                        <h1 class="page-title">Memberships</h1>
                    </div>
                    <div class="page-actions">
                        <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/create.php">Assign membership</a>
                    </div>
                </header>

                <?php if ($successMessage !== null): ?>
                    <div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div>
                <?php endif; ?>
                <?php if ($errorMessage !== null): ?>
                    <div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div>
                <?php endif; ?>

                <section class="filter-panel mb-3">
                    <form method="get" class="row g-2 align-items-end">
                        <div class="col-md-5">
                            <label for="q" class="form-label fw-semibold">Search memberships</label>
                            <input class="form-control" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Member name, email, or membership ID">
                        </div>
                        <div class="col-md-3">
                            <label for="status" class="form-label fw-semibold">Status</label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach (['all' => 'All statuses', 'active' => 'Active', 'expired' => 'Expired', 'pending' => 'Pending', 'cancelled' => 'Cancelled'] as $value => $label): ?>
                                    <option value="<?php echo e($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label for="plan_id" class="form-label fw-semibold">Plan</label>
                            <select class="form-select" id="plan_id" name="plan_id">
                                <option value="all">All plans</option>
                                <?php foreach ($plans as $plan): ?>
                                    <option value="<?php echo (int) $plan['id']; ?>" <?php echo $planFilter === (string) $plan['id'] ? 'selected' : ''; ?>><?php echo e($plan['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex gap-2">
                            <button class="btn btn-outline-primary flex-grow-1" type="submit">Filter</button>
                            <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php" aria-label="Clear filters" title="Clear filters">Clear</a>
                        </div>
                    </form>
                </section>

                <section class="table-panel">
                    <?php if ($loadError): ?>
                        <div class="p-4 text-muted">The membership list could not be loaded.</div>
                    <?php elseif ($memberships === []): ?>
                        <div class="empty-state border-0 shadow-none">
                            <h2 class="h5">No memberships found</h2>
                            <p class="text-muted mb-3"><?php echo $search !== '' || $statusFilter !== 'all' || $planFilter !== 'all' ? 'Try changing or clearing the current filters.' : 'Assign a membership to an active member to get started.'; ?></p>
                            <?php if ($search === '' && $statusFilter === 'all' && $planFilter === 'all'): ?>
                                <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/create.php">Assign membership</a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">ID</th>
                                        <th scope="col">Member</th>
                                        <th scope="col">Plan</th>
                                        <th scope="col">Start</th>
                                        <th scope="col">End</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Payments</th>
                                        <th scope="col" class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($memberships as $membership): ?>
                                        <?php $membershipStatus = effectiveMembershipStatus((string) $membership['display_status'], (string) $membership['end_date']); ?>
                                        <tr>
                                            <td>#<?php echo (int) $membership['id']; ?></td>
                                            <td>
                                                <div class="fw-semibold"><?php echo e($membership['full_name']); ?></div>
                                                <div class="small text-muted"><?php echo e($membership['email']); ?><?php if (!empty($membership['phone'])): ?> · <?php echo e($membership['phone']); ?><?php endif; ?></div>
                                            </td>
                                            <td><?php echo e($membership['plan_name']); ?></td>
                                            <td class="text-nowrap"><?php echo e(date('d M Y', strtotime((string) $membership['start_date']))); ?></td>
                                            <td class="text-nowrap"><?php echo e(date('d M Y', strtotime((string) $membership['end_date']))); ?></td>
                                            <td><span class="badge text-bg-<?php echo e($statusClasses[$membershipStatus] ?? 'secondary'); ?>"><?php echo e(ucfirst($membershipStatus)); ?></span></td>
                                            <td class="small text-nowrap">
                                                <?php if ((int) $membership['payment_count'] === 0): ?>
                                                    <span class="text-muted">No payments</span>
                                                <?php else: ?>
                                                    <div>Paid: ₹<?php echo e(number_format((float) $membership['paid_total'], 2)); ?></div>
                                                    <div class="text-muted">Pending: ₹<?php echo e(number_format((float) $membership['pending_total'], 2)); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end text-nowrap">
                                                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/memberships/view.php?id=<?php echo (int) $membership['id']; ?>">View</a>
                                                <a class="btn btn-sm btn-outline-primary" href="<?php echo e(BASE_URL); ?>/admin/memberships/edit.php?id=<?php echo (int) $membership['id']; ?>">Edit</a>
                                                <a class="btn btn-sm btn-outline-success" href="<?php echo e(BASE_URL); ?>/admin/memberships/renew.php?id=<?php echo (int) $membership['id']; ?>">Renew</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 border-top">
                            <span class="small text-muted"><?php echo e($totalMemberships); ?> membership<?php echo $totalMemberships === 1 ? '' : 's'; ?> found</span>
                            <?php if ($totalPages > 1): ?>
                                <nav aria-label="Membership pages">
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
