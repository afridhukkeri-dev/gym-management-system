<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../memberships/helpers.php';

requireRole('admin');

$formData = [
    'membership_id' => '',
    'amount' => '',
    'payment_method' => 'cash',
    'transaction_reference' => '',
    'payment_date' => date('Y-m-d\TH:i'),
    'status' => 'paid',
    'notes' => '',
];
$errors = [];
$memberships = [];
$loadError = false;
$pdo = null;

try {
    $pdo = getDatabaseConnection();
    $memberships = $pdo->query(
        'SELECT m.id, m.start_date, m.end_date, m.status AS membership_status,
                u.full_name AS member_name, u.email,
                mp.name AS plan_name
         FROM memberships m
         INNER JOIN members mem ON mem.id = m.member_id
         INNER JOIN users u ON u.id = mem.user_id
         INNER JOIN membership_plans mp ON mp.id = m.plan_id
         ORDER BY m.created_at DESC, m.id DESC'
    )->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Payment form memberships failed: ' . $e->getMessage());
    }
    $loadError = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formData['membership_id'] = trim((string) ($_POST['membership_id'] ?? ''));
    $formData['amount'] = trim((string) ($_POST['amount'] ?? ''));
    $formData['payment_method'] = (string) ($_POST['payment_method'] ?? '');
    $formData['transaction_reference'] = trim((string) ($_POST['transaction_reference'] ?? ''));
    $formData['payment_date'] = trim((string) ($_POST['payment_date'] ?? ''));
    $formData['status'] = (string) ($_POST['status'] ?? '');
    $formData['notes'] = trim((string) ($_POST['notes'] ?? ''));

    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid or expired form token. Refresh the page and try again.';
    }

    $membershipId = filter_var($formData['membership_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($membershipId === false) {
        $errors[] = 'Select a valid membership.';
    }

    $normalizedAmount = normalizePaymentAmount($formData['amount']);
    if ($normalizedAmount === null) {
        $errors[] = 'Enter a positive amount with no more than two decimal places (maximum ₹99,999,999.99).';
    }
    if (!array_key_exists($formData['payment_method'], paymentMethods())) {
        $errors[] = 'Select a valid payment method.';
    }
    if (!array_key_exists($formData['status'], paymentStatuses())) {
        $errors[] = 'Select a valid payment status.';
    }
    $normalizedPaymentDate = normalizePaymentDateTime($formData['payment_date']);
    if ($normalizedPaymentDate === null) {
        $errors[] = 'Enter a valid payment date and time.';
    }
    if ($formData['transaction_reference'] !== '') {
        if (mb_strlen($formData['transaction_reference'], 'UTF-8') > 150) {
            $errors[] = 'Transaction reference must be 150 characters or fewer.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $formData['transaction_reference'])) {
            $errors[] = 'Transaction reference cannot contain control characters.';
        }
    }
    if (mb_strlen($formData['notes'], 'UTF-8') > 16000) {
        $errors[] = 'Notes must be 16,000 characters or fewer.';
    }
    if ($loadError || !$pdo instanceof PDO) {
        $errors[] = 'Membership choices are unavailable right now. Please try again.';
    } elseif ($memberships === []) {
        $errors[] = 'A payment cannot be recorded until a membership exists.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            $membershipStmt = $pdo->prepare('SELECT id FROM memberships WHERE id = :id FOR UPDATE');
            $membershipStmt->execute([':id' => $membershipId]);
            if (!$membershipStmt->fetch()) {
                $errors[] = 'The selected membership no longer exists. Choose an existing membership.';
            }

            $reference = $formData['transaction_reference'] !== '' ? $formData['transaction_reference'] : null;
            if ($reference !== null && paymentReferenceExists($pdo, $reference)) {
                $errors[] = 'That transaction reference is already in use. Enter a unique reference or leave it blank.';
            }

            if ($errors === []) {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO payments (membership_id, amount, payment_method, transaction_reference, payment_date, status, notes)
                     VALUES (:membership_id, :amount, :payment_method, :transaction_reference, :payment_date, :status, :notes)'
                );
                $insertStmt->execute([
                    ':membership_id' => $membershipId,
                    ':amount' => $normalizedAmount,
                    ':payment_method' => $formData['payment_method'],
                    ':transaction_reference' => $reference,
                    ':payment_date' => $normalizedPaymentDate,
                    ':status' => $formData['status'],
                    ':notes' => $formData['notes'] !== '' ? $formData['notes'] : null,
                ]);
                $paymentId = (int) $pdo->lastInsertId();
                $pdo->commit();
                setFlash('success', 'Payment recorded successfully.');
                redirect(BASE_URL . '/admin/payments/view.php?id=' . $paymentId);
            }

            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (isDuplicatePaymentReference($e)) {
                $errors[] = 'That transaction reference is already in use. Enter a unique reference or leave it blank.';
            } else {
                if (DEBUG_MODE) {
                    error_log('Payment creation failed: ' . $e->getMessage());
                }
                $errors[] = 'Unable to record this payment right now. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Record Payment</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Record Payment</h1></div>
                <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Back to payments</a></div>
            </header>
            <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Membership choices are temporarily unavailable.</div><?php endif; ?>
            <?php if ($memberships === [] && !$loadError): ?><div class="alert alert-warning" role="status">No memberships are available. Create a membership before recording a payment.</div><?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="post" novalidate onsubmit="return confirm('Record this payment? Existing payment records will not be changed.');">
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div class="full-span">
                        <label class="form-label" for="membership_id">Membership <span class="text-danger">*</span></label>
                        <select class="form-select" id="membership_id" name="membership_id" required>
                            <option value="">Select a membership</option>
                            <?php foreach ($memberships as $membership): ?>
                                <?php $displayMembershipStatus = effectiveMembershipStatus((string) $membership['membership_status'], (string) $membership['end_date']); ?>
                                <option value="<?php echo (int) $membership['id']; ?>" data-member="<?php echo e($membership['member_name']); ?>" data-plan="<?php echo e($membership['plan_name']); ?>" data-status="<?php echo e($displayMembershipStatus); ?>" <?php echo $formData['membership_id'] === (string) $membership['id'] ? 'selected' : ''; ?>>
                                    #<?php echo (int) $membership['id']; ?> · <?php echo e($membership['member_name']); ?> · <?php echo e($membership['plan_name']); ?> · <?php echo e(ucfirst($displayMembershipStatus)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="small text-muted mt-2" id="membership-preview" aria-live="polite">Payment will be linked to the selected membership and its member.</div>
                    </div>
                    <div>
                        <label class="form-label" for="amount">Amount (₹) <span class="text-danger">*</span></label>
                        <input class="form-control" type="number" id="amount" name="amount" min="0.01" max="99999999.99" step="0.01" value="<?php echo e($formData['amount']); ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="payment_method">Payment method <span class="text-danger">*</span></label>
                        <select class="form-select" id="payment_method" name="payment_method" required>
                            <option value="">Select a method</option>
                            <?php foreach (paymentMethods() as $value => $label): ?>
                                <option value="<?php echo e($value); ?>" <?php echo $formData['payment_method'] === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="payment_date">Payment date and time <span class="text-danger">*</span></label>
                        <input class="form-control" type="datetime-local" id="payment_date" name="payment_date" value="<?php echo e($formData['payment_date']); ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="status">Payment status <span class="text-danger">*</span></label>
                        <select class="form-select" id="status" name="status" required>
                            <?php foreach (paymentStatuses() as $value => $label): ?>
                                <option value="<?php echo e($value); ?>" <?php echo $formData['status'] === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="full-span">
                        <label class="form-label" for="transaction_reference">Transaction reference</label>
                        <input class="form-control" type="text" id="transaction_reference" name="transaction_reference" maxlength="150" value="<?php echo e($formData['transaction_reference']); ?>" aria-describedby="reference-help">
                        <div class="form-text" id="reference-help">Optional. If entered, it must be unique.</div>
                    </div>
                    <div class="full-span">
                        <label class="form-label" for="notes">Notes</label>
                        <textarea class="form-control" id="notes" name="notes" rows="4" maxlength="16000"><?php echo e($formData['notes']); ?></textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" <?php echo $loadError || $memberships === [] ? 'disabled' : ''; ?>>Record payment</button>
                    <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Cancel</a>
                </div>
            </form>
        </section>
    </main>
    <script>
        const membershipSelect = document.getElementById('membership_id');
        const membershipPreview = document.getElementById('membership-preview');
        membershipSelect.addEventListener('change', () => {
            const option = membershipSelect.options[membershipSelect.selectedIndex];
            membershipPreview.textContent = option.dataset.member
                ? `Member: ${option.dataset.member} · Plan: ${option.dataset.plan} · Membership status: ${option.dataset.status}`
                : 'Payment will be linked to the selected membership and its member.';
        });
    </script>
</body>
</html>
