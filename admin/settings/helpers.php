<?php

function settingsTableMissing(Throwable $exception): bool
{
    return $exception instanceof PDOException
        && in_array((string) $exception->getCode(), ['42S02', '1146'], true);
}

function loadGymSettings(PDO $pdo): array
{
    $settings = [];
    $stmt = $pdo->query('SELECT setting_key, setting_value FROM gym_settings');
    foreach ($stmt->fetchAll() as $setting) {
        $settings[(string) $setting['setting_key']] = $setting['setting_value'];
    }

    return $settings;
}

function saveGymSettings(PDO $pdo, array $settings): void
{
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'INSERT INTO gym_settings (setting_key, setting_value)
             VALUES (:setting_key, :setting_value)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );

        foreach ($settings as $key => $value) {
            $stmt->execute([
                ':setting_key' => $key,
                ':setting_value' => $value,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function settingsValue(array $settings, string $key, string $default = ''): string
{
    $value = $settings[$key] ?? $default;
    return $value === null ? $default : (string) $value;
}

function validSettingsTime(string $value): bool
{
    return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value) === 1;
}
