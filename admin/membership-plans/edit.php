<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';

requireRole('admin');

$planId = isset($_GET['id']) ? max(0, (int) $_GET['id']) : 0;
$errors = [];
$formData = [
    'name' => '',
    'description' => '',
    'duration_days' => '',
    'price' => '',
    'is_active' => '1',
];

if ($planId <= 0) {
    setFlash('error', 'Invalid plan ID.');
    redirect(BASE_URL . '/admin/membership-plans/index.php');
}

try {
    $pdo = getDatabaseConnection();
    $planStmt = $pdo->prepare('SELECT * FROM membership_plans WHERE id = :id LIMIT 1');
    $planStmt->execute([':id' => $planId]);
    $plan = $planStmt->fetch();

    if (!$plan) {
        setFlash('error', 'Membership plan not found.');
        redirect(BASE_URL . '/admin/membership-plans/index.php');
    }

    $formData = [
        'name' => (string) ($plan['name'] ?? ''),
        'description' => (string) ($plan['description'] ?? ''),
        'duration_days' => (string) ($plan['duration_days'] ?? ''),
        'price' => (string) ($plan['price'] ?? ''),
        'is_active' => ((int) ($plan['is_active'] ?? 0) === 1) ? '1' : '0',
    ];
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership plan fetch failed: ' . $e->getMessage());
    }
    setFlash('error', 'Unable to load the membership plan details.');
    redirect(BASE_URL . '/admin/membership-plans/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        setFlash('error', 'Invalid or expired CSRF token. Please try again.');
        redirect(BASE_URL . '/admin/membership-plans/edit.php?id=' . $planId);
    }

    $formData['name'] = trim((string) ($_POST['name'] ?? ''));
    $formData['description'] = trim((string) ($_POST['description'] ?? ''));
    $formData['duration_days'] = trim((string) ($_POST['duration_days'] ?? ''));
    $formData['price'] = trim((string) ($_POST['price'] ?? ''));
    $formData['is_active'] = in_array($_POST['status'] ?? '', ['active', 'inactive'], true)
        ? ((string) ($_POST['status'] ?? 'active') === 'active' ? '1' : '0')
        : '1';

    if ($formData['name'] === '') {
        $errors[] = 'Plan name is required.';
    } elseif (mb_strlen($formData['name']) > 150) {
        $errors[] = 'Plan name must be 150 characters or fewer.';
    }

    if ($formData['description'] !== '' && mb_strlen($formData['description']) > 2000) {
        $errors[] = 'Description must be 2000 characters or fewer.';
    }

    if ($formData['duration_days'] === '' || !ctype_digit($formData['duration_days']) || (int) $formData['duration_days'] <= 0) {
        $errors[] = 'Duration must be a positive whole number in days.';
    }

    if ($formData['price'] === '' || !is_numeric($formData['price']) || (float) $formData['price'] < 0) {
        $errors[] = 'Price must be a valid non-negative numeric value.';
    }

    if ($errors === []) {
        try {
            $duplicateStmt = $pdo->prepare('SELECT id FROM membership_plans WHERE LOWER(name) = LOWER(:name) AND id != :id LIMIT 1');
            $duplicateStmt->execute([
                ':name' => $formData['name'],
                ':id' => $planId,
            ]);

            if ($duplicateStmt->fetch()) {
                $errors[] = 'A plan with the same name already exists.';
            }
        } catch (Throwable $e) {
            if (DEBUG_MODE) {
                error_log('Membership plan duplicate validation failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to validate the plan details right now.';
        }
    }

    if ($errors === []) {
        try {
            $updateStmt = $pdo->prepare(
                'UPDATE membership_plans SET name = :name, description = :description, duration_days = :duration_days, price = :price, is_active = :is_active, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
            );

            $updateStmt->execute([
                ':name' => $formData['name'],
                ':description' => $formData['description'] !== '' ? $formData['description'] : null,
                ':duration_days' => (int) $formData['duration_days'],
                ':price' => (float) $formData['price'],
                ':is_active' => (int) $formData['is_active'],
                ':id' => $planId,
            ]);

            setFlash('success', 'Membership plan updated successfully.');
            redirect(BASE_URL . '/admin/membership-plans/index.php');
        } catch (Throwable $e) {
            if (DEBUG_MODE) {
                error_log('Membership plan update failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to update the membership plan right now.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8'); ?> | Edit Membership Plan</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
    <style>
        body {
            background: #f4f7fb;
            min-height: 100vh;
        }
    </style>
</head>
<body>
    <div class="container py-5 page-shell">
        <div class="form-panel">
            <div class="page-topbar mb-4">
                <div>
                    <span class="page-kicker">Admin Panel</span>
                    <h3 class="page-title">Edit Membership Plan</h3>
                </div>
                <div class="page-actions">
                    <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/index.php" class="btn btn-outline-secondary btn-sm">Back to Plans</a>
                    <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/view.php?id=<?php echo (int) $planId; ?>" class="btn btn-outline-primary btn-sm">View Plan</a>
                </div>
            </div>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0 ps-3">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post">
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div class="full-span">
                        <label class="form-label" for="plan_name">Plan Name *</label>
                        <input type="text" class="form-control" id="plan_name" name="name" value="<?php echo htmlspecialchars($formData['name'], ENT_QUOTES, 'UTF-8'); ?>" maxlength="150" required>
                    </div>

                    <div class="full-span">
                        <label class="form-label" for="description">Description</label>
                        <textarea class="form-control" id="description" name="description" rows="4" maxlength="2000"><?php echo htmlspecialchars($formData['description'], ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>

                    <div>
                        <label class="form-label" for="duration_days">Duration (Days) *</label>
                        <input type="number" class="form-control" id="duration_days" name="duration_days" value="<?php echo htmlspecialchars($formData['duration_days'], ENT_QUOTES, 'UTF-8'); ?>" min="1" step="1" required>
                    </div>

                    <div>
                        <label class="form-label" for="price">Price (₹) *</label>
                        <input type="number" class="form-control" id="price" name="price" value="<?php echo htmlspecialchars($formData['price'], ENT_QUOTES, 'UTF-8'); ?>" min="0" step="0.01" required>
                    </div>

                    <div class="full-span">
                        <label class="form-label" for="status">Status</label>
                        <select class="form-select" id="status" name="status">
                            <option value="active" <?php echo (string) $formData['is_active'] === '1' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo (string) $formData['is_active'] === '0' ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Update Plan</button>
                    <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/index.php" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</body>
</html>
