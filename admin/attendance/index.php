<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput) ? sanitizeString($searchInput) : '';
$statusInput = $_GET['status'] ?? 'all';
$statusFilter = is_string($statusInput) && in_array($statusInput, ['all', 'open', 'completed'], true)
    ? $statusInput
    : 'all';
$dateFromInput = $_GET['date_from'] ?? '';
$dateToInput = $_GET['date_to'] ?? '';
$dateFrom = is_string($dateFromInput) ? trim($dateFromInput) : '';
$dateTo = is_string($dateToInput) ? trim($dateToInput) : '';
$dateFromFilter = $dateFrom !== '' && isValidAttendanceDate($dateFrom) ? $dateFrom : '';
$dateToFilter = $dateTo !== '' && isValidAttendanceDate($dateTo) ? $dateTo : '';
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

$pageInput = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $pageInput === false ? 1 : $pageInput;
$perPage = 10;
$attendances = [];
$totalAttendances = 0;
$totalPages = 1;
$loadError = false;
$successMessage = getFlash('success');
$errorMessage = getFlash('error');

$fromSql = ' FROM attendance a
    INNER JOIN members mem ON mem.id = a.member_id
    INNER JOIN users u ON u.id = mem.user_id';
$whereSql = ' WHERE 1 = 1';
$params = [];

if ($search !== '') {
    $searchValue = '%' . $search . '%';
    $whereSql .= ' AND (u.full_name LIKE :member_name OR u.email LIKE :member_email OR CAST(mem.id AS CHAR) LIKE :member_id OR CAST(a.id AS CHAR) LIKE :attendance_id)';
    $params[':member_name'] = $searchValue;
    $params[':member_email'] = $searchValue;
    $params[':member_id'] = $searchValue;
    $params[':attendance_id'] = $searchValue;
}
if ($statusFilter === 'open') {
    $whereSql .= ' AND a.check_out IS NULL';
} elseif ($statusFilter === 'completed') {
    $whereSql .= ' AND a.check_out IS NOT NULL';
}
if ($dateFromFilter !== '') {
    $whereSql .= ' AND a.check_in >= :date_from';
    $params[':date_from'] = $dateFromFilter . ' 00:00:00';
}
if ($dateToFilter !== '') {
    $whereSql .= ' AND a.check_in <= :date_to';
    $params[':date_to'] = $dateToFilter . ' 23:59:59';
}

try {
    $pdo = getDatabaseConnection();
    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $fromSql . $whereSql);
    $countStmt->execute($params);
    $totalAttendances = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalAttendances / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        'SELECT a.id, a.member_id, a.check_in, a.check_out, a.notes,
                u.full_name AS member_name, u.email, u.phone'
        . $fromSql . $whereSql . ' ORDER BY a.check_in DESC, a.id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $listStmt->bindValue($key, $value);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $attendances = $listStmt->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Attendance list failed: ' . $e->getMessage());
    }
    $loadError = true;
    $errorMessage = 'Attendance records are temporarily unavailable. Please try again later.';
}

$paginationQuery = http_build_query([
    'q' => $search,
    'status' => $statusFilter,
    'date_from' => $dateFromFilter,
    'date_to' => $dateToFilter,
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Attendance</title>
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
                    <a class="nav-link active bg-white bg-opacity-10 text-white" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php" aria-current="page">Attendance</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Workout Plans</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                    <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
                </nav>
            </aside>
            <main class="col-lg-10 px-3 px-md-4 py-4 workout-reveal">
                <header class="page-topbar">
                    <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Attendance</h1></div>
                    <div class="page-actions"><a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/attendance/check-in.php">Check in member</a></div>
                </header>

                <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>
                <?php if ($filterErrors !== []): ?>
                    <div class="alert alert-warning" role="status"><ul class="mb-0"><?php foreach ($filterErrors as $filterError): ?><li><?php echo e($filterError); ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>

                <section class="filter-panel mb-3">
                    <form method="get" class="row g-3 align-items-end">
                        <div class="col-md-6 col-xl-4">
                            <label class="form-label" for="q">Search attendance</label>
                            <input class="form-control" type="search" id="q" name="q" value="<?php echo e($search); ?>" placeholder="Member, email, member ID, or attendance ID">
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="status">Visit status</label>
                            <select class="form-select" id="status" name="status">
                                <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All visits</option>
                                <option value="open" <?php echo $statusFilter === 'open' ? 'selected' : ''; ?>>Open</option>
                                <option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>Completed</option>
                            </select>
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="date_from">Check-in from</label>
                            <input class="form-control" type="date" id="date_from" name="date_from" value="<?php echo e($dateFrom); ?>">
                        </div>
                        <div class="col-md-3 col-xl-2">
                            <label class="form-label" for="date_to">Check-in to</label>
                            <input class="form-control" type="date" id="date_to" name="date_to" value="<?php echo e($dateTo); ?>">
                        </div>
                        <div class="col-12 d-flex gap-2">
                            <button class="btn btn-outline-primary" type="submit">Filter Results</button>
                            <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Clear filters</a>
                        </div>
                    </form>
                </section>

                <section class="table-panel">
                    <?php if ($loadError): ?>
                        <div class="p-4 text-muted">The attendance list could not be loaded.</div>
                    <?php elseif ($attendances === []): ?>
                        <div class="empty-state border-0 shadow-none">
                            <h2 class="h5">No attendance records found</h2>
                            <p class="text-muted mb-3"><?php echo $search !== '' || $statusFilter !== 'all' || $dateFromFilter !== '' || $dateToFilter !== '' ? 'Try adjusting or clearing the selected filters.' : 'Check in an active member to start recording attendance.'; ?></p>
                            <?php if ($search === '' && $statusFilter === 'all' && $dateFromFilter === '' && $dateToFilter === ''): ?>
                                <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/attendance/check-in.php">Check in member</a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead><tr><th scope="col">Attendance</th><th scope="col">Member</th><th scope="col">Check-in</th><th scope="col">Check-out</th><th scope="col">Status</th><th scope="col" class="text-end">Actions</th></tr></thead>
                                <tbody>
                                    <?php foreach ($attendances as $attendance): ?>
                                        <?php $visitStatus = attendanceVisitStatus($attendance['check_out'] !== null ? (string) $attendance['check_out'] : null); ?>
                                        <tr>
                                            <td class="text-nowrap">#<?php echo (int) $attendance['id']; ?></td>
                                            <td><div class="fw-semibold"><?php echo e($attendance['member_name']); ?></div><div class="small text-muted"><?php echo e($attendance['email']); ?><?php if (!empty($attendance['phone'])): ?> · <?php echo e($attendance['phone']); ?><?php endif; ?><br>Member #<?php echo (int) $attendance['member_id']; ?></div></td>
                                            <td class="text-nowrap"><?php echo e(date('d M Y, h:i A', strtotime((string) $attendance['check_in']))); ?></td>
                                            <td class="text-nowrap"><?php echo $attendance['check_out'] !== null ? e(date('d M Y, h:i A', strtotime((string) $attendance['check_out']))) : '<span class="text-muted">Not checked out</span>'; ?></td>
                                            <td><span class="badge text-bg-<?php echo $visitStatus === 'Open' ? 'warning' : 'success'; ?>"><?php echo e($visitStatus); ?></span></td>
                                            <td class="text-end text-nowrap">
                                                <a class="btn btn-sm btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/attendance/view.php?id=<?php echo (int) $attendance['id']; ?>">View</a>
                                                <?php if ($visitStatus === 'Open'): ?>
                                                    <form method="post" action="<?php echo e(BASE_URL); ?>/admin/attendance/check-out.php" class="d-inline" onsubmit="return confirm('Check out this member now?');">
                                                        <?php echo csrfField(); ?>
                                                        <input type="hidden" name="id" value="<?php echo (int) $attendance['id']; ?>">
                                                        <button class="btn btn-sm btn-outline-primary" type="submit">Check out</button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 border-top">
                            <span class="small text-muted"><?php echo e($totalAttendances); ?> record<?php echo $totalAttendances === 1 ? '' : 's'; ?> found</span>
                            <?php if ($totalPages > 1): ?>
                                <nav aria-label="Attendance pages">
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
