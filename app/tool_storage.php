<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

const TOOL_INLINE_BYTES = 2048;

// The directory is always derived from an authorized chat, never from a browser-supplied filename.
function toolBlob(string $path, string $json): string
{
    $dir = $path . '.tools';
    ensureDirectory($dir);
    $key = hash('sha256', $json);
    $file = $dir . '/' . $key . '.json.gz';
    if (!is_file($file)) {
        $compressed = gzencode($json);
        if ($compressed === false) {
            throw new RuntimeException('Komprimierung fehlgeschlagen.');
        }
        writeAtomic($file, $compressed);
    }
    return $key;
}

function readToolBlob(string $path, string $key): string
{
    if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
        throw new Problem('Ungültige Tool-Referenz.', 500);
    }
    $bytes = @file_get_contents($path . '.tools/' . $key . '.json.gz');
    $json = $bytes === false ? false : @gzdecode($bytes);
    if ($json === false || !hash_equals($key, hash('sha256', $json))) {
        throw new Problem('Das gespeicherte Tool-Ergebnis ist nicht verfügbar.', 500);
    }
    return $json;
}

function storeToolRows(string $path, array $rows): array
{
    foreach ($rows as &$row) {
        if (strlen($row['result_json'] ?? '') > TOOL_INLINE_BYTES) {
            $row['result_ref'] = toolBlob($path, $row['result_json']);
            unset($row['result_json']);
        }
    }
    return $rows;
}

function loadToolRow(string $path, array $row): array
{
    if (isset($row['result_ref'])) {
        $row['result_json'] = readToolBlob($path, $row['result_ref']);
        unset($row['result_ref']);
    }
    return $row;
}

// Checkpoints also contain the provider replay. Deduplicate identical outputs within this chat.
function storeToolState(string $path, array $state): array
{
    $state['activity'] = storeToolRows($path, $state['activity']);
    foreach ($state['replay'] as &$item) {
        $field = match (true) {
            ($item['role'] ?? '') === 'tool' => 'content',
            ($item['type'] ?? '') === 'function_call_output' => 'output',
            default => null,
        };
        if ($field !== null && strlen($item[$field]) > TOOL_INLINE_BYTES) {
            $item['result_ref'] = toolBlob($path, $item[$field]);
            unset($item[$field]);
        } elseif (($item['type'] ?? '') === 'web_search_call') {
            $json = json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > TOOL_INLINE_BYTES) {
                $item = ['search_ref' => toolBlob($path, $json)];
            }
        }
    }
    return $state;
}

function loadToolState(string $path, array $state): array
{
    $state['activity'] = array_map(fn(array $row) => loadToolRow($path, $row), $state['activity']);
    foreach ($state['replay'] as &$item) {
        if (isset($item['result_ref'])) {
            $field = ($item['role'] ?? '') === 'tool' ? 'content' : 'output';
            $item[$field] = readToolBlob($path, $item['result_ref']);
            unset($item['result_ref']);
        } elseif (isset($item['search_ref'])) {
            $item = json_decode(readToolBlob($path, $item['search_ref']), true, 64, JSON_THROW_ON_ERROR);
        }
    }
    return $state;
}

function removeToolBlobs(string $path): void
{
    $dir = $path . '.tools';
    if (is_dir($dir)) {
        foreach (glob($dir . '/*.json.gz') ?: [] as $file) {
            unlink($file);
        }
        if (!rmdir($dir)) {
            throw new Problem('Tool-Dateien konnten nicht vollständig gelöscht werden.', 500);
        }
    }
}
