<?php
function paymentMethods(): array
{
    return [
        'cash' => 'Cash',
        'card' => 'Card',
        'bank_transfer' => 'Bank transfer',
        'upi' => 'UPI',
        'wallet' => 'Wallet',
    ];
}

function paymentStatuses(): array
{
    return [
        'paid' => 'Paid',
        'pending' => 'Pending',
        'failed' => 'Failed',
        'refunded' => 'Refunded',
    ];
}

function normalizePaymentAmount(string $value): ?string
{
    $value = trim($value);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) {
        return null;
    }

    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    $whole = ltrim($whole, '0');
    $whole = $whole === '' ? '0' : $whole;
    if (strlen($whole) > 8) {
        return null;
    }

    $fraction = str_pad($fraction, 2, '0');
    if ((int) $whole === 0 && (int) $fraction === 0) {
        return null;
    }

    return $whole . '.' . $fraction;
}

function isValidPaymentDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $date->format('Y-m-d') === $value
        && $value >= '1000-01-01'
        && $value <= '9999-12-31';
}

function normalizePaymentDateTime(string $value): ?string
{
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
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

function paymentReferenceExists(PDO $pdo, string $reference): bool
{
    $stmt = $pdo->prepare('SELECT id FROM payments WHERE transaction_reference = :reference LIMIT 1');
    $stmt->execute([':reference' => $reference]);
    return (bool) $stmt->fetch();
}

function isDuplicatePaymentReference(Throwable $error): bool
{
    return $error instanceof PDOException
        && isset($error->errorInfo[1])
        && (int) $error->errorInfo[1] === 1062;
}

function paymentStatusBadgeClass(string $status): string
{
    return [
        'paid' => 'success',
        'pending' => 'warning',
        'failed' => 'danger',
        'refunded' => 'secondary',
    ][$status] ?? 'secondary';
}