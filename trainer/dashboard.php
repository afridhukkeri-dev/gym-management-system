<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole('trainer');

$user = currentUser();
$userId = (int) ($user['id'] ?? 0);
$trainer = null;
$stats = [
    'plans' => 0,
    'assigned_members' => 0,
    'active_plans' => 0,
    'members_with_active_plans' => 0,
];
$workoutPlans = [];
$assignedMembers = [];
$dashboardError = null;
$accessDenied = false;

try {
    $pdo = getDatabaseConnection();

    $trainerStmt = $pdo->prepare(
        'SELECT t.id AS trainer_id, t.status AS trainer_status,
                u.status AS user_status, u.role AS user_role
         FROM trainers t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.user_id = :user_id
         LIMIT 1'
    );
    $trainerStmt->execute([':user_id' => $userId]);
    $trainer = $trainerStmt->fetch();

    if (
        !$trainer ||
        $trainer['trainer_status'] !== 'active' ||
        $trainer['user_status'] !== 'active' ||
        $trainer['user_role'] !== 'trainer'
    ) {
        http_response_code(403);
        $accessDenied = true;
    } else {
        $trainerId = (int) $trainer['trainer_id'];

        $statsStmt = $pdo->prepare(
            "SELECT COUNT(*) AS plans,
                    COUNT(DISTINCT member_id) AS assigned_members,
                    COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_plans,
                    COUNT(DISTINCT CASE WHEN status = 'active' THEN member_id END) AS members_with_active_plans
             FROM workout_plans
             WHERE trainer_id = :trainer_id"
        );
        $statsStmt->execute([':trainer_id' => $trainerId]);
        $statsRow = $statsStmt->fetch();
        if ($statsRow) {
            foreach ($stats as $key => $value) {
                $stats[$key] = (int) $statsRow[$key];
            }
        }

        $plansStmt = $pdo->prepare(
            'SELECT wp.id, wp.title, wp.status, wp.start_date, wp.end_date,
                    u.full_name AS member_name
             FROM workout_plans wp
             INNER JOIN members m ON m.id = wp.member_id
             INNER JOIN users u ON u.id = m.user_id
             WHERE wp.trainer_id = :trainer_id
             ORDER BY wp.start_date DESC, wp.id DESC'
        );
        $plansStmt->execute([':trainer_id' => $trainerId]);
        $workoutPlans = $plansStmt->fetchAll();

        $membersStmt = $pdo->prepare(
            "SELECT m.id AS member_id, u.full_name, u.email, u.phone,
                    GROUP_CONCAT(DISTINCT wp.title ORDER BY wp.title SEPARATOR ', ') AS plan_names
             FROM workout_plans wp
             INNER JOIN members m ON m.id = wp.member_id
             INNER JOIN users u ON u.id = m.user_id
             WHERE wp.trainer_id = :trainer_id
             GROUP BY m.id, u.full_name, u.email, u.phone
             ORDER BY u.full_name ASC"
        );
        $membersStmt->execute([':trainer_id' => $trainerId]);
        $assignedMembers = $membersStmt->fetchAll();
    }
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Trainer dashboard query error: ' . $e->getMessage());
    }
    $dashboardError = 'Dashboard information is temporarily unavailable. Please try again later.';
}

$statusClasses = [
    'active' => 'success',
    'completed' => 'secondary',
    'cancelled' => 'danger',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Trainer Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
    <style>
        :root {
            --trainer-blue: #174a83;
            --trainer-blue-deep: #102f55;
            --trainer-blue-soft: #e9f2fb;
            --trainer-teal: #168b91;
        }

        body {
            min-height: 100vh;
            background: #f2f6fb;
        }

        .trainer-sidebar {
            min-height: 100vh;
            background: var(--trainer-blue-deep);
            color: #fff;
        }

        .trainer-brand-mark {
            display: grid;
            width: 42px;
            height: 42px;
            place-items: center;
            border-radius: 8px;
            background: #fff;
            color: var(--trainer-blue-deep);
            font-weight: 800;
        }

        .trainer-nav .nav-link {
            margin-bottom: 0.3rem;
            padding: 0.7rem 0.85rem;
            border-radius: 6px;
            color: rgba(255, 255, 255, 0.78);
            transition: background-color 160ms ease, color 160ms ease, transform 160ms ease;
        }

        .trainer-nav .nav-link:hover,
        .trainer-nav .nav-link:focus,
        .trainer-nav .nav-link.active {
            background: rgba(255, 255, 255, 0.13);
            color: #fff;
            transform: translateX(2px);
        }

        .trainer-panel,
        .trainer-stat {
            border: 1px solid #dce5ef;
            border-radius: 8px;
            background: #fff;
            box-shadow: 0 8px 22px rgba(16, 47, 85, 0.045);
        }

        .trainer-panel {
            animation: trainer-enter 420ms ease both;
        }

        .trainer-stat {
            height: 100%;
            padding: 1.15rem;
            transition: transform 180ms ease, box-shadow 180ms ease;
        }

        .trainer-stat:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 26px rgba(16, 47, 85, 0.1);
        }

        .trainer-stat-mark {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 8px;
            background: var(--trainer-blue-soft);
            color: var(--trainer-blue);
            font-size: 0.8rem;
            font-weight: 800;
        }

        .trainer-stat-mark.teal {
            background: #e6f5f3;
            color: var(--trainer-teal);
        }

        .trainer-table thead th {
            color: #52677e;
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .trainer-table tbody tr {
            transition: background-color 140ms ease;
        }

        .trainer-table tbody tr:hover {
            background: #f7faff;
        }

        .trainer-action {
            transition: transform 160ms ease, background-color 160ms ease;
        }

        .trainer-action:hover,
        .trainer-action:focus {
            transform: translateY(-1px);
        }

        @keyframes trainer-enter {
            from { opacity: 0; transform: translateY(7px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 991.98px) {
            .trainer-sidebar {
                min-height: auto;
            }

            .trainer-nav {
                display: flex;
                flex-direction: row;
                overflow-x: auto;
                gap: 0.25rem;
                padding-bottom: 0.2rem;
            }

            .trainer-nav .nav-link {
                flex: 0 0 auto;
                margin-bottom: 0;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <aside class="col-lg-2 trainer-sidebar p-3 p-xl-4">
                <a class="d-flex align-items-center gap-2 mb-4 text-white" href="<?php echo e(BASE_URL); ?>/trainer/dashboard.php">
                    <span class="trainer-brand-mark">MM</span>
                    <span>
                        <span class="d-block fw-bold">MM Fitness Club</span>
                        <span class="small text-white-50">Trainer workspace</span>
                    </span>
                </a>

                <nav class="nav flex-column trainer-nav" aria-label="Trainer navigation">
                    <a class="nav-link active" href="<?php echo e(BASE_URL); ?>/trainer/dashboard.php" aria-current="page">Dashboard</a>
                    <a class="nav-link" href="#plans">Workout plans</a>
                    <a class="nav-link" href="#members">Assigned members</a>
                </nav>

                <div class="d-none d-lg-block mt-4 pt-3 border-top border-light border-opacity-25">
                    <a class="btn btn-outline-light btn-sm w-100 trainer-action" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                </div>
            </aside>

            <main class="col-lg-10 px-3 px-md-4 px-xl-5 py-4 py-xl-5">
                <header class="trainer-panel p-3 p-md-4 mb-4">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                        <div>
                            <div class="small text-uppercase fw-semibold text-primary">Trainer dashboard</div>
                            <h1 class="h3 mb-0 mt-1">MM Fitness Club</h1>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <div class="text-md-end">
                                <div class="fw-semibold"><?php echo e($user['full_name'] ?? 'Trainer'); ?></div>
                                <span class="badge rounded-pill text-bg-primary">Trainer</span>
                            </div>
                            <a class="btn btn-outline-primary btn-sm d-lg-none trainer-action" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                        </div>
                    </div>
                </header>

                <?php if ($accessDenied): ?>
                    <section class="trainer-panel p-4" role="alert">
                        <h2 class="h5">Trainer access unavailable</h2>
                        <p class="text-muted mb-0">This trainer profile is inactive or unavailable. Please contact an administrator.</p>
                    </section>
                <?php else: ?>
                    <section class="mb-4">
                        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-2">
                            <div>
                                <div class="small text-uppercase fw-semibold text-secondary">Your coaching overview</div>
                                <h2 class="h4 mt-1 mb-1">Welcome back, <?php echo e($user['full_name'] ?? 'Trainer'); ?></h2>
                                <p class="text-muted mb-0">Here is a clear view of your assigned training plans and members.</p>
                            </div>
                            <div class="small text-muted"><?php echo e(date('l, F j, Y')); ?></div>
                        </div>
                    </section>

                    <?php if ($dashboardError !== null): ?>
                        <div class="alert alert-warning" role="alert"><?php echo e($dashboardError); ?></div>
                    <?php endif; ?>

                    <section class="row g-3 g-xl-4 mb-4" aria-label="Trainer statistics">
                        <div class="col-sm-6 col-xl-3">
                            <article class="trainer-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Assigned workout plans</div><div class="fs-3 fw-bold mt-2"><?php echo e($stats['plans']); ?></div></div>
                                    <span class="trainer-stat-mark">WP</span>
                                </div>
                                <div class="small text-muted mt-2">Across all plan statuses</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <article class="trainer-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Total assigned members</div><div class="fs-3 fw-bold mt-2"><?php echo e($stats['assigned_members']); ?></div></div>
                                    <span class="trainer-stat-mark teal">MB</span>
                                </div>
                                <div class="small text-muted mt-2">Unique members linked to your plans</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <article class="trainer-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Active workout plans</div><div class="fs-3 fw-bold mt-2"><?php echo e($stats['active_plans']); ?></div></div>
                                    <span class="trainer-stat-mark teal">AC</span>
                                </div>
                                <div class="small text-muted mt-2">Marked active in the plan record</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <article class="trainer-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Members with assigned workout plans</div><div class="fs-3 fw-bold mt-2"><?php echo e($stats['members_with_active_plans']); ?></div></div>
                                    <span class="trainer-stat-mark">AM</span>
                                </div>
                                <div class="small text-muted mt-2">Unique members on active plans</div>
                            </article>
                        </div>
                    </section>

                    <section id="plans" class="trainer-panel p-3 p-md-4 mb-4">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
                            <div>
                                <h2 class="h5 mb-1">Assigned workout plans</h2>
                                <p class="small text-muted mb-0">Plans assigned to your trainer profile.</p>
                            </div>
                            <span class="badge rounded-pill text-bg-light border"><?php echo e(count($workoutPlans)); ?> shown</span>
                        </div>

                        <?php if ($workoutPlans === []): ?>
                            <div class="text-muted py-3">No workout plans have been assigned to you yet.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table trainer-table table-hover align-middle mb-0">
                                    <thead><tr><th>Plan</th><th>Member</th><th>Start date</th><th>End date</th><th>Status</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($workoutPlans as $plan): ?>
                                            <?php $planStatus = (string) ($plan['status'] ?? ''); ?>
                                            <tr>
                                                <td class="fw-semibold"><?php echo e($plan['title'] ?? 'Untitled plan'); ?></td>
                                                <td><?php echo e($plan['member_name'] ?? 'Unknown member'); ?></td>
                                                <td><?php echo e(!empty($plan['start_date']) ? date('d M Y', strtotime((string) $plan['start_date'])) : 'N/A'); ?></td>
                                                <td><?php echo e(!empty($plan['end_date']) ? date('d M Y', strtotime((string) $plan['end_date'])) : 'N/A'); ?></td>
                                                <td><span class="badge rounded-pill text-bg-<?php echo e($statusClasses[$planStatus] ?? 'secondary'); ?>"><?php echo e($planStatus !== '' ? ucfirst($planStatus) : 'Unknown'); ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section id="members" class="trainer-panel p-3 p-md-4">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
                            <div>
                                <h2 class="h5 mb-1">Assigned members</h2>
                                <p class="small text-muted mb-0">Members connected to at least one of your workout plans.</p>
                            </div>
                            <span class="badge rounded-pill text-bg-light border"><?php echo e(count($assignedMembers)); ?> shown</span>
                        </div>

                        <?php if ($assignedMembers === []): ?>
                            <div class="text-muted py-3">Members will appear here when a workout plan is assigned to them.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table trainer-table table-hover align-middle mb-0">
                                    <thead><tr><th>Member</th><th>Email</th><th>Contact</th><th>Assigned workout plan(s)</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($assignedMembers as $member): ?>
                                            <tr>
                                                <td class="fw-semibold"><?php echo e($member['full_name'] ?? 'Unknown member'); ?></td>
                                                <td><?php echo e($member['email'] ?? 'N/A'); ?></td>
                                                <td><?php echo e(($member['phone'] ?? '') !== '' ? $member['phone'] : 'N/A'); ?></td>
                                                <td><?php echo e($member['plan_names'] ?? 'N/A'); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
