<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$formData = [
    'member_id' => '',
    'plan_id' => '',
    'start_date' => date('Y-m-d'),
    'status' => 'active',
];
$errors = [];
$members = [];
$plans = [];
$loadError = false;
$pdo = null;

try {
    $pdo = getDatabaseConnection();
    $members = $pdo->query(
        "SELECT m.id, u.full_name, u.email
         FROM members m INNER JOIN users u ON u.id = m.user_id
         WHERE m.status = 'active' AND u.status = 'active' AND u.role = 'member'
         ORDER BY u.full_name ASC"
    )->fetchAll();
    $plans = $pdo->query(
        'SELECT id, name, duration_days, price
         FROM membership_plans WHERE is_active = 1 ORDER BY name ASC'
    )->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership assignment options failed: ' . $e->getMessage());
    }
    $loadError = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData['member_id'] = trim((string) ($_POST['member_id'] ?? ''));
    $formData['plan_id'] = trim((string) ($_POST['plan_id'] ?? ''));
    $formData['start_date'] = trim((string) ($_POST['start_date'] ?? ''));
    $formData['status'] = (string) ($_POST['status'] ?? '');

    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid or expired form token. Refresh the page and try again.';
    }

    $memberId = filter_var($formData['member_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $planId = filter_var($formData['plan_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($memberId === false) {
        $errors[] = 'Choose a valid active member.';
    }
    if ($planId === false) {
        $errors[] = 'Choose a valid active membership plan.';
    }
    if (!isValidMembershipDate($formData['start_date'])) {
        $errors[] = 'Enter a valid start date.';
    }
    if (!in_array($formData['status'], ['active', 'pending'], true)) {
        $errors[] = 'Choose Active or Pending as the initial status.';
    } elseif (isValidMembershipDate($formData['start_date']) && $formData['start_date'] > date('Y-m-d') && $formData['status'] === 'active') {
        $errors[] = 'A membership starting in the future must have Pending status.';
    }
    if ($loadError || !$pdo instanceof PDO) {
        $errors[] = 'Member and plan choices are unavailable right now. Please try again.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            $memberStmt = $pdo->prepare(
                "SELECT m.id FROM members m
                 INNER JOIN users u ON u.id = m.user_id
                 WHERE m.id = :id AND m.status = 'active' AND u.status = 'active' AND u.role = 'member'
                 FOR UPDATE"
            );
            $memberStmt->execute([':id' => $memberId]);
            if (!$memberStmt->fetch()) {
                $errors[] = 'The selected member is no longer active. Choose an active member.';
            }

            $planStmt = $pdo->prepare(
                'SELECT id, name, duration_days, price FROM membership_plans WHERE id = :id AND is_active = 1 FOR UPDATE'
            );
            $planStmt->execute([':id' => $planId]);
            $selectedPlan = $planStmt->fetch();
            if (!$selectedPlan) {
                $errors[] = 'The selected plan is no longer active. Choose an active plan.';
            }

            $endDate = $selectedPlan
                ? calculateMembershipEndDate($formData['start_date'], (int) $selectedPlan['duration_days'])
                : null;
            if ($selectedPlan && $endDate === null) {
                $errors[] = 'The membership end date could not be calculated.';
            }

            if ($errors === []) {
                $overlapStmt = $pdo->prepare(
                    "SELECT id FROM memberships
                     WHERE member_id = :member_id
                       AND status IN ('active', 'pending')
                       AND start_date <= :end_date
                       AND end_date >= :start_date
                     LIMIT 1 FOR UPDATE"
                );
                $overlapStmt->execute([
                    ':member_id' => $memberId,
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $endDate,
                ]);
                if ($overlapStmt->fetch()) {
                    $errors[] = 'This date range overlaps an active or pending membership for the selected member.';
                }
            }

            if ($errors === []) {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO memberships (member_id, plan_id, start_date, end_date, status)
                     VALUES (:member_id, :plan_id, :start_date, :end_date, :status)'
                );
                $insertStmt->execute([
                    ':member_id' => $memberId,
                    ':plan_id' => $planId,
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $endDate,
                    ':status' => $formData['status'],
                ]);
                $membershipId = (int) $pdo->lastInsertId();
                $pdo->commit();
                setFlash('success', 'Membership assigned successfully. No payment was recorded.');
                redirect(BASE_URL . '/admin/memberships/view.php?id=' . $membershipId);
            }

            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (DEBUG_MODE) {
                error_log('Membership assignment failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to assign this membership right now. Please try again.';
        }
    }
}

$selectedPlanForPreview = null;
foreach ($plans as $plan) {
    if ((string) $plan['id'] === $formData['plan_id']) {
        $selectedPlanForPreview = $plan;
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Assign Membership</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Assign Membership</h1></div>
                <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Back to memberships</a></div>
            </header>
            <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Member and plan choices are temporarily unavailable.</div><?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if (!$loadError && $members === []): ?><div class="alert alert-warning" role="status">There are no active members available to assign a membership.</div><?php endif; ?>
            <?php if (!$loadError && $plans === []): ?><div class="alert alert-warning" role="status">There are no active membership plans available.</div><?php endif; ?>
            <form method="post" novalidate onsubmit="return confirm('Assign this membership? No payment will be recorded.');">
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label class="form-label" for="member_id">Active member <span class="text-danger">*</span></label>
                        <select class="form-select" id="member_id" name="member_id" required>
                            <option value="">Select a member</option>
                            <?php foreach ($members as $member): ?>
                                <option value="<?php echo (int) $member['id']; ?>" <?php echo $formData['member_id'] === (string) $member['id'] ? 'selected' : ''; ?>><?php echo e($member['full_name']); ?> · <?php echo e($member['email']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="plan_id">Active membership plan <span class="text-danger">*</span></label>
                        <select class="form-select" id="plan_id" name="plan_id" required>
                            <option value="">Select a plan</option>
                            <?php foreach ($plans as $plan): ?>
                                <option value="<?php echo (int) $plan['id']; ?>" data-name="<?php echo e($plan['name']); ?>" data-duration="<?php echo (int) $plan['duration_days']; ?>" data-price="<?php echo e(number_format((float) $plan['price'], 2, '.', '')); ?>" <?php echo $formData['plan_id'] === (string) $plan['id'] ? 'selected' : ''; ?>><?php echo e($plan['name']); ?> · <?php echo (int) $plan['duration_days']; ?> days · ₹<?php echo e(number_format((float) $plan['price'], 2)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="start_date">Start date <span class="text-danger">*</span></label>
                        <input class="form-control" type="date" id="start_date" name="start_date" value="<?php echo e($formData['start_date']); ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="status">Initial status <span class="text-danger">*</span></label>
                        <select class="form-select" id="status" name="status" required>
                            <option value="active" <?php echo $formData['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="pending" <?php echo $formData['status'] === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        </select>
                    </div>
                    <div class="full-span">
                        <div class="data-panel" aria-live="polite">
                            <div class="page-kicker">Selected plan</div>
                            <div class="fw-semibold" id="plan-preview-name"><?php echo $selectedPlanForPreview ? e($selectedPlanForPreview['name']) : 'Select a plan to review its details'; ?></div>
                            <div class="small text-muted" id="plan-preview-details">
                                <?php if ($selectedPlanForPreview): ?>
                                    <?php echo (int) $selectedPlanForPreview['duration_days']; ?> days · ₹<?php echo e(number_format((float) $selectedPlanForPreview['price'], 2)); ?>
                                <?php else: ?>Plan duration and price will appear here.<?php endif; ?>
                            </div>
                            <div class="small mt-2">Calculated end date: <span id="end-date-preview">Calculated after selecting a valid plan and start date.</span></div>
                        </div>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" <?php echo $loadError || $members === [] || $plans === [] ? 'disabled' : ''; ?>>Assign membership</button>
                    <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Cancel</a>
                </div>
            </form>
        </section>
    </main>
    <script>
        const planSelect = document.getElementById('plan_id');
        const startDateInput = document.getElementById('start_date');
        const statusSelect = document.getElementById('status');
        const planNamePreview = document.getElementById('plan-preview-name');
        const planDetailsPreview = document.getElementById('plan-preview-details');
        const endDatePreview = document.getElementById('end-date-preview');

        function updateMembershipPreview() {
            const option = planSelect.options[planSelect.selectedIndex];
            const duration = Number(option.dataset.duration || 0);
            if (!duration || !startDateInput.value) {
                endDatePreview.textContent = 'Calculated after selecting a valid plan and start date.';
            } else {
                const [year, month, day] = startDateInput.value.split('-').map(Number);
                const endDate = new Date(Date.UTC(year, month - 1, day + duration - 1));
                endDatePreview.textContent = endDate.toISOString().slice(0, 10);
            }
        }

        planSelect.addEventListener('change', () => {
            const option = planSelect.options[planSelect.selectedIndex];
            planNamePreview.textContent = option.dataset.name || 'Select a plan to review its details';
            planDetailsPreview.textContent = option.dataset.duration
                ? `${option.dataset.duration} days · ₹${Number(option.dataset.price).toFixed(2)}`
                : 'Plan duration and price will appear here.';
            updateMembershipPreview();
        });
        startDateInput.addEventListener('change', updateMembershipPreview);
        updateMembershipPreview();
    </script>
</body>
</html>
