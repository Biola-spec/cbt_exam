<?php
const EXAM_SCHEDULE_TIMEZONE = 'Africa/Lagos';

function examScheduleTimezone(): DateTimeZone {
    return new DateTimeZone(EXAM_SCHEDULE_TIMEZONE);
}

function examScheduleNow(): DateTimeImmutable {
    return new DateTimeImmutable('now', examScheduleTimezone());
}

function parseExamScheduleFields($date, $time, bool $required = false): ?string {
    $date = trim((string)$date);
    $time = trim((string)$time);
    if ($date === '' && $time === '' && !$required) return null;
    if ($date === '' || $time === '') throw new InvalidArgumentException('Enter both a date and a time for each schedule boundary.');
    $value = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, examScheduleTimezone());
    $errors = DateTimeImmutable::getLastErrors();
    if (!$value || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $value->format('Y-m-d H:i') !== $date . ' ' . $time) {
        throw new InvalidArgumentException('Enter valid start and end dates and times.');
    }
    return $value->format('Y-m-d H:i:s');
}

function examScheduleDateTime(?string $value): ?DateTimeImmutable {
    if (!$value) return null;
    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, examScheduleTimezone());
    return $dateTime ?: null;
}

function examScheduleState(?string $start, ?string $end, ?DateTimeImmutable $now = null): string {
    // Legacy subjects without a schedule retain their existing availability.
    if (!$start && !$end) return 'open';
    $now = $now ?: examScheduleNow();
    $startAt = examScheduleDateTime($start);
    $endAt = examScheduleDateTime($end);
    if (!$startAt || !$endAt) return 'closed';
    if ($now < $startAt) return 'upcoming';
    if ($now >= $endAt) return 'closed';
    return 'open';
}

function formatExamSchedule(?string $value): string {
    $dateTime = examScheduleDateTime($value);
    return $dateTime ? $dateTime->format('M j, Y g:i A') : '';
}
