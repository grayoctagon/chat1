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

function saveAgent(string $user, array $config): void
{
    $id = field('agent_id', 32);
    $nickname = trim(field('nickname', 60));
    $endpoint = trim(field('endpoint', 1024));
    $model = trim(field('model', 160));
    $token = trim(field('api_token', 2048));
    $clearToken = field('clear_token') === '1';
    $effort = field('thinking_enabled') === '1' ? field('reasoning_effort', 12) : null;
    $limit = field('max_tokens_enabled') === '1'
        ? filter_var(field('max_tokens', 8), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8192]])
        : null;
    if ($nickname === '' || $model === '' || field('protocol') !== 'openai'
        || preg_match('/[\x00-\x1f\x7f]/', $nickname . $model)
        || preg_match('/[\x00-\x20\x7f]/', $token)) {
        throw new Problem('Nickname, Protokoll, Modell oder API-Token sind ungültig.', 422);
    }
    if (!allowedEndpoint($endpoint, $config)) {
        throw new Problem('Die Endpunkt-URL ist nicht freigegeben. Bitte eine freigegebene URL wählen.', 422);
    }
    if (($effort !== null && !in_array($effort, ['low', 'medium', 'high'], true)) || $limit === false) {
        throw new Problem('Thinking-Level oder Tokenlimit sind ungültig.', 422);
    }
    updateAgents($user, static function (array $agents) use ($id, $nickname, $endpoint, $model, $token, $clearToken, $effort, $limit): array {
        $previous = $id !== '' ? findAgent($agents, $id) : null;
        if ($id !== '' && $previous === null) {
            throw new Problem('Agent nicht gefunden.', 404);
        }
        if ($previous === null && count($agents) >= 30) {
            throw new Problem('Es sind höchstens 30 Agenten pro Konto möglich.', 422);
        }
        $settings = ['id' => $previous['id'] ?? bin2hex(random_bytes(16)), 'protocol' => 'openai',
            'nickname' => $nickname, 'endpoint' => $endpoint, 'model' => $model,
            'api_token' => $token !== '' ? $token : (($previous['endpoint'] ?? null) === $endpoint && !$clearToken ? $previous['api_token'] : ''),
            'reasoning_effort' => $effort, 'max_tokens' => $limit];
        if ($previous === null) {
            $agents[] = $settings;
        } else {
            foreach ($agents as &$agent) {
                if ($agent['id'] === $id) {
                    $agent = $settings;
                    break;
                }
            }
        }
        return $agents;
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
    if (!allowedEndpoint($agent['endpoint'], $config)) {
        throw new Problem('Der Endpunkt dieses Agenten ist nicht mehr freigegeben.', 422);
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
        'max_tokens' => $agent['max_tokens'] ?? 2048];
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
