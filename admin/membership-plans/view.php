<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';

requireRole('admin');

$planId = isset($_GET['id']) ? max(0, (int) $_GET['id']) : 0;

if ($planId <= 0) {
    setFlash('error', 'Invalid plan ID.');
    redirect(BASE_URL . '/admin/membership-plans/index.php');
}

try {
    $pdo = getDatabaseConnection();
    $planStmt = $pdo->prepare(
        'SELECT mp.*, (SELECT COUNT(*) FROM memberships WHERE plan_id = mp.id) AS usage_count FROM membership_plans mp WHERE mp.id = :id LIMIT 1'
    );
    $planStmt->execute([':id' => $planId]);
    $plan = $planStmt->fetch();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership plan view fetch failed: ' . $e->getMessage());
    }
    $plan = null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8'); ?> | Plan Details</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
    <style>
        body {
            background: #f4f7fb;
            min-height: 100vh;
        }

        .detail-card {
            background: #fff;
            border-radius: 20px;
            border: 1px solid rgba(148, 163, 184, 0.18);
            box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
            padding: 1.5rem;
        }

        .detail-label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #64748b;
            margin-bottom: 0.45rem;
            font-weight: 700;
        }

        .detail-value {
            font-size: 1rem;
            font-weight: 600;
            color: #0f172a;
        }
    </style>
</head>
<body>
    <div class="container py-5 page-shell">
        <div class="form-panel">
            <div class="page-topbar mb-4">
                <div>
                    <span class="page-kicker">Admin Panel</span>
                    <h3 class="page-title">Membership Plan Details</h3>
                </div>
                <div class="page-actions">
                    <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/index.php" class="btn btn-outline-secondary btn-sm">Back to Plans</a>
                    <?php if ($plan): ?>
                        <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/edit.php?id=<?php echo (int) $plan['id']; ?>" class="btn btn-primary btn-sm">Edit Plan</a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$plan): ?>
                <div class="alert alert-danger" role="alert">
                    Membership plan not found.
                </div>
                <div class="mt-3">
                    <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/index.php" class="btn btn-primary">Return to Membership Plans</a>
                </div>
            <?php else: ?>
                <div class="detail-card">
                    <div class="row g-4">
                        <div class="col-md-6">
                            <div class="detail-label">Plan Name</div>
                            <div class="detail-value"><?php echo htmlspecialchars((string) $plan['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="detail-label">Status</div>
                            <div class="detail-value">
                                <span class="plan-status-badge <?php echo (int) $plan['is_active'] === 1 ? 'active' : 'inactive'; ?>">
                                    <?php echo (int) $plan['is_active'] === 1 ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="detail-label">Duration</div>
                            <div class="detail-value"><?php echo htmlspecialchars((string) $plan['duration_days'], ENT_QUOTES, 'UTF-8'); ?> days</div>
                        </div>
                        <div class="col-md-6">
                            <div class="detail-label">Price</div>
                            <div class="detail-value">₹<?php echo htmlspecialchars(number_format((float) $plan['price'], 2), ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="col-12">
                            <div class="detail-label">Description</div>
                            <div class="detail-value"><?php echo nl2br(htmlspecialchars((string) ($plan['description'] ?? 'No description provided.'), ENT_QUOTES, 'UTF-8')); ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="detail-label">Memberships Using This Plan</div>
                            <div class="detail-value"><?php echo htmlspecialchars((string) ($plan['usage_count'] ?? 0), ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="detail-label">Created</div>
                            <div class="detail-value"><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime((string) $plan['created_at'])), ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="detail-label">Updated</div>
                            <div class="detail-value"><?php echo htmlspecialchars(date('d M Y, h:i A', strtotime((string) $plan['updated_at'])), ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
