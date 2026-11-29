<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../storage_helpers.php';
require_once __DIR__ . '/../src/AiSqlJobQueue.php';
require_once __DIR__ . '/../src/AttendanceSqlProjection.php';

if ($argc !== 2 || $argv[1] !== '--once') {
    fwrite(STDERR, "Usage: php tools/project_attendance_mysql.php --once\n");
    exit(2);
}

try {
    $result = bbas_project_next_sql_attendance(bbas_ai_db(), app_storage_file('secure_logs/attendance_chain.json'));
    fwrite(STDOUT, $result . PHP_EOL);
    exit($result === 'lease_lost' ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Attendance projection failed. Check the SQL outbox and ledger storage.\n");
    exit(1);
}
