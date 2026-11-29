<?php
declare(strict_types=1);

/** Compare a known legacy snapshot with one consistent, read-only SQL view. */
function bbas_reconcile_legacy_attendance(PDO $db, array $rows): array
{
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $counts = ['matched' => 0, 'missing' => 0, 'conflicting' => 0, 'unexpected_legacy' => 0, 'colliding_source' => 0];
        $find = $db->prepare("SELECT id, course, name, fingerprint_hash, client_ip, source,
            DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s.%f') AS created_at
            FROM bbas_attendance_events WHERE event_day=? AND course=? AND matric=? AND action=?");
        // SQL compares the course under the table's case/accent-insensitive collation.
        $courseKey = $db->prepare('SELECT HEX(WEIGHT_STRING(RTRIM(CONVERT(? USING utf8mb4)) COLLATE utf8mb4_unicode_ci))');
        $seen = [];
        $seenLegacy = [];
        foreach ($rows as $row) {
            $courseKey->execute([$row['course']]);
            $key = implode(':', [$row['day'], $courseKey->fetchColumn(), $row['matric'], $row['action']]);
            if (isset($seen[$key])) {
                $counts['colliding_source']++;
                continue;
            }
            $seen[$key] = true;
            $find->execute([$row['day'], $row['course'], $row['matric'], $row['action']]);
            $target = $find->fetch(PDO::FETCH_ASSOC);
            if ($target === false) {
                $counts['missing']++;
                continue;
            }
            $imported = $target['source'] === 'legacy_import';
            if ($imported) {
                $seenLegacy[$target['id']] = true;
            }
            if ($imported && $target['course'] === $row['course'] && $target['name'] === $row['name'] &&
                $target['fingerprint_hash'] === $row['fp'] && $target['client_ip'] === $row['ip'] &&
                (!isset($row['created_at']) || $target['created_at'] === $row['created_at'])) {
                $counts['matched']++;
            } else {
                $counts['conflicting']++;
            }
        }
        $legacyTotal = (int)$db->query("SELECT COUNT(*) FROM bbas_attendance_events WHERE source='legacy_import'")->fetchColumn();
        $counts['unexpected_legacy'] = $legacyTotal - count($seenLegacy);
        return $counts;
    } finally {
        $db->exec('ROLLBACK');
    }
}
