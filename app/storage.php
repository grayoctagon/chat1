<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

require_once __DIR__ . '/tool_storage.php';

final class Problem extends RuntimeException {}

function utcNow(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function readJson(string $path): array
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('JSON-Datei nicht lesbar.');
    }
    $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Ungültiger JSON-Dateiinhalt.');
    }
    return $data;
}

function ensureDirectory(string $path): void
{
    if (!is_dir($path) && !@mkdir($path, 0770) && !is_dir($path)) {
        throw new RuntimeException('Datenordner konnte nicht angelegt werden.');
    }
}

function writeJson(string $path, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    writeAtomic($path, $json);
}

function writeAtomic(string $path, string $json): void
{
    $temporary = dirname($path) . '/.write-' . bin2hex(random_bytes(12));
    try {
        if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
            || !chmod($temporary, 0660) || !rename($temporary, $path)) {
            throw new RuntimeException('Daten konnten nicht gespeichert werden.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function locked(string $path, callable $operation, bool $nonBlocking = false): mixed
{
    $handle = fopen($path, 'c');
    if ($handle === false) {
        throw new RuntimeException('Datensperre konnte nicht geöffnet werden.');
    }
    try {
        if (!flock($handle, LOCK_EX | ($nonBlocking ? LOCK_NB : 0))) {
            throw new Problem('Dieser Chat wartet gerade auf eine Antwort.', 409);
        }
        return $operation();
    } finally {
        fclose($handle);
    }
}

function userDir(string $id): string
{
    if (!preg_match('/\A[0-9a-f]{4,}\z/', $id)) {
        throw new RuntimeException('Ungültige Benutzer-ID in der Kontodatei.');
    }
    return CHAT1_DATA . '/users/' . $id;
}

function initializeUser(string $id): void
{
    locked(CHAT1_DATA . '/users.lock', static function () use ($id): void {
        $directory = userDir($id);
        ensureDirectory($directory);
        ensureDirectory($directory . '/chats');
        foreach (['agent-memories.json', 'notes.json', 'user-settings.json'] as $name) {
            if (!is_file($directory . '/' . $name)) {
                $data = readJson(CHAT1_DATA . '/_user-template/' . $name);
                if ($name === 'user-settings.json') {
                    $data['settings'] = (object) $data['settings'];
                }
                writeJson($directory . '/' . $name, $data);
            }
        }
    });
}

function userSettings(string $user): array
{
    return readJson(userDir($user) . '/user-settings.json')['settings'] ?? [];
}

// Agents and personas share one file. Validate references and update both under the same lock.
function updateUserSettings(string $user, callable $update): void
{
    $dir = userDir($user);
    locked($dir . '/settings.lock', static function () use ($dir, $update): void {
        $file = $dir . '/user-settings.json';
        $data = readJson($file);
        $data['settings'] ??= [];
        $update($data['settings']);
        writeJson($file, $data);
    });
}

function field(string $name, int $max = 4096): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || strlen($value) > $max || !preg_match('//u', $value) || str_contains($value, "\0")) {
        throw new Problem('Eingabe ungültig oder zu lang.', 422);
    }
    return $value;
}
