<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';

requireRole('admin');

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = isset($_GET['status']) && in_array($_GET['status'], ['all', 'active', 'completed', 'cancelled'], true)
    ? (string) $_GET['status']
    : 'all';
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;
$plans = [];
$totalPlans = 0;
$totalPages = 1;
$loadError = false;
$successMessage = getFlash('success');
$errorMessage = getFlash('error');

$whereSql = ' WHERE 1 = 1';
$params = [];
if ($search !== '') {
    $whereSql .= " AND (LOWER(wp.title) LIKE LOWER(:search_title)
        OR LOWER(COALESCE(wp.goal, '')) LIKE LOWER(:search_goal)
        OR LOWER(member_user.full_name) LIKE LOWER(:search_member)
        OR LOWER(trainer_user.full_name) LIKE LOWER(:search_trainer))";
    $searchValue = '%' . $search . '%';
    $params = [
        ':search_title' => $searchValue,
        ':search_goal' => $searchValue,
        ':search_member' => $searchValue,
        ':search_trainer' => $searchValue,
    ];
}
if ($statusFilter !== 'all') {
    $whereSql .= ' AND wp.status = :status';
    $params[':status'] = $statusFilter;
}

$fromSql = ' FROM workout_plans wp
    INNER JOIN members m ON m.id = wp.member_id
    INNER JOIN users member_user ON member_user.id = m.user_id
    INNER JOIN trainers t ON t.id = wp.trainer_id
    INNER JOIN users trainer_user ON trainer_user.id = t.user_id';

try {
    $pdo = getDatabaseConnection();
    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $whereSql);
    $countStmt->execute($params);
    $totalPlans = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalPlans / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        'SELECT wp.id, wp.title, wp.goal, wp.start_date, wp.end_date, wp.status,
                member_user.full_name AS member_name, trainer_user.full_name AS trainer_name'
        . $fromSql . $whereSql . ' ORDER BY wp.created_at DESC, wp.id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $plans = $listStmt->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Workout plans list failed: ' . $e->getMessage());
    }
    $loadError = true;
    $errorMessage = 'Workout plans are temporarily unavailable. Please try again later.';
}

$paginationQuery = http_build_query(['q' => $search, 'status' => $statusFilter]);
$statusClasses = [
    'active' => 'success',
    'completed' => 'secondary',
    'cancelled' => 'danger',
];
$user = currentUser();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Workout Plans</title>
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
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Memberships</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Payments</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Attendance</a>
                    <a class="nav-link active bg-white bg-opacity-10 text-white" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php" aria-current="page">Workout Plans</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
                </nav>
            </aside>
            <main class="col-lg-10 px-3 px-md-4 py-4 workout-reveal">
                <header class="page-topbar">
                    <div>
                        <span class="page-kicker">Admin Panel</span>
                        <h1 class="page-title">Workout Plans</h1>
                    </div>
                    <div class="page-actions">
                        <span class="small text-muted d-none d-md-inline"><?php echo e($user['full_name'] ?? 'Administrator'); ?></span>
                        <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/create.php">Create plan</a>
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
                        <div class="col-md-7">
                            <label for="q" class="form-label fw-semibold">Search plans</label>
                            <input class="form-control" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Title, goal, member or trainer">
                        </div>
                        <div class="col-md-3">
                            <label for="status" class="form-label fw-semibold">Status</label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach (['all' => 'All statuses', 'active' => 'Active', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $value => $label): ?>
                                    <option value="<?php echo e($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex gap-2">
                            <button class="btn btn-outline-primary flex-grow-1" type="submit">Filter</button>
                            <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php" aria-label="Clear filters" title="Clear filters">Clear</a>
                        </div>
                    </form>
                </section>

                <section class="table-panel">
                    <?php if ($loadError): ?>
                        <div class="p-4 text-muted">The list could not be loaded.</div>
                    <?php elseif ($plans === []): ?>
                        <div class="empty-state border-0 shadow-none">
                            <h2 class="h5">No workout plans found</h2>
                            <p class="text-muted mb-3">Create a plan for an active member and trainer to get started.</p>
                            <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/create.php">Create plan</a>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead><tr><th>Plan title</th><th>Member</th><th>Trainer</th><th>Goal</th><th>Dates</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                                <tbody>
                                    <?php foreach ($plans as $plan): ?>
                                        <?php $planStatus = (string) $plan['status']; ?>
                                        <tr>
                                            <td class="fw-semibold"><?php echo e($plan['title']); ?></td>
                                            <td><?php echo e($plan['member_name']); ?></td>
                                            <td><?php echo e($plan['trainer_name']); ?></td>
                                            <td><?php echo e($plan['goal'] !== null && $plan['goal'] !== '' ? $plan['goal'] : 'Not specified'); ?></td>
                                            <td class="text-nowrap"><span><?php echo e(date('d M Y', strtotime((string) $plan['start_date']))); ?></span><br><span class="small text-muted">to <?php echo e(date('d M Y', strtotime((string) $plan['end_date']))); ?></span></td>
                                            <td><span class="badge text-bg-<?php echo e($statusClasses[$planStatus] ?? 'secondary'); ?>"><?php echo e(ucfirst($planStatus)); ?></span></td>
                                            <td class="text-end text-nowrap">
                                                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/view.php?id=<?php echo (int) $plan['id']; ?>">View</a>
                                                <a class="btn btn-sm btn-outline-primary" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/edit.php?id=<?php echo (int) $plan['id']; ?>">Edit</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 border-top">
                            <span class="small text-muted"><?php echo e($totalPlans); ?> plan<?php echo $totalPlans === 1 ? '' : 's'; ?> found</span>
                            <?php if ($totalPages > 1): ?>
                                <nav aria-label="Workout plan pages">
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
