<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

// Both collections use the same operations. A caller never supplies a path or scope.
function recordTools(string $group): array
{
    $memory = $group === 'memory';
    $noun = $memory ? 'persona memory' : 'personal note of the chat owner';
    $title = $memory
        ? 'Self-contained informative title, up to a full sentence. End with key search terms in parentheses.'
        : 'Descriptive note title.';
    $properties = [
        'id' => ['type' => 'string', 'description' => 'Record ID returned by list, search or read.'],
        'title' => ['type' => 'string', 'description' => $title],
        'content' => ['type' => 'string', 'description' => 'Full details, up to 12000 UTF-8 bytes.'],
        'query' => ['type' => 'string', 'description' => 'Literal phrase in the title or content.'],
    ];
    $operations = [
        'list' => ['Auflisten', 'List IDs and titles in the collection.', [], []],
        'read' => ['Lesen', 'Read one entry by ID or exact title. Supply exactly one.', ['id','title'], []],
        'search' => ['Suchen', 'Find matching entries and return their IDs and titles.', ['query'], ['query']],
        'create' => ['Erstellen', 'Create one new entry.', ['title','content'], ['title','content']],
        'update' => ['Bearbeiten', 'Replace the title, content or both by ID. Omitted fields stay unchanged.', ['id','title','content'], ['id']],
        'delete' => ['Löschen', 'Move one entry to the user’s trash by ID. Only the user can restore or permanently delete it.', ['id'], ['id']],
        'summarize' => ['Zusammenfassen', 'Return a short extractive summary by ID, without modifying the entry.', ['id'], ['id']],
    ];
    $tools = [];
    foreach ($operations as $op => [$label, $description, $keys, $required]) {
        $fields = array_intersect_key($properties, array_flip($keys));
        if ($op === 'read') {
            $fields['title']['description'] = 'Exact title from the initial memory list or note list.';
        }
        $tools[$group . '_' . $op] = [
            'group' => $group, 'label' => ($memory ? 'Memories' : 'Notizen') . ' · ' . $label,
            'description' => ucfirst($noun) . ': ' . $description,
            'parameters' => ['type' => 'object', 'properties' => (object) $fields,
                'required' => $required, 'additionalProperties' => false],
            'writes' => in_array($op, ['create','update','delete'], true),
            'run' => static function (stdClass $args, array $context) use ($group, $op, $keys, $required): array {
                $values = (array) $args;
                if (array_diff(array_keys($values), $keys) || array_diff($required, array_keys($values))
                    || ($op === 'read' && count($values) !== 1) || ($op === 'update' && count($values) < 2)) {
                    throw new InvalidArgumentException();
                }
                validateRecordFields($values);
                return recordOperation($context['owner'], $context['persona_id'], $group, $op, $values);
            },
        ];
    }
    return $tools;
}

// Local, extractive summary: prefer informative sentences, keep their original order.
function recordSummary(string $content): string
{
    $lines = preg_split('/(?<=[.!?])\s+|\R+/u', trim($content), -1, PREG_SPLIT_NO_EMPTY);
    $lines = array_values(array_unique($lines));
    $scores = [];
    foreach ($lines as $i => $line) {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', $line, $words);
        $scores[$i] = count(array_unique($words[0])) + ($i === 0 ? 8 : 0);
    }
    arsort($scores);
    $selected = array_slice($scores, 0, 3, true);
    ksort($selected);
    $text = implode(' ', array_intersect_key($lines, $selected));
    return preg_match('/^(.{480})./us', $text, $match)
        ? rtrim($match[1]) . '…' : $text;
}

function validateRecordFields(array $values): void
{
    foreach ($values as $key => $value) {
        if (!is_string($value) || !preg_match('/\S/u', $value) || str_contains($value, "\0")
            || strlen($value) > ($key === 'content' ? 12000 : 1024)
            || ($key === 'title' && preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value))
            || ($key === 'id' && !preg_match('/\A[a-f0-9]{32}\z/', $value))) {
            throw new InvalidArgumentException();
        }
    }
}

// All entry reads and writes (including imports) share the same lock and file format.
function withRecordStore(string $owner, string $group, bool $write, callable $operation): array
{
    [$file, $collection] = match ($group) {
        'memory' => ['agent-memories.json', 'memories'],
        'note' => ['notes.json', 'notes'],
    };
    $path = userDir($owner) . '/' . $file;
    return locked($path . '.lock', static function () use ($path, $collection, $write, $operation): array {
        $data = readJson($path);
        $rows = &$data[$collection];
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Invalid collection');
        }
        // Separate arrays in one document allow an atomic move under the existing lock.
        if (!array_key_exists('trash', $data)) {
            $data['trash'] = []; // Older libraries have no trash yet.
        }
        if (!is_array($data['trash']) || !array_is_list($data['trash'])) {
            throw new RuntimeException('Invalid trash collection');
        }
        $result = $operation($rows, $data['trash']);
        if ($write && !isset($result['error'])) {
            writeJson($path, $data);
        }
        return $result;
    });
}

function recordInScope(array $row, string $group, string $persona): bool
{
    return $group === 'note' || ($row['persona_id'] ?? null) === $persona;
}

function copyPersonaMemories(string $user, string $sourceId, string $targetId): array
{
    return withRecordStore($user, 'memory', true, static function (array &$rows, array &$trash) use ($sourceId, $targetId): array {
        $used = array_fill_keys(array_merge(array_column($rows, 'id'), array_column($trash, 'id')), true);
        $copied = [];
        foreach ($rows as $row) {
            if (!recordInScope($row, 'memory', $sourceId)) {
                continue;
            }
            do {
                $id = bin2hex(random_bytes(16));
            } while (isset($used[$id]));
            $used[$id] = $copied[$id] = true;
            $rows[] = ['id' => $id, 'persona_id' => $targetId] + $row;
        }
        return $copied;
    });
}

function recordTimestamps(array $row): array
{
    return array_intersect_key($row, array_flip(['created_at', 'edited_at']));
}

function recordOperation(string $owner, string $persona, string $group, string $op, array $args, bool $includeTimes = false): array
{
    // Personal notes can also be edited directly, without an agent or persona.
    if (($group !== 'note' || $persona !== '') && !preg_match('/\A[0-9a-f]{32}\z/', $persona)) {
        throw new InvalidArgumentException();
    }
    $write = in_array($op, ['create', 'update', 'delete'], true);
    return withRecordStore($owner, $group, $write, static function (array &$rows, array &$trash) use ($group, $persona, $op, $args, $includeTimes): array {
        $matches = [];
        foreach ($rows as $i => $row) {
            if (!recordInScope($row, $group, $persona)) {
                continue;
            }
            if ($op === 'search' && !preg_match('~' . preg_quote($args['query'], '~') . '~iu', $row['title'] . "\n" . $row['content'])) {
                continue;
            }
            if (isset($args['id']) && $row['id'] !== $args['id']) {
                continue;
            }
            if ($op === 'read' && isset($args['title']) && $row['title'] !== $args['title']) {
                continue;
            }
            $matches[$i] = ['id' => $row['id'], 'title' => $row['title']];
        }
        if ($op === 'list' || $op === 'search') {
            return array_values($matches);
        }
        if ($op === 'create') {
            do {
                $id = bin2hex(random_bytes(16));
            } while (in_array($id, array_column($rows, 'id'), true) || in_array($id, array_column($trash, 'id'), true));
            $rows[] = ['id' => $id, 'created_at' => utcNow()] + ($group === 'memory' ? ['persona_id' => $persona] : []);
            $index = array_key_last($rows);
        } else {
            if (count($matches) !== 1) {
                return ['error' => $matches ? 'Mehrdeutiger Titel. Bitte ID verwenden.' : 'Eintrag nicht gefunden.'];
            }
            $index = array_key_first($matches);
        }
        $id = $rows[$index]['id'];
        if ($op === 'delete') {
            $trash[] = $rows[$index];
            array_splice($rows, $index, 1);
            return ['id' => $id, 'deleted' => true];
        }
        if ($op === 'create' || $op === 'update') {
            $fields = array_intersect_key($args, array_flip(['title','content']));
            if ($op === 'update' && array_diff_assoc($fields, $rows[$index])) {
                $rows[$index]['edited_at'] = utcNow();
            }
            $rows[$index] = $fields + $rows[$index];
            // Only the signed-in library needs timestamps. Keep tool results unchanged.
            $result = $op === 'update' ? ['id' => $id, 'updated' => true] + $args : ['id' => $id] + $fields;
            return $result + ($includeTimes ? recordTimestamps($rows[$index]) : []);
        }
        $row = $rows[$index];
        $header = ['id' => $id, 'title' => $row['title']];
        return $header + ($op === 'summarize' ? ['summary' => recordSummary($row['content'])] : ['content' => $row['content']]);
    });
}
