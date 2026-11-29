<?php
declare(strict_types=1);

require_once __DIR__ . '/AttendanceLegacyTimestamp.php';

/** Compare daily log snapshots and the legacy chain without exposing attendee details. */
function bbas_compare_legacy_attendance_ledger(array $rows, array $chain): array
{
    $recordKey = static fn(string $day, string $course, string $matric, string $action): string =>
        json_encode([$day, mb_strtolower($course), $matric, strtolower($action)], JSON_THROW_ON_ERROR);
    $expected = [];
    foreach ($rows as $row) {
        $expected[$recordKey($row['day'], $row['course'], $row['matric'], $row['action'])] = $row;
    }
    $counts = ['matched' => 0, 'missing' => 0, 'conflicting' => 0, 'unexpected' => 0, 'invalid_blocks' => 0];
    $seen = [];
    $previousHash = null;
    $lagos = new DateTimeZone('Africa/Lagos');
    foreach ($chain as $block) {
        if (!is_array($block) || !isset($block['hash']) || !is_string($block['hash'])) {
            $counts['invalid_blocks']++;
            continue;
        }
        $actualHash = $block['hash'];
        unset($block['hash']);
        ksort($block);
        $link = $block['prevHash'] ?? null;
        $verified = array_key_exists('prevHash', $block) && $link === $previousHash &&
            hash_equals(hash('sha256', json_encode($block, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . $previousHash), $actualHash);
        $previousHash = $actualHash;
        $timestamp = $block['timestamp'] ?? null;
        try {
            $day = is_string($timestamp) ? bbas_legacy_attendance_timestamp($timestamp, '')
                ?->setTimezone($lagos)->format('Y-m-d') : null;
        } catch (Exception) {
            $day = null;
        }
        if (!$verified || $day === null || !is_string($block['course'] ?? null) ||
            !is_string($block['matric'] ?? null) || !is_string($block['action'] ?? null)) {
            $counts['invalid_blocks']++;
            continue;
        }
        $key = $recordKey($day, $block['course'], $block['matric'], $block['action']);
        if (!isset($expected[$key]) || isset($seen[$key])) {
            $counts['unexpected']++;
            continue;
        }
        $seen[$key] = true;
        $row = $expected[$key];
        $fingerprint = $block['fingerprint'] ?? '';
        $fingerprintHash = is_string($fingerprint) && trim($fingerprint) !== '' ? hash('sha256', trim($fingerprint)) : null;
        if (is_string($fingerprint) && is_string($block['name'] ?? null) && is_string($block['ip'] ?? null) &&
            trim($block['name']) === $row['name'] && trim($block['ip']) === $row['ip'] && $fingerprintHash === $row['fp']) {
            $counts['matched']++;
        } else {
            $counts['conflicting']++;
        }
    }
    $counts['missing'] = count($expected) - count($seen);
    return $counts;
}
