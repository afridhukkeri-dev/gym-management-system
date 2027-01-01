<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

initializeSession();

try {
    syncThemePreference(getDatabaseConnection());
} catch (Throwable $e) {
    if (DEBUG_MODE) {
        error_log('Theme preference load failed: ' . $e->getMessage());
    }
}

$currentUser = currentUser();
$loggedIn = isLoggedIn();
$homeActionUrl = BASE_URL . '/login.php';
$homeActionLabel = 'Login';

if ($loggedIn && $currentUser && isset($currentUser['role'])) {
    $role = $currentUser['role'];
    $dashboardMap = [
        'admin' => BASE_URL . '/admin/dashboard.php',
        'trainer' => BASE_URL . '/trainer/dashboard.php',
        'member' => BASE_URL . '/member/test.php',
    ];
    $homeActionUrl = $dashboardMap[$role] ?? BASE_URL . '/login.php';
    $homeActionLabel = 'Dashboard';
}

$navCtaLabel = $loggedIn ? $homeActionLabel : 'Login';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Gym Management System</title>
    <meta name="description" content="Manage gym members, trainers, membership plans, workout plans, and payment records.">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body class="home-page-body">
    <div class="home-shell">
        <header class="home-hero" id="home">
            <div class="container home-container">
                <nav class="navbar navbar-expand-lg home-navbar" aria-label="Main navigation">
                    <div class="home-navbar-inner">
                        <a class="home-brand" href="<?php echo e(BASE_URL); ?>/index.php" aria-label="Home page">
                            <span class="home-brand-mark">G</span>
                            <span class="home-brand-copy">
                                <span class="home-brand-name"><?php echo e(APP_NAME); ?></span>
                            </span>
                        </a>

                        <button class="navbar-toggler home-nav-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
                            <span class="navbar-toggler-icon"></span>
                        </button>

                        <div class="collapse navbar-collapse home-nav-collapse" id="mainNav">
                            <ul class="navbar-nav home-nav-menu ms-auto align-items-lg-center">
                                <li class="nav-item"><a class="home-nav-link" href="#home">Home</a></li>
                                <li class="nav-item"><a class="home-nav-link" href="#about">About Us</a></li>
                                <li class="nav-item"><a class="home-nav-link" href="#services">Services</a></li>
                                <li class="nav-item home-nav-cta-item">
                                    <a class="home-cta-button" href="<?php echo e($homeActionUrl); ?>"><?php echo e($navCtaLabel); ?></a>
                                </li>
                            </ul>
                        </div>
                    </div>
                </nav>

                <div class="row home-hero-row align-items-center">
                    <div class="col-lg-6">
                        <div class="home-hero-copy">
                            <span class="home-kicker">Gym management system</span>
                            <h1>Manage Your<br>Gym With Confidence</h1>
                            <p>
                                Manage member and trainer records, membership plans, workout plans, and payment tracking in one system.
                            </p>

                            <div class="home-cta-row">
                                <a class="home-btn home-btn-primary" href="<?php echo e($homeActionUrl); ?>"><?php echo e($homeActionLabel); ?> <span aria-hidden="true">→</span></a>
                                <a class="home-btn home-btn-secondary" href="#services">
                                    Explore Services <span aria-hidden="true">→</span>
                                </a>
                            </div>

                            <div class="home-proof" aria-label="Gym management features">
                                <div class="home-proof-text">
                                    <strong>Management tools</strong>
                                    <span>Member records, trainer management, membership plans, workout plans, and payment tracking.</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div class="home-visual-wrap">
                            <div class="home-image-frame">
                                <img src="https://images.unsplash.com/photo-1517836357463-d25dfeac3438?auto=format&fit=crop&w=1200&q=80" alt="Athlete training with weights in a modern gym">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="home-tags" id="services" aria-label="Gym management features">
                    <span class="home-tag">Member Management</span>
                    <span class="home-tag">Trainer Management</span>
                    <span class="home-tag">Membership Plans</span>
                    <span class="home-tag">Workout Plans</span>
                    <span class="home-tag">Payment Tracking</span>
                </div>

                <div class="home-stats" aria-label="Gym management features">
                    <div class="home-stat-item">
                        <strong>Member Management</strong>
                        <span>Organize member records</span>
                    </div>
                    <div class="home-stat-item">
                        <strong>Trainer Management</strong>
                        <span>Maintain trainer records</span>
                    </div>
                    <div class="home-stat-item">
                        <strong>Membership Plans</strong>
                        <span>Manage plan options</span>
                    </div>
                    <div class="home-stat-item">
                        <strong>Workout Plans</strong>
                        <span>Organize workout plans</span>
                    </div>
                </div>
            </div>
        </header>

        <main>
            <section class="home-about-section" id="about">
                <div class="container home-container">
                    <div class="row home-about-row align-items-end">
                        <div class="col-lg-6">
                            <span class="home-section-kicker">About Us</span>
                            <h2 class="home-section-title">TOOLS FOR <span>GYM MANAGEMENT</span></h2>
                        </div>
                        <div class="col-lg-6">
                            <p class="home-about-copy">
                                Manage member and trainer records, organize membership and workout plans, and track payments through the system.
                            </p>
                        </div>
                    </div>

                    <div class="home-about-stats" aria-label="Gym management capabilities">
                        <div class="home-stat-item">
                            <strong>Membership Plans</strong>
                            <span>Manage membership offerings</span>
                        </div>
                        <div class="home-stat-item">
                            <strong>Workout Plans</strong>
                            <span>Manage member workout plans</span>
                        </div>
                        <div class="home-stat-item">
                            <strong>Payment Tracking</strong>
                            <span>Track payment records</span>
                        </div>
                        <div class="home-stat-item">
                            <strong>Member &amp; Trainer Records</strong>
                            <span>Manage people in one system</span>
                        </div>
                    </div>

                    <div class="home-video-card">
                        <img src="https://images.unsplash.com/photo-1534438327276-14e5300c3a48?auto=format&fit=crop&w=1400&q=80" alt="Premium gym interior with workout equipment and training area">
                    </div>
                </div>
            </section>
        </main>

        <footer class="home-footer">
            <div class="container home-container home-footer-inner">
                <div class="home-footer-brand"><?php echo e(APP_NAME); ?></div>
                <div class="home-footer-copy">&copy; <span id="current-year"></span> Gym Management System</div>
            </div>
        </footer>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
