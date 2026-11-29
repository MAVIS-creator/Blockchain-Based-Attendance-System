<?php
declare(strict_types=1);

/** Parse an optional legacy timestamp. Offset-free values use the legacy Lagos clock. */
function bbas_legacy_attendance_timestamp(string $value, string $day): ?DateTimeImmutable
{
    if ($value === '') {
        return null;
    }
    if (preg_match('/\A\d{2}:\d{2}:\d{2}\z/', $value)) {
        $value = $day . ' ' . $value;
    }
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?\z/', $value)) {
        throw new InvalidArgumentException('Invalid legacy attendance timestamp');
    }
    $timestamp = new DateTimeImmutable($value, new DateTimeZone('Africa/Lagos'));
    if (DateTimeImmutable::getLastErrors() !== false) {
        throw new InvalidArgumentException('Invalid legacy attendance timestamp');
    }
    return $timestamp;
}
