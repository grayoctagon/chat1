<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

// Rebuild the context with the original writer's visibility, never the approving owner's.
function writerAccess(array $chat, array $message): ?array
{
    $id = $message['author_id'];
    if (($message['author_type'] ?? 'user') === 'guest') {
        $grant = $chat['shares'][$id] ?? null;
        return ($grant['kind'] ?? '') === 'guest' ? $grant['window'] : null;
    }
    foreach ($chat['participants'] as $participant) {
        if ($participant['type'] === 'user' && $participant['id'] === $id) {
            return $participant['window'] ?? [];
        }
    }
    return null;
}

function toolBinding(array $agent, array $personas, array $window): string
{
    // Do not store API credentials or system prompts in the chat.
    $persona = $personas[$agent['persona_id'] ?? ''] ?? [];
    return hash('sha256', json_encode([$agent['id'], $agent['protocol'], $agent['endpoint'],
        $agent['model'], $agent['persona_id'] ?? '', $persona, $window], JSON_THROW_ON_ERROR));
}

// Settings may change while a model is generating. Keep the final check and local
// handler together, without holding the settings lock during a model request.
function authorizeTool(string $owner, array $agent, array $personas): Closure
{
    $binding = toolBinding($agent, $personas, []);
    return static function (callable $execute) use ($owner, $agent, $binding): array {
        return locked(userDir($owner) . '/settings.lock', static function () use ($owner, $agent, $binding, $execute): array {
            $settings = userSettings($owner);
            $current = findAgent($settings['agents'] ?? [], $agent['id']);
            $personas = array_column($settings['personas'] ?? [], null, 'id');
            if (!$current || !empty($current['is_draft']) || toolBinding($current, $personas, []) !== $binding) {
                throw new Problem('Die Tool-Berechtigungen haben sich geändert. Bitte erneut versuchen.', 409);
            }
            return $execute();
        });
    };
}

function toolCheckpoint(array &$chat, string $path, string $turn, array $agent, array $personas,
    array $message, string $timezone): Closure
{
    $binding = toolBinding($agent, $personas, writerAccess($chat, $message) ?? []);
    return static function (array $state, ?array $row) use (&$chat, $path, $turn, $agent, $binding, $message, $timezone): void {
        $saved = ['agent' => $agent['id'], 'binding' => $binding, 'timezone' => $timezone, 'state' => storeToolState($path, $state)];
        if ($row !== null) {
            $saved['approval'] = [
                'id' => bin2hex(random_bytes(16)), 'turn' => $turn, 'agent' => $agent['nickname'],
                'writer' => $message['nickname'] ?? 'Teilnehmer', 'request' => $row + ['status' => 'pending'],
            ];
        }
        $chat['tool_turns'][$turn] = $saved;
        writeJson($path, $chat);
    };
}

// Only the owner sees undecided arguments. Never expose continuation data in polling responses.
function chatApprovals(array $chat, array $access): array
{
    $approvals = [];
    if ($access['manage']) {
        foreach ($chat['tool_turns'] ?? [] as $saved) {
            if (isset($saved['approval'])) {
                $item = $saved['approval'];
                $item['request'] = toolActivityView($item['request']);
                $approvals[] = $item;
            }
        }
    }
    return $approvals;
}

function clearToolTurn(array &$chat, string $turn): void
{
    unset($chat['tool_turns'][$turn]);
    if (empty($chat['tool_turns'])) {
        unset($chat['tool_turns']);
    }
}
