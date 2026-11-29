<?php
declare(strict_types=1);

require_once __DIR__ . '/AttendanceChainStore.php';
require_once __DIR__ . '/AttendanceSqlOutbox.php';

/** Write a deterministic ledger block. The event ID is scoped to this database and ledger. */
function bbas_project_sql_attendance(PDO $db, string $path, string $eventId): void
{
    $query = $db->prepare("SELECT event_day, course, matric, action, name, fingerprint_hash, client_ip,
        DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') AS event_time
        FROM bbas_attendance_events WHERE id=?");
    $query->execute([$eventId]);
    $event = $query->fetch(PDO::FETCH_ASSOC);
    if ($event === false) {
        throw new RuntimeException('attendance_projection_missing_event');
    }
    attendance_chain_append_atomic($path, [
        'timestamp' => $event['event_time'],
        'eventDay' => $event['event_day'],
        'name' => $event['name'],
        'matric' => $event['matric'],
        'action' => $event['action'],
        'fingerprintHash' => $event['fingerprint_hash'],
        'ip' => $event['client_ip'],
        'course' => $event['course'],
    ], $eventId);
}

/** Return idle, projected, or lease_lost. Failed projection is rescheduled and reported to the caller. */
function bbas_project_next_sql_attendance(PDO $db, string $path): string
{
    $lease = bbas_attendance_outbox_claim($db);
    if ($lease === null) {
        return 'idle';
    }
    try {
        bbas_project_sql_attendance($db, $path, $lease['event_id']);
    } catch (Throwable $exception) {
        bbas_attendance_outbox_finish($db, $lease['event_id'], $lease['token'], false);
        throw $exception;
    }
    return bbas_attendance_outbox_finish($db, $lease['event_id'], $lease['token'], true)
        ? 'projected' : 'lease_lost';
}
