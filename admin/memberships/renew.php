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
                u.full_name AS member_name, u.email, u.phone, mem.status AS member_status,
                mp.name AS plan_name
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

    $plans = $pdo->query(
        'SELECT id, name, duration_days, price
         FROM membership_plans WHERE is_active = 1 ORDER BY name ASC'
    )->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Membership renewal load failed: ' . $e->getMessage());
    }
    if ($membership) {
        $loadError = true;
    } else {
        setFlash('error', 'Unable to load this membership right now.');
        redirect(BASE_URL . '/admin/memberships/index.php');
    }
}

$today = date('Y-m-d');
$defaultStartDate = $today;
if ($membership['status'] === 'active' && $membership['end_date'] >= $today) {
    $defaultStartDate = (new DateTimeImmutable((string) $membership['end_date']))->modify('+1 day')->format('Y-m-d');
}
$formData = [
    'plan_id' => '',
    'start_date' => $defaultStartDate,
    'status' => $defaultStartDate > $today ? 'pending' : 'active',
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
        $errors[] = 'Choose a valid active membership plan.';
    }
    if (!isValidMembershipDate($formData['start_date'])) {
        $errors[] = 'Enter a valid start date.';
    }
    if (!in_array($formData['status'], ['active', 'pending'], true)) {
        $errors[] = 'Choose Active or Pending as the new membership status.';
    } elseif (isValidMembershipDate($formData['start_date']) && $formData['start_date'] > $today && $formData['status'] === 'active') {
        $errors[] = 'A membership starting in the future must have Pending status.';
    }
    if ($loadError || !$pdo instanceof PDO) {
        $errors[] = 'Membership and plan details are unavailable right now. Please try again.';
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
            $memberStmt->execute([':id' => (int) $membership['member_id']]);
            if (!$memberStmt->fetch()) {
                $errors[] = 'The member must be active to renew this membership.';
            }

            $sourceStmt = $pdo->prepare('SELECT id, member_id FROM memberships WHERE id = :id FOR UPDATE');
            $sourceStmt->execute([':id' => $membershipId]);
            $sourceMembership = $sourceStmt->fetch();
            if (!$sourceMembership) {
                $errors[] = 'The original membership could not be found.';
            } elseif ((int) $sourceMembership['member_id'] !== (int) $membership['member_id']) {
                $errors[] = 'The source membership changed. Reload the page and try again.';
            }

            $planStmt = $pdo->prepare(
                'SELECT id, duration_days FROM membership_plans WHERE id = :id AND is_active = 1 FOR UPDATE'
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
                $errors[] = 'The new membership end date could not be calculated.';
            }

            if ($errors === [] && $sourceMembership) {
                $overlapStmt = $pdo->prepare(
                    "SELECT id FROM memberships
                     WHERE member_id = :member_id
                       AND status IN ('active', 'pending')
                       AND start_date <= :end_date
                       AND end_date >= :start_date
                     LIMIT 1 FOR UPDATE"
                );
                $overlapStmt->execute([
                    ':member_id' => (int) $sourceMembership['member_id'],
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $endDate,
                ]);
                if ($overlapStmt->fetch()) {
                    $errors[] = 'This date range overlaps an active or pending membership for this member. Choose a start date after the existing term.';
                }
            }

            if ($errors === [] && $sourceMembership) {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO memberships (member_id, plan_id, start_date, end_date, status)
                     VALUES (:member_id, :plan_id, :start_date, :end_date, :status)'
                );
                $insertStmt->execute([
                    ':member_id' => (int) $sourceMembership['member_id'],
                    ':plan_id' => $planId,
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $endDate,
                    ':status' => $formData['status'],
                ]);
                $newMembershipId = (int) $pdo->lastInsertId();
                $pdo->commit();
                setFlash('success', 'Renewal created as a new membership. Existing membership and payment history were not changed.');
                redirect(BASE_URL . '/admin/memberships/view.php?id=' . $newMembershipId);
            }

            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (DEBUG_MODE) {
                error_log('Membership renewal failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to renew this membership right now. Please try again.';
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
$displayStatus = effectiveMembershipStatus((string) $membership['status'], (string) $membership['end_date']);
$statusClasses = ['active' => 'success', 'expired' => 'secondary', 'pending' => 'warning', 'cancelled' => 'danger'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Renew Membership</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Renew Membership #<?php echo (int) $membershipId; ?></h1></div>
                <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/memberships/view.php?id=<?php echo (int) $membershipId; ?>">Back to details</a></div>
            </header>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <div class="data-panel mb-4">
                <div class="page-kicker">Existing membership · #<?php echo (int) $membership['id']; ?></div>
                <div class="fw-semibold"><?php echo e($membership['member_name']); ?></div>
                <div class="small text-muted"><?php echo e($membership['email']); ?><?php if (!empty($membership['phone'])): ?> · <?php echo e($membership['phone']); ?><?php endif; ?></div>
                <div class="small mt-2">Plan: <?php echo e($membership['plan_name']); ?> · Ends <?php echo e(date('d M Y', strtotime((string) $membership['end_date']))); ?> · <span class="badge text-bg-<?php echo e($statusClasses[$displayStatus] ?? 'secondary'); ?>"><?php echo e(ucfirst($displayStatus)); ?></span></div>
            </div>
            <?php if ($displayStatus === 'active'): ?>
                <div class="alert alert-warning" role="status">This membership is still active. The new term must start after its end date; overlapping active or pending terms are blocked.</div>
            <?php endif; ?>
            <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Active plan choices are temporarily unavailable.</div><?php endif; ?>
            <?php if (!$loadError && $plans === []): ?><div class="alert alert-warning" role="status">There are no active membership plans available for renewal.</div><?php endif; ?>
            <form method="post" novalidate onsubmit="return confirm('Create a new membership record? The existing membership and payment history will remain unchanged.');">
                <?php echo csrfField(); ?>
                <div class="form-grid">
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
                        <label class="form-label" for="start_date">New start date <span class="text-danger">*</span></label>
                        <input class="form-control" type="date" id="start_date" name="start_date" value="<?php echo e($formData['start_date']); ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="status">New membership status <span class="text-danger">*</span></label>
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
                                <?php if ($selectedPlanForPreview): ?><?php echo (int) $selectedPlanForPreview['duration_days']; ?> days · ₹<?php echo e(number_format((float) $selectedPlanForPreview['price'], 2)); ?><?php else: ?>Plan duration and price will appear here.<?php endif; ?>
                            </div>
                            <div class="small mt-2">Calculated end date: <span id="end-date-preview">Calculated after selecting a valid plan and start date.</span></div>
                            <div class="small text-muted mt-1">This creates a new membership only. No payment is recorded.</div>
                        </div>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" <?php echo $loadError || $plans === [] ? 'disabled' : ''; ?>>Create renewal</button>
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

        function updateRenewalPreview() {
            const option = planSelect.options[planSelect.selectedIndex];
            const duration = Number(option.dataset.duration || 0);
            if (!duration || !startDateInput.value) {
                endDatePreview.textContent = 'Calculated after selecting a valid plan and start date.';
                return;
            }
            const [year, month, day] = startDateInput.value.split('-').map(Number);
            endDatePreview.textContent = new Date(Date.UTC(year, month - 1, day + duration - 1)).toISOString().slice(0, 10);
        }

        planSelect.addEventListener('change', () => {
            const option = planSelect.options[planSelect.selectedIndex];
            planNamePreview.textContent = option.dataset.name || 'Select a plan to review its details';
            planDetailsPreview.textContent = option.dataset.duration
                ? `${option.dataset.duration} days · ₹${Number(option.dataset.price).toFixed(2)}`
                : 'Plan duration and price will appear here.';
            updateRenewalPreview();
        });
        startDateInput.addEventListener('change', updateRenewalPreview);
        updateRenewalPreview();
    </script>
</body>
</html>
