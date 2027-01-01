<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';

requireRole('admin');

$planId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($planId === false) {
    setFlash('error', 'A valid workout plan ID is required.');
    redirect(BASE_URL . '/admin/workout-plans/index.php');
}

try {
    $pdo = getDatabaseConnection();
    $planStmt = $pdo->prepare('SELECT * FROM workout_plans WHERE id = :id LIMIT 1');
    $planStmt->execute([':id' => $planId]);
    $plan = $planStmt->fetch();
    if (!$plan) {
        setFlash('error', 'Workout plan not found.');
        redirect(BASE_URL . '/admin/workout-plans/index.php');
    }
    $members = $pdo->query(
        "SELECT m.id, u.full_name FROM members m INNER JOIN users u ON u.id = m.user_id
         WHERE m.status = 'active' AND u.status = 'active' AND u.role = 'member' ORDER BY u.full_name ASC"
    )->fetchAll();
    $trainers = $pdo->query(
        "SELECT t.id, u.full_name FROM trainers t INNER JOIN users u ON u.id = t.user_id
         WHERE t.status = 'active' AND u.status = 'active' AND u.role = 'trainer' ORDER BY u.full_name ASC"
    )->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Workout plan edit load failed: ' . $e->getMessage());
    }
    setFlash('error', 'Unable to load this workout plan right now.');
    redirect(BASE_URL . '/admin/workout-plans/index.php');
}

$formData = [
    'member_id' => (string) $plan['member_id'],
    'trainer_id' => (string) $plan['trainer_id'],
    'title' => (string) $plan['title'],
    'description' => (string) ($plan['description'] ?? ''),
    'goal' => (string) ($plan['goal'] ?? ''),
    'start_date' => (string) $plan['start_date'],
    'end_date' => (string) $plan['end_date'],
    'status' => (string) $plan['status'],
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid or expired form token. Refresh the page and try again.';
    }
    $formData['member_id'] = trim((string) ($_POST['member_id'] ?? ''));
    $formData['trainer_id'] = trim((string) ($_POST['trainer_id'] ?? ''));
    $formData['title'] = sanitizeString((string) ($_POST['title'] ?? ''));
    $formData['description'] = trim((string) ($_POST['description'] ?? ''));
    $formData['goal'] = sanitizeString((string) ($_POST['goal'] ?? ''));
    $formData['start_date'] = trim((string) ($_POST['start_date'] ?? ''));
    $formData['end_date'] = trim((string) ($_POST['end_date'] ?? ''));
    $formData['status'] = (string) ($_POST['status'] ?? '');

    $memberId = filter_var($formData['member_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $trainerId = filter_var($formData['trainer_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($memberId === false) {
        $errors[] = 'Choose a valid active member.';
    }
    if ($trainerId === false) {
        $errors[] = 'Choose a valid active trainer.';
    }
    if ($formData['title'] === '' || mb_strlen($formData['title'], 'UTF-8') > 150) {
        $errors[] = 'Title is required and must be 150 characters or fewer.';
    }
    if (mb_strlen($formData['description'], 'UTF-8') > 16000) {
        $errors[] = 'Description is too long.';
    }
    if (mb_strlen($formData['goal'], 'UTF-8') > 255) {
        $errors[] = 'Goal must be 255 characters or fewer.';
    }
    $isValidDate = static function (string $value): bool {
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        $dateErrors = DateTime::getLastErrors();
        return $date !== false
            && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
            && $date->format('Y-m-d') === $value;
    };
    if (!$isValidDate($formData['start_date']) || !$isValidDate($formData['end_date'])) {
        $errors[] = 'Enter valid start and end dates.';
    } elseif ($formData['end_date'] < $formData['start_date']) {
        $errors[] = 'End date cannot be earlier than start date.';
    }
    if (!in_array($formData['status'], ['active', 'completed', 'cancelled'], true)) {
        $errors[] = 'Choose a valid plan status.';
    }

    if ($errors === []) {
        try {
            $memberCheck = $pdo->prepare(
                "SELECT m.id FROM members m INNER JOIN users u ON u.id = m.user_id
                 WHERE m.id = :id AND m.status = 'active' AND u.status = 'active' AND u.role = 'member' LIMIT 1"
            );
            $memberCheck->execute([':id' => $memberId]);
            if (!$memberCheck->fetch()) {
                $errors[] = 'The selected member is no longer active. Choose an active member.';
            }
            $trainerCheck = $pdo->prepare(
                "SELECT t.id FROM trainers t INNER JOIN users u ON u.id = t.user_id
                 WHERE t.id = :id AND t.status = 'active' AND u.status = 'active' AND u.role = 'trainer' LIMIT 1"
            );
            $trainerCheck->execute([':id' => $trainerId]);
            if (!$trainerCheck->fetch()) {
                $errors[] = 'The selected trainer is no longer active. Choose an active trainer.';
            }
            if ($errors === []) {
                $updateStmt = $pdo->prepare(
                    'UPDATE workout_plans
                     SET trainer_id = :trainer_id, member_id = :member_id, title = :title,
                         description = :description, goal = :goal, start_date = :start_date,
                         end_date = :end_date, status = :status
                     WHERE id = :id'
                );
                $updateStmt->execute([
                    ':trainer_id' => $trainerId,
                    ':member_id' => $memberId,
                    ':title' => $formData['title'],
                    ':description' => $formData['description'] !== '' ? $formData['description'] : null,
                    ':goal' => $formData['goal'] !== '' ? $formData['goal'] : null,
                    ':start_date' => $formData['start_date'],
                    ':end_date' => $formData['end_date'],
                    ':status' => $formData['status'],
                    ':id' => $planId,
                ]);
                setFlash('success', 'Workout plan updated successfully.');
                redirect(BASE_URL . '/admin/workout-plans/view.php?id=' . (int) $planId);
            }
        } catch (Throwable $e) {
            if (DEBUG_MODE) {
                error_log('Workout plan update failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to update the workout plan right now. Please try again.';
        }
    }
}
$user = currentUser();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Edit Workout Plan</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <div class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Edit Workout Plan</h1></div>
                <div class="page-actions"><span class="small text-muted"><?php echo e($user['full_name'] ?? 'Administrator'); ?></span><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Back to plans</a></div>
            </header>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="post" novalidate>
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label class="form-label" for="title">Plan title <span class="text-danger">*</span></label>
                        <input class="form-control" id="title" name="title" maxlength="150" required value="<?php echo e($formData['title']); ?>">
                    </div>
                    <div>
                        <label class="form-label" for="status">Status <span class="text-danger">*</span></label>
                        <select class="form-select" id="status" name="status" required>
                            <?php foreach (['active' => 'Active', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $value => $label): ?>
                                <option value="<?php echo e($value); ?>" <?php echo $formData['status'] === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="member_id">Active member <span class="text-danger">*</span></label>
                        <select class="form-select" id="member_id" name="member_id" required>
                            <option value="">Select a member</option>
                            <?php foreach ($members as $member): ?>
                                <option value="<?php echo (int) $member['id']; ?>" <?php echo $formData['member_id'] === (string) $member['id'] ? 'selected' : ''; ?>><?php echo e($member['full_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="trainer_id">Active trainer <span class="text-danger">*</span></label>
                        <select class="form-select" id="trainer_id" name="trainer_id" required>
                            <option value="">Select a trainer</option>
                            <?php foreach ($trainers as $trainer): ?>
                                <option value="<?php echo (int) $trainer['id']; ?>" <?php echo $formData['trainer_id'] === (string) $trainer['id'] ? 'selected' : ''; ?>><?php echo e($trainer['full_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="start_date">Start date <span class="text-danger">*</span></label>
                        <input class="form-control" type="date" id="start_date" name="start_date" required value="<?php echo e($formData['start_date']); ?>">
                    </div>
                    <div>
                        <label class="form-label" for="end_date">End date <span class="text-danger">*</span></label>
                        <input class="form-control" type="date" id="end_date" name="end_date" required value="<?php echo e($formData['end_date']); ?>">
                    </div>
                    <div class="full-span">
                        <label class="form-label" for="goal">Goal</label>
                        <input class="form-control" id="goal" name="goal" maxlength="255" value="<?php echo e($formData['goal']); ?>">
                    </div>
                    <div class="full-span">
                        <label class="form-label" for="description">Description</label>
                        <textarea class="form-control" id="description" name="description" rows="5" maxlength="16000"><?php echo e($formData['description']); ?></textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Save changes</button>
                    <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/view.php?id=<?php echo (int) $planId; ?>">Cancel</a>
                </div>
            </form>
        </div>
    </main>
</body>
</html>
