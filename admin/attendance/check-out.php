<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';

requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    setFlash('error', 'Check-out must be submitted from the attendance list.');
    redirect(BASE_URL . '/admin/attendance/index.php');
}

if (!is_string($_POST['csrf_token'] ?? null) || !verifyCsrfToken()) {
    setFlash('error', 'Invalid or expired form token. Refresh the page and try again.');
    redirect(BASE_URL . '/admin/attendance/index.php');
}

$attendanceIdInput = $_POST['id'] ?? null;
$attendanceId = is_string($attendanceIdInput)
    ? filter_var($attendanceIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($attendanceId === false) {
    setFlash('error', 'A valid attendance record is required for check-out.');
    redirect(BASE_URL . '/admin/attendance/index.php');
}

try {
    $pdo = getDatabaseConnection();
    $pdo->beginTransaction();

    $memberLookup = $pdo->prepare('SELECT member_id FROM attendance WHERE id = :id LIMIT 1');
    $memberLookup->execute([':id' => $attendanceId]);
    $memberId = $memberLookup->fetchColumn();
    if ($memberId === false) {
        $pdo->rollBack();
        setFlash('error', 'Attendance record not found.');
        redirect(BASE_URL . '/admin/attendance/index.php');
    }

    $memberLock = $pdo->prepare('SELECT id FROM members WHERE id = :member_id FOR UPDATE');
    $memberLock->execute([':member_id' => (int) $memberId]);
    if (!$memberLock->fetch()) {
        $pdo->rollBack();
        setFlash('error', 'The member for this attendance record no longer exists.');
        redirect(BASE_URL . '/admin/attendance/index.php');
    }

    $attendanceLock = $pdo->prepare(
        'SELECT id, check_in, check_out FROM attendance WHERE id = :id AND member_id = :member_id FOR UPDATE'
    );
    $attendanceLock->execute([':id' => $attendanceId, ':member_id' => (int) $memberId]);
    $attendance = $attendanceLock->fetch();
    if (!$attendance) {
        $pdo->rollBack();
        setFlash('error', 'Attendance record not found.');
        redirect(BASE_URL . '/admin/attendance/index.php');
    }
    if ($attendance['check_out'] !== null) {
        $pdo->rollBack();
        setFlash('error', 'This attendance record has already been checked out.');
        redirect(BASE_URL . '/admin/attendance/index.php');
    }

    $checkOutDateTime = new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE));
    $checkInDateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $attendance['check_in'], new DateTimeZone(APP_TIMEZONE));
    if ($checkInDateTime === false || $checkOutDateTime < $checkInDateTime) {
        $pdo->rollBack();
        setFlash('error', 'The recorded check-in time is invalid or later than the current time. No changes were made.');
        redirect(BASE_URL . '/admin/attendance/index.php');
    }

    $updateStmt = $pdo->prepare(
        'UPDATE attendance SET check_out = :check_out WHERE id = :id AND check_out IS NULL'
    );
    $updateStmt->execute([
        ':check_out' => $checkOutDateTime->format('Y-m-d H:i:s'),
        ':id' => $attendanceId,
    ]);
    if ($updateStmt->rowCount() !== 1) {
        $pdo->rollBack();
        setFlash('error', 'This attendance record could not be checked out. It may have already been updated.');
        redirect(BASE_URL . '/admin/attendance/index.php');
    }

    $pdo->commit();
    setFlash('success', 'Member checked out successfully.');
    redirect(BASE_URL . '/admin/attendance/view.php?id=' . $attendanceId);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (DEBUG_MODE) {
        error_log('Attendance check-out failed: ' . $e->getMessage());
    }
    setFlash('error', 'Unable to check out this attendance record right now. Please try again.');
    redirect(BASE_URL . '/admin/attendance/index.php');
}