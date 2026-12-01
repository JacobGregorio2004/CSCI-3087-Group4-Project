<?php
declare(strict_types=1);

// Loaded by auth.php after bootstrap.php. All actions use its existing CSRF check.
// Do not expose credentials, tokens, or mail diagnostics in API responses.
function password_reset_settings(): array {
    $path = getenv('MYPLANNER_RESET_CONFIG') ?: '/home/group4f26/MyPlannerPHP-private/password-reset-config.php';
    $settings = is_file($path) ? require $path : [];
    $url = is_array($settings) ? ($settings['base_url'] ?? null) : null;
    $from = is_array($settings) ? ($settings['from_email'] ?? null) : null;
    // Use an explicitly configured HTTPS URL, never the incoming Host header.
    $parts = is_string($url) ? parse_url($url) : false;
    if (!is_array($settings) || ($settings['enabled'] ?? false) !== true ||
        !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        !is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url) ||
        !is_string($from) || !filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from) ||
        !function_exists('mail')) {
        json_response(503, ['error' => 'Password reset is temporarily unavailable. Please contact the MyPlanner+ team.']);
    }
    return ['base_url' => rtrim($url, '/'), 'from_email' => $from];
}

// Fixed 10-minute window per client address, shared across sessions. Do not trust X-Forwarded-For.
function password_reset_rate_allowed(PDO $db, string $scope, int $limit): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = hash('sha256', $ip);
    $window = intdiv(time(), 600) * 600;
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('INSERT INTO password_reset_limits (scope, ip_hash, window_start, attempts)
            VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE
            attempts = IF(window_start = VALUES(window_start), LEAST(attempts + 1, 1000000), 1),
            window_start = VALUES(window_start)');
        $stmt->execute([$scope, $key, $window]);
        $stmt = $db->prepare('SELECT attempts FROM password_reset_limits WHERE scope = ? AND ip_hash = ?');
        $stmt->execute([$scope, $key]);
        $allowed = (int)$stmt->fetchColumn() <= $limit;
        $db->commit();
        return $allowed;
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
}

function password_reset_generic_response(float $started): void {
    // A minimum response duration reduces obvious timing differences. Synchronous
    // mail transport can still introduce timing variation; an async queue is stronger.
    $remaining = 0.5 - (microtime(true) - $started);
    if ($remaining > 0) { usleep((int)($remaining * 1000000)); }
    json_response(200, ['ok' => true, 'csrfToken' => csrf_token(),
        'message' => 'If an account exists for that email, a password reset link will be sent. Check your inbox and spam folder.']);
}

function request_password_reset(array $data): void {
    $started = microtime(true);
    $email = strtolower(required_string($data['email'] ?? null, 100, 'Email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_response(422, ['error' => 'Enter a valid email address.']);
    }
    $settings = password_reset_settings();
    $db = database();
    if (!password_reset_rate_allowed($db, 'request', 5)) {
        password_reset_generic_response($started);
    }
    $token = null;
    $recipient = null;
    $db->beginTransaction();
    try {
        // Lock the user first in both actions, so concurrent requests/resets serialize.
        $stmt = $db->prepare('SELECT user_id, email FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user && filter_var($user['email'], FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $user['email'])) {
            $stmt = $db->prepare('SELECT user_id FROM password_reset_tokens WHERE user_id = ?
                AND requested_at > UTC_TIMESTAMP() - INTERVAL 5 MINUTE');
            $stmt->execute([$user['user_id']]);
            // At most one email per account in five minutes, even from different IPs.
            if (!$stmt->fetch()) {
                $token = bin2hex(random_bytes(32));
                $recipient = $user['email'];
                $stmt = $db->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, requested_at, expires_at)
                    VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 15 MINUTE)
                    ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), requested_at = VALUES(requested_at),
                    expires_at = VALUES(expires_at)');
                $stmt->execute([$user['user_id'], hash('sha256', $token)]);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    if ($token !== null && $recipient !== null) {
        // The fragment stays out of normal web-server access logs and Referer headers.
        $link = $settings['base_url'] . '/reset-password.html#token=' . $token;
        $message = "A password reset was requested for your MyPlanner+ account.\n\n"
            . "Open this link within 15 minutes to choose a new password:\n" . $link
            . "\n\nIf you did not request this, ignore this email. Your password has not changed.\n";
        try {
            if (!mail($recipient, 'MyPlanner+ password reset', $message,
                ['From' => $settings['from_email'], 'Content-Type' => 'text/plain; charset=UTF-8'])) {
                error_log('MyPlanner+ password reset: mail transport rejected a message.');
            }
        } catch (Throwable $error) {
            error_log('MyPlanner+ password reset: mail transport failed.');
        }
    }
    password_reset_generic_response($started);
}

function complete_password_reset(array $data): void {
    $token = $data['token'] ?? null;
    $password = $data['password'] ?? null;
    $confirmation = $data['confirmPassword'] ?? null;
    $db = database();
    if (!password_reset_rate_allowed($db, 'complete', 30)) {
        json_response(429, ['error' => 'Too many attempts. Try again in a few minutes.']);
    }
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        json_response(400, ['error' => 'This reset link is invalid or expired. Request a new one.']);
    }
    // PASSWORD_DEFAULT currently uses bcrypt on the project's PHP 8.x runtime.
    // Limit bytes rather than silently truncating long passwords at bcrypt's 72-byte limit.
    if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
        json_response(422, ['error' => 'Password must be between 8 and 72 bytes and contain no null characters.']);
    }
    if (!is_string($confirmation) || $password !== $confirmation) {
        json_response(422, ['error' => 'Passwords do not match.']);
    }
    $digest = hash('sha256', $token);
    $stmt = $db->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash = ? AND expires_at > UTC_TIMESTAMP()');
    $stmt->execute([$digest]);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        json_response(400, ['error' => 'This reset link is invalid or expired. Request a new one.']);
    }
    $newHash = password_hash($password, PASSWORD_DEFAULT);
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $userExists = $stmt->fetchColumn() !== false;
        $stmt = $db->prepare('SELECT token_hash FROM password_reset_tokens WHERE user_id = ? AND expires_at > UTC_TIMESTAMP() FOR UPDATE');
        $stmt->execute([$id]);
        $stored = $stmt->fetchColumn();
        if (!$userExists || !is_string($stored) || !hash_equals($stored, $digest)) {
            $db->rollBack();
            json_response(400, ['error' => 'This reset link is invalid or expired. Request a new one.']);
        }
        $stmt = $db->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
        $stmt->execute([$newHash, $id]);
        // Invalidate the token in the same transaction as the password change.
        // Keep the request timestamp so a completed reset cannot bypass the email cooldown.
        $stmt = $db->prepare('UPDATE password_reset_tokens SET token_hash = NULL, expires_at = UTC_TIMESTAMP() WHERE user_id = ?');
        $stmt->execute([$id]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $error;
    }
    // Do not automatically sign in the reset user. Other sessions fail the fingerprint check.
    $_SESSION = [];
    session_regenerate_id(true);
    json_response(200, ['ok' => true, 'csrfToken' => csrf_token(), 'message' => 'Password updated. You can now log in.']);
}
