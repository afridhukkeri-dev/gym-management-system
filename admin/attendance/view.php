<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$attendanceIdInput = $_GET['id'] ?? null;
$attendanceId = is_string($attendanceIdInput)
    ? filter_var($attendanceIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($attendanceId === false) {
    setFlash('error', 'A valid attendance ID is required.');
    redirect(BASE_URL . '/admin/attendance/index.php');
}

$attendance = null;
$loadError = false;
try {
    $pdo = getDatabaseConnection();
    $attendanceStmt = $pdo->prepare(
        'SELECT a.id, a.member_id, a.check_in, a.check_out, a.notes, a.created_at, a.updated_at,
                u.full_name AS member_name, u.email, u.phone, m.status AS member_status, u.status AS user_status
         FROM attendance a
         INNER JOIN members m ON m.id = a.member_id
         INNER JOIN users u ON u.id = m.user_id
         WHERE a.id = :id LIMIT 1'
    );
    $attendanceStmt->execute([':id' => $attendanceId]);
    $attendance = $attendanceStmt->fetch();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Attendance details failed: ' . $e->getMessage());
    }
    $loadError = true;
}

$successMessage = getFlash('success');
$errorMessage = getFlash('error');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Attendance Details</title>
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
                    <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Attendance Details</h1></div>
                    <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Back to attendance</a></div>
                </header>
                <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>
                <?php if ($loadError): ?>
                    <div class="alert alert-danger" role="alert">Attendance details are temporarily unavailable.</div>
                <?php elseif (!$attendance): ?>
                    <div class="alert alert-warning" role="status">Attendance record not found.</div>
                <?php else: ?>
                    <?php $visitStatus = attendanceVisitStatus($attendance['check_out'] !== null ? (string) $attendance['check_out'] : null); ?>
                    <section class="row g-3">
                        <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Attendance ID</div><div class="fw-semibold">#<?php echo (int) $attendance['id']; ?></div></div></div>
                        <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Visit status</div><span class="badge text-bg-<?php echo $visitStatus === 'Open' ? 'warning' : 'success'; ?> fs-6"><?php echo e($visitStatus); ?></span></div></div>
                        <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Member</div><div class="fw-semibold"><?php echo e($attendance['member_name']); ?></div><div class="small text-muted"><?php echo e($attendance['email']); ?><?php if (!empty($attendance['phone'])): ?> · <?php echo e($attendance['phone']); ?><?php endif; ?></div><div class="small text-muted">Member #<?php echo (int) $attendance['member_id']; ?></div><div class="small text-muted">Member status: <?php echo e(ucfirst((string) $attendance['member_status'])); ?> · Account: <?php echo e(ucfirst((string) $attendance['user_status'])); ?></div></div></div>
                        <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Check-in</div><div class="fw-semibold"><?php echo e(date('d M Y, h:i A', strtotime((string) $attendance['check_in']))); ?></div></div></div>
                        <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Check-out</div><div class="fw-semibold"><?php echo $attendance['check_out'] !== null ? e(date('d M Y, h:i A', strtotime((string) $attendance['check_out']))) : '<span class="text-muted">Not checked out</span>'; ?></div></div></div>
                        <div class="col-12"><div class="data-panel"><div class="page-kicker">Notes</div><div class="text-break"><?php echo $attendance['notes'] !== null && $attendance['notes'] !== '' ? nl2br(e($attendance['notes'])) : '<span class="text-muted">No notes provided.</span>'; ?></div></div></div>
                        <div class="col-12"><div class="small text-muted">Created <?php echo e(date('d M Y, h:i A', strtotime((string) $attendance['created_at']))); ?> · Last updated <?php echo e(date('d M Y, h:i A', strtotime((string) $attendance['updated_at']))); ?></div></div>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>
</html>
