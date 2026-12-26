<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }
require_once __DIR__ . '/approvals.php';

function chatPath(string $owner, string $id): string
{
    if (!preg_match('/\A[0-9a-f]{4,}\z/', $owner) || !preg_match('/\A[0-9a-f]{32}\z/', $id)) {
        throw new Problem('Chat nicht gefunden.', 404);
    }
    $path = userDir($owner) . '/chats/' . $id . '.json';
    if (!is_file($path)) {
        throw new Problem('Chat nicht gefunden.', 404);
    }
    return $path;
}

function listChats(array $account): array
{
    $chats = [];
    // The PoC does not maintain a second, potentially stale index of access grants.
    foreach (glob(CHAT1_DATA . '/users/*/chats/*.json') ?: [] as $path) {
        try {
            $chat = readJson($path);
            $access = chatAccess($chat, $account, '');
        } catch (Problem) {
            continue;
        } catch (JsonException | RuntimeException $failure) {
            error_log('Chat1 skipped an unreadable chat file: ' . get_class($failure));
            continue;
        }
        $title = chatTitle($chat, $access);
        $visible = visibleChatMessages($chat, $access);
        $chats[] = ['id' => $chat['id'], 'owner_id' => $chat['owner_id'], 'title' => $title,
            'updated_at' => $visible[array_key_last($visible)]['created_at'] ?? $chat['created_at']];
    }
    usort($chats, static fn(array $a, array $b) => [$b['updated_at'], $b['id']] <=> [$a['updated_at'], $a['id']]);
    return $chats;
}

function createChat(array $account, array $config, array $agentIds): string
{
    $owner = $account['id'];
    $participants = [['type' => 'user', 'id' => $owner, 'nickname' => $account['username']]];
    $settings = $agentIds === [] ? [] : userSettings($owner);
    $available = array_column($settings['agents'] ?? [], null, 'id');
    $personas = array_column($settings['personas'] ?? [], null, 'id');
    $starts = [];
    foreach ($agentIds as $id) {
        $agent = is_string($id) ? ($available[$id] ?? null) : null;
        if ($agent === null || !agentAvailableForNewChat($agent, $config)) {
            throw new Problem('Bitte jeden einsatzbereiten eigenen Agenten höchstens einmal auswählen.', 422);
        }
        $participants[] = ['type' => 'agent', 'id' => $agent['id'], 'nickname' => $agent['nickname']];
        $personaId = $agent['persona_id'] ?? '';
        if (!empty($personas[$personaId]['memory_start'])) {
            $starts[$personaId] = $personas[$personaId]['name'];
        }
        unset($available[$id]);
    }
    $dir = userDir($owner) . '/chats';
    return locked($dir . '/create.lock', static function () use ($owner, $participants, $dir, $starts): string {
        do {
            $id = bin2hex(random_bytes(16));
            $path = $dir . '/' . $id . '.json';
        } while (file_exists($path));
        $now = utcNow();
        writeJson($path, ['schema_version' => 1, 'id' => $id, 'owner_id' => $owner,
            'title' => 'Neuer Chat',
            'created_at' => $now, 'updated_at' => $now, 'participants' => $participants,
            'shares' => [], 'messages' => initialMemoryMessages($owner, $starts, $path)]);
        return $id;
    });
}

// This opt-in runs only at creation, not on reload and not as a model-callable function.
function initialMemoryMessages(string $owner, array $starts, string $path): array
{
    $messages = [];
    foreach ($starts as $persona => $name) {
        $start = hrtime(true);
        // Same handler and serialization as memory_list; only the trigger differs.
        $result = executeChatTool(toolCatalog()['memory_list'], '{}', ['owner' => $owner, 'persona_id' => $persona]);
        $row = ['name' => 'memory_list_all_at_new_chat', 'arguments_json' => '{}', 'step' => 0,
            'label' => 'Memory-Liste beim Chatstart',
            'duration_ms' => (hrtime(true) - $start) / 1e6] + $result;
        $messages[] = ['id' => bin2hex(random_bytes(16)), 'role' => 'assistant', 'author_id' => $persona,
            'startup_persona' => $persona, 'nickname' => $name, 'content' => '', 'created_at' => chatTime(),
            'tool_activity' => storeToolRows($path, [$row])];
    }
    return $messages;
}

function editOwnedChat(array $account, string $owner, string $id, string $action): array
{
    if ($owner !== $account['id']) {
        throw new Problem('Chat nicht gefunden.', 404);
    }
    $path = chatPath($owner, $id);
    return locked($path . '.lock', static function () use ($path, $account, $action): array {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            throw new Problem('Chat nicht gefunden.', 404);
        }
        $chat = readJson($path);
        if (!chatAccess($chat, $account, '')['manage']) {
            throw new Problem('Chat nicht gefunden.', 404);
        }
        if ($action === 'delete_chat') {
            if (!unlink($path)) {
                throw new Problem('Der Chat konnte nicht gelöscht werden.', 500);
            }
            removeToolBlobs($path);
            return ['deleted' => true];
        }
        if ($action !== 'rename_chat') {
            throw new Problem('Unbekannte Aktion.', 400);
        }
        $title = trim(field('title', 640));
        if (!preg_match('/\A[^\p{Cc}\p{Zl}\p{Zp}]{1,160}\z/u', $title) || !preg_match('/\S/u', $title)) {
            throw new Problem('Bitte einen einzeiligen Titel mit 1 bis 160 Zeichen eingeben.', 422);
        }
        $chat['title'] = $title;
        $chat['title_edited'] = true;
        $chat['updated_at'] = utcNow();
        writeJson($path, $chat);
        return ['title' => $title];
    }, true);
}

function directChatAgentId(array $chat): ?string
{
    $participants = array_values(array_filter($chat['participants'], static fn(array $participant): bool =>
        $participant['type'] !== 'user' || $participant['id'] !== $chat['owner_id']));
    if (count($participants) !== 1 || $participants[0]['type'] !== 'agent') {
        return null;
    }
    foreach ($chat['shares'] ?? [] as $grant) {
        if ($grant['kind'] === 'guest') {
            return null;
        }
    }
    return $participants[0]['id'];
}

function chatMessageNickname(array $chat, array $message): string
{
    if (isset($message['nickname'])) {
        return $message['nickname'];
    }
    // Messages from version 1.1 did not store their human author's nickname.
    static $names;
    $names ??= array_column(readJson(CHAT1_DATA . '/users.json')['users'], 'username', 'id');
    return $names[$chat['owner_id']] ?? 'Teilnehmer';
}

function chatAgentIds(array $chat): array
{
    return array_column(array_filter($chat['participants'], static fn(array $p): bool => $p['type'] === 'agent'), 'id');
}

function turnBelongsTo(array $message, array $access): bool
{
    return $message['role'] === 'user' && $message['author_id'] === $access['id']
        && ($message['author_type'] ?? 'user') === $access['type'];
}

function unansweredAgents(array $chat, array $message): array
{
    $targets = $message['reply_agents'] ?? [];
    if (!isset($message['reply_agents'])
        && $message['id'] === ($chat['messages'][array_key_last($chat['messages'])]['id'] ?? null)) {
        $directAgent = directChatAgentId($chat);
        $targets = $directAgent === null ? [] : [$directAgent]; // A pending turn from before reply plans existed.
    }
    $answered = [];
    foreach ($chat['messages'] as $reply) {
        if ($reply['role'] === 'assistant' && ($reply['reply_to'] ?? null) === $message['id']) {
            $answered[] = $reply['author_id'];
        }
    }
    return array_values(array_intersect(array_diff($targets, $answered), chatAgentIds($chat)));
}

function pendingChatTurn(array $chat, array $access): ?string
{
    if (!$access['write']) {
        return null;
    }
    foreach (array_reverse(visibleChatMessages($chat, $access)) as $message) {
        if (turnBelongsTo($message, $access)) {
            return unansweredAgents($chat, $message) === [] ? null : $message['id'];
        }
    }
    return null;
}

function mentionedAgents(array $chat, array $agents, string $text, array $config): array
{
    $targets = [];
    foreach (chatAgentIds($chat) as $id) {
        $agent = findAgent($agents, $id);
        if ($agent !== null && agentAvailableForNewChat($agent, $config)
            && preg_match('~(?<![\p{L}\p{M}\p{N}_@])@' . preg_quote($agent['nickname'], '~') . '(?![\p{L}\p{M}\p{N}_])~iu', $text)) {
            $targets[] = $id;
        }
    }
    return $targets;
}

function replyContext(array $chat, array $access, string $turn, string $agentId, ?string $personaId = null): array
{
    $context = [];
    $passedTurn = false;
    $direct = directChatAgentId($chat) !== null;
    foreach (visibleChatMessages($chat, $access) as $message) {
        if (isset($message['startup_persona'])) {
            if ($message['startup_persona'] === $personaId) {
                $message['tool_activity'][0] = loadToolRow(chatPath($chat['owner_id'], $chat['id']), $message['tool_activity'][0]);
                $context[] = $message;
            }
            continue;
        }
        if (!$passedTurn || ($message['reply_to'] ?? null) === $turn) {
            $ownReply = $message['role'] === 'assistant' && $message['author_id'] === $agentId;
            $ownerMessage = $message['role'] === 'user' && $message['author_id'] === $chat['owner_id']
                && ($message['author_type'] ?? 'user') === 'user';
            if (!$ownReply && !($direct && $ownerMessage)) {
                $message['role'] = 'user';
                $message['content'] = '[' . ($message['nickname'] ?? 'Teilnehmer') . '] ' . $message['content'];
            }
            $context[] = $message;
        }
        $passedTurn = $passedTurn || $message['id'] === $turn;
    }
    return $context;
}

function sendTurn(?array $account, string $owner, string $chatId, string $share, bool $retry, array $config, ?callable $emit = null): void
{
    $path = chatPath($owner, $chatId);
    $turn = field('turn_id', 32);
    if (!preg_match('/\A[0-9a-f]{32}\z/', $turn)) {
        throw new Problem('Ungültige Nachrichten-ID.', 422);
    }
    $text = $retry ? '' : trim(field('message', 12000));
    $timezone = field('timezone', 128);
    if (!$retry && $text === '') {
        throw new Problem('Schreib zuerst eine Nachricht.', 422);
    }
    locked($path . '.lock', static function () use ($account, $owner, $share, $path, $text, $turn, $retry, $config, $emit, $timezone): void {
        $chat = readJson($path);
        $access = chatAccess($chat, $account, $share);
        if (!$access['write']) {
            throw new Problem('Diese Freigabe erlaubt nur Lesen.', 403);
        }
        // Use the chat owner's settings, even when a guest triggers a reply.
        $preferences = userSettings($owner);
        $agentList = $preferences['agents'] ?? [];
        $personas = array_column($preferences['personas'] ?? [], null, 'id');
        $messageIndex = array_search($turn, array_column($chat['messages'], 'id'), true);
        $saved = $chat['tool_turns'][$turn] ?? null;
        $decision = null;
        if (($_POST['action'] ?? '') === 'tool_decision') {
            if (!$access['manage']) {
                throw new Problem('Nur der Chat-Owner kann Tool-Aufrufe bestätigen.', 403);
            }
            $decision = field('decision', 8);
            if (!isset($saved['approval']) || !hash_equals($saved['approval']['id'], field('approval_id', 32))
                || !in_array($decision, ['allow','deny'], true)) {
                throw new Problem('Diese Freigabe ist nicht mehr offen.', 409);
            }
        } elseif (isset($saved['approval'])) {
            throw new Problem('Dieser Tool-Aufruf wartet auf die Entscheidung des Chat-Owners.', 409);
        }
        if ($retry) {
            $message = $messageIndex !== false ? $chat['messages'][$messageIndex] : null;
            if ($message === null || ($decision === null && !turnBelongsTo($message, $access)) || !messageInWindow($message, $access)) {
                throw new Problem('Diese Nachricht kann nicht erneut gesendet werden.', 404);
            }
            $targets = unansweredAgents($chat, $message);
            if ($saved !== null) {
                $writer = writerAccess($chat, $message);
                $agent = findAgent($agentList, $saved['agent']);
                if ($writer === null || !messageInWindow($message, $writer) || ($targets[0] ?? null) !== $saved['agent']
                    || !$agent || !agentAvailableForNewChat($agent, $config)
                    || $saved['binding'] !== toolBinding($agent, $personas, $writer)) {
                    // A stale request cannot be approved or forwarded to another model.
                    clearToolTurn($chat, $turn);
                    $chat['messages'][$messageIndex]['reply_agents'] = array_values(array_diff(
                        $message['reply_agents'] ?? [], [$saved['agent']]));
                    writeJson($path, $chat);
                    throw new Problem('Freigabe oder Agent geändert. Der offene Aufruf wurde verworfen.', 409);
                }
                $access = $writer;
                $timezone = $saved['timezone'];
            }
        } else {
            if ($messageIndex !== false) {
                return; // A resubmitted form never starts another inference.
            }
            $directAgent = directChatAgentId($chat);
            if ($directAgent !== null && pendingChatTurn($chat, $access) !== null) {
                throw new Problem('Für die letzte Nachricht fehlt noch eine Antwort. Bitte zuerst erneut versuchen.', 409);
            }
            if (count($chat['messages']) >= 400) {
                throw new Problem('Dieser Chat hat sein Limit erreicht. Bitte erstelle einen neuen Chat.', 422);
            }
            $targets = $directAgent === null ? mentionedAgents($chat, $agentList, $text, $config) : [$directAgent];
            if ($directAgent !== null) {
                $agent = findAgent($agentList, $directAgent);
                if ($agent === null || agentProblems($agent, $config) !== []) {
                    throw new Problem('Der Agent oder sein Endpunkt ist nicht mehr verfügbar.', 422);
                }
            }
            $message = ['id' => $turn, 'role' => 'user', 'author_id' => $access['id'], 'author_type' => $access['type'],
                'nickname' => $access['nickname'], 'content' => $text, 'created_at' => chatTime(),
                'reply_agents' => $targets];
            if (!messageInWindow($message, $access)) {
                $targets = $message['reply_agents'] = [];
            }
            if (!in_array('user', array_column($chat['messages'], 'role'), true) && empty($chat['title_edited'])) {
                preg_match('/^.{1,55}/us', preg_replace('/\s+/u', ' ', $text), $title);
                $chat['title'] = $title[0] ?? 'Neuer Chat';
            }
            $chat['messages'][] = $message;
            $chat['updated_at'] = $message['created_at'];
            writeJson($path, $chat);
        }
        foreach ($targets as $id) {
            $agent = findAgent($agentList, $id);
            if ($agent === null || agentProblems($agent, $config) !== []) {
                throw new Problem('Ein angesprochener Agent ist nicht mehr verfügbar.', 422);
            }
        }
        if ($emit !== null) {
            $first = findAgent($agentList, $targets[0] ?? '');
            $emit(['type' => 'start', 'nickname' => $first['nickname'] ?? '', 'message' => $retry ? null : $text,
                'created_at' => $message['created_at']]);
        }
        foreach ($targets as $position => $agentId) {
            $agent = findAgent($agentList, $agentId);
            $onDelta = null;
            $onTool = null;
            if ($emit !== null) {
                if ($position !== 0) {
                    $emit(['type' => 'reply', 'nickname' => $agent['nickname'], 'previous_created_at' => $chat['updated_at']]);
                }
                $onDelta = static function (string $delta) use ($emit): void {
                    // The preview starts with the first token; the saved reply uses its completion time.
                    static $firstChunk = true;
                    $event = ['type' => 'delta', 'text' => $delta];
                    if ($firstChunk) {
                        $event['created_at'] = chatTime();
                        $firstChunk = false;
                    }
                    $emit($event);
                };
                $onTool = static function (array $activity) use ($emit): void {
                    $emit(['type' => 'tool', 'activity' => $activity, 'created_at' => chatTime()]);
                };
            }
            $runtime = ['owner' => $owner, 'chat_path' => $path,
                'resume' => isset($saved['state']) ? loadToolState($path, $saved['state']) : null, 'decision' => $decision,
                'authorize' => authorizeTool($owner, $agent, $personas),
                'checkpoint' => toolCheckpoint($chat, $path, $turn, $agent, $personas, $message, $timezone)];
            $answer = complete($agent, replyContext($chat, $access, $turn, $agentId, $agent['persona_id'] ?? null), $config,
                $personas, $timezone, $onDelta, $onTool, $runtime);
            if (isset($answer['waiting'])) {
                return;
            }
            if (isset($answer['tool_activity'])) {
                $answer['tool_activity'] = storeToolRows($path, $answer['tool_activity']);
            }
            clearToolTurn($chat, $turn);
            $saved = $decision = null;
            $chat['messages'][] = ['id' => bin2hex(random_bytes(16)), 'role' => 'assistant', 'author_id' => $agentId,
                'nickname' => $agent['nickname'], 'created_at' => chatTime(), 'reply_to' => $turn] + $answer;
            $chat['updated_at'] = $chat['messages'][array_key_last($chat['messages'])]['created_at'];
            writeJson($path, $chat);
        }
    }, true);
}
