<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$membershipId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($membershipId === false) {
    setFlash('error', 'A valid membership ID is required.');
    redirect(BASE_URL . '/admin/memberships/index.php');
}

$membership = null;
$payments = [];
$paymentTotals = ['paid' => 0.0, 'pending' => 0.0];
$loadError = false;

try {
    $pdo = getDatabaseConnection();
    $membershipStmt = $pdo->prepare(
        'SELECT m.id, m.member_id, m.plan_id, m.start_date, m.end_date, m.status, m.created_at, m.updated_at,
                u.full_name AS member_name, u.email, u.phone,
                mp.name AS plan_name, mp.duration_days, mp.price
         FROM memberships m
         INNER JOIN members mem ON mem.id = m.member_id
         INNER JOIN users u ON u.id = mem.user_id
         INNER JOIN membership_plans mp ON mp.id = m.plan_id
         WHERE m.id = :id LIMIT 1'
    );
    $membershipStmt->execute([':id' => $membershipId]);
    $membership = $membershipStmt->fetch();

    if ($membership) {
        $paymentsStmt = $pdo->prepare(
            'SELECT id, amount, payment_method, transaction_reference, payment_date, status, notes
             FROM payments WHERE membership_id = :membership_id ORDER BY payment_date DESC, id DESC'
        );
        $paymentsStmt->execute([':membership_id' => $membershipId]);
        $payments = $paymentsStmt->fetchAll();

        $totalsStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) AS paid_total,
                    COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END), 0) AS pending_total
             FROM payments WHERE membership_id = :membership_id"
        );
        $totalsStmt->execute([':membership_id' => $membershipId]);
        $totals = $totalsStmt->fetch();
        $paymentTotals = [
            'paid' => (float) ($totals['paid_total'] ?? 0),
            'pending' => (float) ($totals['pending_total'] ?? 0),
        ];
    }
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership details failed: ' . $e->getMessage());
    }
    $loadError = true;
    http_response_code(500);
}

if (!$loadError && !$membership) {
    http_response_code(404);
}
$statusClasses = ['active' => 'success', 'expired' => 'secondary', 'pending' => 'warning', 'cancelled' => 'danger'];
$displayStatus = $membership
    ? effectiveMembershipStatus((string) $membership['status'], (string) $membership['end_date'])
    : '';
$successMessage = getFlash('success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Membership Details</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Membership Details</h1></div>
                <div class="page-actions">
                    <a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Back to memberships</a>
                    <?php if ($membership): ?>
                        <a class="btn btn-outline-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/edit.php?id=<?php echo (int) $membership['id']; ?>">Edit</a>
                        <a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/renew.php?id=<?php echo (int) $membership['id']; ?>">Renew</a>
                    <?php endif; ?>
                </div>
            </header>
            <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
            <?php if ($loadError): ?>
                <div class="alert alert-danger" role="alert">Membership details are temporarily unavailable.</div>
            <?php elseif (!$membership): ?>
                <div class="alert alert-warning" role="status">Membership not found.</div>
            <?php else: ?>
                <?php if ($displayStatus === 'active' && $membership['end_date'] >= date('Y-m-d')): ?>
                    <div class="alert alert-info" role="status">This membership is still active. A renewal that overlaps its date range will be blocked.</div>
                <?php endif; ?>
                <div class="row g-3 mb-4">
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Membership ID</div><div class="fw-semibold">#<?php echo (int) $membership['id']; ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Current status</div><span class="badge text-bg-<?php echo e($statusClasses[$displayStatus] ?? 'secondary'); ?> fs-6"><?php echo e(ucfirst($displayStatus)); ?></span></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Member</div><div class="fw-semibold"><?php echo e($membership['member_name']); ?></div><div class="small text-muted"><?php echo e($membership['email']); ?><?php if (!empty($membership['phone'])): ?> · <?php echo e($membership['phone']); ?><?php endif; ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Membership plan</div><div class="fw-semibold"><?php echo e($membership['plan_name']); ?></div><div class="small text-muted"><?php echo (int) $membership['duration_days']; ?> days · ₹<?php echo e(number_format((float) $membership['price'], 2)); ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Start date</div><div class="fw-semibold"><?php echo e(date('d M Y', strtotime((string) $membership['start_date']))); ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">End date</div><div class="fw-semibold"><?php echo e(date('d M Y', strtotime((string) $membership['end_date']))); ?></div></div></div>
                </div>

                <section class="row g-3 mb-4" aria-label="Payment totals">
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Total paid</div><div class="h4 mb-0">₹<?php echo e(number_format($paymentTotals['paid'], 2)); ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Pending payments</div><div class="h4 mb-0">₹<?php echo e(number_format($paymentTotals['pending'], 2)); ?></div></div></div>
                </section>

                <section class="table-panel">
                    <div class="p-3 border-bottom"><h2 class="h5 mb-0">Payment history</h2></div>
                    <?php if ($payments === []): ?>
                        <div class="empty-state border-0 shadow-none"><h3 class="h6">No payments recorded</h3><p class="text-muted mb-0">Payments for this membership will appear here when recorded.</p></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead><tr><th scope="col">Payment ID</th><th scope="col">Date</th><th scope="col">Amount</th><th scope="col">Method</th><th scope="col">Reference</th><th scope="col">Status</th><th scope="col">Notes</th></tr></thead>
                                <tbody>
                                    <?php foreach ($payments as $payment): ?>
                                        <?php $paymentStatus = (string) $payment['status']; ?>
                                        <tr>
                                            <td>#<?php echo (int) $payment['id']; ?></td>
                                            <td class="text-nowrap"><?php echo e(date('d M Y, h:i A', strtotime((string) $payment['payment_date']))); ?></td>
                                            <td class="text-nowrap">₹<?php echo e(number_format((float) $payment['amount'], 2)); ?></td>
                                            <td><?php echo e(ucwords(str_replace('_', ' ', (string) $payment['payment_method']))); ?></td>
                                            <td><?php echo e($payment['transaction_reference'] !== null && $payment['transaction_reference'] !== '' ? $payment['transaction_reference'] : '—'); ?></td>
                                            <td><span class="badge text-bg-<?php echo e(['paid' => 'success', 'pending' => 'warning', 'failed' => 'danger', 'refunded' => 'secondary'][$paymentStatus] ?? 'secondary'); ?>"><?php echo e(ucfirst($paymentStatus)); ?></span></td>
                                            <td class="text-break"><?php echo e($payment['notes'] !== null && $payment['notes'] !== '' ? $payment['notes'] : '—'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
