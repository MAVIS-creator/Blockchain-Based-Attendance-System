<?php
declare(strict_types=1);

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

require_once dirname(__DIR__) . '/env_helpers.php';
require_once dirname(__DIR__) . '/src/UnifiedNativeAdminGrant.php';

$browserOrigin = (string)app_env_value('BBAS_NATIVE_LOGIN_BROWSER_ORIGIN', '');
$publicKey = (string)app_env_value('BBAS_NATIVE_LOGIN_PUBLIC_KEY', '');
$subjects = json_decode((string)app_env_value('BBAS_NATIVE_LOGIN_SUBJECTS', ''), true);
if ($browserOrigin === '' || $publicKey === '' || !is_array($subjects) || $subjects === []) {
    http_response_code(404);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

$grant = $_POST['grant'] ?? null;
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $browserOrigin || !is_string($grant)) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/state_helpers.php';
$now = time();
try {
    $identity = bbas_redeem_native_admin_grant(
        $grant,
        $publicKey,
        $subjects,
        app_storage_file('security/native_login_grants'),
        'admin_current_account_role',
        $now
    );
} catch (RuntimeException $e) {
    http_response_code(503);
    exit;
}
if ($identity === null) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/session_bootstrap.php';
if (session_status() !== PHP_SESSION_ACTIVE || !session_regenerate_id(false)) {
    http_response_code(503);
    exit;
}

$username = $identity['username'];
$role = $identity['role'];
if (!admin_register_session($username, ['role' => $role, 'name' => $username, 'absolute_expires_at' => $now + 900])) {
    http_response_code(503);
    exit;
}

$_SESSION = ['admin_logged_in' => true, 'admin_user' => $username, 'admin_name' => $username, 'admin_role' => $role];
if (!session_write_close()) {
    admin_unregister_session();
    http_response_code(503);
    exit;
}

header('Location: /admin/index.php', true, 303);
