import base64
import http.cookiejar
import json
import os
import socket
import subprocess
import shutil
from contextlib import contextmanager
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

root = Path(__file__).resolve().parents[1]
origin = 'https://admin.smart-attendance-samex.me'

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

def encode(data):
    return base64.urlsafe_b64encode(data).decode().rstrip('=')

@contextmanager
def fixture_directory():
    path = root / ('bbas-native-http-' + os.urandom(8).hex())
    path.mkdir()
    try:
        yield str(path)
    finally:
        shutil.rmtree(path)

with fixture_directory() as directory:
    env = os.environ | {'STORAGE_PATH': directory, 'APP_ENV': 'testing', 'ADMIN_ACCOUNTS_BACKEND': 'json',
                        'BBAS_NATIVE_LOGIN_BROWSER_ORIGIN': origin, 'BBAS_NATIVE_LOGIN_SUBJECTS': '{"42":"SyntheticAdmin"}'}
    def php(code):
        return subprocess.check_output(['php', '-r', code], cwd=root, env=env, text=True).strip()
    env['PRIVATE_FIXTURE'] = php('$k=openssl_pkey_new(["private_key_bits"=>2048]);openssl_pkey_export($k,$s);echo $s;')
    env['BBAS_NATIVE_LOGIN_PUBLIC_KEY'] = php('echo openssl_pkey_get_details(openssl_pkey_get_private(getenv("PRIVATE_FIXTURE")))["key"];')
    def grant():
        issued = int(time.time())
        claims = {'iss': 'attendancebot-admin', 'aud': 'bbas-admin', 'sub': '42', 'scope': 'native-admin:login',
                  'jti': os.urandom(16).hex(), 'iat': issued, 'exp': issued + 25}
        env['GRANT_FIXTURE_DATA'] = encode(b'{"alg":"RS256","typ":"bbas-admin+jwt"}') + '.' + encode(json.dumps(claims).encode())
        signature = php('openssl_sign(getenv("GRANT_FIXTURE_DATA"),$s,getenv("PRIVATE_FIXTURE"),OPENSSL_ALGO_SHA256);echo rtrim(strtr(base64_encode($s),"+/","-_"),"=");')
        return env.pop('GRANT_FIXTURE_DATA') + '.' + signature
    accounts = Path(php('require "admin/state_helpers.php"; app_storage_init(); echo admin_accounts_file();'))
    accounts.write_text(json.dumps({'SyntheticAdmin': {'name': 'Fixture', 'role': 'superadmin'}}))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    server_env = {name: value for name, value in env.items() if name != 'PRIVATE_FIXTURE'}
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}'], cwd=root, env=server_env,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    jar = http.cookiejar.CookieJar()
    client = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(jar))
    def call(path, token=None, refer=origin):
        data = None if token is None else urllib.parse.urlencode({'grant': token}).encode()
        req = urllib.request.Request(f'http://127.0.0.1:{port}/admin/{path}', data=data, headers={'Origin': refer})
        try:
            result = client.open(req, timeout=6)
        except urllib.error.HTTPError as error:
            result = error
        with result:
            return result.status, result.headers, result.read()
    try:
        for attempt in range(30):
            try:
                assert call('unified_native_login.php')[0] == 405
                break
            except urllib.error.URLError:
                time.sleep(.1)
        else:
            raise RuntimeError('PHP server did not start')
        assert call('index.php?page=dashboard')[0] == 302
        token = grant()
        assert call('unified_native_login.php', token, 'https://other.example.test')[0] == 403
        status, headers, _ = call('unified_native_login.php', token)
        assert status == 303 and headers['Location'] == '/admin/index.php', (status, headers)
        assert 'no-store' in headers['Cache-Control']
        status, _, body = call('index.php?page=status')
        assert status == 200 and b'System Status Control' in body, (status, body[:100])
        assert call('unified_native_login.php', token)[0] == 403
        tracker = Path(php('require "admin/state_helpers.php"; echo admin_sessions_file();'))
        tracked = json.loads(tracker.read_text())
        linked = next(row for row in tracked.values() if row.get('absolute_expires_at'))
        linked['absolute_expires_at'] = int(time.time()) - 1
        tracker.write_text(json.dumps(tracked))
        assert call('index.php?page=status')[0] == 302
        print('Native login HTTP: anonymous, origin, signed launch, native status, replay and expiry passed')
    finally:
        server.terminate()
        server.wait(timeout=10)
