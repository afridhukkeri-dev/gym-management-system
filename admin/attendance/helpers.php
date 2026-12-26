<?php
function isValidAttendanceDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(APP_TIMEZONE));
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $date->format('Y-m-d') === $value
        && $value >= '1000-01-01'
        && $value <= '9999-12-31';
}

function normalizeAttendanceDateTime(string $value): ?string
{
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(APP_TIMEZONE));
    $dateErrors = DateTimeImmutable::getLastErrors();

    if ($dateTime === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $dateTime->format('Y-m-d\TH:i') !== $value
        || $dateTime->format('Y-m-d') < '1000-01-01'
        || $dateTime->format('Y-m-d') > '9999-12-31') {
        return null;
    }

    return $dateTime->format('Y-m-d H:i:s');
}

function attendanceVisitStatus(?string $checkOut): string
{
    return $checkOut === null ? 'Open' : 'Completed';
}