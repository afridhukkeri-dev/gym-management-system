<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

$formData = ['member_id' => '', 'notes' => ''];
$errors = [];
$members = [];
$loadError = false;
$pdo = null;

try {
    $pdo = getDatabaseConnection();
    $members = $pdo->query(
        "SELECT m.id, u.full_name, u.email
         FROM members m
         INNER JOIN users u ON u.id = m.user_id
         WHERE m.status = 'active' AND u.status = 'active' AND u.role = 'member'
         ORDER BY u.full_name ASC, m.id ASC"
    )->fetchAll();
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Attendance member choices failed: ' . $e->getMessage());
    }
    $loadError = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $memberIdInput = $_POST['member_id'] ?? '';
    $notesInput = $_POST['notes'] ?? '';
    $formData['member_id'] = is_string($memberIdInput) ? trim($memberIdInput) : '';
    $formData['notes'] = is_string($notesInput) ? trim($notesInput) : '';

    if (!is_string($_POST['csrf_token'] ?? null) || !verifyCsrfToken()) {
        $errors[] = 'Invalid or expired form token. Refresh the page and try again.';
    }

    $memberId = is_string($memberIdInput)
        ? filter_var($formData['member_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    if ($memberId === false) {
        $errors[] = 'Select a valid active member.';
    }
    if (!is_string($notesInput)) {
        $errors[] = 'Enter valid notes.';
    }
    if (mb_strlen($formData['notes'], 'UTF-8') > 16000) {
        $errors[] = 'Notes must be 16,000 characters or fewer.';
    }
    if ($loadError || !$pdo instanceof PDO) {
        $errors[] = 'Member choices are unavailable right now. Please try again.';
    } elseif ($members === []) {
        $errors[] = 'There are no active members available to check in.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            $memberStmt = $pdo->prepare(
                'SELECT id, user_id, status FROM members WHERE id = :id FOR UPDATE'
            );
            $memberStmt->execute([':id' => $memberId]);
            $member = $memberStmt->fetch();
            if (!$member) {
                $errors[] = 'The selected member is no longer active. Choose an active member.';
            } else {
                $userStmt = $pdo->prepare(
                    'SELECT id, status, role FROM users WHERE id = :user_id FOR UPDATE'
                );
                $userStmt->execute([':user_id' => (int) $member['user_id']]);
                $user = $userStmt->fetch();

                if ($member['status'] !== 'active'
                    || !$user
                    || $user['status'] !== 'active'
                    || $user['role'] !== 'member') {
                    $errors[] = 'The selected member is no longer active. Choose an active member.';
                }
            }

            if ($errors === []) {
                $openAttendanceStmt = $pdo->prepare(
                    'SELECT id FROM attendance WHERE member_id = :member_id AND check_out IS NULL LIMIT 1 FOR UPDATE'
                );
                $openAttendanceStmt->execute([':member_id' => $memberId]);
                if ($openAttendanceStmt->fetch()) {
                    $errors[] = 'This member already has an open attendance record. Check them out before starting another visit.';
                }
            }

            if ($errors === []) {
                $checkIn = (new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d H:i:s');
                $insertStmt = $pdo->prepare(
                    'INSERT INTO attendance (member_id, check_in, notes) VALUES (:member_id, :check_in, :notes)'
                );
                $insertStmt->execute([
                    ':member_id' => $memberId,
                    ':check_in' => $checkIn,
                    ':notes' => $formData['notes'] !== '' ? $formData['notes'] : null,
                ]);
                $attendanceId = (int) $pdo->lastInsertId();
                $pdo->commit();
                setFlash('success', 'Member checked in successfully.');
                redirect(BASE_URL . '/admin/attendance/view.php?id=' . $attendanceId);
            }

            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (DEBUG_MODE) {
                error_log('Attendance check-in failed: ' . $e->getMessage());
            }
            $errors[] = 'Unable to check in this member right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Check In</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
    <main class="container py-4 py-lg-5 workout-reveal">
        <section class="form-panel">
            <header class="page-topbar px-0 pt-0 border-0 shadow-none">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Check In Member</h1></div>
                <div class="page-actions"><a class="btn btn-outline-secondary btn-sm" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Back to attendance</a></div>
            </header>
            <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Active member choices are temporarily unavailable.</div><?php endif; ?>
            <?php if ($members === [] && !$loadError): ?><div class="alert alert-warning" role="status">No active members are available to check in.</div><?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <form method="post" novalidate>
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div class="full-span">
                        <label class="form-label" for="member_id">Active member <span class="text-danger">*</span></label>
                        <select class="form-select" id="member_id" name="member_id" required>
                            <option value="">Select a member</option>
                            <?php foreach ($members as $member): ?>
                                <option value="<?php echo (int) $member['id']; ?>" <?php echo $formData['member_id'] === (string) $member['id'] ? 'selected' : ''; ?>><?php echo e($member['full_name']); ?> · <?php echo e($member['email']); ?> · Member #<?php echo (int) $member['id']; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Check-in time is recorded using the configured application timezone: <?php echo e(APP_TIMEZONE); ?>.</div>
                    </div>
                    <div class="full-span">
                        <label class="form-label" for="notes">Notes</label>
                        <textarea class="form-control" id="notes" name="notes" rows="4" maxlength="16000"><?php echo e($formData['notes']); ?></textarea>
                    </div>
                </div>
                <div class="d-flex gap-2 mt-4">
                    <button class="btn btn-primary" type="submit" <?php echo $members === [] || $loadError ? 'disabled' : ''; ?>>Check in</button>
                    <a class="btn btn-outline-secondary" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Cancel</a>
                </div>
            </form>
        </section>
    </main>
</body>
</html>
