<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';

requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    setFlash('error', 'Progress records must be deleted through the confirmed form.');
    redirect(BASE_URL . '/admin/progress/index.php');
}

if (!is_string($_POST['csrf_token'] ?? null) || !verifyCsrfToken()) {
    setFlash('error', 'Invalid or expired form token. Refresh the page and try again.');
    redirect(BASE_URL . '/admin/progress/index.php');
}

$progressId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($progressId === false) {
    setFlash('error', 'A valid progress record ID is required.');
    redirect(BASE_URL . '/admin/progress/index.php');
}

try {
    $pdo = getDatabaseConnection();
    $pdo->beginTransaction();

    $lockStmt = $pdo->prepare('SELECT id FROM progress WHERE id = :id LIMIT 1 FOR UPDATE');
    $lockStmt->execute([':id' => $progressId]);
    if (!$lockStmt->fetch()) {
        $pdo->rollBack();
        setFlash('error', 'Progress record not found.');
        redirect(BASE_URL . '/admin/progress/index.php');
    }

    $deleteStmt = $pdo->prepare('DELETE FROM progress WHERE id = :id');
    $deleteStmt->execute([':id' => $progressId]);
    if ($deleteStmt->rowCount() !== 1) {
        $pdo->rollBack();
        setFlash('error', 'The progress record could not be deleted.');
        redirect(BASE_URL . '/admin/progress/index.php');
    }

    $pdo->commit();
    setFlash('success', 'Progress record deleted successfully.');
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (DEBUG_MODE) {
        error_log('Progress delete failed: ' . $e->getMessage());
    }
    setFlash('error', 'Unable to delete this progress record right now. Please try again.');
}

redirect(BASE_URL . '/admin/progress/index.php');
