<?php
function isValidMembershipDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $date->format('Y-m-d') === $value
        && $value >= '1000-01-01'
        && $value <= '9999-12-31';
}

function calculateMembershipEndDate(string $startDate, int $durationDays): ?string
{
    if (!isValidMembershipDate($startDate) || $durationDays < 1) {
        return null;
    }

    try {
        $start = new DateTimeImmutable($startDate);
        $endDate = $start->modify('+' . ($durationDays - 1) . ' days')->format('Y-m-d');
        return isValidMembershipDate($endDate) ? $endDate : null;
    } catch (Throwable $e) {
        return null;
    }
}

function effectiveMembershipStatus(string $status, string $endDate): string
{
    if ($status === 'active' && isValidMembershipDate($endDate) && $endDate < date('Y-m-d')) {
        return 'expired';
    }

    return $status;
}