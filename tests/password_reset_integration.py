"""Disposable CI only. Never point this test at the live planner database."""
import hashlib
import http.cookiejar
import json
import os
import re
import shutil
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DB = 'planner_reset_ci'
BASE = 'http://127.0.0.1:18765/api/auth.php'
EMAIL = 'reset-user@example.test'
OTHER = 'other-user@example.test'
OLD = 'old-password-123'
NEW = 'new-password-456'


def sql(statement):
    env = dict(os.environ, MYSQL_PWD='ci-only-password')
    return subprocess.check_output(['mariadb', '-h', '127.0.0.1', '-P', '3306', '-u', 'planner_ci',
                                    '-N', '-B', DB, '-e', statement], env=env, text=True).strip()


class Client:
    def __init__(self):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf = None

    def call(self, action=None, expect=200, csrf=True, **fields):
        headers = {}
        payload = None
        if action is not None:
            headers = {'Content-Type': 'application/json', 'X-CSRF-Token': self.csrf if csrf else 'wrong'}
            payload = json.dumps(dict(action=action, **fields)).encode()
        req = urllib.request.Request(BASE, data=payload, headers=headers)
        try:
            response = self.opener.open(req, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status = response.status
            data = json.load(response)
        assert status == expect, f'{action}: expected {expect}, got {status}: {data.get("error", "")} '
        if 'csrfToken' in data:
            self.csrf = data['csrfToken']
        return data


def fresh():
    client = Client()
    assert client.call()['authenticated'] is False
    return client


def main():
    # CI service contains a minimal users fixture; never use a production config.
    sql('CREATE TABLE users (user_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(50) NOT NULL UNIQUE, email VARCHAR(100) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;')
    migration = (ROOT / 'database/password_reset.sql').read_text()
    sql(migration)
    sql(migration)  # repeatable
    with tempfile.TemporaryDirectory(prefix='planner-reset-ci-') as tmp:
        temp = Path(tmp)
        app = temp / 'app'
        (app / 'api').mkdir(parents=True)
        for name in ('auth.php', 'bootstrap.php', 'password-reset.php'):
            shutil.copyfile(ROOT / 'api' / name, app / 'api' / name)
        private = temp / 'db.php'
        private.write_text("<?php function getDatabaseConnection(): PDO { return new PDO('mysql:host=127.0.0.1;port=3306;dbname=planner_reset_ci;charset=utf8mb4','planner_ci','ci-only-password'); }\n")
        (app / 'api/config.php').write_text(f"<?php return ['private_db_file' => '{private}'];\n")
        config = temp / 'reset-config.php'
        config.write_text("<?php return ['enabled'=>false];\n")
        capture = temp / 'captured-mail.txt'
        sender = temp / 'capture-mail.sh'
        sender.write_text('#!/bin/sh\ncat >> "$MYPLANNER_TEST_MAIL"\nprintf "\\n---END MAIL---\\n" >> "$MYPLANNER_TEST_MAIL"\n')
        sender.chmod(0o700)
        # Test current_user_id() as used by other authenticated API endpoints.
        (app / 'api/protected-test.php').write_text("<?php require __DIR__.'/bootstrap.php'; json_response(200, ['id'=>current_user_id()]);\n")
        env = dict(os.environ, MYPLANNER_RESET_CONFIG=str(config), MYPLANNER_TEST_MAIL=str(capture))
        with (temp / 'server.log').open('w') as log:
            proc = subprocess.Popen(['php', '-d', f'sendmail_path={sender}', '-S', '127.0.0.1:18765', '-t', str(app)], env=env, stdout=log, stderr=log)
            try:
                for _ in range(60):
                    try:
                        fresh()
                        break
                    except (OSError, urllib.error.URLError):
                        time.sleep(.1)
                else:
                    raise RuntimeError('PHP test server did not start')
                first = fresh()
                user = first.call('register', expect=201, email=EMAIL, name='reset-user', password=OLD)['user']
                other = fresh()
                other.call('register', expect=201, email=OTHER, name='other-user', password=OLD)
                assert first.call()['authenticated']
                first.call('logout')
                assert not first.call()['authenticated']
                first.call('login', email='reset-user', password=OLD)
                second = fresh()
                second.call('login', email=EMAIL, password=OLD)
                recovery = fresh()
                recovery.call('forgot_password', expect=503, email=EMAIL)
                config.write_text("<?php return ['enabled'=>true,'base_url'=>'https://planner.example.test/staging','from_email'=>'sender@example.test'];\n")
                recovery.call('forgot_password', expect=403, csrf=False, email=EMAIL)
                recovery.call('forgot_password', expect=422, email='not-an-email')
                unknown = recovery.call('forgot_password', email='missing@example.test')
                assert not capture.exists()
                known = recovery.call('forgot_password', email=EMAIL)
                assert known['message'] == unknown['message'] and set(known) == set(unknown)
                text = capture.read_text()
                token = re.search(r'https://planner\.example\.test/staging/reset-password\.html#token=([a-f0-9]{64})', text).group(1)
                assert token not in json.dumps(known)
                assert sql(f'SELECT token_hash FROM password_reset_tokens WHERE user_id={user["user_id"]}') == hashlib.sha256(token.encode()).hexdigest()
                recovery.call('forgot_password', email=EMAIL)
                assert capture.read_text() == text, 'per-account cooldown failed'
                recovery.call('reset_password', expect=403, csrf=False, token=token, password=NEW, confirmPassword=NEW)
                recovery.call('reset_password', expect=400, token='b'*64, password=NEW, confirmPassword=NEW)
                recovery.call('reset_password', expect=422, token=token, password='short', confirmPassword='short')
                recovery.call('reset_password', expect=422, token=token, password=NEW, confirmPassword='different')
                recovery.call('reset_password', expect=422, token=token, password='é'*37, confirmPassword='é'*37)
                sql('UPDATE password_reset_tokens SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND')
                recovery.call('reset_password', expect=400, token=token, password=NEW, confirmPassword=NEW)
                assert first.call()['authenticated']
                sql('UPDATE password_reset_tokens SET requested_at=UTC_TIMESTAMP()-INTERVAL 6 MINUTE')
                recovery.call('forgot_password', email=EMAIL)
                token2 = re.findall(r'#token=([a-f0-9]{64})', capture.read_text())[-1]
                assert token2 != token
                recovery.call('reset_password', expect=400, token=token, password=NEW, confirmPassword=NEW)
                recovery.call('reset_password', token=token2, password=NEW, confirmPassword=NEW)
                assert not recovery.call()['authenticated']
                recovery.call('reset_password', expect=400, token=token2, password=OLD, confirmPassword=OLD)
                assert not first.call()['authenticated']
                try:
                    second.opener.open(BASE.replace('auth.php', 'protected-test.php'), timeout=10)
                    raise AssertionError('Old authenticated API session still works')
                except urllib.error.HTTPError as exc:
                    assert exc.code == 401
                    exc.close()
                assert other.call()['authenticated'], 'unrelated account was logged out'
                recovery.call('login', expect=401, email=EMAIL, password=OLD)
                assert recovery.call('login', email=EMAIL, password=NEW)['user']['user_id'] == user['user_id']
                other.call('logout')
                assert not other.call()['authenticated']
                other.call('login', email=OTHER, password=OLD)
                assert sql('SELECT COUNT(*) FROM users') == '2'
                # Force a full IP window and verify a different cookie cannot bypass it.
                sql("UPDATE password_reset_limits SET attempts=100, window_start=FLOOR(UNIX_TIMESTAMP()/600)*600 WHERE scope='request'")
                before = capture.read_text()
                fresh().call('forgot_password', email=OTHER)
                assert capture.read_text() == before
                sql("UPDATE password_reset_limits SET attempts=100, window_start=FLOOR(UNIX_TIMESTAMP()/600)*600 WHERE scope='complete'")
                fresh().call('reset_password', expect=429, token='a'*64, password=NEW, confirmPassword=NEW)
                print('PASS: auth regression, disabled config, CSRF, generic replies, token hashing, expiry, reuse, password validation, session revocation, account isolation, and rate limiting.')
            finally:
                proc.terminate()
                proc.wait(timeout=10)


if __name__ == '__main__':
    main()
