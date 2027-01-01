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

$pdo = null;
$record = null;
$members = [];
$plans = [];
$loadError = false;
$errors = [];

try {
    $pdo = getDatabaseConnection();
    $recordStmt = $pdo->prepare('SELECT * FROM progress WHERE id = :id LIMIT 1');
    $recordStmt->execute([':id' => $progressId]);
    $record = $recordStmt->fetch();
    $members = $pdo->query('SELECT m.id, u.full_name, u.email FROM members m INNER JOIN users u ON u.id = m.user_id ORDER BY u.full_name ASC')->fetchAll();
    $plans = $pdo->query('SELECT wp.id, wp.member_id, wp.title FROM workout_plans wp ORDER BY wp.title ASC, wp.id ASC')->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Progress edit load failed: ' . $e->getMessage());
    }
    $loadError = true;
}

if (!$loadError && !$record) {
    http_response_code(404);
}

$measurements = $record ? decodeProgressMeasurements($record['measurements'] !== null ? (string) $record['measurements'] : null) : [];
$formData = $record
    ? progressFormDataFromRecord($record, $measurements)
    : array_fill_keys([
        'member_id', 'workout_plan_id', 'weight', 'body_fat_percentage',
        'chest', 'waist', 'arm', 'thigh', 'hips', 'measurements_json',
        'notes', 'recorded_at',
    ], '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$record) {
        $errors[] = 'This progress record no longer exists.';
    }
    foreach (array_keys($formData) as $key) {
        $formData[$key] = is_string($_POST[$key] ?? null) ? trim((string) $_POST[$key]) : '';
    }

    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCsrfToken()) {
        $errors[] = 'Invalid or expired form token. Refresh the page and try again.';
    }

    $memberId = filter_var($formData['member_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $planId = $formData['workout_plan_id'] === ''
        ? null
        : filter_var($formData['workout_plan_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $normalizedWeight = normalizeProgressDecimal($formData['weight'], false);
    $normalizedBodyFat = normalizeProgressDecimal($formData['body_fat_percentage'], true);
    $normalizedRecordedAt = normalizeProgressDateTime($formData['recorded_at']);

    if ($memberId === false) {
        $errors[] = 'Select a valid member.';
    }
    if ($formData['workout_plan_id'] !== '' && $planId === false) {
        $errors[] = 'Select a valid workout plan.';
    }
    if ($formData['weight'] !== '' && $normalizedWeight === null) {
        $errors[] = 'Weight must be greater than zero and no more than 999.99 kg with up to two decimal places.';
    }
    if ($formData['body_fat_percentage'] !== '' && ($normalizedBodyFat === null || (float) $normalizedBodyFat > 100)) {
        $errors[] = 'Body-fat percentage must be between 0 and 100 with up to two decimal places.';
    }
    if ($normalizedRecordedAt === null) {
        $errors[] = 'Enter a valid recorded date and time.';
    }
    if (mb_strlen($formData['notes'], 'UTF-8') > 16000) {
        $errors[] = 'Notes must be 16,000 characters or fewer.';
    }

    try {
        $measurements = parseProgressMeasurementsJson($formData['measurements_json']);
        $structuredMeasurements = normalizeProgressMeasurements([
            'chest' => $formData['chest'],
            'waist' => $formData['waist'],
            'arm' => $formData['arm'],
            'thigh' => $formData['thigh'],
            'hips' => $formData['hips'],
        ]);
        foreach ($structuredMeasurements as $key => $value) {
            $measurements[$key] = $value;
        }
        $measurementsJson = encodeProgressMeasurements($measurements);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $measurementsJson = null;
    }

    if ($loadError || !$pdo instanceof PDO) {
        $errors[] = 'Progress choices are unavailable right now.';
    } elseif ($record && $errors === []) {
        try {
            $pdo->beginTransaction();

            $recordLock = $pdo->prepare('SELECT id FROM progress WHERE id = :id LIMIT 1 FOR UPDATE');
            $recordLock->execute([':id' => $progressId]);
            if (!$recordLock->fetch()) {
                $errors[] = 'This progress record no longer exists.';
            }

            $memberStmt = $pdo->prepare('SELECT id FROM members WHERE id = :id LIMIT 1');
            $memberStmt->execute([':id' => $memberId]);
            if (!$memberStmt->fetch()) {
                $errors[] = 'The selected member no longer exists.';
            }

            if ($planId !== null) {
                $planStmt = $pdo->prepare('SELECT id FROM workout_plans WHERE id = :id AND member_id = :member_id LIMIT 1');
                $planStmt->execute([':id' => $planId, ':member_id' => $memberId]);
                if (!$planStmt->fetch()) {
                    $errors[] = 'The selected workout plan does not belong to the selected member.';
                }
            }

            if ($errors === []) {
                $updateStmt = $pdo->prepare(
                    'UPDATE progress SET member_id = :member_id, workout_plan_id = :workout_plan_id,
                         weight = :weight, body_fat_percentage = :body_fat_percentage,
                         measurements = :measurements, notes = :notes, recorded_at = :recorded_at
                     WHERE id = :id'
                );
                $updateStmt->execute([
                    ':member_id' => $memberId,
                    ':workout_plan_id' => $planId,
                    ':weight' => $normalizedWeight,
                    ':body_fat_percentage' => $normalizedBodyFat,
                    ':measurements' => $measurementsJson,
                    ':notes' => $formData['notes'] !== '' ? $formData['notes'] : null,
                    ':recorded_at' => $normalizedRecordedAt,
                    ':id' => $progressId,
                ]);
                $pdo->commit();
                setFlash('success', 'Progress record updated successfully.');
                redirect(BASE_URL . '/admin/progress/view.php?id=' . $progressId);
            }

            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (DEBUG_MODE) {
                error_log('Progress update failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to update this progress record right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Edit Progress</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
<main class="container py-4 py-lg-5 workout-reveal">
    <section class="form-panel">
        <header class="page-topbar px-0 pt-0 border-0 shadow-none">
            <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Edit Progress Record</h1></div>
            <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Back to progress</a></div>
        </header>
        <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Progress details are temporarily unavailable.</div><?php elseif (!$record): ?><div class="alert alert-warning" role="alert">Progress record not found.</div><?php endif; ?>
        <?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if ($record): ?>
        <form method="post" novalidate>
            <?php echo csrfField(); ?>
            <div class="form-grid">
                <div><label class="form-label" for="member_id">Member <span class="text-danger">*</span></label><select class="form-select" id="member_id" name="member_id" required><option value="">Select a member</option><?php foreach ($members as $member): ?><option value="<?php echo (int) $member['id']; ?>" <?php echo $formData['member_id'] === (string) $member['id'] ? 'selected' : ''; ?>><?php echo e($member['full_name']); ?> · <?php echo e($member['email']); ?></option><?php endforeach; ?></select></div>
                <div><label class="form-label" for="workout_plan_id">Workout plan</label><select class="form-select" id="workout_plan_id" name="workout_plan_id"><option value="">No workout plan</option><?php foreach ($plans as $plan): ?><option value="<?php echo (int) $plan['id']; ?>" data-member="<?php echo (int) $plan['member_id']; ?>" <?php echo $formData['workout_plan_id'] === (string) $plan['id'] ? 'selected' : ''; ?>><?php echo e($plan['title']); ?></option><?php endforeach; ?></select></div>
                <div><label class="form-label" for="weight">Weight (kg)</label><input class="form-control" type="number" id="weight" name="weight" min="0.01" max="999.99" step="0.01" value="<?php echo e($formData['weight']); ?>"></div>
                <div><label class="form-label" for="body_fat_percentage">Body-fat percentage</label><input class="form-control" type="number" id="body_fat_percentage" name="body_fat_percentage" min="0" max="100" step="0.01" value="<?php echo e($formData['body_fat_percentage']); ?>"></div>
                <div class="full-span"><span class="page-kicker">Measurements (optional)</span></div>
                <?php foreach (['chest' => 'Chest', 'waist' => 'Waist', 'arm' => 'Arm', 'thigh' => 'Thigh', 'hips' => 'Hips'] as $key => $label): ?><div><label class="form-label" for="<?php echo e($key); ?>"><?php echo e($label); ?> (cm)</label><input class="form-control" type="number" id="<?php echo e($key); ?>" name="<?php echo e($key); ?>" min="0" max="999.99" step="0.01" value="<?php echo e($formData[$key]); ?>"></div><?php endforeach; ?>
                <div class="full-span"><label class="form-label" for="measurements_json">Additional measurements JSON</label><textarea class="form-control" id="measurements_json" name="measurements_json" rows="3"><?php echo e($formData['measurements_json']); ?></textarea><div class="form-text">Use a valid JSON object. Structured values above take precedence for matching keys.</div></div>
                <div class="full-span"><label class="form-label" for="recorded_at">Recorded date and time <span class="text-danger">*</span></label><input class="form-control" type="datetime-local" id="recorded_at" name="recorded_at" value="<?php echo e($formData['recorded_at']); ?>" required></div>
                <div class="full-span"><label class="form-label" for="notes">Notes</label><textarea class="form-control" id="notes" name="notes" rows="5" maxlength="16000"><?php echo e($formData['notes']); ?></textarea></div>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Update progress</button><a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/progress/view.php?id=<?php echo (int) $progressId; ?>">Cancel</a></div>
        </form>
        <?php endif; ?>
    </section>
</main>
<script>
    const memberSelect = document.getElementById('member_id');
    const planSelect = document.getElementById('workout_plan_id');
    if (memberSelect && planSelect) {
        function filterPlans() {
            const memberId = memberSelect.value;
            Array.from(planSelect.options).forEach((option, index) => {
                if (index === 0) return;
                option.hidden = memberId !== '' && option.dataset.member !== memberId;
                option.disabled = option.hidden;
            });
            if (planSelect.selectedOptions.length && planSelect.selectedOptions[0].disabled) planSelect.value = '';
        }
        memberSelect.addEventListener('change', filterPlans);
    }
</script>
</body>
</html>
