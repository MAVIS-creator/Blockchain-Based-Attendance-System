<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/UnifiedNativeAdminGrant.php';

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$publicKey = openssl_pkey_get_details($key)['key'];
$directory = sys_get_temp_dir() . '/bbas-grant-test-' . bin2hex(random_bytes(10));
$now = time();
$issue = static function (array $changes = []) use ($key, $now): string {
    $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $claims = array_replace([
        'iss' => 'attendancebot-admin', 'aud' => 'bbas-admin', 'sub' => '42',
        'scope' => 'native-admin:login', 'jti' => bin2hex(random_bytes(16)), 'iat' => $now, 'exp' => $now + 25,
    ], $changes);
    $input = $encode('{"alg":"RS256","typ":"bbas-admin+jwt"}') . '.' . $encode(json_encode($claims, JSON_THROW_ON_ERROR));
    openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);
    return $input . '.' . $encode($signature);
};
$redeem = static fn(string $grant): ?array => bbas_redeem_native_admin_grant(
    $grant, $publicKey, [42 => 'Fixture', 44 => 'Inactive'], $directory,
    static fn(string $username): ?string => $username === 'Fixture' ? 'lecturer' : null,
    $now
);
$check = static function (bool $passed, string $message): void {
    if (!$passed) {
        throw new RuntimeException($message);
    }
};

try {
    $check($redeem($issue(['sub' => '43'])) === null, 'Unmapped account was accepted');
    $check($redeem($issue(['sub' => '44'])) === null, 'Inactive account was accepted');
    $check($redeem($issue(['scope' => 'dashboard:read'])) === null, 'Dashboard grant was accepted');
    $check($redeem($issue(['iat' => $now - 10, 'exp' => $now])) === null, 'Expired grant was accepted');
    $check($redeem($issue(['jti' => '../other'])) === null, 'Malformed grant identifier was accepted');
    $grant = $issue(['role' => 'superadmin']);
    $check($redeem($grant) === ['username' => 'Fixture', 'role' => 'lecturer'], 'Native role was not used');
    $check($redeem($grant) === null, 'Grant replay succeeded');
    echo "Native admin grant smoke checks passed\n";
} finally {
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($directory)) {
        rmdir($directory);
    }
}
