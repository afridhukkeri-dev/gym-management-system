<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

requireRole('member');

function formatProgressRecordedAt(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return 'Not available';
    }

    $value = trim($value);
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone(APP_TIMEZONE));
    $dateErrors = DateTimeImmutable::getLastErrors();

    if ($dateTime === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $dateTime->format('Y-m-d H:i:s') !== $value
        || $dateTime->format('Y-m-d') < '1000-01-01'
        || $dateTime->format('Y-m-d') > '9999-12-31') {
        return 'Not available';
    }

    return $dateTime->format('d M Y, h:i A');
}

function formatProgressWeight(string|int|float $weight): string
{
    return number_format((float) $weight, 2) . ' kg';
}

function progressMeasurementPairs(?string $json): array
{
    if ($json === null || trim($json) === '') {
        return [];
    }

    try {
        $measurements = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return [];
    }

    if (!is_array($measurements)) {
        return [];
    }

    $pairs = [];
    foreach ($measurements as $key => $value) {
        $label = is_string($key) && trim($key) !== '' ? trim($key) : 'Measurement ' . ((int) $key + 1);

        if (is_array($value)) {
            $displayValue = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $displayValue = $displayValue === false ? 'Unavailable' : $displayValue;
        } elseif (is_bool($value)) {
            $displayValue = $value ? 'Yes' : 'No';
        } elseif ($value === null) {
            $displayValue = '—';
        } elseif (is_scalar($value)) {
            $displayValue = (string) $value;
        } else {
            $displayValue = 'Unavailable';
        }

        $pairs[] = ['label' => $label, 'value' => $displayValue];
    }

    return $pairs;
}

$user = currentUser();
$userId = (int) ($user['id'] ?? 0);
$member = null;
$progressRecords = [];
$summary = ['record_count' => 0, 'latest_weight' => null, 'latest_body_fat' => null];
$dashboardError = null;
$accessUnavailable = false;
$perPage = 10;
$pageInput = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $pageInput === false ? 1 : $pageInput;
$totalPages = 1;

if ($userId <= 0) {
    http_response_code(403);
    $accessUnavailable = true;
} else {
    try {
        $pdo = getDatabaseConnection();

        $memberStmt = $pdo->prepare(
            'SELECT m.id AS member_id, m.status AS member_status,
                    u.status AS account_status, u.role AS account_role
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

            $summaryStmt = $pdo->prepare(
                'SELECT COUNT(*) AS record_count,
                        (SELECT weight FROM progress
                         WHERE member_id = :weight_member_id AND weight IS NOT NULL
                         ORDER BY recorded_at DESC, id DESC LIMIT 1) AS latest_weight,
                        (SELECT body_fat_percentage FROM progress
                         WHERE member_id = :body_fat_member_id AND body_fat_percentage IS NOT NULL
                         ORDER BY recorded_at DESC, id DESC LIMIT 1) AS latest_body_fat
                 FROM progress
                 WHERE member_id = :count_member_id'
            );
            $summaryStmt->execute([
                ':weight_member_id' => $memberId,
                ':body_fat_member_id' => $memberId,
                ':count_member_id' => $memberId,
            ]);
            $summary = $summaryStmt->fetch() ?: $summary;

            $totalRecords = (int) $summary['record_count'];
            $totalPages = max(1, (int) ceil($totalRecords / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;

            $progressStmt = $pdo->prepare(
                'SELECT p.id, p.weight, p.body_fat_percentage, p.measurements, p.notes, p.recorded_at,
                        wp.title AS workout_plan_title
                 FROM progress p
                 LEFT JOIN workout_plans wp
                   ON wp.id = p.workout_plan_id AND wp.member_id = p.member_id
                 WHERE p.member_id = :member_id
                 ORDER BY p.recorded_at DESC, p.id DESC
                 LIMIT :limit OFFSET :offset'
            );
            $progressStmt->bindValue(':member_id', $memberId, PDO::PARAM_INT);
            $progressStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
            $progressStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $progressStmt->execute();
            $progressRecords = $progressStmt->fetchAll();
        }
    } catch (Throwable $e) {
        if (DEBUG_MODE) {
            error_log('Member progress query error: ' . $e->getMessage());
        }
        $dashboardError = 'Progress information is temporarily unavailable. Please try again later.';
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Progress Tracking</title>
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
            background: linear-gradient(112deg, #fff 0%, #fff 63%, #edf5e8 100%);
            animation: member-enter 420ms ease both;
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

        .member-panel,
        .member-stat {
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

        .measurement-pair {
            display: flex;
            justify-content: space-between;
            gap: 1rem;
            padding: 0.2rem 0;
        }

        .measurement-pair + .measurement-pair {
            border-top: 1px solid #edf1ed;
        }

        .measurement-label {
            color: var(--member-muted);
            overflow-wrap: anywhere;
        }

        .measurement-value {
            text-align: right;
            overflow-wrap: anywhere;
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
                    <a class="nav-link" href="<?php echo e(BASE_URL); ?>/member/dashboard.php">Dashboard</a>
                    <a class="nav-link active" href="<?php echo e(BASE_URL); ?>/member/progress.php" aria-current="page">Progress Tracking</a>
                </nav>
                <div class="d-none d-lg-block mt-4 pt-3 border-top border-light border-opacity-25">
                    <a class="btn btn-outline-light btn-sm w-100" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                </div>
            </aside>

            <main class="col-lg-10 px-3 px-md-4 px-xl-5 py-4 py-xl-5">
                <header class="member-hero p-3 p-md-4 mb-4">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                        <div>
                            <div class="member-kicker mb-2">Training insights</div>
                            <h1 class="member-hero-title mb-1">Progress Tracking</h1>
                            <p class="text-secondary mb-0">Your recorded measurements and progress over time.</p>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <div class="text-md-end">
                                <div class="fw-bold"><?php echo e($member['full_name'] ?? $user['full_name'] ?? 'Member'); ?></div>
                                <span class="badge rounded-pill text-bg-success">Member</span>
                            </div>
                            <a class="btn btn-outline-secondary btn-sm d-lg-none" href="<?php echo e(BASE_URL); ?>/logout.php">Logout</a>
                        </div>
                    </div>
                    <div class="small text-muted mt-3"><?php echo e(date('l, F j, Y')); ?></div>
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
                    <section class="row g-3 g-xl-4 mb-4" aria-label="Progress summary">
                        <div class="col-sm-6 col-xl-4">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Progress records</div><div class="fs-3 fw-bold mt-2"><?php echo e((int) $summary['record_count']); ?></div></div>
                                    <span class="member-stat-mark">LOG</span>
                                </div>
                                <div class="small text-muted mt-2">Measurements recorded for your profile</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-4">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Latest weight</div><div class="fs-3 fw-bold mt-2"><?php echo $summary['latest_weight'] !== null ? e(formatProgressWeight($summary['latest_weight'])) : '—'; ?></div></div>
                                    <span class="member-stat-mark warm">WT</span>
                                </div>
                                <div class="small text-muted mt-2">Most recent recorded weight</div>
                            </article>
                        </div>
                        <div class="col-sm-6 col-xl-4">
                            <article class="member-stat">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div><div class="small text-muted">Latest body-fat</div><div class="fs-3 fw-bold mt-2"><?php echo $summary['latest_body_fat'] !== null ? e(number_format((float) $summary['latest_body_fat'], 2)) . '%' : '—'; ?></div></div>
                                    <span class="member-stat-mark">BF</span>
                                </div>
                                <div class="small text-muted mt-2">Most recent body-fat percentage</div>
                            </article>
                        </div>
                    </section>

                    <section class="member-panel p-3 p-md-4" aria-labelledby="history-heading">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3">
                            <div>
                                <div class="member-kicker">Your measurements</div>
                                <h2 class="h5 mb-0 mt-1" id="history-heading">Progress history</h2>
                            </div>
                            <span class="badge rounded-pill text-bg-light border"><?php echo e((int) $summary['record_count']); ?> record<?php echo (int) $summary['record_count'] === 1 ? '' : 's'; ?></span>
                        </div>

                        <?php if ($progressRecords === []): ?>
                            <div class="py-4 text-center">
                                <div class="member-stat-mark mx-auto mb-3">LOG</div>
                                <h3 class="h6">No progress records yet</h3>
                                <p class="text-muted mb-0">Your measurements will appear here when they are recorded by the club.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table member-table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Recorded</th>
                                            <th scope="col">Weight</th>
                                            <th scope="col">Body fat</th>
                                            <th scope="col">Measurements</th>
                                            <th scope="col">Workout plan</th>
                                            <th scope="col">Notes</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($progressRecords as $record): ?>
                                            <?php $measurementPairs = progressMeasurementPairs($record['measurements'] !== null ? (string) $record['measurements'] : null); ?>
                                            <tr>
                                                <td class="text-nowrap"><?php echo e(formatProgressRecordedAt($record['recorded_at'] !== null ? (string) $record['recorded_at'] : null)); ?></td>
                                                <td class="text-nowrap"><?php echo $record['weight'] !== null ? e(formatProgressWeight($record['weight'])) : '<span class="text-muted">Not recorded</span>'; ?></td>
                                                <td class="text-nowrap"><?php echo $record['body_fat_percentage'] !== null ? e(number_format((float) $record['body_fat_percentage'], 2)) . '%' : '<span class="text-muted">Not recorded</span>'; ?></td>
                                                <td>
                                                    <?php if ($measurementPairs === []): ?>
                                                        <span class="text-muted">Not recorded</span>
                                                    <?php else: ?>
                                                        <dl class="mb-0 small">
                                                            <?php foreach ($measurementPairs as $pair): ?>
                                                                <div class="measurement-pair"><dt class="measurement-label fw-normal"><?php echo e($pair['label']); ?></dt><dd class="measurement-value mb-0 fw-semibold"><?php echo e($pair['value']); ?></dd></div>
                                                            <?php endforeach; ?>
                                                        </dl>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?php echo e($record['workout_plan_title'] ?? 'Not linked'); ?></td>
                                                <td class="text-break"><?php echo $record['notes'] !== null && trim((string) $record['notes']) !== '' ? nl2br(e($record['notes'])) : '<span class="text-muted">No notes</span>'; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php if ($totalPages > 1): ?>
                                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mt-3 pt-3 border-top">
                                    <span class="small text-muted">Page <?php echo e($page); ?> of <?php echo e($totalPages); ?></span>
                                    <nav aria-label="Progress history pages">
                                        <ul class="pagination pagination-sm mb-0">
                                            <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e(http_build_query(['page' => max(1, $page - 1)])); ?>" aria-label="Previous page">Previous</a></li>
                                            <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>"><a class="page-link" href="?<?php echo e(http_build_query(['page' => min($totalPages, $page + 1)])); ?>" aria-label="Next page">Next</a></li>
                                        </ul>
                                    </nav>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <footer class="small text-muted text-center mt-4">MM Fitness Club · Progress tracking</footer>
            </main>
        </div>
    </div>
</body>
</html>
