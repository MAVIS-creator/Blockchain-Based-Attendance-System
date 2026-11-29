<?php
declare(strict_types=1);

require_once __DIR__ . '/UnifiedAdminDashboardAuth.php';

/** Resolve an independently configured native account and consume a one-use login grant. */
function bbas_redeem_native_admin_grant(
    string $grant,
    string $publicKey,
    array $subjects,
    string $replayDirectory,
    callable $getAccountRole,
    int $now
): ?array {
    $claims = bbas_unified_admin_claims(
        'Bearer ' . $grant,
        $publicKey,
        implode(',', array_keys($subjects)),
        $now,
        'native-admin:login'
    );
    $requestId = $claims['jti'] ?? null;
    if (!is_string($requestId) || !preg_match('/\A[a-f0-9]{32}\z/', $requestId)) {
        return null;
    }

    $username = $subjects[$claims['sub']] ?? null;
    if (!is_string($username) || $username === '' || ($role = $getAccountRole($username)) === null) {
        return null;
    }

    if (!is_dir($replayDirectory) && !@mkdir($replayDirectory, 0700, true) && !is_dir($replayDirectory)) {
        throw new RuntimeException('Native admin grant replay storage unavailable');
    }

    $marker = $replayDirectory . DIRECTORY_SEPARATOR . $requestId;
    $handle = @fopen($marker, 'x');
    if ($handle === false) {
        if (is_file($marker)) {
            return null;
        }
        throw new RuntimeException('Native admin grant replay storage unavailable');
    }
    fclose($handle);

    return ['username' => $username, 'role' => $role];
}
