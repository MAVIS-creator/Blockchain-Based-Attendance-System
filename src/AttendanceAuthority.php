<?php
declare(strict_types=1);

/**
 * Authoritative attendance commit.
 *
 * SQL is the source of truth when BBAS_SQL_DSN is configured. The legacy daily
 * log and chain remain as a compatibility projection; they are never allowed to
 * accept a record that SQL rejected.
 */
require_once __DIR__ . '/AiSqlJobQueue.php';
require_once __DIR__ . '/AttendanceSqlStore.php';

function bbas_attendance_sql_configured(): bool
{
    return trim((string)app_env_value('BBAS_SQL_DSN', '')) !== '';
}

/**
 * Stable idempotency key. A client retry reuses the same key and is replayed
 * instead of creating a second event.
 *
 * @param array{day:string,course:string,matric:string,action:string,fingerprint_hash:string,device:string,token:string} $input
 */
function bbas_attendance_request_key(array $input): string
{
    $token = (string)($input['token'] ?? '');
    if (preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $token) === 1) {
        return $token;
    }
    $material = implode("\0", [
        (string)$input['day'],
        (string)$input['course'],
        (string)$input['matric'],
        (string)$input['action'],
        (string)$input['fingerprint_hash'],
        (string)$input['device'],
        $token,
    ]);
    return 'rk_' . substr(hash('sha256', $material), 0, 60);
}

/**
 * @param array{day:string,course:string,matric:string,action:string,name:string,fingerprint_hash:string,ip:string,device:string,token:string} $input
 * @return array{id:string,replayed:bool}
 */
function bbas_attendance_authority_write(array $input): array
{
    $event = [
        'day' => (string)$input['day'],
        'course' => (string)$input['course'],
        'matric' => (string)$input['matric'],
        'action' => (string)$input['action'],
        'name' => (string)$input['name'],
        'fingerprint_hash' => (string)$input['fingerprint_hash'] !== '' ? (string)$input['fingerprint_hash'] : null,
        'ip' => (string)$input['ip'] !== '' ? (string)$input['ip'] : null,
        'device' => (string)$input['device'],
        'token' => (string)$input['token'],
    ];
    return bbas_record_sql_attendance(bbas_ai_db(), $event, bbas_attendance_request_key($input));
}
