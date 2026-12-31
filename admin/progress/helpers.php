<?php

function normalizeProgressDateTime(string $value): ?string
{
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(APP_TIMEZONE));
    $errors = DateTimeImmutable::getLastErrors();

    if ($dateTime === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $dateTime->format('Y-m-d\TH:i') !== $value
        || $dateTime->format('Y-m-d') < '1000-01-01'
        || $dateTime->format('Y-m-d') > '9999-12-31') {
        return null;
    }

    return $dateTime->format('Y-m-d H:i:s');
}

function normalizeProgressDecimal(string $value, bool $allowZero): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) {
        return null;
    }

    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    $whole = ltrim($whole, '0');
    $whole = $whole === '' ? '0' : $whole;
    $fraction = str_pad($fraction, 2, '0');

    if (strlen($whole) > 3 || ((int) $whole === 999 && (int) $fraction > 99)) {
        return null;
    }

    $number = (float) ($whole . '.' . $fraction);
    if ((!$allowZero && $number <= 0) || ($allowZero && $number < 0)) {
        return null;
    }

    return $whole . '.' . $fraction;
}

function normalizeProgressMeasurements(array $values): array
{
    $measurements = [];
    foreach (['chest', 'waist', 'arm', 'thigh', 'hips'] as $key) {
        $raw = $values[$key] ?? '';
        $raw = is_string($raw) ? trim($raw) : '';
        if ($raw === '') {
            continue;
        }

        $normalized = normalizeProgressDecimal($raw, true);
        if ($normalized === null) {
            throw new InvalidArgumentException('Measurements must be valid numbers with no more than two decimal places.');
        }
        $measurements[$key] = (float) $normalized;
    }

    return $measurements;
}

function encodeProgressMeasurements(array $measurements): ?string
{
    if ($measurements === []) {
        return null;
    }

    try {
        return json_encode($measurements, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (JsonException $e) {
        throw new InvalidArgumentException('Measurements could not be encoded.');
    }
}

function parseProgressMeasurementsJson(string $json): array
{
    $json = trim($json);
    if ($json === '') {
        return [];
    }

    try {
        $container = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new InvalidArgumentException('Measurements JSON is malformed.');
    }

    if (!$container instanceof stdClass || !is_array($decoded)) {
        throw new InvalidArgumentException('Measurements JSON must be a JSON object.');
    }

    return $decoded;
}

function decodeProgressMeasurements(?string $json): array
{
    if ($json === null || trim($json) === '') {
        return [];
    }

    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return [];
    }

    return is_array($decoded) ? $decoded : [];
}

function progressMeasurementPairs(?string $json): array
{
    $measurements = decodeProgressMeasurements($json);
    $pairs = [];

    foreach ($measurements as $key => $value) {
        $label = is_string($key) && trim($key) !== '' ? trim($key) : 'Measurement';
        if (is_array($value)) {
            $display = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $display = $display === false ? 'Unavailable' : $display;
        } elseif (is_bool($value)) {
            $display = $value ? 'Yes' : 'No';
        } elseif ($value === null) {
            $display = '—';
        } elseif (is_scalar($value)) {
            $display = (string) $value;
        } else {
            $display = 'Unavailable';
        }

        $pairs[] = ['label' => ucfirst(str_replace('_', ' ', $label)), 'value' => $display];
    }

    return $pairs;
}

function formatProgressRecordedAt(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return 'Not available';
    }

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim($value), new DateTimeZone(APP_TIMEZONE));
    $errors = DateTimeImmutable::getLastErrors();
    if ($dateTime === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $dateTime->format('Y-m-d H:i:s') !== trim($value)) {
        return 'Not available';
    }

    return $dateTime->format('d M Y, h:i A');
}

function progressDateTimeForInput(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim($value), new DateTimeZone(APP_TIMEZONE));
    $errors = DateTimeImmutable::getLastErrors();
    if ($dateTime === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $dateTime->format('Y-m-d H:i:s') !== trim($value)) {
        return '';
    }

    return $dateTime->format('Y-m-d\TH:i');
}

function progressFormDataFromRecord(array $record, array $measurements): array
{
    return [
        'member_id' => (string) $record['member_id'],
        'workout_plan_id' => $record['workout_plan_id'] !== null ? (string) $record['workout_plan_id'] : '',
        'weight' => $record['weight'] !== null ? (string) $record['weight'] : '',
        'body_fat_percentage' => $record['body_fat_percentage'] !== null ? (string) $record['body_fat_percentage'] : '',
        'chest' => array_key_exists('chest', $measurements) ? (string) $measurements['chest'] : '',
        'waist' => array_key_exists('waist', $measurements) ? (string) $measurements['waist'] : '',
        'arm' => array_key_exists('arm', $measurements) ? (string) $measurements['arm'] : '',
        'thigh' => array_key_exists('thigh', $measurements) ? (string) $measurements['thigh'] : '',
        'hips' => array_key_exists('hips', $measurements) ? (string) $measurements['hips'] : '',
        'measurements_json' => $record['measurements'] !== null ? (string) $record['measurements'] : '',
        'notes' => $record['notes'] !== null ? (string) $record['notes'] : '',
        'recorded_at' => progressDateTimeForInput($record['recorded_at'] !== null ? (string) $record['recorded_at'] : null),
    ];
}
