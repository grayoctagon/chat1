<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function agents(string $user): array
{
    return readJson(userDir($user) . '/user-settings.json')['settings']['agents'] ?? [];
}

function findAgent(array $agents, string $id): ?array
{
    foreach ($agents as $agent) {
        if ($agent['id'] === $id) {
            return $agent;
        }
    }
    return null;
}

function allowedEndpoint(string $url, array $config): bool
{
    // Match the exact completion URL, including its path; registered users cannot add allowlist entries.
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])) {
        return false;
    }
    $loopback = in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true);
    return ($parts['scheme'] === 'https' || ($loopback && $parts['scheme'] === 'http'))
        && in_array($url, $config['allowed_agent_endpoints'] ?? [], true);
}

function tokenLimit(string|int $value): int|false
{
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8192]]);
}

function agentProblems(array $agent, array $config): array
{
    $problems = [];
    if ($agent['nickname'] === '' || $agent['model'] === '' || preg_match('/[\x00-\x1f\x7f]/', $agent['nickname'] . $agent['model'])) {
        $problems[] = 'Nickname und Modell müssen gültig und ausgefüllt sein.';
    }
    if ($agent['protocol'] !== 'openai') {
        $problems[] = 'Bitte das unterstützte Protokoll wählen.';
    }
    if (!allowedEndpoint($agent['endpoint'], $config)) {
        $problems[] = 'Eine freigegebene Endpunkt-URL ist erforderlich.';
    }
    if (preg_match('/[\x00-\x20\x7f]/', $agent['api_token'])) {
        $problems[] = 'Der API-Token darf keine Leer- oder Steuerzeichen enthalten.';
    }
    $effort = $agent['reasoning_effort'];
    $limit = $agent['max_tokens'];
    if (($effort !== null && !in_array($effort, ['low', 'medium', 'high'], true))
        || ($limit !== null && tokenLimit($limit) === false)) {
        $problems[] = 'Thinking-Level oder Tokenlimit sind ungültig.';
    }
    return $problems;
}

function agentAvailableForNewChat(array $agent, array $config): bool
{
    // Existing agents without the new flag remain available if their settings are usable.
    return !($agent['is_draft'] ?? false) && agentProblems($agent, $config) === [];
}

function createAgent(string $user): string
{
    $id = bin2hex(random_bytes(16));
    updateAgents($user, static function (array $agents) use ($id): array {
        if (count($agents) >= 30) {
            throw new Problem('Es sind höchstens 30 Agenten pro Konto möglich.', 422);
        }
        $agents[] = ['id' => $id, 'is_draft' => true, 'protocol' => 'openai',
            'nickname' => '', 'endpoint' => '', 'model' => '', 'api_token' => '',
            'reasoning_effort' => null, 'max_tokens' => null];
        return $agents;
    });
    return $id;
}

function saveAgent(string $user, string $id, array $config): void
{
    $token = trim(field('api_token', 2048));
    $clearToken = field('clear_token') === '1';
    $keepDraft = field('is_draft', 1) === '1';
    $limit = field('max_tokens_enabled') === '1' ? trim(field('max_tokens', 8)) : null;
    $settings = ['id' => $id, 'protocol' => field('protocol', 24),
        'nickname' => trim(field('nickname', 60)), 'endpoint' => trim(field('endpoint', 1024)),
        'model' => trim(field('model', 160)),
        'reasoning_effort' => field('thinking_enabled') === '1' ? field('reasoning_effort', 12) : null,
        'max_tokens' => $limit === null ? null : (tokenLimit($limit) ?: $limit)];
    updateAgents($user, static function (array $agents) use ($settings, $token, $clearToken, $keepDraft, $config): array {
        foreach ($agents as &$agent) {
            if ($agent['id'] !== $settings['id']) {
                continue;
            }
            // Never reuse a stored credential at a changed endpoint.
            $settings['api_token'] = $token !== '' ? $token
                : ($agent['endpoint'] === $settings['endpoint'] && !$clearToken ? $agent['api_token'] : '');
            $settings['is_draft'] = $keepDraft || agentProblems($settings, $config) !== [];
            $agent = $settings;
            return $agents;
        }
        throw new Problem('Agent nicht gefunden.', 404);
    });
}

function deleteAgent(string $user, string $id): void
{
    updateAgents($user, static function (array $agents) use ($id): array {
        $remaining = array_filter($agents, static fn(array $agent): bool => $agent['id'] !== $id);
        if (count($remaining) === count($agents)) {
            throw new Problem('Agent nicht gefunden.', 404);
        }
        return array_values($remaining);
    });
}

function updateAgents(string $user, callable $update): void
{
    $dir = userDir($user);
    locked($dir . '/settings.lock', static function () use ($dir, $update): void {
        $file = $dir . '/user-settings.json';
        $data = readJson($file);
        $data['settings']['agents'] = $update($data['settings']['agents'] ?? []);
        writeJson($file, $data);
    });
}

function complete(array $agent, array $messages, array $config): string
{
    if (agentProblems($agent, $config) !== []) {
        throw new Problem('Die Einstellungen dieses Agenten sind nicht vollständig oder nicht freigegeben.', 422);
    }
    $context = [];
    $bytes = 0;
    foreach (array_reverse(array_slice($messages, -30)) as $message) {
        $bytes += strlen($message['content']);
        if ($bytes > 96000) {
            break;
        }
        $context[] = ['role' => $message['role'], 'content' => $message['content']];
    }
    $payload = ['model' => $agent['model'], 'messages' => array_reverse($context), 'stream' => false,
        'max_tokens' => (int) ($agent['max_tokens'] ?? 2048)];
    if ($agent['reasoning_effort'] !== null) {
        $payload['reasoning_effort'] = $agent['reasoning_effort'];
    }
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'Connection: close'];
    if ($agent['api_token'] !== '') {
        $headers[] = 'Authorization: Bearer ' . $agent['api_token'];
    }
    $options = stream_context_create(['http' => ['method' => 'POST', 'header' => $headers,
        'content' => json_encode($payload, JSON_THROW_ON_ERROR), 'follow_location' => 0,
        'timeout' => 40.0, 'ignore_errors' => true]]);
    $result = @file_get_contents($agent['endpoint'], false, $options, 0, 1048577);
    $status = $http_response_header[0] ?? '';
    if ($result === false || strlen($result) > 1048576 || !preg_match('~^HTTP/\S+ 2\d\d\b~', $status)) {
        throw new Problem('Der Modellserver ist nicht erreichbar oder hat einen Fehler gemeldet. Du kannst dieselbe Nachricht erneut versuchen.', 502);
    }
    $response = json_decode($result, true, 64);
    $answer = $response['choices'][0]['message']['content'] ?? null;
    if (!is_string($answer) || trim($answer) === '' || strlen($answer) > 80000) {
        throw new Problem('Der Modellserver hat keine verwendbare Textantwort geliefert.', 502);
    }
    return trim($answer);
}
