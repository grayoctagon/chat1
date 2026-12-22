<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

const RECORD_IMPORT_BYTES = 1000000;
const RECORD_IMPORT_ACTIONS = ['records_import', 'records_import_trash'];
const RECORD_LIBRARY_ACTIONS = [
    'records_list', 'records_create', 'records_update', 'records_delete',
    'records_trash', 'records_restore', 'records_purge', ...RECORD_IMPORT_ACTIONS,
];

// The archive is data only. It cannot select the owner, persona, or destination path.
function uploadedRecords(string $key): array
{
    $file = $_FILES['archive'] ?? [];
    if (($file['size'] ?? 0) > RECORD_IMPORT_BYTES || ($file['error'] ?? null) === UPLOAD_ERR_INI_SIZE) {
        throw new Problem('Die JSON-Datei darf höchstens 1 MB groß sein.', 413);
    }
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new Problem('Bitte eine JSON-Datei auswählen.', 422);
    }
    try {
        $raw = file_get_contents($file['tmp_name']);
        $archive = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new Problem('Die Datei enthält kein gültiges JSON.', 422);
    }
    if (!$archive instanceof stdClass || ($archive->schema_version ?? null) !== 1
        || !is_array($archive->$key ?? null) || count((array) $archive) !== 2) {
        throw new Problem('Bitte einen passenden Chat1-Export verwenden (Version 1, „' . $key . '“).', 422);
    }
    $entries = [];
    foreach ($archive->$key as $i => $item) {
        try {
            if (!$item instanceof stdClass || !isset($item->title, $item->content)
                || array_diff(array_keys((array) $item), ['title', 'content', 'id'])) {
                throw new InvalidArgumentException();
            }
            validateRecordFields((array) $item);
        } catch (InvalidArgumentException) {
            throw new Problem('Ungültiger Eintrag an Position ' . ($i + 1) . '. Nichts importiert.', 422);
        }
        $entries[] = ['title' => $item->title, 'content' => $item->content];
    }
    return $entries;
}

function mergeRecords(array &$rows, string $group, string $persona, array $incoming, array $other = []): array
{
    $used = array_fill_keys(array_column($other, 'id'), true);
    $known = [];
    foreach ($rows as $record) {
        $used[$record['id']] = true;
        if (recordInScope($record, $group, $persona)) {
            $known[$record['title'] . "\0" . $record['content']] = true;
        }
    }
    $added = 0;
    foreach ($incoming as $entry) {
        $key = $entry['title'] . "\0" . $entry['content'];
        if (isset($known[$key])) {
            continue;
        }
        do {
            $id = bin2hex(random_bytes(16));
        } while (isset($used[$id]));
        $used[$id] = $known[$key] = true;
        $rows[] = ['id' => $id, 'created_at' => utcNow()] + ($group === 'memory' ? ['persona_id' => $persona] : []) + $entry;
        ++$added;
    }
    return ['imported' => $added, 'skipped' => count($incoming) - $added];
}

// Only the signed-in account can act on the trash. No agent tool exposes these operations.
function manageTrash(string $owner, string $group, string $persona, string $action): array
{
    $id = field('id', 32);
    if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
        throw new Problem('Ungültige Eintrags-ID.', 422);
    }
    if ($action === 'records_delete') {
        $result = recordOperation($owner, $persona, $group, 'delete', ['id' => $id]);
        if (isset($result['error'])) {
            throw new Problem('Eintrag nicht gefunden.', 404);
        }
        return $result;
    }
    return withRecordStore($owner, $group, true, static function (array &$rows, array &$trash) use ($id, $group, $persona, $action): array {
        foreach ($trash as $i => $row) {
            if ($row['id'] !== $id || !recordInScope($row, $group, $persona)) {
                continue;
            }
            if ($action === 'records_restore') {
                if (in_array($id, array_column($rows, 'id'), true)) {
                    throw new Problem('Ein aktiver Eintrag hat bereits diese ID.', 409);
                }
                $rows[] = $row;
            }
            array_splice($trash, $i, 1);
            return ['id' => $id];
        }
        throw new Problem('Eintrag im Papierkorb nicht gefunden.', 404);
    });
}

// This is the signed-in user's own library, independent of any agent's tool permissions.
function recordLibrary(string $owner, string $action): array
{
    $group = field('group', 16);
    $persona = field('persona_id', 32);
    $key = match ($group) {
        'memory' => 'memories', 'note' => 'notes',
        default => throw new Problem('Unbekannter Bereich.', 422),
    };
    return locked(userDir($owner) . '/settings.lock', static function () use ($owner, $group, $persona, $key, $action): array {
        if ($group === 'memory' && !in_array($persona, array_column(userSettings($owner)['personas'] ?? [], 'id'), true)) {
            throw new Problem('Persona nicht gefunden. Bitte die Einstellungen neu laden.', 404);
        }
        if (in_array($action, ['records_delete', 'records_restore', 'records_purge'], true)) {
            return manageTrash($owner, $group, $persona, $action);
        }
        if ($action === 'records_create' || $action === 'records_update') {
            $operation = $action === 'records_create' ? 'create' : 'update';
            $fields = [
                'title' => field('title', 1024),
                // Multipart forms transmit textarea line breaks as CRLF.
                'content' => str_replace("\r\n", "\n", field('content', 24000)),
            ];
            if ($operation === 'update') {
                $fields['id'] = field('id', 32);
            }
            try {
                validateRecordFields($fields);
            } catch (InvalidArgumentException) {
                throw new Problem('Bitte einen einzeiligen Titel und einen Inhalt mit höchstens 12.000 UTF-8-Bytes eingeben.', 422);
            }
            $result = recordOperation($owner, $persona, $group, $operation, $fields, includeTimes: true);
            if (isset($result['error'])) {
                throw new Problem('Eintrag nicht gefunden.', 404);
            }
            return $result;
        }
        $inTrash = in_array($action, ['records_trash', 'records_import_trash'], true);
        if ($inTrash) {
            $key .= '_trash';
        }
        $incoming = in_array($action, RECORD_IMPORT_ACTIONS, true) ? uploadedRecords($key) : null;
        return withRecordStore($owner, $group, $incoming !== null, static function (array &$rows, array &$trash) use ($group, $persona, $key, $incoming, $inTrash): array {
            if ($incoming !== null) {
                return $inTrash ? mergeRecords($trash, $group, $persona, $incoming, $rows)
                    : mergeRecords($rows, $group, $persona, $incoming, $trash);
            }
            $entries = [];
            foreach (($inTrash ? $trash : $rows) as $row) {
                if (recordInScope($row, $group, $persona)) {
                    $entries[] = ['id' => $row['id'], 'title' => $row['title'], 'content' => $row['content']] + recordTimestamps($row);
                }
            }
            return ['schema_version' => 1, $key => $entries];
        });
    });
}
