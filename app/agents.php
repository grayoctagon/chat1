<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function agents(string $user): array
{
    return userSettings($user)['agents'] ?? [];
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

function isPublicModelAddress(string $address): bool
{
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
        return false;
    }
    $packed = inet_pton($address);
    if (strlen($packed) === 4) {
        return ord($packed[0]) < 224; // Never use multicast addresses.
    }
    // Global unicast only; exclude 6to4 and other translation ranges outside 2000::/3.
    return (ord($packed[0]) & 0xe0) === 0x20 && !str_starts_with($packed, "\x20\x02");
}

function modelEndpoint(string $url, array $config): ?array
{
    if (preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')
        || !filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['host'], $parts['scheme'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return null;
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower(trim($parts['host'], '[]'));
    $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || !in_array($scheme, ['http', 'https'], true)) {
        return null;
    }
    $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
    $loopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    if ($loopback) {
        if (!in_array($url, $config['allowed_agent_endpoints'] ?? [], true)) {
            return null;
        }
    } elseif ($scheme !== 'https' || ($literal && !isPublicModelAddress($host))) {
        return null;
    }
    $authority = $parts['host'] . (isset($parts['port']) ? ':' . $port : '');
    $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    return ['scheme' => $scheme, 'host' => $host, 'port' => $port,
        'authority' => $authority, 'path' => $path, 'literal' => $literal, 'loopback' => $loopback];
}

function modelConnection(array $endpoint): string
{
    $host = $endpoint['host'];
    if ($endpoint['loopback']) {
        $address = $host === 'localhost' ? '127.0.0.1' : $host;
    } elseif ($endpoint['literal']) {
        $address = $host;
    } else {
        $address = null;
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $answer) {
            $candidate = $answer['ip'] ?? $answer['ipv6'] ?? '';
            if (isPublicModelAddress($candidate)) {
                $address = $candidate;
                if (isset($answer['ip'])) {
                    break; // Prefer IPv4 where the provider offers both.
                }
            }
        }
        if ($address === null) {
            throw new Problem('Die Endpunkt-Domain hat keine erreichbare öffentliche Adresse.', 422);
        }
    }
    // Use the verified address without another DNS lookup. The HTTP and TLS host stay unchanged.
    $socketHost = str_contains($address, ':') ? '[' . $address . ']' : $address;
    return $endpoint['scheme'] . '://' . $socketHost . ':' . $endpoint['port'] . $endpoint['path'];
}

function openModelResponse(array $endpoint, string $token, float $timeout, ?string $payload, string $accept): array
{
    $connection = modelConnection($endpoint);
    $headers = ['Accept: ' . $accept, 'Connection: close', 'Host: ' . $endpoint['authority']];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $http = ['method' => 'GET', 'follow_location' => 0, 'timeout' => $timeout, 'ignore_errors' => true];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $http['method'] = 'POST';
        $http['content'] = $payload;
    }
    $http['header'] = $headers;
    $options = stream_context_create(['http' => $http,
        'ssl' => ['peer_name' => $endpoint['host'], 'verify_peer' => true, 'verify_peer_name' => true]]);
    $stream = @fopen($connection, 'rb', false, $options);
    preg_match('~^HTTP/\S+ (\d{3})\b~', $http_response_header[0] ?? '', $status);
    $contentType = '';
    foreach ($http_response_header ?? [] as $header) {
        if (stripos($header, 'Content-Type:') === 0) {
            $contentType = strtolower(trim(explode(';', substr($header, 13), 2)[0]));
        }
    }
    return [(int) ($status[1] ?? 0), $stream, $contentType];
}

function modelRequest(array $endpoint, string $token, float $timeout, ?string $payload = null, int $maxBytes = 1048576): array
{
    [$status, $stream] = openModelResponse($endpoint, $token, $timeout, $payload, 'application/json');
    if ($stream === false) {
        return [$status, null];
    }
    try {
        $result = stream_get_contents($stream, $maxBytes + 1);
    } finally {
        fclose($stream);
    }
    return [$status, $result !== false && strlen($result) <= $maxBytes ? $result : null];
}

const OPENAI_ENDPOINTS = [
    'openai' => 'https://api.openai.com/v1/chat/completions',
    'responses' => 'https://api.openai.com/v1/responses',
];

function canKeepAgentToken(string $old, string $new): bool
{
    // A protocol change does not authorize sending a key to another provider or arbitrary path.
    return $old === $new || (in_array($old, OPENAI_ENDPOINTS, true) && in_array($new, OPENAI_ENDPOINTS, true));
}

function discoverAgentModels(string $user, array $config): array
{
    $agent = findAgent(agents($user), field('agent_id', 32));
    if ($agent === null) {
        throw new Problem('Agent nicht gefunden.', 404);
    }
    $url = trim(field('endpoint', 1024));
    $endpoint = modelEndpoint($url, $config);
    if ($endpoint === null) {
        throw new Problem('Bitte zuerst eine gültige Endpunkt-URL eingeben.', 422);
    }

    // Validate the configured chat URL first, then change only its final route.
    // This also permits /models on a trusted local server without widening its allowlist.
    [$path, $query] = array_pad(explode('?', $endpoint['path'], 2), 2, null);
    $modelsPath = preg_replace('~/(?:chat/completions|responses)/?$~D', '/models', $path, 1, $replacements);
    if ($replacements !== 1) {
        throw new Problem('Aus dieser URL lässt sich keine Modellliste ableiten. Die URL sollte auf /chat/completions oder /responses enden.', 422);
    }
    $endpoint['path'] = $modelsPath . ($query !== null ? '?' . $query : '');

    $token = trim(field('api_token', 2048));
    if ($token === '' && canKeepAgentToken($agent['endpoint'], $url) && field('clear_token', 1) !== '1') {
        $token = $agent['api_token'];
    }
    if (preg_match('/[\x00-\x20\x7f]/', $token)) {
        throw new Problem('Der API-Token darf keine Leer- oder Steuerzeichen enthalten.', 422);
    }

    [$status, $result] = modelRequest($endpoint, $token, 8.0, maxBytes: 4194304);
    if ($status === 401 || $status === 403) {
        throw new Problem('Der Anbieter verweigert den Zugriff auf die Modellliste. Bitte API-Token prüfen.', 502);
    }
    if ($status === 404 || $status === 405) {
        throw new Problem('Der Anbieter stellt unter dieser URL keine /models-Liste bereit.', 502);
    }
    if ($status < 200 || $status >= 300 || $result === null) {
        throw new Problem('Die Modellliste konnte nicht geladen werden. Bitte Endpunkt prüfen und erneut versuchen.', 502);
    }
    $response = json_decode($result, true, 64);
    if (!is_array($response['data'] ?? null) || !array_is_list($response['data'])) {
        throw new Problem('Der Anbieter hat keine verwendbare Modellliste geliefert.', 502);
    }

    $officialOpenAi = $endpoint['host'] === 'api.openai.com' && $endpoint['port'] === 443 && $modelsPath === '/v1/models';
    // Published Standard text rates in USD per million tokens, short context, 2026-12-13.
    // See the OpenAI pricing page and individual model docs; match exact model IDs only.
    $openAiPrices = $officialOpenAi ? [
        'gpt-6.3-astra' => [8.00, 40.00],
        'gpt-6.2-sol' => [2.00, 10.00],
        'gpt-6.1-terra' => [1.00, 5.00],
        'gpt-6-luna' => [0.10, 0.50],
        'gpt-5.5' => [5.00, 30.00],
        'gpt-5.4' => [2.50, 15.00],
        'gpt-5.4-mini' => [0.75, 4.50],
        'gpt-5.4-nano' => [0.20, 1.25],
        'gpt-5.2' => [1.75, 14.00],
        'gpt-5-mini' => [0.25, 2.00],
        'gpt-4.1' => [2.00, 8.00],
        'chat-latest' => [5.00, 30.00],
    ] : [];
    $models = [];
    foreach ($response['data'] as $model) {
        $id = $model['id'] ?? null;
        if (!is_string($id) || $id === '' || strlen($id) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $id)) {
            continue;
        }
        // Pricing is optional. Compatible providers may return OpenRouter-style USD rates per token.
        $pricing = $model['pricing'] ?? null;
        [$input, $output] = $openAiPrices[$id] ?? [
            pricePerMillion($pricing['prompt'] ?? null, $pricing['currency'] ?? 'USD'),
            pricePerMillion($pricing['completion'] ?? null, $pricing['currency'] ?? 'USD'),
        ];
        $models[$id] = ['id' => $id, 'input' => $input, 'output' => $output];
    }
    uksort($models, 'strnatcasecmp');
    return ['models' => array_values($models), 'openai' => $officialOpenAi];
}

function pricePerMillion(mixed $rate, mixed $currency): ?float
{
    if (!is_string($currency) || strcasecmp($currency, 'USD') !== 0 || !is_numeric($rate)) {
        return null;
    }
    $price = (float) $rate * 1000000;
    return is_finite($price) && $price >= 0 ? $price : null;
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
    if (!isset(OPENAI_ENDPOINTS[$agent['protocol']])) {
        $problems[] = 'Bitte ein unterstütztes Protokoll wählen.';
    }
    if (modelEndpoint($agent['endpoint'], $config) === null) {
        $problems[] = 'Bitte eine öffentliche HTTPS-Endpunkt-URL oder einen eingetragenen lokalen Endpunkt angeben.';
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

function createAgent(string $user, ?string $copyFrom = null, string $timezone = 'Europe/Vienna'): string
{
    $id = bin2hex(random_bytes(16));
    updateUserSettings($user, static function (array &$settings) use ($id, $copyFrom, $timezone): void {
        if (count($settings['agents'] ?? []) >= 30) {
            throw new Problem('Es sind höchstens 30 Agenten pro Konto möglich.', 422);
        }
        if ($copyFrom !== null) {
            // Copy stored settings under the account lock, including the token and persona reference.
            $copy = findAgent($settings['agents'] ?? [], $copyFrom) ?? throw new Problem('Agent nicht gefunden.', 404);
            $date = (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('Y-m-d');
            $copy['id'] = $id;
            $name = $copy['nickname'] !== '' ? $copy['nickname'] : 'Agent ohne Namen';
            $copy['nickname'] = $name . ' (Kopie vom ' . $date . ')';
            $settings['agents'][] = $copy;
            return;
        }
        $settings['agents'][] = ['id' => $id, 'is_draft' => true, 'protocol' => 'openai',
            'nickname' => '', 'endpoint' => '', 'model' => '', 'api_token' => '',
            'persona_id' => null, 'system_prompt' => '',
            'reasoning_effort' => null, 'max_tokens' => null];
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
        'endpoint' => trim(field('endpoint', 1024)),
        'model' => trim(field('model', 160)),
        'reasoning_effort' => field('thinking_enabled') === '1' ? field('reasoning_effort', 12) : null,
        'max_tokens' => $limit === null ? null : (tokenLimit($limit) ?: $limit)];
    $personaId = isset($_POST['persona_id']) ? field('persona_id', 32) : null;
    updateUserSettings($user, static function (array &$preferences) use (
        $settings, $token, $clearToken, $keepDraft, $config, $personaId
    ): void {
        foreach ($preferences['agents'] ?? [] as $key => $agent) {
            if ($agent['id'] !== $settings['id']) {
                continue;
            }
            // A generated copy suffix can take the saved name beyond the normal limit.
            $settings['nickname'] = trim(field('nickname', max(60, strlen($agent['nickname']))));
            // An older form may not contain the new fields; an explicit empty value clears one.
            $selected = $personaId ?? $agent['persona_id'] ?? '';
            if ($selected !== '' && !in_array($selected, array_column($preferences['personas'] ?? [], 'id'), true)) {
                throw new Problem('Die gewählte Persona ist nicht mehr verfügbar. Bitte erneut auswählen.', 422);
            }
            $settings['persona_id'] = $selected === '' ? null : $selected;
            // Keep the inactive prompt intact, even if an old form submits both fields.
            $settings['system_prompt'] = $selected === '' && isset($_POST['system_prompt'])
                ? promptInput() : ($agent['system_prompt'] ?? '');
            $settings['api_token'] = $token !== '' ? $token
                : (canKeepAgentToken($agent['endpoint'], $settings['endpoint']) && !$clearToken ? $agent['api_token'] : '');
            $settings['is_draft'] = $keepDraft || agentProblems($settings, $config) !== [];
            $preferences['agents'][$key] = $settings;
            return;
        }
        throw new Problem('Agent nicht gefunden.', 404);
    });
}

function deleteAgent(string $user, string $id): void
{
    updateUserSettings($user, static function (array &$settings) use ($id): void {
        $agents = $settings['agents'] ?? [];
        $remaining = array_filter($agents, static fn(array $agent): bool => $agent['id'] !== $id);
        if (count($remaining) === count($agents)) {
            throw new Problem('Agent nicht gefunden.', 404);
        }
        $settings['agents'] = array_values($remaining);
    });
}

/**
 * Reconstruct completed tool pairs, not executable requests. Only our own replies
 * have role assistant here: replyContext already applied visibility and authorship.
 * A local, stable call ID works even for old chats and protocol changes.
 */
function historyPair(array $row, string $id, bool $responses): array
{
    // Hosted searches have no function arguments. Their recorded action (including
    // queries or URL) is in the result. The historical alias is never registered.
    $arguments = $row['arguments_json'];
    if ($arguments === 'null') {
        $arguments = '{}';
    }
    $fn = ['name' => $row['name'], 'arguments' => $arguments];
    if ($responses) {
        return [
            ['type' => 'function_call', 'call_id' => $id] + $fn,
            ['type' => 'function_call_output', 'call_id' => $id, 'output' => $row['result_json']],
        ];
    }
    return [
        ['role' => 'assistant', 'content' => null, 'tool_calls' => [
            ['type' => 'function', 'id' => $id, 'function' => $fn]]],
        ['role' => 'tool', 'tool_call_id' => $id, 'content' => $row['result_json']],
    ];
}

function modelHistory(array $messages, bool $responses, ?string $path): array
{
    $context = [];
    $remaining = 96000;
    // Build newest first. Include a call and its result together or neither.
    foreach (array_reverse(array_slice($messages, -30)) as $message) {
        $startup = isset($message['startup_persona']);
        if (!$startup) {
            $remaining -= strlen($message['content']);
            if ($remaining < 0) {
                break;
            }
            $context[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        if ($message['role'] !== 'assistant') {
            continue;
        }
        foreach (array_reverse($message['tool_activity'] ?? [], true) as $index => $row) {
            if (!isset($row['arguments_json'])) {
                $row = legacyToolActivity($row);
            }
            $cost = strlen($row['name']) + strlen($row['arguments_json']);
            if (!$startup && $remaining < $cost) {
                continue;
            }
            if (isset($row['result_ref']) && $path !== null) {
                try {
                    $row = loadToolRow($path, $row);
                } catch (Problem) {
                    // A missing archive must not block a new message or trigger a new fetch.
                }
            }
            $row['result_json'] ??= '{"history_result_omitted":"unavailable"}';
            // Keep the existing startup memory behavior. Never truncate JSON or
            // discard the latest question to fit an oversized historical result.
            if (!$startup) {
                if ($cost + strlen($row['result_json']) > $remaining) {
                    $row['result_json'] = json_encode(['history_result_omitted' => 'context_limit',
                        'original_status' => $row['status']], JSON_THROW_ON_ERROR);
                }
                $cost += strlen($row['result_json']);
                if ($cost > $remaining) {
                    continue;
                }
                $remaining -= $cost;
            }
            $id = 'call_' . $message['id'] . ($startup ? '' : '_' . $index);
            [$call, $output] = historyPair($row, $id, $responses);
            $context[] = $output;
            $context[] = $call;
        }
    }
    return array_reverse($context);
}

function complete(array $agent, array $messages, array $config, array $personas, string $timezone,
    ?callable $onDelta, ?callable $onTool, array $runtime = []): array
{
    if (agentProblems($agent, $config) !== []) {
        throw new Problem('Die Einstellungen dieses Agenten sind nicht vollständig oder nicht freigegeben.', 422);
    }
    $messages = modelHistory($messages, $agent['protocol'] === 'responses', $runtime['chat_path'] ?? null);
    $prompt = agentSystemPrompt($agent, $personas);
    $endpoint = modelEndpoint($agent['endpoint'], $config);
    if ($agent['protocol'] === 'responses') {
        $payload = responsesPayload($agent, $messages, $prompt, $onDelta !== null);
    } else {
        if ($prompt !== '') {
            array_unshift($messages, ['role' => 'system', 'content' => $prompt]);
        }
        $payload = ['model' => $agent['model'], 'messages' => $messages, 'stream' => $onDelta !== null];
        if ($agent['max_tokens'] !== null) {
            $limitField = $endpoint['host'] === 'api.openai.com' ? 'max_completion_tokens' : 'max_tokens';
            $payload[$limitField] = (int) $agent['max_tokens'];
        }
        if ($agent['reasoning_effort'] !== null) {
            $payload['reasoning_effort'] = $agent['reasoning_effort'];
        }
    }
    $context = ['timezone' => $timezone, 'default_timezone' => $config['timezone'] ?? 'UTC',
        'persona_id' => $agent['persona_id'] ?? ''] + $runtime;
    $request = static fn(array $body, ?callable $delta, ?callable $progress): array =>
        requestModelRound($endpoint, $agent['api_token'], $body, $delta, $progress);
    return toolConversation($payload, agentTools($agent, $personas), $context, $request, $onDelta, $onTool);
}

function requestModelRound(array $endpoint, string $token, array $payload, ?callable $onDelta, ?callable $progress = null): array
{
    if ($onDelta !== null) {
        return streamCompletion($endpoint, $token, $payload, $onDelta, $progress);
    }
    [$status, $result] = modelRequest($endpoint, $token, 40.0, json_encode($payload, JSON_THROW_ON_ERROR));
    return parseModelResponse($status, json_decode($result ?? '', true, 64), $payload);
}

function streamCompletion(array $endpoint, string $token, array $payload, callable $onDelta, ?callable $progress = null): array
{
    $request = json_encode($payload, JSON_THROW_ON_ERROR);
    [$status, $stream, $contentType] = openModelResponse($endpoint, $token, 40.0, $request, 'text/event-stream, application/json');
    if ($stream === false) {
        throw new Problem('Der Modellserver ist nicht erreichbar. Du kannst dieselbe Nachricht erneut versuchen.', 502);
    }
    try {
        if ($status >= 200 && $status < 300 && $contentType === 'text/event-stream') {
            return isset($payload['input'])
                ? readResponsesStream($stream, $onDelta, $progress) : readCompletionStream($stream, $onDelta);
        }
        // Some compatible servers return ordinary JSON even when asked to stream.
        $result = stream_get_contents($stream, 1048577);
    } finally {
        fclose($stream);
    }
    $response = $result !== false && strlen($result) <= 1048576 ? json_decode($result, true, 64) : null;
    if (in_array($status, [400, 422], true) && ($response['error']['param'] ?? null) === 'stream') {
        // Only retry a request explicitly rejected before generation for this parameter.
        $payload['stream'] = false;
        [$status, $result] = modelRequest($endpoint, $token, 40.0, json_encode($payload, JSON_THROW_ON_ERROR));
        $response = json_decode($result ?? '', true, 64);
    }
    $round = parseModelResponse($status, $response, $payload);
    if ($round['content'] !== '') {
        $onDelta($round['content']);
    }
    return $round;
}

function parseModelResponse(int $status, mixed $response, array $payload): array
{
    // Suggest the compatible protocol without changing the model settings or exposing raw provider errors.
    $error = $response['error'] ?? null;
    if ($status === 400 && isset($payload['messages'], $payload['tools'])
        && ($error['param'] ?? null) === 'reasoning_effort' && is_string($error['message'] ?? null)
        && str_contains($error['message'], '/v1/responses')) {
        throw new Problem('Dieses Modell unterstützt Tools mit dem gewählten Thinking-Level nicht über Chat Completions. '
            . 'Wähle beim Agenten das Protokoll „OpenAI – Responses API“.', 502);
    }
    if (in_array($status, [400, 422], true) && (isset($payload['web_search_options'])
        || in_array('web_search', array_column($payload['tools'] ?? [], 'type'), true))) {
        throw new Problem('OpenAI hat die Anfrage mit Websuche abgelehnt. Bitte Modell, Protokoll und Tool-Kombination prüfen.', 502);
    }
    if ($status < 200 || $status >= 300 || !is_array($response)) {
        throw new Problem('Der Modellserver hat keine nutzbare Antwort geliefert. Du kannst dieselbe Nachricht erneut versuchen.', 502);
    }
    if (isset($payload['input'])) {
        return responsesRound($response);
    }
    $choice = $response['choices'][0] ?? [];
    $message = $choice['message'] ?? [];
    $round = modelRound($message['content'] ?? '', $message['tool_calls'] ?? [], $choice['finish_reason'] ?? null);
    return chatSearchRound($round, $message['annotations'] ?? [], $message['content'] ?? '');
}

const MAX_TOOL_CALLS = 6;

// Keep only the protocol fields needed for the next request, never arbitrary provider data.
function modelRound(mixed $text, mixed $calls, mixed $finish): array
{
    if (!is_string($text) || strlen($text) > 80000 || !is_array($calls) || !array_is_list($calls)
        || count($calls) > MAX_TOOL_CALLS || ($finish === 'tool_calls' && !$calls)
        || ($calls && !in_array($finish, ['tool_calls', 'stop', null], true))) {
        throw new Problem('Der Modellserver hat eine unvollständige Antwort geliefert.', 502);
    }
    $normalized = [];
    foreach ($calls as $call) {
        $id = $call['id'] ?? null;
        $name = $call['function']['name'] ?? null;
        $args = $call['function']['arguments'] ?? null;
        if (($call['type'] ?? null) !== 'function' || !is_string($id) || !preg_match('/\A[!-~]{1,256}\z/', $id)
            || isset($normalized[$id]) || !is_string($name) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $name)
            || !is_string($args) || strlen($args) > 16384) {
            throw new Problem('Der Modellserver hat einen ungültigen Tool-Aufruf geliefert.', 502);
        }
        $normalized[$id] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $args]];
    }
    return ['content' => $calls ? $text : completionText($text), 'tool_calls' => array_values($normalized)];
}

// Chunks from parallel calls can be interleaved. Never execute a partial call.
function collectToolDeltas(array &$calls, mixed $parts): void
{
    if (!is_array($parts) || !array_is_list($parts)) {
        throw new Problem('Ungültige Tool-Daten im Stream.', 502);
    }
    foreach ($parts as $part) {
        $index = $part['index'] ?? null;
        $fn = $part['function'] ?? [];
        if (!is_int($index) || $index < 0 || $index >= MAX_TOOL_CALLS || !is_array($fn)
            || ($part['type'] ?? 'function') !== 'function' || !is_string($part['id'] ?? '')
            || !is_string($fn['name'] ?? '') || !is_string($fn['arguments'] ?? '')) {
            throw new Problem('Ungültiges Tool-Fragment im Stream.', 502);
        }
        $calls[$index] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
        $calls[$index]['id'] .= $part['id'] ?? '';
        $calls[$index]['function']['name'] .= $fn['name'] ?? '';
        $calls[$index]['function']['arguments'] .= $fn['arguments'] ?? '';
    }
}

/** @param resource $stream */
function modelStreamEvents($stream): Generator
{
    $data = [];
    $bytes = 0;
    while (($line = fgets($stream, 1048577)) !== false) {
        $bytes += strlen($line);
        if ($bytes > 4194304 || !str_ends_with($line, "\n")) {
            break;
        }
        $line = rtrim($line, "\r\n");
        if (str_starts_with($line, 'data:')) {
            $data[] = ltrim(substr($line, 5), ' ');
        }
        if ($line !== '' || $data === []) {
            continue;
        }
        $event = implode("\n", $data);
        $data = [];
        if ($event === '[DONE]') {
            yield null;
            return;
        }
        $chunk = json_decode($event, true, 64);
        if (!is_array($chunk) || isset($chunk['error'])) {
            break;
        }
        yield $chunk;
    }
}

/** @param resource $stream */
function readCompletionStream($stream, callable $onDelta): array
{
    $calls = [];
    $answer = '';
    $annotations = [];
    foreach (modelStreamEvents($stream) as $chunk) {
        if ($chunk === null) {
            ksort($calls);
            return chatSearchRound(modelRound($answer, $calls, null), $annotations, $answer);
        }
        $choice = $chunk['choices'][0] ?? [];
        foreach ($choice['delta']['annotations'] ?? $choice['message']['annotations'] ?? [] as $annotation) {
            $annotations[] = $annotation;
        }
        if (isset($choice['delta']['tool_calls'])) {
            collectToolDeltas($calls, $choice['delta']['tool_calls']);
        }
        $delta = $choice['delta']['content'] ?? null;
        if (is_string($delta) && $delta !== '') {
            $answer .= $delta;
            if (strlen($answer) > 80000) {
                break;
            }
            $onDelta($delta);
        }
        if (is_string($choice['finish_reason'] ?? null)) {
            ksort($calls);
            return chatSearchRound(modelRound($answer, $calls, $choice['finish_reason']), $annotations, $answer);
        }
    }
    throw new Problem('Die Antwort wurde unterbrochen. Du kannst dieselbe Nachricht erneut versuchen.', 502);
}

function completionText(mixed $answer): string
{
    if (!is_string($answer) || trim($answer) === '' || strlen($answer) > 80000) {
        throw new Problem('Der Modellserver hat keine verwendbare Textantwort geliefert.', 502);
    }
    return trim($answer);
}
