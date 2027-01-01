<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$membershipId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($membershipId === false) {
    setFlash('error', 'A valid membership ID is required.');
    redirect(BASE_URL . '/admin/memberships/index.php');
}

$pdo = null;
$membership = null;
$plans = [];
$loadError = false;
$errors = [];

try {
    $pdo = getDatabaseConnection();
    $membershipStmt = $pdo->prepare(
        'SELECT m.id, m.member_id, m.plan_id, m.start_date, m.end_date, m.status,
                u.full_name AS member_name, u.email, u.phone,
                mp.name AS plan_name, mp.duration_days, mp.price, mp.is_active
         FROM memberships m
         INNER JOIN members mem ON mem.id = m.member_id
         INNER JOIN users u ON u.id = mem.user_id
         INNER JOIN membership_plans mp ON mp.id = m.plan_id
         WHERE m.id = :id LIMIT 1'
    );
    $membershipStmt->execute([':id' => $membershipId]);
    $membership = $membershipStmt->fetch();
    if (!$membership) {
        setFlash('error', 'Membership not found.');
        redirect(BASE_URL . '/admin/memberships/index.php');
    }

    $plansStmt = $pdo->prepare(
        'SELECT id, name, duration_days, price, is_active
         FROM membership_plans WHERE is_active = 1 OR id = :current_plan ORDER BY name ASC'
    );
    $plansStmt->execute([':current_plan' => (int) $membership['plan_id']]);
    $plans = $plansStmt->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership edit load failed: ' . $e->getMessage());
    }
    if ($membership) {
        $loadError = true;
    } else {
        setFlash('error', 'Unable to load this membership right now.');
        redirect(BASE_URL . '/admin/memberships/index.php');
    }
}

$formData = [
    'plan_id' => (string) $membership['plan_id'],
    'start_date' => (string) $membership['start_date'],
    'status' => (string) $membership['status'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData['plan_id'] = trim((string) ($_POST['plan_id'] ?? ''));
    $formData['start_date'] = trim((string) ($_POST['start_date'] ?? ''));
    $formData['status'] = (string) ($_POST['status'] ?? '');

    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid or expired form token. Refresh the page and try again.';
    }
    $planId = filter_var($formData['plan_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($planId === false) {
        $errors[] = 'Choose a valid membership plan.';
    }
    if (!isValidMembershipDate($formData['start_date'])) {
        $errors[] = 'Enter a valid start date.';
    }
    if (!in_array($formData['status'], ['active', 'expired', 'cancelled', 'pending'], true)) {
        $errors[] = 'Choose a valid membership status.';
    } elseif ($formData['status'] === 'active' && isValidMembershipDate($formData['start_date']) && $formData['start_date'] > date('Y-m-d')) {
        $errors[] = 'A membership starting in the future must have Pending status.';
    }
    if ($loadError || !$pdo instanceof PDO) {
        $errors[] = 'Membership data is unavailable right now. Please try again.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            $memberLockStmt = $pdo->prepare('SELECT id FROM members WHERE id = :member_id FOR UPDATE');
            $memberLockStmt->execute([':member_id' => (int) $membership['member_id']]);
            if (!$memberLockStmt->fetch()) {
                $errors[] = 'The member associated with this membership no longer exists.';
            }

            $currentStmt = $pdo->prepare('SELECT id, member_id, plan_id FROM memberships WHERE id = :id FOR UPDATE');
            $currentStmt->execute([':id' => $membershipId]);
            $currentMembership = $currentStmt->fetch();
            if (!$currentMembership) {
                $errors[] = 'Membership not found.';
            } elseif ((int) $currentMembership['member_id'] !== (int) $membership['member_id']) {
                $errors[] = 'The member associated with this membership changed. Reload the page and try again.';
            }

            $planStmt = $pdo->prepare(
                'SELECT id, duration_days, is_active FROM membership_plans
                 WHERE id = :id AND (is_active = 1 OR id = :current_plan) FOR UPDATE'
            );
            $planStmt->execute([
                ':id' => $planId,
                ':current_plan' => $currentMembership ? (int) $currentMembership['plan_id'] : (int) $membership['plan_id'],
            ]);
            $selectedPlan = $planStmt->fetch();
            if (!$selectedPlan) {
                $errors[] = 'Choose an active membership plan.';
            }

            $endDate = $selectedPlan
                ? calculateMembershipEndDate($formData['start_date'], (int) $selectedPlan['duration_days'])
                : null;
            if ($selectedPlan && $endDate === null) {
                $errors[] = 'The membership end date could not be calculated.';
            }

            if ($errors === [] && in_array($formData['status'], ['active', 'pending'], true)) {
                $overlapStmt = $pdo->prepare(
                    "SELECT id FROM memberships
                     WHERE member_id = :member_id AND id <> :id
                       AND status IN ('active', 'pending')
                       AND start_date <= :end_date AND end_date >= :start_date
                     LIMIT 1 FOR UPDATE"
                );
                $overlapStmt->execute([
                    ':member_id' => (int) $currentMembership['member_id'],
                    ':id' => (int) $membershipId,
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $endDate,
                ]);
                if ($overlapStmt->fetch()) {
                    $errors[] = 'This date range overlaps another active or pending membership for this member.';
                }
            }

            if ($errors === []) {
                $updateStmt = $pdo->prepare(
                    'UPDATE memberships
                     SET plan_id = :plan_id, start_date = :start_date, end_date = :end_date, status = :status
                     WHERE id = :id'
                );
                $updateStmt->execute([
                    ':plan_id' => $planId,
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $endDate,
                    ':status' => $formData['status'],
                    ':id' => (int) $membershipId,
                ]);
                $pdo->commit();
                setFlash('success', 'Membership updated successfully. Associated payment records were not changed.');
                redirect(BASE_URL . '/admin/memberships/view.php?id=' . (int) $membershipId);
            }

            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (DEBUG_MODE) {
                error_log('Membership update failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to update this membership right now. Please try again.';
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
$statusClasses = ['active' => 'success', 'expired' => 'secondary', 'pending' => 'warning', 'cancelled' => 'danger'];
$displayStatus = effectiveMembershipStatus((string) $membership['status'], (string) $membership['end_date']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Edit Membership</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Edit Membership #<?php echo (int) $membershipId; ?></h1></div>
                <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/view.php?id=<?php echo (int) $membershipId; ?>">Back to details</a></div>
            </header>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <div class="data-panel mb-4">
                <div class="page-kicker">Member (cannot be reassigned)</div>
                <div class="fw-semibold"><?php echo e($membership['member_name']); ?></div>
                <div class="small text-muted"><?php echo e($membership['email']); ?><?php if (!empty($membership['phone'])): ?> · <?php echo e($membership['phone']); ?><?php endif; ?></div>
                <div class="small mt-2">Current status: <span class="badge text-bg-<?php echo e($statusClasses[$displayStatus] ?? 'secondary'); ?>"><?php echo e(ucfirst($displayStatus)); ?></span></div>
            </div>
            <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Plan choices are temporarily unavailable.</div><?php endif; ?>
            <form method="post" novalidate onsubmit="return confirm('Save these membership changes? Existing payment records will not be changed.');">
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label class="form-label" for="plan_id">Membership plan <span class="text-danger">*</span></label>
                        <select class="form-select" id="plan_id" name="plan_id" required>
                            <?php foreach ($plans as $plan): ?>
                                <option value="<?php echo (int) $plan['id']; ?>" data-name="<?php echo e($plan['name']); ?>" data-duration="<?php echo (int) $plan['duration_days']; ?>" data-price="<?php echo e(number_format((float) $plan['price'], 2, '.', '')); ?>" <?php echo $formData['plan_id'] === (string) $plan['id'] ? 'selected' : ''; ?>><?php echo e($plan['name']); ?><?php echo (int) $plan['is_active'] === 1 ? '' : ' (inactive; unchanged only)'; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="start_date">Start date <span class="text-danger">*</span></label>
                        <input class="form-control" type="date" id="start_date" name="start_date" value="<?php echo e($formData['start_date']); ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="status">Status <span class="text-danger">*</span></label>
                        <select class="form-select" id="status" name="status" required>
                            <?php foreach (['active' => 'Active', 'pending' => 'Pending', 'expired' => 'Expired', 'cancelled' => 'Cancelled'] as $value => $label): ?>
                                <option value="<?php echo e($value); ?>" <?php echo $formData['status'] === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="full-span">
                        <div class="data-panel" aria-live="polite">
                            <div class="page-kicker">Selected plan</div>
                            <div class="fw-semibold" id="plan-preview-name"><?php echo $selectedPlanForPreview ? e($selectedPlanForPreview['name']) : 'Plan unavailable'; ?></div>
                            <div class="small text-muted" id="plan-preview-details"><?php echo $selectedPlanForPreview ? (int) $selectedPlanForPreview['duration_days'] . ' days · ₹' . e(number_format((float) $selectedPlanForPreview['price'], 2)) : 'Select an available plan.'; ?></div>
                            <div class="small mt-2">New end date: <span id="end-date-preview"><?php echo e((string) $membership['end_date']); ?></span>. Payment history will remain unchanged.</div>
                        </div>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" <?php echo $loadError ? 'disabled' : ''; ?>>Save changes</button>
                    <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/memberships/view.php?id=<?php echo (int) $membershipId; ?>">Cancel</a>
                </div>
            </form>
        </section>
    </main>
    <script>
        const planSelect = document.getElementById('plan_id');
        const startDateInput = document.getElementById('start_date');
        const planNamePreview = document.getElementById('plan-preview-name');
        const planDetailsPreview = document.getElementById('plan-preview-details');
        const endDatePreview = document.getElementById('end-date-preview');

        function updateMembershipPreview() {
            const option = planSelect.options[planSelect.selectedIndex];
            const duration = Number(option.dataset.duration || 0);
            if (!duration || !startDateInput.value) {
                endDatePreview.textContent = 'Select a plan and valid start date.';
                return;
            }
            const [year, month, day] = startDateInput.value.split('-').map(Number);
            endDatePreview.textContent = new Date(Date.UTC(year, month - 1, day + duration - 1)).toISOString().slice(0, 10);
        }

        planSelect.addEventListener('change', () => {
            const option = planSelect.options[planSelect.selectedIndex];
            planNamePreview.textContent = option.dataset.name || 'Plan unavailable';
            planDetailsPreview.textContent = option.dataset.duration
                ? `${option.dataset.duration} days · ₹${Number(option.dataset.price).toFixed(2)}`
                : 'Select an available plan.';
            updateMembershipPreview();
        });
        startDateInput.addEventListener('change', updateMembershipPreview);
        updateMembershipPreview();
    </script>
</body>
</html>
