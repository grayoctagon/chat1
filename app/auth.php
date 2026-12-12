<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

const PASSWORD_MIN_BYTES = 16;
const PASSWORD_MAX_BYTES = 128;

function accountPasswordMatches(string $password, string $hash): bool
{
    // Existing bcrypt passwords were limited to 72 bytes. Do not silently ignore a suffix.
    if (strlen($password) > 72 && password_get_info($hash)['algo'] === PASSWORD_BCRYPT) {
        return false;
    }
    return password_verify($password, $hash);
}

function startSession(bool $secure): void
{
    $sessions = CHAT1_DATA . '/sessions';
    if (!is_dir($sessions) && !@mkdir($sessions, 0700) && !is_dir($sessions)) {
        throw new RuntimeException('Sitzungsordner ist nicht verfügbar.');
    }
    session_name('CHAT1SID');
    session_save_path($sessions);
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    ini_set('session.gc_maxlifetime', '43200');
    // Omit Path so the browser scopes the cookie to whichever proxy prefix it actually used.
    session_set_cookie_params(['lifetime' => 0, 'path' => '', 'domain' => '',
        'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    if (!session_start()) {
        throw new RuntimeException('Die Sitzung konnte nicht geöffnet werden.');
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function sessionUser(): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    if ($id === null) {
        return null;
    }
    if (($_SESSION['last_activity'] ?? 0) >= time() - 12 * 3600) {
        foreach (readJson(CHAT1_DATA . '/users.json')['users'] as $user) {
            if ($user['id'] === $id && hash_equals(sessionProof($user), $_SESSION['proof'] ?? '')) {
                $_SESSION['last_activity'] = time();
                return $user;
            }
        }
    }
    session_regenerate_id(true);
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    return null;
}

function sessionProof(array $user): string
{
    return hash('sha256', $user['password_hash']);
}

function signIn(array $user): void
{
    session_regenerate_id(true);
    $_SESSION = ['user_id' => $user['id'], 'proof' => sessionProof($user),
        'last_activity' => time(), 'csrf' => bin2hex(random_bytes(32))];
}

function limitLogin(string $username): void
{
    locked(CHAT1_DATA . '/login-limit.lock', static function () use ($username): void {
        $file = CHAT1_DATA . '/login-limit.json';
        $now = time();
        $data = is_file($file) ? readJson($file) : [];
        if (($data['until'] ?? 0) <= $now) {
            $data = ['until' => $now + 600, 'total' => 0, 'names' => []];
        }
        $key = hash('sha256', strtolower($username));
        $count = $data['names'][$key] ?? 0;
        if ($count >= 8 || $data['total'] >= 120) {
            throw new Problem('Zu viele Anmeldeversuche. Bitte später erneut versuchen.', 429);
        }
        $data['total']++;
        $data['names'][$key] = $count + 1;
        writeJson($file, $data);
    });
}

function login(): void
{
    $name = trim(field('username', 128));
    $password = field('password', PASSWORD_MAX_BYTES);
    limitLogin($name);
    $path = CHAT1_DATA . '/users.json';
    // A valid bcrypt hash for unknown accounts avoids a fast username oracle.
    $dummy = '$2y$12$4ogdRdLuCFmyR.7JQg1HLuiUfHu0rhfTq4ZJKqBQF0jY/R4p7afjy';
    $record = null;
    foreach (readJson($path)['users'] as $user) {
        if (strcasecmp($user['username'], $name) === 0) {
            $record = $user;
            break;
        }
    }
    if (!accountPasswordMatches($password, $record['password_hash'] ?? $dummy) || $record === null) {
        throw new Problem('Benutzername oder Passwort ist falsch.', 401);
    }
    initializeUser($record['id']);
    $user = locked(CHAT1_DATA . '/users.lock', static function () use ($path, $record, $password): array {
        $data = readJson($path);
        foreach ($data['users'] as &$user) {
            if ($user['id'] !== $record['id'] || strcasecmp($record['username'], $user['username']) !== 0
                || !hash_equals($record['password_hash'], $user['password_hash'])) {
                continue;
            }
            $now = utcNow();
            $user['last_pw_check'] = $now;
            $user['last_logins'] = array_slice([...($user['last_logins'] ?? []), $now], -20);
            $algorithm = password_get_info($user['password_hash'])['algo'];
            if ($algorithm !== null && password_needs_rehash($user['password_hash'], $algorithm)) {
                $user['password_hash'] = password_hash($password, $algorithm);
            }
            writeJson($path, $data);
            return $user;
        }
        throw new Problem('Benutzername oder Passwort ist falsch.', 401);
    });
    signIn($user);
}

function saveProfile(array $account): void
{
    $username = trim(field('new_username', 128));
    if ($username === '' || preg_match('/[\x00-\x1f\x7f]/', $username)) {
        throw new Problem('Bitte gib einen gültigen Benutzernamen ein.', 422);
    }
    $path = CHAT1_DATA . '/users.json';
    locked(CHAT1_DATA . '/users.lock', static function () use ($path, $account, $username): void {
        $data = readJson($path);
        foreach ($data['users'] as $user) {
            if ($user['id'] !== $account['id'] && strcasecmp($user['username'], $username) === 0) {
                throw new Problem('Dieser Benutzername ist bereits vergeben.', 422);
            }
        }
        foreach ($data['users'] as &$user) {
            if ($user['id'] !== $account['id'] || !hash_equals($account['password_hash'], $user['password_hash'])) {
                continue;
            }
            $user['username'] = $username;
            unset($user['nickname']); // Remove the obsolete separate name when this profile is saved.
            writeJson($path, $data);
            return;
        }
        throw new Problem('Die Sitzung ist nicht mehr aktuell. Bitte erneut anmelden.', 409);
    });
}

function changePassword(array $account): void
{
    $current = field('current_password', PASSWORD_MAX_BYTES);
    $new = field('new_password');
    $length = strlen($new);
    if ($length < PASSWORD_MIN_BYTES || $length > PASSWORD_MAX_BYTES) {
        throw new Problem('Das neue Passwort muss ' . PASSWORD_MIN_BYTES . '–' . PASSWORD_MAX_BYTES . ' UTF-8-Bytes lang sein.', 422);
    }
    if ($new !== field('confirm_password', PASSWORD_MAX_BYTES)) {
        throw new Problem('Die beiden Passworteingaben stimmen nicht überein.', 422);
    }
    if (!accountPasswordMatches($current, $account['password_hash'])) {
        throw new Problem('Das aktuelle Passwort ist falsch.', 422);
    }
    $hash = password_hash($new, PASSWORD_ARGON2ID);
    $path = CHAT1_DATA . '/users.json';
    $updated = locked(CHAT1_DATA . '/users.lock', static function () use ($path, $account, $hash): array {
        $data = readJson($path);
        foreach ($data['users'] as &$user) {
            if ($user['id'] === $account['id'] && hash_equals($account['password_hash'], $user['password_hash'])) {
                $user['password_hash'] = $hash;
                $user['last_pw_check'] = utcNow();
                writeJson($path, $data);
                return $user;
            }
        }
        throw new Problem('Die Sitzung ist nicht mehr aktuell. Bitte erneut anmelden.', 409);
    });
    signIn($updated);
}

function logout(): void
{
    $params = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => 1, 'path' => $params['path'],
        'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    $_SESSION = [];
    session_destroy();
}
