<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$search = isset($_GET['q']) && is_string($_GET['q']) ? sanitizeString(substr($_GET['q'], 0, 100)) : '';
$memberInput = filter_var($_GET['member_id'] ?? 'all', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$memberFilter = $memberInput === false ? 'all' : (string) $memberInput;
$planInput = filter_var($_GET['plan_id'] ?? 'all', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$planFilter = $planInput === false ? 'all' : (string) $planInput;
$dateFrom = isset($_GET['date_from']) && is_string($_GET['date_from']) ? trim($_GET['date_from']) : '';
$dateTo = isset($_GET['date_to']) && is_string($_GET['date_to']) ? trim($_GET['date_to']) : '';

function validProgressFilterDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(APP_TIMEZONE));
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

$filterErrors = [];
$dateFromFilter = $dateFrom !== '' && validProgressFilterDate($dateFrom) ? $dateFrom : '';
$dateToFilter = $dateTo !== '' && validProgressFilterDate($dateTo) ? $dateTo : '';
if ($dateFrom !== '' && $dateFromFilter === '') {
    $filterErrors[] = 'Enter a valid from date.';
}
if ($dateTo !== '' && $dateToFilter === '') {
    $filterErrors[] = 'Enter a valid to date.';
}
if ($dateFromFilter !== '' && $dateToFilter !== '' && $dateFromFilter > $dateToFilter) {
    $filterErrors[] = 'The from date must be on or before the to date.';
    $dateFromFilter = '';
    $dateToFilter = '';
}

$pageInput = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $pageInput === false ? 1 : $pageInput;
$perPage = 10;
$records = [];
$members = [];
$plans = [];
$totalRecords = 0;
$totalPages = 1;
$loadError = false;
$successMessage = getFlash('success');
$errorMessage = getFlash('error');

$fromSql = ' FROM progress p
    INNER JOIN members m ON m.id = p.member_id
    INNER JOIN users u ON u.id = m.user_id
    LEFT JOIN workout_plans wp ON wp.id = p.workout_plan_id AND wp.member_id = p.member_id';
$whereSql = ' WHERE 1 = 1';
$params = [];

if ($search !== '') {
    $searchValue = '%' . $search . '%';
    $whereSql .= ' AND (u.full_name LIKE :search_name OR u.email LIKE :search_email OR COALESCE(wp.title, \'\') LIKE :search_plan)';
    $params[':search_name'] = $searchValue;
    $params[':search_email'] = $searchValue;
    $params[':search_plan'] = $searchValue;
}
if ($memberFilter !== 'all') {
    $whereSql .= ' AND p.member_id = :member_id';
    $params[':member_id'] = (int) $memberFilter;
}
if ($planFilter !== 'all') {
    $whereSql .= ' AND p.workout_plan_id = :plan_id';
    $params[':plan_id'] = (int) $planFilter;
}
if ($dateFromFilter !== '') {
    $whereSql .= ' AND p.recorded_at >= :date_from';
    $params[':date_from'] = $dateFromFilter . ' 00:00:00';
}
if ($dateToFilter !== '') {
    $whereSql .= ' AND p.recorded_at <= :date_to';
    $params[':date_to'] = $dateToFilter . ' 23:59:59';
}

try {
    $pdo = getDatabaseConnection();
    $members = $pdo->query('SELECT m.id, u.full_name FROM members m INNER JOIN users u ON u.id = m.user_id ORDER BY u.full_name ASC')->fetchAll();
    $plans = $pdo->query('SELECT wp.id, wp.title, wp.member_id, u.full_name AS member_name FROM workout_plans wp INNER JOIN members m ON m.id = wp.member_id INNER JOIN users u ON u.id = m.user_id ORDER BY wp.title ASC')->fetchAll();

    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $whereSql);
    $countStmt->execute($params);
    $totalRecords = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRecords / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        'SELECT p.id, p.member_id, p.workout_plan_id, p.weight, p.body_fat_percentage, p.recorded_at,
                u.full_name AS member_name, u.email,
                wp.title AS workout_plan_title'
        . $fromSql . $whereSql . ' ORDER BY p.recorded_at DESC, p.id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $records = $listStmt->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Admin progress list failed: ' . $e->getMessage());
    }
    $loadError = true;
    $errorMessage = 'Progress records are temporarily unavailable. Please try again later.';
}

$paginationQuery = http_build_query([
    'q' => $search,
    'member_id' => $memberFilter,
    'plan_id' => $planFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Progress Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
<div class="container-fluid p-0">
    <div class="row g-0">
        <aside class="col-lg-2 p-3 text-white" style="min-height:100vh;background:#0f172a">
            <div class="d-flex align-items-center gap-2 mb-4"><span class="px-2 py-1 rounded bg-warning text-dark fw-bold">GM</span><span class="fw-bold">Gym Management</span></div>
            <nav class="nav flex-column" aria-label="Admin navigation">
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/dashboard.php">Dashboard</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/members/index.php">Members</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/trainers/index.php">Trainers</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/membership-plans/index.php">Membership Plans</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Memberships</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Payments</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Attendance</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Workout Plans</a>
                <a class="nav-link active bg-white bg-opacity-10 text-white" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php" aria-current="page">Progress</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
            </nav>
        </aside>
        <main class="col-lg-10 px-3 px-md-4 py-4 workout-reveal">
            <header class="page-topbar">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Progress Management</h1></div>
                <div class="page-actions"><a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/progress/create.php">Add progress</a></div>
            </header>
            <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
            <?php if ($errorMessage !== null): ?><div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>
            <?php if ($filterErrors !== []): ?><div class="alert alert-warning" role="alert"><ul class="mb-0"><?php foreach ($filterErrors as $filterError): ?><li><?php echo e($filterError); ?></li><?php endforeach; ?></ul></div><?php endif; ?>

            <section class="filter-panel mb-3">
                <form method="get" class="row g-3 align-items-end">
                    <div class="col-md-4"><label class="form-label" for="q">Search</label><input class="form-control" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Member, email or workout plan"></div>
                    <div class="col-md-4"><label class="form-label" for="member_id">Member</label><select class="form-select" id="member_id" name="member_id"><option value="all">All members</option><?php foreach ($members as $member): ?><option value="<?php echo (int) $member['id']; ?>" <?php echo $memberFilter === (string) $member['id'] ? 'selected' : ''; ?>><?php echo e($member['full_name']); ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-4"><label class="form-label" for="plan_id">Workout plan</label><select class="form-select" id="plan_id" name="plan_id"><option value="all">All plans</option><?php foreach ($plans as $plan): ?><option value="<?php echo (int) $plan['id']; ?>" <?php echo $planFilter === (string) $plan['id'] ? 'selected' : ''; ?>><?php echo e($plan['title']); ?> · <?php echo e($plan['member_name']); ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-3"><label class="form-label" for="date_from">From date</label><input class="form-control" type="date" id="date_from" name="date_from" value="<?php echo e($dateFrom); ?>"></div>
                    <div class="col-md-3"><label class="form-label" for="date_to">To date</label><input class="form-control" type="date" id="date_to" name="date_to" value="<?php echo e($dateTo); ?>"></div>
                    <div class="col-md-6 d-flex gap-2"><button class="btn btn-outline-primary" type="submit">Filter Results</button><a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Clear filters</a></div>
                </form>
            </section>

            <section class="table-panel">
                <?php if ($loadError): ?><div class="p-4 text-muted">The progress list could not be loaded.</div>
                <?php elseif ($records === []): ?><div class="empty-state border-0 shadow-none"><h2 class="h5">No progress records found</h2><p class="text-muted mb-3">Try changing the filters or add a progress record.</p><a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/progress/create.php">Add progress</a></div>
                <?php else: ?>
                    <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Member</th><th>Workout plan</th><th>Weight</th><th>Body fat</th><th>Recorded</th><th class="text-end">Actions</th></tr></thead><tbody>
                    <?php foreach ($records as $record): ?>
                        <tr>
                            <td><div class="fw-semibold"><?php echo e($record['member_name']); ?></div><div class="small text-muted"><?php echo e($record['email']); ?></div></td>
                            <td><?php echo $record['workout_plan_title'] !== null ? e($record['workout_plan_title']) : '<span class="text-muted">Not assigned</span>'; ?></td>
                            <td><?php echo $record['weight'] !== null ? e(number_format((float) $record['weight'], 2) . ' kg') : '<span class="text-muted">N/A</span>'; ?></td>
                            <td><?php echo $record['body_fat_percentage'] !== null ? e(number_format((float) $record['body_fat_percentage'], 2) . '%') : '<span class="text-muted">N/A</span>'; ?></td>
                            <td class="text-nowrap"><?php echo e(formatProgressRecordedAt((string) $record['recorded_at'])); ?></td>
                            <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/progress/view.php?id=<?php echo (int) $record['id']; ?>">View</a> <a class="btn btn-sm btn-outline-primary" href="<?php echo e(BASE_URL); ?>/admin/progress/edit.php?id=<?php echo (int) $record['id']; ?>">Edit</a> <form method="post" action="<?php echo e(BASE_URL); ?>/admin/progress/delete.php" class="d-inline" onsubmit="return confirm('Delete this progress record permanently?');"><?php echo csrfField(); ?><input type="hidden" name="id" value="<?php echo (int) $record['id']; ?>"><button type="submit" class="btn btn-sm btn-outline-danger">Delete</button></form></td>
                        </tr>
                    <?php endforeach; ?></tbody></table></div>
                    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 border-top"><span class="small text-muted"><?php echo (int) $totalRecords; ?> progress record<?php echo $totalRecords === 1 ? '' : 's'; ?> found</span>
                        <?php if ($totalPages > 1): ?><nav aria-label="Progress pages"><ul class="pagination pagination-sm mb-0"><li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo max(1, $page - 1); ?>">Previous</a></li><?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?><li class="page-item <?php echo $pageNumber === $page ? 'active' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo $pageNumber; ?>"><?php echo $pageNumber; ?></a></li><?php endfor; ?><li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e($paginationQuery); ?>&amp;page=<?php echo min($totalPages, $page + 1); ?>">Next</a></li></ul></nav><?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>
</body>
</html>
