<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function chatPath(string $owner, string $id): string
{
    if (!preg_match('/\A[0-9a-f]{32}\z/', $id)) {
        throw new Problem('Chat nicht gefunden.', 404);
    }
    $path = userDir($owner) . '/chats/' . $id . '.json';
    if (!is_file($path)) {
        throw new Problem('Chat nicht gefunden.', 404);
    }
    return $path;
}

function listChats(string $owner): array
{
    $chats = [];
    foreach (glob(userDir($owner) . '/chats/*.json') ?: [] as $path) {
        $chat = readJson($path);
        unset($chat['messages']);
        $chats[] = $chat;
    }
    usort($chats, static fn(array $a, array $b) => [$b['updated_at'], $b['id']] <=> [$a['updated_at'], $a['id']]);
    return $chats;
}

function createChat(array $account, array $config): string
{
    $owner = $account['id'];
    $agent = findAgent(agents($owner), field('agent_id', 32));
    if ($agent === null || !agentAvailableForNewChat($agent, $config)) {
        throw new Problem('Bitte einen eigenen, einsatzbereiten Agenten auswählen.', 422);
    }
    $dir = userDir($owner) . '/chats';
    return locked($dir . '/create.lock', static function () use ($owner, $agent, $dir): string {
        do {
            $id = bin2hex(random_bytes(16));
            $path = $dir . '/' . $id . '.json';
        } while (file_exists($path));
        $now = utcNow();
        writeJson($path, ['schema_version' => 1, 'id' => $id, 'owner_id' => $owner,
            'title' => 'Neuer Chat', 'created_at' => $now, 'updated_at' => $now,
            'participants' => [['type' => 'user', 'id' => $owner], ['type' => 'agent', 'id' => $agent['id'], 'nickname' => $agent['nickname']]],
            'messages' => []]);
        return $id;
    });
}

function sendTurn(array $account, string $chatId, bool $retry, array $config, ?callable $emit = null): void
{
    $owner = $account['id'];
    $path = chatPath($owner, $chatId);
    $turn = field('turn_id', 32);
    if (!preg_match('/\A[0-9a-f]{32}\z/', $turn)) {
        throw new Problem('Ungültige Nachrichten-ID.', 422);
    }
    $text = $retry ? '' : trim(field('message', 12000));
    if (!$retry && $text === '') {
        throw new Problem('Schreib zuerst eine Nachricht.', 422);
    }
    // Per-chat lock stays held across the request. The session itself has already been closed.
    locked($path . '.lock', static function () use ($path, $owner, $text, $turn, $retry, $config, $emit): void {
        $chat = readJson($path);
        $last = $chat['messages'][array_key_last($chat['messages'])] ?? null;
        if (!$retry && in_array($turn, array_column($chat['messages'], 'id'), true)) {
            return; // A resubmitted form never starts another inference.
        }
        if ($retry && ($last === null || $last['role'] !== 'user' || $last['id'] !== $turn)) {
            return;
        }
        if (!$retry && ($last['role'] ?? null) === 'user') {
            throw new Problem('Für die letzte Nachricht fehlt noch eine Antwort. Bitte zuerst erneut versuchen.', 409);
        }
        $agentId = $chat['participants'][1]['id'];
        $agent = findAgent(agents($owner), $agentId);
        if ($agent === null || agentProblems($agent, $config) !== []) {
            throw new Problem('Der Agent oder sein Endpunkt ist nicht mehr verfügbar.', 422);
        }
        if (!$retry && count($chat['messages']) >= 400) {
            throw new Problem('Dieser Chat hat sein Limit erreicht. Bitte erstelle einen neuen Chat.', 422);
        }
        if (!$retry) {
            if ($chat['messages'] === []) {
                preg_match('/^.{1,55}/us', preg_replace('/\s+/u', ' ', $text), $title);
                $chat['title'] = $title[0] ?? 'Neuer Chat';
            }
            $chat['messages'][] = ['id' => $turn, 'role' => 'user', 'author_id' => $owner,
                'content' => $text, 'created_at' => utcNow()];
            $chat['updated_at'] = utcNow();
            writeJson($path, $chat);
        }
        $onDelta = null;
        if ($emit !== null) {
            // A retry is only offered after the original user message is safely stored.
            $emit(['type' => 'start', 'nickname' => $agent['nickname'], 'message' => $retry ? null : $text]);
            $onDelta = static function (string $delta) use ($emit): void {
                $emit(['type' => 'delta', 'text' => $delta]);
            };
        }
        $answer = complete($agent, $chat['messages'], $config, $onDelta);
        $chat['messages'][] = ['id' => bin2hex(random_bytes(16)), 'role' => 'assistant', 'author_id' => $agentId,
            'nickname' => $agent['nickname'], 'content' => $answer, 'created_at' => utcNow()];
        $chat['updated_at'] = utcNow();
        writeJson($path, $chat);
    }, true);
}
