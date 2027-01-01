<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';

requireRole('admin');

$pdo = getDatabaseConnection();
$successMessage = getFlash('success');
$errorMessage = getFlash('error');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        setFlash('error', 'Invalid or expired CSRF token. Please try again.');
        redirect(BASE_URL . '/admin/membership-plans/index.php');
    }

    $action = $_POST['action'] ?? '';
    $planId = isset($_POST['plan_id']) ? max(0, (int) $_POST['plan_id']) : 0;

    if ($planId <= 0) {
        setFlash('error', 'A valid membership plan ID is required.');
        redirect(BASE_URL . '/admin/membership-plans/index.php');
    }

    if ($action === 'activate' || $action === 'deactivate') {
        $newStatus = ($action === 'activate') ? 1 : 0;

        try {
            $stmt = $pdo->prepare('UPDATE membership_plans SET is_active = :is_active WHERE id = :id');
            $stmt->execute([
                ':is_active' => $newStatus,
                ':id' => $planId,
            ]);

            setFlash('success', $newStatus ? 'Membership plan activated successfully.' : 'Membership plan deactivated successfully.');
        } catch (Throwable $e) {
            if (DEBUG_MODE) {
                error_log('Membership plan status change failed: ' . $e->getMessage());
            }
            setFlash('error', 'Unable to update the plan status right now.');
        }

        redirect(BASE_URL . '/admin/membership-plans/index.php');
    }

    if ($action === 'delete') {
        try {
            $usageStmt = $pdo->prepare('SELECT COUNT(*) FROM memberships WHERE plan_id = :plan_id');
            $usageStmt->execute([':plan_id' => $planId]);
            $usageCount = (int) $usageStmt->fetchColumn();

            if ($usageCount > 0) {
                setFlash('error', 'This membership plan cannot be deleted because it is currently associated with existing memberships.');
                redirect(BASE_URL . '/admin/membership-plans/index.php');
            }

            $deleteStmt = $pdo->prepare('DELETE FROM membership_plans WHERE id = :id');
            $deleteStmt->execute([':id' => $planId]);
            setFlash('success', 'Membership plan deleted successfully.');
        } catch (Throwable $e) {
            if (DEBUG_MODE) {
                error_log('Membership plan delete failed: ' . $e->getMessage());
            }
            setFlash('error', 'Unable to delete the membership plan right now.');
        }

        redirect(BASE_URL . '/admin/membership-plans/index.php');
    }

    setFlash('error', 'Unsupported action.');
    redirect(BASE_URL . '/admin/membership-plans/index.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$statusFilter = isset($_GET['status']) && in_array($_GET['status'], ['all', 'active', 'inactive'], true)
    ? $_GET['status']
    : 'all';
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;

$whereSql = ' WHERE 1 = 1';
$params = [];

if ($search !== '') {
    $whereSql .= ' AND (LOWER(mp.name) LIKE LOWER(:search_name) OR LOWER(COALESCE(mp.description, \"\")) LIKE LOWER(:search_text))';
    $params[':search_name'] = '%' . $search . '%';
    $params[':search_text'] = '%' . $search . '%';
}

if ($statusFilter !== 'all') {
    $whereSql .= ' AND mp.is_active = :is_active';
    $params[':is_active'] = ($statusFilter === 'active') ? 1 : 0;
}

$countSql = 'SELECT COUNT(*) FROM membership_plans mp ' . $whereSql;
$countStmt = $pdo->prepare($countSql);
foreach ($params as $key => $value) {
    $countStmt->bindValue($key, $value);
}
$countStmt->execute();
$totalPlans = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalPlans / $perPage));
if ($page > $totalPages && $totalPlans > 0) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$listSql = 'SELECT mp.*, (SELECT COUNT(*) FROM memberships WHERE plan_id = mp.id) AS usage_count
    FROM membership_plans mp ' . $whereSql . ' ORDER BY mp.created_at DESC LIMIT :limit OFFSET :offset';
$listStmt = $pdo->prepare($listSql);
foreach ($params as $key => $value) {
    $listStmt->bindValue($key, $value);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$plans = $listStmt->fetchAll();

$totalPlansCount = (int) $pdo->query('SELECT COUNT(*) FROM membership_plans')->fetchColumn();
$activePlansCount = (int) $pdo->query('SELECT COUNT(*) FROM membership_plans WHERE is_active = 1')->fetchColumn();
$inactivePlansCount = (int) $pdo->query('SELECT COUNT(*) FROM membership_plans WHERE is_active = 0')->fetchColumn();
$usedPlansCount = (int) $pdo->query('SELECT COUNT(DISTINCT plan_id) FROM memberships')->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8'); ?> | Membership Plans</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
    <style>
        body {
            background: #f4f7fb;
            min-height: 100vh;
        }

        .summary-card {
            background: #fff;
            border: 1px solid rgba(148, 163, 184, 0.18);
            border-radius: 18px;
            box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
            padding: 1.3rem 1.2rem;
        }

        .summary-label {
            font-size: 0.72rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #64748b;
            font-weight: 700;
        }

        .summary-value {
            margin-top: 0.35rem;
            font-size: clamp(1.6rem, 2vw, 2.1rem);
            font-weight: 800;
            color: #0f172a;
            line-height: 1.1;
        }

        .table-panel {
            background: rgba(255,255,255,0.96);
            border: 1px solid rgba(148, 163, 184, 0.18);
            border-radius: 18px;
            box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
            overflow: hidden;
        }

        .plan-status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 82px;
            padding: 0.4rem 0.7rem;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }

        .plan-status-badge.active {
            background: rgba(34, 197, 94, 0.12);
            color: #15803d;
        }

        .plan-status-badge.inactive {
            background: rgba(100, 116, 139, 0.12);
            color: #475569;
        }
    </style>
</head>
<body>
    <div class="container-fluid p-0 page-shell">
        <div class="row g-0">
            <aside class="col-lg-2 sidebar p-3">
                <div class="d-flex align-items-center mb-4">
                    <div class="me-2 px-2 py-1 rounded bg-warning text-dark fw-bold">GM</div>
                    <div>
                        <div class="fw-bold">Gym Management</div>
                    </div>
                </div>
                <nav class="nav flex-column">
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/dashboard.php">Dashboard</a>
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/members/index.php">Members</a>
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/trainers/index.php">Trainers</a>
                    <a class="nav-link active" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/index.php">Membership Plans</a>
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/memberships/index.php">Memberships</a>
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/payments/index.php">Payments</a>
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/attendance/index.php">Attendance</a>
                    <a class="nav-link" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/workout-plans/index.php">Workout Plans</a>
                    <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                    <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                    <a class="nav-link" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php">Settings</a>
                </nav>
            </aside>

            <main class="col-lg-10 px-4 py-4">
                <div class="page-topbar">
                    <div>
                        <span class="page-kicker">Admin Panel</span>
                        <h3 class="page-title">Membership Plans</h3>
                        <p class="text-muted mb-0 mt-2">Manage gym plans, pricing, duration, and availability.</p>
                    </div>
                    <div class="page-actions">
                        <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/dashboard.php" class="btn btn-outline-secondary btn-sm">Back to Dashboard</a>
                        <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/admin/membership-plans/create.php" class="btn btn-primary btn-sm">Add New Plan</a>
                    </div>
                </div>

                <?php if ($successMessage): ?>
                    <div class="alert alert-success" role="alert"><?php echo htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if ($errorMessage): ?>
                    <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <section class="row g-4 mb-4">
                    <div class="col-md-6 col-xl-3">
                        <div class="summary-card">
                            <div class="summary-label">Total Plans</div>
                            <div class="summary-value"><?php echo htmlspecialchars((string) $totalPlansCount, ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <div class="summary-card">
                            <div class="summary-label">Active Plans</div>
                            <div class="summary-value"><?php echo htmlspecialchars((string) $activePlansCount, ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <div class="summary-card">
                            <div class="summary-label">Inactive Plans</div>
                            <div class="summary-value"><?php echo htmlspecialchars((string) $inactivePlansCount, ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <div class="summary-card">
                            <div class="summary-label">Used by Memberships</div>
                            <div class="summary-value"><?php echo htmlspecialchars((string) $usedPlansCount, ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                </section>

                <div class="filter-panel mb-4">
                    <form method="get" class="row g-3 align-items-end">
                        <div class="col-md-7">
                            <label class="form-label" for="planSearch">Search plans</label>
                            <input type="text" class="form-control" id="planSearch" name="q" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search by plan name or description">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="planStatus">Status</label>
                            <select class="form-select" id="planStatus" name="status">
                                <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All</option>
                                <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                                <option value="inactive" <?php echo $statusFilter === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="col-md-2 d-grid">
                            <button type="submit" class="btn btn-outline-primary">Filter</button>
                        </div>
                    </form>
                </div>

                <div class="table-panel">
                    <?php if (empty($plans)): ?>
                        <div class="empty-state">
                            <h5>No membership plans found</h5>
                            <p class="text-muted mb-3">Create your first membership plan to start onboarding members.</p>
                            <a href="create.php" class="btn btn-primary">Add Membership Plan</a>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Plan Name</th>
                                        <th>Duration</th>
                                        <th>Price</th>
                                        <th>Status</th>
                                        <th>Usage</th>
                                        <th>Created</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($plans as $plan): ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold"><?php echo htmlspecialchars((string) ($plan['name'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></div>
                                                <div class="small text-muted"><?php echo htmlspecialchars((string) ($plan['description'] ?: 'No description'), ENT_QUOTES, 'UTF-8'); ?></div>
                                            </td>
                                            <td><?php echo htmlspecialchars((string) ($plan['duration_days'] ?? 0), ENT_QUOTES, 'UTF-8'); ?> days</td>
                                            <td>₹<?php echo htmlspecialchars(number_format((float) ($plan['price'] ?? 0), 2), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <span class="plan-status-badge <?php echo (int) ($plan['is_active'] ?? 0) === 1 ? 'active' : 'inactive'; ?>">
                                                    <?php echo (int) ($plan['is_active'] ?? 0) === 1 ? 'Active' : 'Inactive'; ?>
                                                </span>
                                            </td>
                                            <td><?php echo htmlspecialchars((string) ($plan['usage_count'] ?? 0), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars(date('d M Y', strtotime((string) ($plan['created_at'] ?? date('Y-m-d')))), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <a href="view.php?id=<?php echo (int) $plan['id']; ?>" class="btn btn-sm btn-outline-secondary">View</a>
                                                    <a href="edit.php?id=<?php echo (int) $plan['id']; ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                                    <form method="post" class="d-inline" onsubmit="return confirm('<?php echo (int) ($plan['usage_count'] ?? 0) > 0 ? 'This plan is in use and cannot be deleted.' : 'Deactivate or activate this plan?'; ?>');">
                                                        <?php echo csrfField(); ?>
                                                        <input type="hidden" name="plan_id" value="<?php echo (int) $plan['id']; ?>">
                                                        <input type="hidden" name="action" value="<?php echo (int) ($plan['is_active'] ?? 0) === 1 ? 'deactivate' : 'activate'; ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-warning"><?php echo (int) ($plan['is_active'] ?? 0) === 1 ? 'Deactivate' : 'Activate'; ?></button>
                                                    </form>
                                                    <?php if ((int) ($plan['usage_count'] ?? 0) === 0): ?>
                                                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this membership plan?');">
                                                            <?php echo csrfField(); ?>
                                                            <input type="hidden" name="plan_id" value="<?php echo (int) $plan['id']; ?>">
                                                            <input type="hidden" name="action" value="delete">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <button type="button" class="btn btn-sm btn-outline-secondary" disabled>In Use</button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($totalPlans > 0): ?>
                    <nav aria-label="Membership plans pagination" class="mt-4">
                        <ul class="pagination justify-content-center mb-0">
                            <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                                <a class="page-link" href="?page=<?php echo max(1, $page - 1); ?><?php echo $search !== '' ? '&q=' . urlencode($search) : ''; ?><?php echo $statusFilter !== 'all' ? '&status=' . urlencode($statusFilter) : ''; ?>">Previous</a>
                            </li>
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                                    <a class="page-link" href="?page=<?php echo $i; ?><?php echo $search !== '' ? '&q=' . urlencode($search) : ''; ?><?php echo $statusFilter !== 'all' ? '&status=' . urlencode($statusFilter) : ''; ?>"><?php echo $i; ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
                                <a class="page-link" href="?page=<?php echo min($totalPages, $page + 1); ?><?php echo $search !== '' ? '&q=' . urlencode($search) : ''; ?><?php echo $statusFilter !== 'all' ? '&status=' . urlencode($statusFilter) : ''; ?>">Next</a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>
</html>
