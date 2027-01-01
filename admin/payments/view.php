<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../memberships/helpers.php';

requireRole('admin');

$paymentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($paymentId === false) {
    setFlash('error', 'A valid payment ID is required.');
    redirect(BASE_URL . '/admin/payments/index.php');
}

$payment = null;
$loadError = false;
try {
    $pdo = getDatabaseConnection();
    $paymentStmt = $pdo->prepare(
        'SELECT p.id, p.membership_id, p.amount, p.payment_method, p.transaction_reference,
                p.payment_date, p.status, p.notes, p.created_at, p.updated_at,
                m.member_id, m.plan_id, m.start_date, m.end_date, m.status AS membership_status,
                mem.status AS member_status, u.full_name AS member_name, u.email, u.phone,
                mp.name AS plan_name, mp.duration_days
         FROM payments p
         INNER JOIN memberships m ON m.id = p.membership_id
         INNER JOIN members mem ON mem.id = m.member_id
         INNER JOIN users u ON u.id = mem.user_id
         INNER JOIN membership_plans mp ON mp.id = m.plan_id
         WHERE p.id = :id LIMIT 1'
    );
    $paymentStmt->execute([':id' => $paymentId]);
    $payment = $paymentStmt->fetch();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Payment details failed: ' . $e->getMessage());
    }
    $loadError = true;
    http_response_code(500);
}

if (!$loadError && !$payment) {
    http_response_code(404);
}
$membershipStatus = $payment
    ? effectiveMembershipStatus((string) $payment['membership_status'], (string) $payment['end_date'])
    : '';
$successMessage = getFlash('success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Payment Details</title>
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
                <section class="form-panel">
                    <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                        <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Payment Details</h1></div>
                        <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Back to payments</a></div>
                    </header>
                    <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
                    <?php if ($loadError): ?>
                        <div class="alert alert-danger" role="alert">Payment details are temporarily unavailable.</div>
                    <?php elseif (!$payment): ?>
                        <div class="alert alert-warning" role="status">Payment not found.</div>
                    <?php else: ?>
                        <div class="row g-3">
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Payment ID</div><div class="fw-semibold">#<?php echo (int) $payment['id']; ?></div></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Status</div><span class="badge text-bg-<?php echo e(paymentStatusBadgeClass((string) $payment['status'])); ?> fs-6"><?php echo e(paymentStatuses()[$payment['status']] ?? (string) $payment['status']); ?></span></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Amount</div><div class="h4 mb-0">₹<?php echo e(number_format((float) $payment['amount'], 2)); ?></div></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Payment method</div><div class="fw-semibold"><?php echo e(paymentMethods()[$payment['payment_method']] ?? (string) $payment['payment_method']); ?></div></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Transaction reference</div><div class="text-break"><?php echo e($payment['transaction_reference'] !== null && $payment['transaction_reference'] !== '' ? $payment['transaction_reference'] : 'Not provided'); ?></div></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Payment date</div><div class="fw-semibold"><?php echo e(date('d M Y, h:i A', strtotime((string) $payment['payment_date']))); ?></div></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Member</div><div class="fw-semibold"><?php echo e($payment['member_name']); ?></div><div class="small text-muted"><?php echo e($payment['email']); ?><?php if (!empty($payment['phone'])): ?> · <?php echo e($payment['phone']); ?><?php endif; ?></div><div class="small text-muted">Member #<?php echo (int) $payment['member_id']; ?> · <?php echo e(ucfirst((string) $payment['member_status'])); ?></div></div></div>
                            <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Membership</div><div class="fw-semibold">#<?php echo (int) $payment['membership_id']; ?> · <?php echo e($payment['plan_name']); ?></div><div class="small text-muted"><?php echo (int) $payment['duration_days']; ?> days · <?php echo e(date('d M Y', strtotime((string) $payment['start_date']))); ?> to <?php echo e(date('d M Y', strtotime((string) $payment['end_date']))); ?></div><div class="small text-muted">Membership status: <?php echo e(ucfirst($membershipStatus)); ?></div></div></div>
                            <div class="col-12"><div class="data-panel"><div class="page-kicker">Notes</div><div class="text-break"><?php echo $payment['notes'] !== null && $payment['notes'] !== '' ? nl2br(e($payment['notes'])) : '<span class="text-muted">No notes provided.</span>'; ?></div></div></div>
                            <div class="col-12"><div class="small text-muted">Recorded <?php echo e(date('d M Y, h:i A', strtotime((string) $payment['created_at']))); ?><?php if (!empty($payment['updated_at'])): ?> · Updated <?php echo e(date('d M Y, h:i A', strtotime((string) $payment['updated_at']))); ?><?php endif; ?></div></div>
                        </div>
                    <?php endif; ?>
                </section>
            </main>
        </div>
    </div>
</body>
</html>
