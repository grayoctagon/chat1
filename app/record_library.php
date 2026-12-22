<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

const RECORD_IMPORT_BYTES = 1000000;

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

function mergeRecords(array &$rows, string $group, string $persona, array $incoming): array
{
    $used = [];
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
        $incoming = $action === 'records_import' ? uploadedRecords($key) : null;
        return withRecordStore($owner, $group, $incoming !== null, static function (array &$rows) use ($group, $persona, $key, $incoming): array {
            if ($incoming !== null) {
                return mergeRecords($rows, $group, $persona, $incoming);
            }
            $entries = [];
            foreach ($rows as $row) {
                if (recordInScope($row, $group, $persona)) {
                    $entries[] = ['id' => $row['id'], 'title' => $row['title'], 'content' => $row['content']] + recordTimestamps($row);
                }
            }
            return ['schema_version' => 1, $key => $entries];
        });
    });
}
