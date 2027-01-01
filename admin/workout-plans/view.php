<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';

requireRole('admin');

$planId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($planId === false) {
    setFlash('error', 'A valid workout plan ID is required.');
    redirect(BASE_URL . '/admin/workout-plans/index.php');
}

$plan = null;
$loadError = false;
try {
    $pdo = getDatabaseConnection();
    $planStmt = $pdo->prepare(
        'SELECT wp.id, wp.title, wp.description, wp.goal, wp.start_date, wp.end_date,
                wp.status, wp.created_at, wp.updated_at,
                m.id AS member_id, member_user.full_name AS member_name,
                t.id AS trainer_id, trainer_user.full_name AS trainer_name
         FROM workout_plans wp
         INNER JOIN members m ON m.id = wp.member_id
         INNER JOIN users member_user ON member_user.id = m.user_id
         INNER JOIN trainers t ON t.id = wp.trainer_id
         INNER JOIN users trainer_user ON trainer_user.id = t.user_id
         WHERE wp.id = :id LIMIT 1'
    );
    $planStmt->execute([':id' => $planId]);
    $plan = $planStmt->fetch();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Workout plan view failed: ' . $e->getMessage());
    }
    $loadError = true;
    http_response_code(500);
}
if (!$loadError && !$plan) {
    http_response_code(404);
}
$statusClasses = ['active' => 'success', 'completed' => 'secondary', 'cancelled' => 'danger'];
$user = currentUser();
$successMessage = getFlash('success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Workout Plan Details</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Workout Plan Details</h1></div>
                <div class="page-actions">
                    <span class="small text-muted"><?php echo e($user['full_name'] ?? 'Administrator'); ?></span>
                    <a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Back to plans</a>
                    <?php if ($plan): ?><a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/edit.php?id=<?php echo (int) $plan['id']; ?>">Edit plan</a><?php endif; ?>
                </div>
            </header>
            <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
            <?php if ($loadError): ?>
                <div class="alert alert-danger" role="alert">Workout plan details are temporarily unavailable.</div>
            <?php elseif (!$plan): ?>
                <div class="alert alert-warning" role="alert">Workout plan not found.</div>
            <?php else: ?>
                <div class="row g-3">
                    <div class="col-md-8"><div class="data-panel h-100"><div class="page-kicker">Plan title</div><h2 class="h4 mb-0"><?php echo e($plan['title']); ?></h2></div></div>
                    <div class="col-md-4"><div class="data-panel h-100"><div class="page-kicker">Status</div><span class="badge text-bg-<?php echo e($statusClasses[(string) $plan['status']] ?? 'secondary'); ?> fs-6"><?php echo e(ucfirst((string) $plan['status'])); ?></span></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Member</div><div class="fw-semibold"><?php echo e($plan['member_name']); ?></div><div class="small text-muted">Member record #<?php echo (int) $plan['member_id']; ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Trainer</div><div class="fw-semibold"><?php echo e($plan['trainer_name']); ?></div><div class="small text-muted">Trainer record #<?php echo (int) $plan['trainer_id']; ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Goal</div><div><?php echo e($plan['goal'] !== null && $plan['goal'] !== '' ? $plan['goal'] : 'Not specified'); ?></div></div></div>
                    <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Schedule</div><div class="fw-semibold"><?php echo e(date('d M Y', strtotime((string) $plan['start_date']))); ?> to <?php echo e(date('d M Y', strtotime((string) $plan['end_date']))); ?></div></div></div>
                    <div class="col-12"><div class="data-panel"><div class="page-kicker">Description</div><div class="text-break"><?php echo $plan['description'] !== null && $plan['description'] !== '' ? nl2br(e($plan['description'])) : '<span class="text-muted">No description provided.</span>'; ?></div></div></div>
                    <div class="col-12"><div class="small text-muted">Created <?php echo e(date('d M Y, h:i A', strtotime((string) $plan['created_at']))); ?><?php if (!empty($plan['updated_at'])): ?> · Updated <?php echo e(date('d M Y, h:i A', strtotime((string) $plan['updated_at']))); ?><?php endif; ?></div></div>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
