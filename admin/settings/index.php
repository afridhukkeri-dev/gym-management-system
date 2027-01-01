<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/helpers.php';

requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();
}

$admin = currentUser();
$adminId = $admin !== null ? (int) $admin['id'] : 0;
$pdo = null;
$settingsTableMissing = false;
$loadError = false;
$settings = [];
$profile = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
];
$errors = [];
$successMessage = getFlash('success');
$errorMessage = getFlash('error');

try {
    $pdo = getDatabaseConnection();
} catch (Throwable $e) {
    $loadError = true;
    if (DEBUG_MODE) {
        error_log('Admin settings database connection failed: ' . $e->getMessage());
    }
}

if ($pdo instanceof PDO) {
    try {
        $settings = loadGymSettings($pdo);
    } catch (Throwable $e) {
        if (settingsTableMissing($e)) {
            $settingsTableMissing = true;
        } else {
            $loadError = true;
        }
        if (DEBUG_MODE) {
            error_log('Admin settings load failed: ' . $e->getMessage());
        }
    }

    try {
        $profileStmt = $pdo->prepare(
            'SELECT id, full_name, email, phone
             FROM users
             WHERE id = :id AND role = :role
             LIMIT 1'
        );
        $profileStmt->execute([
            ':id' => $adminId,
            ':role' => 'admin',
        ]);
        $adminRecord = $profileStmt->fetch();
        if ($adminRecord) {
            $profile = [
                'full_name' => (string) ($adminRecord['full_name'] ?? ''),
                'email' => (string) ($adminRecord['email'] ?? ''),
                'phone' => (string) ($adminRecord['phone'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        $loadError = true;
        if (DEBUG_MODE) {
            error_log('Admin profile load failed: ' . $e->getMessage());
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    if (!$pdo instanceof PDO) {
        $errors[] = 'Settings are temporarily unavailable. Please try again later.';
    } elseif ($action === 'general') {
        $gymName = sanitizeString((string) ($_POST['gym_name'] ?? ''));
        $gymEmail = sanitizeEmail((string) ($_POST['gym_email'] ?? ''));
        $gymPhone = sanitizeString((string) ($_POST['gym_phone'] ?? ''));
        $gymAddress = sanitizeString((string) ($_POST['gym_address'] ?? ''));

        if ($gymName === '' || mb_strlen($gymName) > 150) {
            $errors[] = 'Gym name is required and must be 150 characters or fewer.';
        }
        if ($gymEmail === '' || !isValidEmail($gymEmail) || mb_strlen($gymEmail) > 150) {
            $errors[] = 'Enter a valid gym email address of 150 characters or fewer.';
        }
        if (mb_strlen($gymPhone) > 30) {
            $errors[] = 'Gym phone must be 30 characters or fewer.';
        }
        if (mb_strlen($gymAddress) > 500) {
            $errors[] = 'Gym address must be 500 characters or fewer.';
        }

        if ($errors === []) {
            try {
                saveGymSettings($pdo, [
                    'gym_name' => $gymName,
                    'gym_email' => $gymEmail,
                    'gym_phone' => $gymPhone,
                    'gym_address' => $gymAddress,
                ]);
                setFlash('success', 'General settings saved successfully.');
                redirect(BASE_URL . '/admin/settings/index.php');
            } catch (Throwable $e) {
                if (settingsTableMissing($e)) {
                    $settingsTableMissing = true;
                    $errors[] = 'The gym_settings table is missing. Run the provided migration before saving settings.';
                } else {
                    $errors[] = 'Unable to save general settings right now.';
                }
            }
        }
    } elseif ($action === 'appearance') {
        $themePreference = sanitizeString((string) ($_POST['theme_preference'] ?? ''));

        if (!in_array($themePreference, ['light', 'dark'], true)) {
            $errors[] = 'Select a valid theme preference.';
        }

        if ($errors === []) {
            try {
                saveGymSettings($pdo, [
                    'theme_preference' => $themePreference,
                ]);
                setThemePreference($themePreference);

                if (
                    isset($_SERVER['HTTP_X_REQUESTED_WITH'])
                    && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
                ) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['success' => true, 'theme' => $themePreference]);
                    exit;
                }

                setFlash('success', 'Theme settings saved successfully.');
                redirect(BASE_URL . '/admin/settings/index.php');
            } catch (Throwable $e) {
                if (settingsTableMissing($e)) {
                    $settingsTableMissing = true;
                    $errors[] = 'The gym_settings table is missing. Run the provided migration before saving settings.';
                } else {
                    $errors[] = 'Unable to save theme settings right now.';
                }

                if (
                    isset($_SERVER['HTTP_X_REQUESTED_WITH'])
                    && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
                ) {
                    header('Content-Type: application/json; charset=UTF-8');
                    http_response_code(500);
                    echo json_encode([
                        'success' => false,
                        'error' => $settingsTableMissing
                            ? 'The gym_settings table is missing.'
                            : 'Unable to save theme settings right now.',
                    ]);
                    exit;
                }
            }
        }
    } elseif ($action === 'profile') {
        $fullName = sanitizeString((string) ($_POST['full_name'] ?? ''));
        $email = sanitizeEmail((string) ($_POST['email'] ?? ''));
        $phone = sanitizeString((string) ($_POST['phone'] ?? ''));

        if ($fullName === '' || mb_strlen($fullName) > 150) {
            $errors[] = 'Name is required and must be 150 characters or fewer.';
        }
        if ($email === '' || !isValidEmail($email) || mb_strlen($email) > 150) {
            $errors[] = 'Enter a valid email address of 150 characters or fewer.';
        }
        if (mb_strlen($phone) > 20) {
            $errors[] = 'Phone must be 20 characters or fewer.';
        }

        if ($errors === []) {
            try {
                $uniqueStmt = $pdo->prepare(
                    'SELECT id FROM users WHERE email = :email AND id != :id LIMIT 1'
                );
                $uniqueStmt->execute([
                    ':email' => $email,
                    ':id' => $adminId,
                ]);
                if ($uniqueStmt->fetch()) {
                    $errors[] = 'This email address already belongs to another user.';
                }
            } catch (Throwable $e) {
                $errors[] = 'Unable to validate the profile email right now.';
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                $lockStmt = $pdo->prepare(
                    'SELECT id FROM users WHERE id = :id AND role = :role LIMIT 1 FOR UPDATE'
                );
                $lockStmt->execute([
                    ':id' => $adminId,
                    ':role' => 'admin',
                ]);
                if (!$lockStmt->fetch()) {
                    throw new RuntimeException('Authenticated admin record not found.');
                }

                $updateStmt = $pdo->prepare(
                    'UPDATE users SET full_name = :full_name, email = :email, phone = :phone WHERE id = :id AND role = :role'
                );
                $updateStmt->execute([
                    ':full_name' => $fullName,
                    ':email' => $email,
                    ':phone' => $phone !== '' ? $phone : null,
                    ':id' => $adminId,
                    ':role' => 'admin',
                ]);
                $pdo->commit();

                $_SESSION['user']['full_name'] = $fullName;
                $_SESSION['user']['email'] = $email;
                $profile = [
                    'full_name' => $fullName,
                    'email' => $email,
                    'phone' => $phone,
                ];
                setFlash('success', 'Admin profile updated successfully.');
                redirect(BASE_URL . '/admin/settings/index.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (DEBUG_MODE) {
                    error_log('Admin profile update failed: ' . $e->getMessage());
                }
                $errors[] = 'Unable to update the admin profile right now.';
            }
        }
    } elseif ($action === 'preferences') {
        $openingTime = sanitizeString((string) ($_POST['opening_time'] ?? ''));
        $closingTime = sanitizeString((string) ($_POST['closing_time'] ?? ''));
        $timezone = sanitizeString((string) ($_POST['timezone'] ?? ''));

        if (!validSettingsTime($openingTime)) {
            $errors[] = 'Enter a valid opening time.';
        }
        if (!validSettingsTime($closingTime)) {
            $errors[] = 'Enter a valid closing time.';
        }
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $errors[] = 'Select a valid timezone.';
        }

        if ($errors === []) {
            try {
                saveGymSettings($pdo, [
                    'opening_time' => $openingTime,
                    'closing_time' => $closingTime,
                    'timezone' => $timezone,
                ]);
                setFlash('success', 'Gym preferences saved successfully.');
                redirect(BASE_URL . '/admin/settings/index.php');
            } catch (Throwable $e) {
                if (settingsTableMissing($e)) {
                    $settingsTableMissing = true;
                    $errors[] = 'The gym_settings table is missing. Run the provided migration before saving settings.';
                } else {
                    $errors[] = 'Unable to save gym preferences right now.';
                }
            }
        }
    } elseif ($action === 'password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '') {
            $errors[] = 'Enter your current password.';
        }
        if (strlen($newPassword) < 8 || strlen($newPassword) > 72) {
            $errors[] = 'New password must be between 8 and 72 characters.';
        }
        if ($newPassword !== $confirmPassword) {
            $errors[] = 'New password and confirmation do not match.';
        }

        if ($errors === []) {
            try {
                $passwordStmt = $pdo->prepare(
                    'SELECT password_hash FROM users WHERE id = :id AND role = :role LIMIT 1'
                );
                $passwordStmt->execute([
                    ':id' => $adminId,
                    ':role' => 'admin',
                ]);
                $passwordRecord = $passwordStmt->fetch();
                if (!$passwordRecord || !password_verify($currentPassword, (string) $passwordRecord['password_hash'])) {
                    $errors[] = 'Current password is incorrect.';
                }
            } catch (Throwable $e) {
                $errors[] = 'Unable to verify the current password right now.';
            }
        }

        if ($errors === []) {
            try {
                $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $passwordUpdate = $pdo->prepare(
                    'UPDATE users SET password_hash = :password_hash WHERE id = :id AND role = :role'
                );
                $passwordUpdate->execute([
                    ':password_hash' => $passwordHash,
                    ':id' => $adminId,
                    ':role' => 'admin',
                ]);
                setFlash('success', 'Password changed successfully.');
                redirect(BASE_URL . '/admin/settings/index.php');
            } catch (Throwable $e) {
                if (DEBUG_MODE) {
                    error_log('Admin password update failed: ' . $e->getMessage());
                }
                $errors[] = 'Unable to change the password right now.';
            }
        }
    } else {
        $errors[] = 'Invalid settings action.';
    }
}

$gymName = settingsValue($settings, 'gym_name', APP_NAME);
$gymEmail = settingsValue($settings, 'gym_email');
$gymPhone = settingsValue($settings, 'gym_phone');
$gymAddress = settingsValue($settings, 'gym_address');
$openingTime = settingsValue($settings, 'opening_time', '06:00');
$closingTime = settingsValue($settings, 'closing_time', '22:00');
$timezone = settingsValue($settings, 'timezone', APP_TIMEZONE);
$themePreference = normalizeThemePreference(settingsValue($settings, 'theme_preference', 'light'));
$timezoneIdentifiers = DateTimeZone::listIdentifiers();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e(APP_NAME); ?> | Settings</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo e(BASE_URL); ?>/assets/css/style.css">
    <script src="<?php echo e(BASE_URL); ?>/assets/js/theme.php"></script>
    <script defer src="<?php echo e(BASE_URL); ?>/assets/js/script.js"></script>
</head>
<body>
<div class="container-fluid p-0">
    <div class="row g-0">
        <aside class="col-lg-2 p-3 text-white" style="min-height:100vh;background:#0f172a">
            <div class="d-flex align-items-center gap-2 mb-4"><span class="px-2 py-1 rounded bg-warning text-dark fw-bold">GM</span><span class="fw-bold">Gym Management</span></div>
            <nav class="nav flex-column" aria-label="Admin navigation">
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/dashboard.php">Dashboard</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/members/index.php">Members</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/trainers/index.php">Trainers</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/membership-plans/index.php">Membership Plans</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/memberships/index.php">Memberships</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/payments/index.php">Payments</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/attendance/index.php">Attendance</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/workout-plans/index.php">Workout Plans</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/progress/index.php">Progress</a>
                <a class="nav-link text-white-50" href="<?php echo e(BASE_URL); ?>/admin/reports/index.php">Reports</a>
                <a class="nav-link active bg-white bg-opacity-10 text-white" href="<?php echo e(BASE_URL); ?>/admin/settings/index.php" aria-current="page">Settings</a>
            </nav>
        </aside>
        <main class="col-lg-10 px-3 px-md-4 py-4 workout-reveal">
            <header class="page-topbar">
                <div><span class="page-kicker">Admin Panel</span><h1 class="page-title">Settings</h1></div>
            </header>

            <?php if ($successMessage !== null): ?><div class="alert alert-success" role="status"><?php echo e($successMessage); ?></div><?php endif; ?>
            <?php if ($errorMessage !== null): ?><div class="alert alert-danger" role="alert"><?php echo e($errorMessage); ?></div><?php endif; ?>
            <?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
            <?php if ($loadError): ?><div class="alert alert-danger" role="alert">Settings could not be loaded right now.</div><?php endif; ?>
            <?php if ($settingsTableMissing): ?><div class="alert alert-warning" role="alert">The gym_settings table is not available. Run <code>database/migrations/001_create_gym_settings.sql</code> before saving settings.</div><?php endif; ?>

            <div class="row g-4">
                <section class="col-xl-6">
                    <div class="table-panel p-4 h-100">
                        <h2 class="h5 mb-3">General Settings</h2>
                        <form method="post">
                            <input type="hidden" name="action" value="general">
                            <?php echo csrfField(); ?>
                            <div class="mb-3"><label class="form-label" for="gym_name">Gym name</label><input class="form-control" id="gym_name" name="gym_name" maxlength="150" value="<?php echo e($gymName); ?>" required></div>
                            <div class="mb-3"><label class="form-label" for="gym_email">Gym email</label><input class="form-control" id="gym_email" name="gym_email" type="email" maxlength="150" value="<?php echo e($gymEmail); ?>" required></div>
                            <div class="mb-3"><label class="form-label" for="gym_phone">Gym phone</label><input class="form-control" id="gym_phone" name="gym_phone" maxlength="30" value="<?php echo e($gymPhone); ?>"></div>
                            <div class="mb-3"><label class="form-label" for="gym_address">Gym address</label><textarea class="form-control" id="gym_address" name="gym_address" rows="3" maxlength="500"><?php echo e($gymAddress); ?></textarea></div>
                            <button class="btn btn-primary" type="submit">Save Changes</button>
                        </form>
                    </div>
                </section>

                <section class="col-xl-6">
                    <div class="table-panel p-4 h-100">
                        <h2 class="h5 mb-3">Admin Profile</h2>
                        <form method="post">
                            <input type="hidden" name="action" value="profile">
                            <?php echo csrfField(); ?>
                            <div class="mb-3"><label class="form-label" for="full_name">Name</label><input class="form-control" id="full_name" name="full_name" maxlength="150" value="<?php echo e($profile['full_name']); ?>" required></div>
                            <div class="mb-3"><label class="form-label" for="email">Email</label><input class="form-control" id="email" name="email" type="email" maxlength="150" value="<?php echo e($profile['email']); ?>" required></div>
                            <div class="mb-3"><label class="form-label" for="phone">Phone</label><input class="form-control" id="phone" name="phone" maxlength="20" value="<?php echo e($profile['phone']); ?>"></div>
                            <button class="btn btn-primary" type="submit">Save Changes</button>
                        </form>
                    </div>
                </section>

                <section class="col-xl-6">
                    <div class="table-panel p-4 h-100">
                        <h2 class="h5 mb-3">Gym Preferences</h2>
                        <form method="post">
                            <input type="hidden" name="action" value="preferences">
                            <?php echo csrfField(); ?>
                            <div class="row g-3">
                                <div class="col-sm-6"><label class="form-label" for="opening_time">Opening time</label><input class="form-control" id="opening_time" name="opening_time" type="time" value="<?php echo e($openingTime); ?>" required></div>
                                <div class="col-sm-6"><label class="form-label" for="closing_time">Closing time</label><input class="form-control" id="closing_time" name="closing_time" type="time" value="<?php echo e($closingTime); ?>" required></div>
                                <div class="col-12"><label class="form-label" for="timezone">Timezone</label><select class="form-select" id="timezone" name="timezone" required><?php foreach ($timezoneIdentifiers as $timezoneIdentifier): ?><option value="<?php echo e($timezoneIdentifier); ?>" <?php echo $timezone === $timezoneIdentifier ? 'selected' : ''; ?>><?php echo e($timezoneIdentifier); ?></option><?php endforeach; ?></select></div>
                            </div>
                            <p class="small text-muted mt-3">Changing this saved preference does not automatically change the PHP runtime timezone. The application continues to use <code><?php echo e(APP_TIMEZONE); ?></code>.</p>
                            <button class="btn btn-primary" type="submit">Save Changes</button>
                        </form>
                    </div>
                </section>

                <section class="col-xl-6">
                    <div class="table-panel p-4 h-100">
                        <h2 class="h5 mb-3">Security Settings</h2>
                        <form method="post">
                            <input type="hidden" name="action" value="password">
                            <?php echo csrfField(); ?>
                            <div class="mb-3"><label class="form-label" for="current_password">Current password</label><input class="form-control" id="current_password" name="current_password" type="password" autocomplete="current-password" required></div>
                            <div class="mb-3"><label class="form-label" for="new_password">New password</label><input class="form-control" id="new_password" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
                            <div class="mb-3"><label class="form-label" for="confirm_password">Confirm new password</label><input class="form-control" id="confirm_password" name="confirm_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
                            <button class="btn btn-primary" type="submit">Save Changes</button>
                        </form>
                    </div>
                </section>

                <section class="col-12">
                    <form method="post" action="<?php echo e(BASE_URL); ?>/admin/settings/index.php" data-theme-settings-form>
                        <input type="hidden" name="action" value="appearance">
                        <?php echo csrfField(); ?>
                        <fieldset>
                            <div class="theme-selector" role="radiogroup" aria-label="Theme preference">
                                <div class="theme-option">
                                    <input class="btn-check" type="radio" name="theme_preference" id="theme_light" value="light" data-theme-option autocomplete="off" <?php echo $themePreference === 'light' ? 'checked' : ''; ?>>
                                    <label class="btn btn-outline-secondary" for="theme_light"><span aria-hidden="true">☀</span> Light</label>
                                </div>
                                <div class="theme-option">
                                    <input class="btn-check" type="radio" name="theme_preference" id="theme_dark" value="dark" data-theme-option autocomplete="off" <?php echo $themePreference === 'dark' ? 'checked' : ''; ?>>
                                    <label class="btn btn-outline-secondary" for="theme_dark"><span aria-hidden="true">☾</span> Dark</label>
                                </div>
                            </div>
                        </fieldset>
                        <div class="theme-status small mt-2" role="status" aria-live="polite"></div>
                    </form>
                </section>
            </div>
        </main>
    </div>
</div>
</body>
</html>
