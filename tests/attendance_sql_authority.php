<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/AttendanceSqlStore.php';
require_once __DIR__ . '/../src/AttendanceSqlOutbox.php';
require_once __DIR__ . '/../src/AttendanceSqlProjection.php';
require_once __DIR__ . '/../src/AttendanceImportReconciliation.php';
require_once __DIR__ . '/../src/AttendanceLegacyLedgerComparison.php';
require_once __DIR__ . '/../src/AiSqlJobQueue.php';

function demand(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

function reject(callable $operation, string $expected): void
{
    try {
        $operation();
    } catch (DomainException $error) {
        demand($error->getMessage() === $expected, $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected ' . $expected);
}

$endpoint = bbas_ai_db();
$migration = file_get_contents(__DIR__ . '/../db/attendance-authority.mysql.sql');
foreach (explode(';', $migration) as $statement) {
    if (trim($statement) !== '') $endpoint->exec($statement);
}
$tables = ['bbas_attendance_events'=>2, 'bbas_attendance_outbox'=>2,
    'bbas_attendance_receipts'=>2, 'bbas_attendance_device_claims'=>4];
$before = [];
foreach ($tables as $table => $added) {
    $before[$table] = (int)$endpoint->query("SELECT COUNT(*) FROM $table")->fetchColumn();
}
$event = ['day'=>'2030-04-17','course'=>'SQL CI ' . bin2hex(random_bytes(4)),'matric'=>(string)random_int(10000000, 99999999),'action'=>'checkin',
    'name'=>'Synthetic Student','fingerprint_hash'=>str_repeat('a', 64),'ip'=>'192.0.2.1',
    'device'=>'test-device','token'=>'test-token'];
$checkout = array_replace($event, ['action'=>'checkout']);
$record = static fn(array $entry, string $key): array => bbas_record_sql_attendance($endpoint, $entry, $key);
reject(fn() => $record($checkout, 'sql-checkout-synthetic'), 'NO_CHECKIN');
$checkin = $record($event, 'sql-checkin-synthetic');
demand(!$checkin['replayed'], 'New check-in incorrectly reported as replay');
demand($record(array_replace($event, ['ip'=>'192.0.2.2']), 'sql-checkin-synthetic') ===
    ['id'=>$checkin['id'], 'replayed'=>true], 'Retry did not return the same receipt');
reject(fn() => $record(array_replace($event, ['name'=>'Different Student']), 'sql-checkin-synthetic'), 'IDEMPOTENCY_KEY_CONFLICT');
reject(fn() => $record($event, 'sql-duplicate-event-key'), 'DUPLICATE_ATTENDANCE');
reject(fn() => $record(array_replace($event, ['matric'=>'654321']), 'sql-duplicate-device-key'), 'DUPLICATE_DEVICE');
reject(fn() => $record(array_replace($event, ['matric'=>'654321','device'=>'other-device']), 'sql-duplicate-token-key'), 'DUPLICATE_DEVICE');
demand($record($checkout, 'sql-checkout-synthetic')['id'] !== $checkin['id'], 'Checkout did not persist');
foreach ($tables as $table => $added) {
    demand((int)$endpoint->query("SELECT COUNT(*) FROM $table")->fetchColumn() === $before[$table] + $added,
        "$table count is inconsistent");
}
echo "Transactional event, receipt, device uniqueness, checkout and outbox checks passed.\n";

$initial = bbas_attendance_outbox_claim($endpoint);
$second = bbas_attendance_outbox_claim($endpoint);
demand($initial['event_id'] === $checkin['id'] && $initial['attempts'] === 1, 'Check-in lease missing');
demand($second !== null && $second['event_id'] !== $initial['event_id'], 'An active lease was claimed twice');
demand(bbas_attendance_outbox_claim($endpoint) === null, 'Unexpected extra outbox job');
demand(!bbas_attendance_outbox_finish($endpoint, $initial['event_id'], str_repeat('0', 32), true), 'Wrong token acknowledged job');
demand(bbas_attendance_outbox_finish($endpoint, $initial['event_id'], $initial['token'], false), 'Retry acknowledgement failed');
demand(bbas_attendance_outbox_claim($endpoint) === null, 'Backoff was bypassed');
$expire = $endpoint->prepare('UPDATE bbas_attendance_outbox SET lease_until=TIMESTAMPADD(SECOND,-1,UTC_TIMESTAMP(6)) WHERE event_id=?');
$expire->execute([$second['event_id']]);
demand(!bbas_attendance_outbox_finish($endpoint, $second['event_id'], $second['token'], true), 'Expired token acknowledged job');
$reclaimed = bbas_attendance_outbox_claim($endpoint);
demand($reclaimed['event_id'] === $second['event_id'] && $reclaimed['token'] !== $second['token'] && $reclaimed['attempts'] === 2,
    'Expired job failed to acquire a distinct lease');
demand(!bbas_attendance_outbox_finish($endpoint, $second['event_id'], $second['token'], true), 'Superseded token acknowledged job');
demand(bbas_attendance_outbox_finish($endpoint, $reclaimed['event_id'], $reclaimed['token'], true), 'Valid current acknowledgement failed');
$endpoint->prepare("UPDATE bbas_attendance_outbox SET available_at=UTC_TIMESTAMP(6), attempts=? WHERE event_id=?")
    ->execute([BBAS_ATTENDANCE_OUTBOX_MAX_ATTEMPTS - 1, $initial['event_id']]);
$final = bbas_attendance_outbox_claim($endpoint);
demand($final['event_id'] === $initial['event_id'] && $final['attempts'] === BBAS_ATTENDANCE_OUTBOX_MAX_ATTEMPTS, 'Final retry missing');
$expire->execute([$initial['event_id']]);
demand(bbas_attendance_outbox_claim($endpoint) === null, 'Exhausted event was reclaimed');
$died = $endpoint->prepare("SELECT status FROM bbas_attendance_outbox WHERE event_id=?");
$died->execute([$initial['event_id']]);
demand($died->fetchColumn() === 'dead', 'Exhausted job was not dead-lettered');
echo "Outbox leases, stale-token rejection, retry, recovery and dead-letter checks passed.\n";

$ledger = tempnam(sys_get_temp_dir(), 'bbas-projection-');
demand($ledger !== false, 'Could not allocate projection fixture');
try {
    file_put_contents($ledger, '[]');
    $legacy = attendance_chain_append_atomic($ledger, ['timestamp' => '2026-01-01 00:00:00'])['block'];
    $retryJob = $endpoint->prepare("UPDATE bbas_attendance_outbox SET status='pending', attempts=0,
        available_at=UTC_TIMESTAMP(6) WHERE event_id=?");
    $retryJob->execute([$initial['event_id']]);
    $lease = bbas_attendance_outbox_claim($endpoint);
    demand($lease['event_id'] === $initial['event_id'], 'Could not prepare a projection retry');
    bbas_project_sql_attendance($endpoint, $ledger, $lease['event_id']);
    // Simulate process death after the atomic chain update and before SQL acknowledgement.
    $projected = file_get_contents($ledger);
    $expire->execute([$lease['event_id']]);
    demand(bbas_project_next_sql_attendance($endpoint, $ledger) === 'projected', 'Reclaimed projection did not complete');
    demand(file_get_contents($ledger) === $projected, 'Retry rewrote the committed chain');
    $chain = json_decode($projected, true, flags: JSON_THROW_ON_ERROR);
    demand(count($chain) === 2 && $chain[0] === $legacy && $chain[1]['prevHash'] === $legacy['hash']
        && $chain[1]['sqlEventId'] === $lease['event_id'], 'Projection lost the legacy prefix, link or event identity');
    demand(bbas_project_next_sql_attendance($endpoint, $ledger) === 'idle', 'Acknowledged projection remained claimable');
} finally {
    unlink($ledger);
    if (is_file($ledger . '.lock')) {
        unlink($ledger . '.lock');
    }
}
echo "Idempotent SQL ledger projection and recovery after an interrupted acknowledgement passed.\n";

$historical = ['day' => '2020-01-01', 'course' => 'Café', 'matric' => '123456', 'action' => 'checkin',
    'name' => 'Historical fixture', 'fp' => null, 'ip' => ''];
$seedHistorical = $endpoint->prepare("INSERT INTO bbas_attendance_events
    (event_day,course,matric,action,name,fingerprint_hash,client_ip,source)
    VALUES (?,?,?,?,?,?,?,'legacy_import')");
$seedHistorical->execute(array_values($historical));
$baselineCounts = ['matched' => 1, 'missing' => 0, 'conflicting' => 0, 'unexpected_legacy' => 0, 'colliding_source' => 0];
demand(bbas_reconcile_legacy_attendance($endpoint, [$historical]) === $baselineCounts, 'Exact import did not reconcile');
$colliding = array_replace($historical, ['course' => 'Cafe']);
$conflicting = array_replace($historical, ['name' => 'Changed fixture']);
$missing = array_replace($historical, ['matric' => '234567']);
$extra = array_replace($historical, ['matric' => '345678']);
$seedHistorical->execute(array_values($extra));
demand(bbas_reconcile_legacy_attendance($endpoint, [$conflicting, $colliding, $missing]) === [
    'matched' => 0, 'missing' => 1, 'conflicting' => 1, 'unexpected_legacy' => 1, 'colliding_source' => 1,
], 'Reconciliation missed a content mismatch, missing row, extra row or SQL collation collision');
echo "Read-only legacy import reconciliation, including collation conflicts, passed.\n";

$snapshot = tempnam(sys_get_temp_dir(), 'bbas-legacy-');
demand($snapshot !== false && unlink($snapshot) && mkdir($snapshot), 'Could not allocate legacy snapshot fixture');
$logPath = $snapshot . '/2020-01-02.log';
$chainPath = $snapshot . '/chain.json';
try {
    file_put_contents($logPath, "Ledger Fixture | 123456 | checkin | fingerprint | 127.0.0.1 | 2020-01-02 00:30:00 | Client | Ledger\n");
    attendance_chain_append_atomic($chainPath, [
        'timestamp' => '2020-01-02T00:30:00+01:00', 'name' => 'Ledger Fixture', 'matric' => '123456',
        'action' => 'checkin', 'course' => 'Ledger', 'ip' => '127.0.0.1', 'fingerprint' => 'fingerprint',
    ]);
    $runImporter = static function (array $args): array {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../tools/import_attendance_mysql.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output];
    };
    $compareArgs = ['--compare-ledger', '--source', $snapshot, '--ledger', $chainPath];
    [$status, $output] = $runImporter($compareArgs);
    demand($status === 0 && json_decode($output, true, flags: JSON_THROW_ON_ERROR)['matched'] === 1,
        'Matching ledger snapshot did not reconcile');
    $chain = json_decode(file_get_contents($chainPath), true, flags: JSON_THROW_ON_ERROR);
    $chain[0]['name'] = 'Tampered';
    file_put_contents($chainPath, json_encode($chain, JSON_THROW_ON_ERROR));
    [$status, $output] = $runImporter($compareArgs);
    demand($status === 5 && json_decode($output, true, flags: JSON_THROW_ON_ERROR)['invalid_blocks'] === 1,
        'Tampered chain was accepted');
    [$status] = $runImporter(['--apply', '--source', $snapshot]);
    demand($status === 0, 'Fixture import failed');
    $time = $endpoint->query("SELECT created_at FROM bbas_attendance_events WHERE course='Ledger'")->fetchColumn();
    demand($time === '2020-01-01 23:30:00.000000', 'Import did not preserve the Lagos timestamp as UTC');
} finally {
    unlink($logPath);
    unlink($chainPath);
    unlink($chainPath . '.lock');
    rmdir($snapshot);
}
echo "Legacy log and ledger comparison, hash corruption detection, and UTC timestamp preservation passed.\n";
