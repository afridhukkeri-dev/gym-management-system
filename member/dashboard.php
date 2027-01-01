<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../admin/memberships/helpers.php';
require_once __DIR__ . '/../admin/payments/helpers.php';

requireRole('member');

$user = currentUser();
$userId = (int) ($user['id'] ?? 0);
$member = null;
$membership = null;
$payments = [];
$attendanceRecords = [];
$workoutPlans = [];
$totalPaid = 0.0;
$totalVisits = 0;
$dashboardError = null;
$accessUnavailable = false;
$today = new DateTimeImmutable('today', new DateTimeZone(APP_TIMEZONE));
$todayDate = $today->format('Y-m-d');

if ($userId <= 0) {
    http_response_code(403);
    $accessUnavailable = true;
} else {
    try {
        $pdo = getDatabaseConnection();

        $memberStmt = $pdo->prepare(
            'SELECT m.id AS member_id, m.status AS member_status, m.join_date,
                    u.full_name, u.email, u.phone, u.status AS account_status, u.role AS account_role
             FROM members m
             INNER JOIN users u ON u.id = m.user_id
             WHERE m.user_id = :user_id
             LIMIT 1'
        );
        $memberStmt->execute([':user_id' => $userId]);
        $member = $memberStmt->fetch() ?: null;

        if (!$member
            || $member['member_status'] !== 'active'
            || $member['account_status'] !== 'active'
            || $member['account_role'] !== 'member') {
            http_response_code(403);
            $accessUnavailable = true;
        } else {
            $memberId = (int) $member['member_id'];

            $membershipStmt = $pdo->prepare(
                "SELECT ms.id, ms.start_date, ms.end_date, ms.status, mp.name AS plan_name
                 FROM memberships ms
                 INNER JOIN membership_plans mp ON mp.id = ms.plan_id
                 WHERE ms.member_id = :member_id
                 ORDER BY CASE
                     WHEN ms.status = 'active' AND :today_active BETWEEN ms.start_date AND ms.end_date THEN 0
                     WHEN ms.status = 'pending' AND ms.start_date > :today_pending THEN 1
                     ELSE 2
                 END, ms.end_date DESC, ms.id DESC
                 LIMIT 1"
            );
            $membershipStmt->execute([
                ':member_id' => $memberId,
                ':today_active' => $todayDate,
                ':today_pending' => $todayDate,
            ]);
            $membership = $membershipStmt->fetch() ?: null;

            $paidTotalStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(p.amount), 0)
                 FROM payments p
                 INNER JOIN memberships ms ON ms.id = p.membership_id
                 WHERE ms.member_id = :member_id AND p.status = 'paid'"
            );
            $paidTotalStmt->execute([':member_id' => $memberId]);
            $totalPaid = (float) $paidTotalStmt->fetchColumn();

            $paymentsStmt = $pdo->prepare(
                'SELECT p.payment_date, p.amount, p.payment_method, p.status
                 FROM payments p
                 INNER JOIN memberships ms ON ms.id = p.membership_id
                 WHERE ms.member_id = :member_id
                 ORDER BY p.payment_date DESC, p.id DESC
                 LIMIT 5'
            );
            $paymentsStmt->execute([':member_id' => $memberId]);
            $payments = $paymentsStmt->fetchAll();

            $visitCountStmt = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE member_id = :member_id');
            $visitCountStmt->execute([':member_id' => $memberId]);
            $totalVisits = (int) $visitCountStmt->fetchColumn();

            $attendanceStmt = $pdo->prepare(
                'SELECT check_in, check_out
                 FROM attendance
                 WHERE member_id = :member_id
                 ORDER BY check_in DESC, id DESC
                 LIMIT 5'
            );
            $attendanceStmt->execute([':member_id' => $memberId]);
            $attendanceRecords = $attendanceStmt->fetchAll();

            $workoutStmt = $pdo->prepare(
                'SELECT wp.title, wp.goal, wp.start_date, wp.end_date, wp.status,
                        u.full_name AS trainer_name
                 FROM workout_plans wp
                 INNER JOIN trainers t ON t.id = wp.trainer_id
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE wp.member_id = :member_id
                 ORDER BY wp.start_date DESC, wp.id DESC'
            );
            $workoutStmt->execute([':member_id' => $memberId]);
            $workoutPlans = $workoutStmt->fetchAll();
        }
    } catch (Throwable $e) {
        if (DEBUG_MODE) {
            error_log('Member dashboard query error: ' . $e->getMessage());
        }
        $dashboardError = 'Your dashboard information is temporarily unavailable. Please try again later.';
    }
}

$membershipStatus = 'none';
$membershipTiming = 'No current membership';
$remainingDays = null;
if ($membership !== null) {
    $membershipStatus = (string) $membership['status'];
    $membershipEndDate = (string) $membership['end_date'];
    if ($membershipStatus === 'active'
        && isValidMembershipDate($membershipEndDate)
        && $membershipEndDate < $todayDate) {
        $membershipStatus = 'expired';
    }
    $membershipStart = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $membership['start_date'], new DateTimeZone(APP_TIMEZONE));
    $membershipEnd = DateTimeImmutable::createFromFormat('!Y-m-d', $membershipEndDate, new DateTimeZone(APP_TIMEZONE));

    if ($membershipStatus === 'active' && $membershipStart !== false && $membershipStart > $today) {
        $membershipStatus = 'upcoming';
    }
    if ($membershipStatus === 'active' && $membershipEnd !== false) {
        $remainingDays = max(0, (int) $today->diff($membershipEnd)->format('%r%a'));
        $membershipTiming = $remainingDays === 0 ? 'Ends today' : $remainingDays . ' days remaining';
    } elseif ($membershipStatus === 'upcoming' && $membershipStart !== false) {
        $daysUntilStart = max(0, (int) $today->diff($membershipStart)->format('%r%a'));
        $membershipTiming = $daysUntilStart === 0 ? 'Starts today' : 'Starts in ' . $daysUntilStart . ' days';
    } elseif ($membershipStatus === 'expired') {
        $membershipTiming = 'Ended ' . date('d M Y', strtotime((string) $membership['end_date']));
    } else {
        $membershipTiming = 'Remaining days are not applicable';
    }
}

$membershipStatusLabels = [
    'active' => 'Active',
    'upcoming' => 'Upcoming',
    'expired' => 'Expired',
    'pending' => 'Pending',
    'cancelled' => 'Cancelled',
    'none' => 'No membership',
];
$membershipStatusClasses = [
    'active' => 'success',
    'upcoming' => 'info',
    'expired' => 'secondary',
    'pending' => 'warning',
    'cancelled' => 'danger',
    'none' => 'secondary',
];
$workoutStatusClasses = [
    'active' => 'success',
    'completed' => 'secondary',
    'cancelled' => 'danger',
];
$paymentMethodsList = paymentMethods();
$paymentStatusesList = paymentStatuses();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Member Dashboard</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
    <style>
        :root {
            --member-forest: #173b31;
            --member-forest-deep: #102a24;
            --member-mint: #e8f3ed;
            --member-lime: #d4e86d;
            --member-coral: #c96b4c;
            --member-ink: #1d302a;
            --member-muted: #718078;
            --member-line: #e1e9e3;
            --member-paper: #fff;
            --member-ground: #f4f7f3;
        }

        body {
            min-height: 100vh;
            background: var(--member-ground);
            color: var(--member-ink);
            font-family: 'DM Sans', sans-serif;
        }

        .member-sidebar {
            position: sticky;
            top: 0;
            min-height: 100vh;
            background: var(--member-forest-deep);
            color: #fff;
        }

        .member-brand-mark {
            display: grid;
            width: 42px;
            height: 42px;
            flex: 0 0 42px;
            place-items: center;
            border-radius: 8px;
            background: var(--member-lime);
            color: var(--member-forest-deep);
            font-size: 0.9rem;
            font-weight: 800;
        }

        .member-nav .nav-link {
            margin-bottom: 0.3rem;
            padding: 0.72rem 0.85rem;
            border-radius: 6px;
            color: rgba(255, 255, 255, 0.72);
            transition: background-color 160ms ease, color 160ms ease, transform 160ms ease;
        }

        .member-nav .nav-link:hover,
        .member-nav .nav-link:focus,
        .member-nav .nav-link.active {
            background: rgba(255, 255, 255, 0.12);
            color: #fff;
            transform: translateX(2px);
        }

        .member-panel,
        .member-stat,
        .member-hero {
            border: 1px solid var(--member-line);
            border-radius: 8px;
            background: var(--member-paper);
            box-shadow: 0 8px 24px rgba(23, 59, 49, 0.045);
        }

        .member-hero {
            overflow: hidden;
            position: relative;
            background: linear-gradient(112deg, #fff 0%, #fff 63%, #edf5e8 100%);
            animation: member-enter 420ms ease both;
        }

        .member-hero::after {
            position: absolute;
            top: -42px;
            right: 5%;
            width: 190px;
            height: 190px;
            border: 1px solid rgba(23, 59, 49, 0.1);
            border-radius: 50%;
            box-shadow: 0 0 0 24px rgba(23, 59, 49, 0.025), 0 0 0 48px rgba(23, 59, 49, 0.02);
            content: '';
            pointer-events: none;
        }

        .member-kicker {
            color: var(--member-muted);
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.09em;
            text-transform: uppercase;
        }

        .member-hero-title {
            color: var(--member-forest);
            font-size: clamp(1.55rem, 2.5vw, 2.1rem);
            font-weight: 800;
        }

        .member-panel {
            animation: member-enter 480ms ease both;
        }

        .member-stat {
            height: 100%;
            padding: 1.1rem;
            transition: transform 180ms ease, box-shadow 180ms ease;
        }

        .member-stat:hover {
            transform: translateY(-3px);
            box-shadow: 0 13px 28px rgba(23, 59, 49, 0.1);
        }

        .member-stat-mark {
            display: grid;
            width: 38px;
            height: 38px;
            place-items: center;
            border-radius: 8px;
            background: var(--member-mint);
            color: var(--member-forest);
            font-size: 0.72rem;
            font-weight: 800;
        }

        .member-stat-mark.warm {
            background: #fff0e9;
            color: var(--member-coral);
        }

        .member-table thead th {
            color: #65766d;
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .member-table tbody tr:hover {
            background: #f7faf6;
        }

        .member-plan-highlight {
            background: linear-gradient(135deg, #edf5e8, #fff 74%);
        }

        .member-status-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            margin-right: 0.35rem;
            border-radius: 50%;
            background: var(--member-lime);
            vertical-align: 1px;
        }

        @keyframes member-enter {
            from { opacity: 0; transform: translateY(7px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 991.98px) {
            .member-sidebar {
                position: static;
                min-height: 0;
            }

            .member-nav {
                display: flex;
                flex-direction: row;
                gap: 0.25rem;
                overflow-x: auto;
                padding-bottom: 0.2rem;
            }

            .member-nav .nav-link {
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
            <aside class="col-lg-2 member-sidebar p-3 p-xl-4">
                <a class="d-flex align-items-center gap-2 mb-4 text-white text-decoration-none" href="<?php echo e(BASE_URL); ?>/member/dashboard.php">
                    <span class="member-brand-mark">MM</span>
                    <span>
                        <span class="d-block fw-bold">MM Fitness Club</span>
                        <span class="small text-white-50">Member space</span>
                    </span>
                </a>

                <nav class="nav flex-column member-nav" aria-label="Member navigation">
                    <a class="nav-link active" href="<?php echo e(BASE_URL); ?>/member/dashboard.php" aria-current="page">Dashboard</a>
                    <a class="nav-link" href="#membership">Membership</a>
                    <a class="nav-link" href="#payments">Payments</a>
                    <a class="nav-link" href="#attendance">Attendance</a>
                    <a class="nav-link" href="#workouts">Workout plans</a>
                    <a class="nav-link" href="<?php echo e(BASE_URL); ?>/member/progress.php">Progress tracking</a>
                </nav>

                <div class="d-none d-lg-block mt-4 pt-3 border-top border-light border-opacity-25">
                    <a class="btn btn-outline-light btn-sm w-100" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                </div>
            </aside>

            <main class="col-lg-10 px-3 px-md-4 px-xl-5 py-4 py-xl-5">
                <header class="member-hero p-3 p-md-4 mb-4">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 position-relative" style="z-index:1">
                        <div>
                            <div class="member-kicker mb-2">Member dashboard</div>
                            <h1 class="member-hero-title mb-1">Your club, at a glance.</h1>
                            <p class="text-secondary mb-0">A clear view of your membership, training and visits.</p>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <div class="text-md-end">
                                <div class="fw-bold"><?php echo e($member['full_name'] ?? $user['full_name'] ?? 'Member'); ?></div>
                                <span class="badge rounded-pill text-bg-success">Member</span>
                            </div>
                            <a class="btn btn-outline-secondary btn-sm d-lg-none" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                        </div>
                    </div>
                    <div class="small text-muted mt-3 position-relative" style="z-index:1"><?php echo e(date('l, F j, Y')); ?></div>
                </header>

                <?php if ($accessUnavailable): ?>
                    <section class="member-panel p-4 p-md-5" role="alert">
                        <div class="member-kicker mb-2">Account access</div>
                        <h2 class="h4">Member access unavailable</h2>
                        <p class="text-muted">Your active member profile could not be verified. Please contact the club administrator if you believe this is an error.</p>
                        <a class="btn btn-outline-danger" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                    </section>
                <?php elseif ($dashboardError !== null): ?>
                    <div class="alert alert-warning" role="alert"><?php echo e($dashboardError); ?></div>
                <?php else: ?>
                    <section class="mb-4">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-end gap-2">
                            <div>
                                <div class="member-kicker">Welcome back</div>
                                <h2 class="h4 mt-1 mb-1">Good to see you, <?php echo e($member['full_name']); ?>.</h2>
                                <p class="text-muted mb-0">Keep your routine moving. Your latest club activity is ready below.</p>
                            </div>
                        </div>
                    </section>

                    <section class="row g-3 g-xl-4 mb-4" aria-label="Member statistics">
                        <div class="col-sm-6 col-xl-3">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start"><div><div class="small text-muted">Total visits</div><div class="fs-3 fw-bold mt-2"><?php echo e($totalVisits); ?></div></div><span class="member-stat-mark">VIS</span></div>
                                <div class="small text-muted mt-2">Recorded club check-ins</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start"><div><div class="small text-muted">Total paid</div><div class="fs-3 fw-bold mt-2">₹<?php echo e(number_format($totalPaid, 2)); ?></div></div><span class="member-stat-mark warm">₹</span></div>
                                <div class="small text-muted mt-2">Payments recorded as paid</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start"><div><div class="small text-muted">Workout plans</div><div class="fs-3 fw-bold mt-2"><?php echo e(count($workoutPlans)); ?></div></div><span class="member-stat-mark">PLAN</span></div>
                                <div class="small text-muted mt-2">Assigned to your profile</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start"><div><div class="small text-muted">Membership</div><div class="fs-5 fw-bold mt-2"><?php echo e($membershipStatusLabels[$membershipStatus] ?? 'Unknown'); ?></div></div><span class="member-stat-mark warm">MEM</span></div>
                                <div class="small text-muted mt-2"><?php echo e($membershipTiming); ?></div>
                            </article>
                        </div>
                    </section>

                    <section class="member-panel p-3 p-md-4 mb-4" aria-labelledby="profile-heading">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
                            <div><div class="member-kicker">Your details</div><h2 class="h5 mb-0 mt-1" id="profile-heading">Member profile</h2></div>
                            <span class="badge rounded-pill text-bg-<?php echo e($membershipStatusClasses[$membershipStatus] ?? 'secondary'); ?>"><span class="member-status-dot"></span><?php echo e($membershipStatusLabels[$membershipStatus] ?? 'Unknown'); ?></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-sm-6 col-xl-3"><div class="small text-muted">Full name</div><div class="fw-semibold mt-1"><?php echo e($member['full_name']); ?></div></div>
                            <div class="col-sm-6 col-xl-3"><div class="small text-muted">Email</div><div class="fw-semibold mt-1 text-break"><?php echo e($member['email']); ?></div></div>
                            <div class="col-sm-6 col-xl-3"><div class="small text-muted">Phone</div><div class="fw-semibold mt-1"><?php echo e(($member['phone'] ?? '') !== '' ? $member['phone'] : 'Not provided'); ?></div></div>
                            <div class="col-sm-6 col-xl-3"><div class="small text-muted">Joined</div><div class="fw-semibold mt-1"><?php echo e(date('d M Y', strtotime((string) $member['join_date']))); ?></div></div>
                        </div>
                    </section>

                    <section id="membership" class="member-panel member-plan-highlight p-3 p-md-4 mb-4" aria-labelledby="membership-heading">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-start gap-2 mb-3">
                            <div><div class="member-kicker">Your plan</div><h2 class="h5 mb-0 mt-1" id="membership-heading">Membership</h2></div>
                            <span class="badge rounded-pill text-bg-<?php echo e($membershipStatusClasses[$membershipStatus] ?? 'secondary'); ?>"><?php echo e($membershipStatusLabels[$membershipStatus] ?? 'Unknown'); ?></span>
                        </div>
                        <?php if ($membership === null): ?>
                            <div class="py-2">
                                <div class="fw-semibold">No membership found</div>
                                <p class="text-muted mb-0 mt-1">Your membership details will appear here once a plan has been assigned.</p>
                            </div>
                        <?php else: ?>
                            <div class="row g-3 align-items-end">
                                <div class="col-12 col-xl-4"><div class="small text-muted">Plan name</div><div class="h4 mb-0 mt-1"><?php echo e($membership['plan_name']); ?></div></div>
                                <div class="col-6 col-xl-2"><div class="small text-muted">Start date</div><div class="fw-semibold mt-1"><?php echo e(date('d M Y', strtotime((string) $membership['start_date']))); ?></div></div>
                                <div class="col-6 col-xl-2"><div class="small text-muted">End date</div><div class="fw-semibold mt-1"><?php echo e(date('d M Y', strtotime((string) $membership['end_date']))); ?></div></div>
                                <div class="col-12 col-xl-4"><div class="small text-muted"><?php echo $membershipStatus === 'upcoming' ? 'Plan timing' : 'Time remaining'; ?></div><div class="fw-semibold mt-1"><?php echo e($membershipTiming); ?></div></div>
                            </div>
                        <?php endif; ?>
                    </section>

                    <div class="row g-3 g-xl-4 mb-4">
                        <div class="col-xl-6" id="payments">
                            <section class="member-panel h-100 p-3 p-md-4" aria-labelledby="payments-heading">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                    <div><div class="member-kicker">Billing history</div><h2 class="h5 mb-0 mt-1" id="payments-heading">Recent payments</h2></div>
                                    <div class="text-end"><div class="small text-muted">Total paid</div><div class="fw-bold">₹<?php echo e(number_format($totalPaid, 2)); ?></div></div>
                                </div>
                                <?php if ($payments === []): ?>
                                    <div class="text-muted py-3">No payment records are available yet.</div>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table member-table table-hover align-middle mb-0">
                                            <thead><tr><th scope="col">Date</th><th scope="col">Amount</th><th scope="col">Method</th><th scope="col">Status</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($payments as $payment): ?>
                                                    <?php $paymentStatus = (string) $payment['status']; ?>
                                                    <tr>
                                                        <td class="text-nowrap"><?php echo e(formatDateTime((string) $payment['payment_date'])); ?></td>
                                                        <td class="text-nowrap fw-semibold">₹<?php echo e(number_format((float) $payment['amount'], 2)); ?></td>
                                                        <td><?php echo e($paymentMethodsList[$payment['payment_method']] ?? ucwords(str_replace('_', ' ', (string) $payment['payment_method']))); ?></td>
                                                        <td><span class="badge rounded-pill text-bg-<?php echo e(paymentStatusBadgeClass($paymentStatus)); ?>"><?php echo e($paymentStatusesList[$paymentStatus] ?? ucfirst($paymentStatus)); ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </section>
                        </div>

                        <div class="col-xl-6" id="attendance">
                            <section class="member-panel h-100 p-3 p-md-4" aria-labelledby="attendance-heading">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                    <div><div class="member-kicker">At the club</div><h2 class="h5 mb-0 mt-1" id="attendance-heading">Recent visits</h2></div>
                                    <div class="text-end"><div class="small text-muted">Total visits</div><div class="fw-bold"><?php echo e($totalVisits); ?></div></div>
                                </div>
                                <?php if ($attendanceRecords === []): ?>
                                    <div class="text-muted py-3">Your attendance history will appear here after your first check-in.</div>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table member-table table-hover align-middle mb-0">
                                            <thead><tr><th scope="col">Check-in</th><th scope="col">Check-out</th><th scope="col">Visit status</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($attendanceRecords as $attendance): ?>
                                                    <?php $visitIsOpen = $attendance['check_out'] === null; ?>
                                                    <tr>
                                                        <td class="text-nowrap"><?php echo e(formatDateTime((string) $attendance['check_in'])); ?></td>
                                                        <td class="text-nowrap"><?php echo $visitIsOpen ? '<span class="text-muted">Not checked out</span>' : e(formatDateTime((string) $attendance['check_out'])); ?></td>
                                                        <td><span class="badge rounded-pill text-bg-<?php echo $visitIsOpen ? 'warning' : 'success'; ?>"><?php echo $visitIsOpen ? 'Ongoing' : 'Completed'; ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </section>
                        </div>
                    </div>

                    <section id="workouts" class="member-panel p-3 p-md-4" aria-labelledby="workouts-heading">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
                            <div><div class="member-kicker">Training</div><h2 class="h5 mb-0 mt-1" id="workouts-heading">Workout plans</h2></div>
                            <span class="badge rounded-pill text-bg-light border"><?php echo e(count($workoutPlans)); ?> assigned</span>
                        </div>
                        <?php if ($workoutPlans === []): ?>
                            <div class="text-muted py-3">No workout plans have been assigned to you yet.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table member-table table-hover align-middle mb-0">
                                    <thead><tr><th scope="col">Plan</th><th scope="col">Goal</th><th scope="col">Trainer</th><th scope="col">Start</th><th scope="col">End</th><th scope="col">Status</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($workoutPlans as $plan): ?>
                                            <?php $planStatus = (string) $plan['status']; ?>
                                            <tr>
                                                <td class="fw-semibold"><?php echo e($plan['title']); ?></td>
                                                <td><?php echo e(($plan['goal'] ?? '') !== '' ? $plan['goal'] : 'Not specified'); ?></td>
                                                <td><?php echo e($plan['trainer_name']); ?></td>
                                                <td class="text-nowrap"><?php echo e(date('d M Y', strtotime((string) $plan['start_date']))); ?></td>
                                                <td class="text-nowrap"><?php echo e(date('d M Y', strtotime((string) $plan['end_date']))); ?></td>
                                                <td><span class="badge rounded-pill text-bg-<?php echo e($workoutStatusClasses[$planStatus] ?? 'secondary'); ?>"><?php echo e(ucfirst($planStatus)); ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <footer class="small text-muted text-center mt-4">MM Fitness Club · Member dashboard</footer>
            </main>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
