<?php
declare(strict_types=1);
// CLI-only, deliberately never enables SQL primary without migration review.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../storage_helpers.php';
require_once __DIR__ . '/../src/AiSqlJobQueue.php';
require_once __DIR__ . '/../admin/log_helpers.php';
require_once __DIR__ . '/../src/AttendanceLegacyTimestamp.php';
$mode = $argv[1] ?? '';
$hasSource = ($argv[2] ?? '') === '--source' && ($argv[3] ?? '') !== '';
$valid = match ($mode) {
    '--dry-run', '--apply' => $argc === 2 || ($argc === 4 && $hasSource),
    '--reconcile' => $argc === 4 && $hasSource,
    '--compare-ledger' => $argc === 6 && $hasSource && $argv[4] === '--ledger' && $argv[5] !== '',
    default => false,
};
if (!$valid) {
    fwrite(STDERR, "Usage: php tools/import_attendance_mysql.php --dry-run|--apply [--source <log directory>]\n"
        . "       php tools/import_attendance_mysql.php --reconcile --source <snapshot log directory>\n"
        . "       php tools/import_attendance_mysql.php --compare-ledger --source <snapshot log directory> --ledger <snapshot chain file>\n");
    exit(2);
}
$apply = $mode === '--apply';
$dir = $argv[3] ?? app_storage_file('logs');
$files = is_dir($dir) && is_readable($dir) ? glob($dir . '/????-??-??.log') : false;
if (!$files) {
    fwrite(STDERR, "Attendance source has no readable daily log files.\n");
    exit(3);
}
$rows = []; $invalid = []; $duplicate = []; $found = [];
foreach ($files as $file) {
    $date = basename($file, '.log');
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
        $invalid[] = basename($file);
        continue;
    }
    $lines = is_file($file) && !is_link($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;
    if ($lines === false) {
        $invalid[] = basename($file);
        continue;
    }
    foreach ($lines as $lineNumber => $line) {
        if (trim($line) === '') continue;
        $entry = admin_parse_attendance_line($line);
        $matric = (string)($entry['matric'] ?? '');
        $action = strtolower((string)($entry['action'] ?? ''));
        $course = (string)($entry['course'] ?? '');
        $name = (string)($entry['name'] ?? '');
        $ip = (string)($entry['ip'] ?? '');
        if (!mb_check_encoding($line, 'UTF-8') || !preg_match('/^\d{6,20}$/D', $matric) ||
            !in_array($action, ['checkin','checkout'], true) ||
            $name === '' || $course === '' || mb_strlen($course) > 191 ||
            mb_strlen($name) > 255 || strlen($ip) > 45) {
            $invalid[] = basename($file) . ':' . ($lineNumber + 1);
            continue;
        }
        try {
            $createdAt = bbas_legacy_attendance_timestamp((string)($entry['timestamp'] ?? ''), $date)
                ?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        } catch (Exception) {
            $invalid[] = basename($file) . ':' . ($lineNumber + 1);
            continue;
        }
        $key = $date . '|' . mb_strtolower($course) . '|' . $matric . '|' . $action;
        if (isset($found[$key])) {
            $duplicate[] = basename($file) . ':' . ($lineNumber + 1);
            continue;
        }
        $found[$key] = true;
        $fingerprint = (string)($entry['fingerprint'] ?? '');
        $rows[] = [
            'day'=>$date,'course'=>$course,
            'matric'=>$matric,'action'=>$action,'name'=>$name,
            'fp'=>$fingerprint !== '' ? hash('sha256',$fingerprint) : null,
            'ip'=>$ip,'created_at'=>$createdAt,
        ];
    }
}
$summary=['valid_rows'=>count($rows),'invalid_rows'=>count($invalid),
 'duplicate_rows'=>count($duplicate),'source_files'=>count($files),'mode'=>substr($mode, 2)];
if (!$rows || $invalid || $duplicate) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    fwrite(STDERR, "Review empty, invalid or duplicate legacy records; import aborted.\n");
    foreach ([...$invalid, ...$duplicate] as $location) {
        fwrite(STDERR, "  " . $location . PHP_EOL);
    }
    exit(3);
}
if ($mode === '--reconcile') {
    require_once __DIR__ . '/../src/AttendanceImportReconciliation.php';
    try {
        $counts = bbas_reconcile_legacy_attendance(bbas_ai_db(), $rows);
        echo json_encode($summary + $counts, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    } catch (Throwable) {
        fwrite(STDERR, "Reconciliation failed; verify SQL credentials and schema.\n");
        exit(4);
    }
    exit($counts['missing'] || $counts['conflicting'] || $counts['unexpected_legacy'] || $counts['colliding_source'] ? 5 : 0);
}
if ($mode === '--compare-ledger') {
    require_once __DIR__ . '/../src/AttendanceLegacyLedgerComparison.php';
    try {
        $path = $argv[5];
        $raw = is_file($path) && !is_link($path) ? @file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException('Unreadable ledger snapshot');
        }
        $chain = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($chain) || !array_is_list($chain) || ltrim($raw)[0] !== '[') {
            throw new RuntimeException('Invalid ledger snapshot');
        }
        $counts = bbas_compare_legacy_attendance_ledger($rows, $chain);
        echo json_encode($summary + $counts, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    } catch (Throwable) {
        fwrite(STDERR, "Ledger comparison requires a readable JSON chain snapshot.\n");
        exit(4);
    }
    exit($counts['missing'] || $counts['conflicting'] || $counts['unexpected'] || $counts['invalid_blocks'] ? 5 : 0);
}
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
if (!$apply) exit(0);
$db = bbas_ai_db();
$db->beginTransaction();
try {
    $insert = $db->prepare("INSERT INTO bbas_attendance_events
      (event_day,course,matric,action,name,fingerprint_hash,client_ip,source,created_at)
      VALUES (:day,:course,:matric,:action,:name,:fp,:ip,'legacy_import',COALESCE(:created_at, UTC_TIMESTAMP(6)))");
    foreach ($rows as $row) $insert->execute($row);
    $db->commit();
    echo "Imported " . count($rows) . " rows. Compare exports and chain before any cutover.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "SQL import rolled back; check credentials/schema/duplicate records.\n");
    exit(4);
}
