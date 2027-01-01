<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$progressId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($progressId === false) {
    setFlash('error', 'A valid progress record ID is required.');
    redirect(BASE_URL . '/admin/progress/index.php');
}

$record = null;
$loadError = false;
try {
    $pdo = getDatabaseConnection();
    $stmt = $pdo->prepare(
        'SELECT p.id, p.member_id, p.workout_plan_id, p.weight, p.body_fat_percentage,
                p.measurements, p.notes, p.recorded_at, p.created_at, p.updated_at,
                u.full_name AS member_name, u.email, u.phone,
                m.status AS member_status,
                wp.title AS workout_plan_title
         FROM progress p
         INNER JOIN members m ON m.id = p.member_id
         INNER JOIN users u ON u.id = m.user_id
         LEFT JOIN workout_plans wp ON wp.id = p.workout_plan_id AND wp.member_id = p.member_id
         WHERE p.id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $progressId]);
    $record = $stmt->fetch();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Progress view failed: ' . $e->getMessage());
    }
    $loadError = true;
    http_response_code(500);
}

if (!$loadError && !$record) {
    http_response_code(404);
}
$measurementPairs = $record ? progressMeasurementPairs($record['measurements'] !== null ? (string) $record['measurements'] : null) : [];
$successMessage = getFlash('success');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Progress Details</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
<main class="container py-4 py-lg-5 workout-reveal">
    <section class="form-panel">
        <header class="page-topbar px-0 pt-0 border-0 shadow-none">
            <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Progress Details</h1></div>
            <div class="page-actions">
                <a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Back to progress</a>
                <?php if ($record): ?><a class="btn btn-primary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/progress/edit.php?id=<?php echo (int) $progressId; ?>">Edit</a><?php endif; ?>
            </div>
        </header>
        <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
        <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Progress details are temporarily unavailable.</div>
        <?php elseif (!$record): ?><div class="alert alert-warning" role="alert">Progress record not found.</div>
        <?php else: ?>
            <div class="row g-3">
                <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Member</div><div class="fw-semibold"><?php echo e($record['member_name']); ?></div><div class="small text-muted"><?php echo e($record['email']); ?><?php if (!empty($record['phone'])): ?> · <?php echo e($record['phone']); ?><?php endif; ?></div><div class="small text-muted">Member #<?php echo (int) $record['member_id']; ?> · <?php echo e(ucfirst((string) $record['member_status'])); ?></div></div></div>
                <div class="col-md-6"><div class="data-panel h-100"><div class="page-kicker">Workout plan</div><div class="fw-semibold"><?php echo $record['workout_plan_title'] !== null ? e($record['workout_plan_title']) : '<span class="text-muted">Not assigned</span>'; ?></div></div></div>
                <div class="col-md-4"><div class="data-panel h-100"><div class="page-kicker">Weight</div><div class="h4 mb-0"><?php echo $record['weight'] !== null ? e(number_format((float) $record['weight'], 2) . ' kg') : '<span class="text-muted h6">Not recorded</span>'; ?></div></div></div>
                <div class="col-md-4"><div class="data-panel h-100"><div class="page-kicker">Body-fat percentage</div><div class="h4 mb-0"><?php echo $record['body_fat_percentage'] !== null ? e(number_format((float) $record['body_fat_percentage'], 2) . '%') : '<span class="text-muted h6">Not recorded</span>'; ?></div></div></div>
                <div class="col-md-4"><div class="data-panel h-100"><div class="page-kicker">Recorded</div><div class="fw-semibold"><?php echo e(formatProgressRecordedAt((string) $record['recorded_at'])); ?></div></div></div>
                <div class="col-12"><div class="data-panel"><div class="page-kicker mb-2">Measurements</div><?php if ($measurementPairs === []): ?><span class="text-muted">No valid measurements recorded.</span><?php else: ?><div class="row g-2"><?php foreach ($measurementPairs as $pair): ?><div class="col-sm-6 col-lg-4"><div class="d-flex justify-content-between gap-3 border-bottom pb-2"><span class="text-muted"><?php echo e($pair['label']); ?></span><strong><?php echo e($pair['value']); ?></strong></div></div><?php endforeach; ?></div><?php endif; ?></div></div>
                <div class="col-12"><div class="data-panel"><div class="page-kicker mb-2">Notes</div><div><?php echo $record['notes'] !== null && $record['notes'] !== '' ? nl2br(e($record['notes'])) : '<span class="text-muted">No notes provided.</span>'; ?></div></div></div>
                <div class="col-12"><div class="small text-muted">Created <?php echo e(formatProgressRecordedAt($record['created_at'] !== null ? (string) $record['created_at'] : null)); ?><?php if (!empty($record['updated_at'])): ?> · Updated <?php echo e(formatProgressRecordedAt((string) $record['updated_at'])); ?><?php endif; ?></div></div>
            </div>
            <div class="d-flex gap-2 mt-4">
                <a class="btn btn-primary" href="<?php echo e(BASE_URL); ?>/admin/progress/edit.php?id=<?php echo (int) $progressId; ?>">Edit record</a>
                <form method="post" action="<?php echo e(BASE_URL); ?>/admin/progress/delete.php" onsubmit="return confirm('Delete this progress record permanently?');">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="id" value="<?php echo (int) $progressId; ?>">
                    <button class="btn btn-outline-danger" type="submit">Delete</button>
                </form>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
