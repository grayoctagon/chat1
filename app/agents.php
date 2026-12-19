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
    $modelsPath = preg_replace('~/chat/completions/?$~D', '/models', $path, 1, $replacements);
    if ($replacements !== 1) {
        throw new Problem('Aus dieser URL lässt sich keine Modellliste ableiten. Die URL sollte auf /chat/completions enden.', 422);
    }
    $endpoint['path'] = $modelsPath . ($query !== null ? '?' . $query : '');

    $token = trim(field('api_token', 2048));
    if ($token === '' && $agent['endpoint'] === $url && field('clear_token', 1) !== '1') {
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
    if ($agent['protocol'] !== 'openai') {
        $problems[] = 'Bitte das unterstützte Protokoll wählen.';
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

function createAgent(string $user): string
{
    $id = bin2hex(random_bytes(16));
    updateUserSettings($user, static function (array &$settings) use ($id): void {
        if (count($settings['agents'] ?? []) >= 30) {
            throw new Problem('Es sind höchstens 30 Agenten pro Konto möglich.', 422);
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
        'nickname' => trim(field('nickname', 60)), 'endpoint' => trim(field('endpoint', 1024)),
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
            // An older form may not contain the new fields; an explicit empty value clears one.
            $selected = $personaId ?? $agent['persona_id'] ?? '';
            if ($selected !== '' && !in_array($selected, array_column($preferences['personas'] ?? [], 'id'), true)) {
                throw new Problem('Die gewählte Persona ist nicht mehr verfügbar. Bitte erneut auswählen.', 422);
            }
            $settings['persona_id'] = $selected === '' ? null : $selected;
            // Keep the inactive prompt intact, even if an old form submits both fields.
            $settings['system_prompt'] = $selected === '' && isset($_POST['system_prompt'])
                ? promptInput() : ($agent['system_prompt'] ?? '');
            // Never reuse a stored credential at a changed endpoint.
            $settings['api_token'] = $token !== '' ? $token
                : ($agent['endpoint'] === $settings['endpoint'] && !$clearToken ? $agent['api_token'] : '');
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

function complete(array $agent, array $messages, array $config, ?callable $onDelta = null, array $personas = []): string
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
    // The prompt is not a chat message; keep it outside the rolling history window.
    $prompt = agentSystemPrompt($agent, $personas);
    if ($prompt !== '') {
        $context[] = ['role' => 'system', 'content' => $prompt];
    }
    $endpoint = modelEndpoint($agent['endpoint'], $config);
    $payload = ['model' => $agent['model'], 'messages' => array_reverse($context), 'stream' => $onDelta !== null];
    if ($agent['max_tokens'] !== null) {
        // Keep the legacy parameter for compatible servers; newer OpenAI models reject it.
        $limitField = $endpoint['host'] === 'api.openai.com' ? 'max_completion_tokens' : 'max_tokens';
        $payload[$limitField] = (int) $agent['max_tokens'];
    }
    if ($agent['reasoning_effort'] !== null) {
        $payload['reasoning_effort'] = $agent['reasoning_effort'];
    }
    if ($onDelta !== null) {
        return streamCompletion($endpoint, $agent['api_token'], $payload, $onDelta);
    }
    [$status, $result] = modelRequest($endpoint, $agent['api_token'], 40.0, json_encode($payload, JSON_THROW_ON_ERROR));
    if ($status < 200 || $status >= 300 || $result === null) {
        throw new Problem('Der Modellserver ist nicht erreichbar oder hat einen Fehler gemeldet. Du kannst dieselbe Nachricht erneut versuchen.', 502);
    }
    $response = json_decode($result, true, 64);
    return completionText($response['choices'][0]['message']['content'] ?? null);
}

function streamCompletion(array $endpoint, string $token, array $payload, callable $onDelta): string
{
    $request = json_encode($payload, JSON_THROW_ON_ERROR);
    [$status, $stream, $contentType] = openModelResponse($endpoint, $token, 40.0, $request, 'text/event-stream, application/json');
    if ($stream === false) {
        throw new Problem('Der Modellserver ist nicht erreichbar. Du kannst dieselbe Nachricht erneut versuchen.', 502);
    }
    try {
        if ($status >= 200 && $status < 300 && $contentType === 'text/event-stream') {
            return readCompletionStream($stream, $onDelta);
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
    if ($status < 200 || $status >= 300 || !is_array($response)) {
        throw new Problem('Der Modellserver hat keine nutzbare Antwort geliefert. Du kannst dieselbe Nachricht erneut versuchen.', 502);
    }
    $answer = completionText($response['choices'][0]['message']['content'] ?? null);
    $onDelta($answer);
    return $answer;
}

/** @param resource $stream */
function readCompletionStream($stream, callable $onDelta): string
{
    $data = [];
    $answer = '';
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
            return completionText($answer);
        }
        $chunk = json_decode($event, true, 64);
        if (!is_array($chunk) || isset($chunk['error'])) {
            break;
        }
        $choice = $chunk['choices'][0] ?? [];
        $delta = $choice['delta']['content'] ?? null;
        if (is_string($delta) && $delta !== '') {
            $answer .= $delta;
            if (strlen($answer) > 80000) {
                break;
            }
            $onDelta($delta);
        }
        if (is_string($choice['finish_reason'] ?? null)) {
            return completionText($answer);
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
