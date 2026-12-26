<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }
require_once __DIR__ . '/records.php';
require_once __DIR__ . '/web.php';

// Only server code can register a handler. The provider and the persona supply names, never callbacks.
function toolCatalog(): array
{
    static $catalog;
    return $catalog ??= [
        'get_current_datetime' => [
            'group' => 'clock',
            'label' => 'Datum und Uhrzeit',
            'success' => 'abgerufen',
            'description' => 'Get the current date and time in the asking user’s time zone, as ISO 8601 with UTC offset. '
                . 'Use for questions about the current date or time, not for formatting a given date.',
            'parameters' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
            'run' => 'currentDateTimeTool',
        ],
    ] + recordTools('memory') + recordTools('note') + webTools();
}

function currentDateTimeTool(stdClass $args, array $context): array
{
    if ((array) $args !== []) {
        throw new InvalidArgumentException();
    }
    // The browser supplies a zone, never the clock.
    $zones = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
    $zone = $context['timezone'] ?? '';
    if (!in_array($zone, $zones, true)) {
        $zone = $context['default_timezone'] ?? 'UTC';
    }
    $now = new DateTimeImmutable('now', new DateTimeZone($zone));
    return ['datetime' => $now->format(DateTimeInterface::ATOM), 'timezone' => $zone];
}

function agentTools(array $agent, array $personas): array
{
    $persona = $personas[$agent['persona_id'] ?? ''] ?? [];
    $tools = [];
    foreach (toolCatalog() as $name => $tool) {
        if (in_array($name, $persona['tools'] ?? [], true) && (empty($tool['hosted']) || supportsHostedSearch($agent))) {
            $tools[$name] = $tool + ['confirm' => in_array($name, $persona['confirm_tools'] ?? [], true)];
        }
    }
    if (isset($tools['web_fetch'], $tools['web_search_openai'])) {
        $tools['web_fetch']['description'] = WEB_PAIR_HINT . "\n" . $tools['web_fetch']['description'];
    }
    return $tools;
}

function toolSchemas(array $tools, bool $responses): array
{
    $schemas = [];
    foreach ($tools as $name => $tool) {
        $function = [
            'name' => $name, 'description' => $tool['description'], 'parameters' => $tool['parameters'],
        ];
        if ($responses && count((array) ($tool['parameters']['properties'] ?? [])) > count($tool['parameters']['required'] ?? [])) {
            $function['strict'] = false; // read and update allow omitted fields
        }
        $schemas[] = ['type' => 'function'] + ($responses ? $function : ['function' => $function]);
    }
    return $schemas;
}

// Encode once: this exact JSON goes to the provider and into the chat activity.
function executeChatTool(array $tool, string $arguments, array $context): array
{
    try {
        $args = json_decode($arguments, false, 64, JSON_BIGINT_AS_STRING);
        if (!$args instanceof stdClass) {
            throw new InvalidArgumentException();
        }
        $result = ($tool['run'])($args, $context);
        return ['status' => is_array($result) && isset($result['error']) ? 'error' : 'done', 'result_json' => json_encode($result,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION, 64)];
    } catch (InvalidArgumentException) {
        $error = 'Ungültige Tool-Argumente.';
    } catch (Throwable $failure) {
        error_log('Chat1 tool failed: ' . get_class($failure));
        $error = 'Tool konnte nicht ausgeführt werden.';
    }
    return ['status' => 'error', 'result_json' => json_encode(['error' => $error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
}

/** Older chat files only recorded display details, not the original JSON pair. */
function legacyToolActivity(array $activity): array
{
    $detail = $activity['detail'] ?? null;
    $arguments = 'null';
    if ($activity['status'] === 'error') {
        $detail = ['error' => $detail];
    } elseif ($activity['name'] === 'get_current_datetime') {
        $arguments = '{}';
        if (is_string($detail)) {
            $detail = ['datetime' => $detail, 'timezone' => null];
        }
    }
    return $activity + ['arguments_json' => $arguments, 'result_json' => json_encode($detail,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
}

/**
 * Only the model's continuation (not the prompt, credentials or full chat) is checkpointed.
 * A pending decision ends this HTTP request. Resume consumes one decision for one call.
 */
function toolConversation(array $payload, array $tools, array $context, callable $request,
    ?callable $onDelta, ?callable $onTool): array
{
    $responses = isset($payload['input']);
    $key = $responses ? 'input' : 'messages';
    $hosted = isset($tools['web_search_openai']);
    unset($tools['web_search_openai']);
    if ($tools) {
        $payload['tools'] = toolSchemas($tools, $responses);
    }
    if ($hosted) {
        if ($responses) {
            $payload['tools'][] = ['type' => 'web_search'];
            $payload['include'][] = 'web_search_call.action.sources';
        } else {
            $payload['web_search_options'] = (object) [];
        }
    }
    $state = $context['resume'] ?? ['round' => 0, 'answer' => '', 'activity' => [], 'replay' => [], 'calls' => []];
    $decision = $context['decision'] ?? null;
    $checkpoint = $context['checkpoint'] ?? null;
    $durable = isset($context['resume']);
    if ($onTool) {
        foreach ($state['activity'] as $row) {
            $onTool($row);
        }
    }
    if ($onDelta && $state['answer'] !== '') {
        $onDelta($state['answer']);
    }
    while (true) {
        if (!$state['calls']) {
            $body = $payload;
            array_push($body[$key], ...$state['replay']);
            $progress = null;
            if ($hosted && $onTool) {
                $step = count($state['activity']);
                $progress = static fn(int $index) => $onTool(searchRow($step + $index));
                if (!$responses) {
                    $progress(0);
                }
            }
            $reply = $request($body, $onDelta, $progress);
            if ($hosted) {
                appendHostedSearch($state, $reply, $responses, $onTool);
            }
            $state['answer'] .= $reply['content'];
            if (strlen($state['answer']) > 80000) {
                throw new Problem('Die Modellantwort ist zu lang.', 502);
            }
            $calls = $reply['tool_calls'];
            if (!$calls) {
                $result = ['content' => completionText($state['answer'])];
                foreach ($state['activity'] as $entry) {
                    if (isset($entry['source_url'])) {
                        $state['citations'][] = ['at' => iconv_strlen($state['answer'], 'UTF-8'),
                            'url' => $entry['source_url'], 'title' => 'Abgerufene Webseite'];
                    }
                }
                if (!empty($state['citations'])) {
                    $leading = iconv_strlen($state['answer'], 'UTF-8') - iconv_strlen(ltrim($state['answer']), 'UTF-8');
                    foreach ($state['citations'] as $link) {
                        $link['at'] = max(0, $link['at'] - $leading);
                        $result['citations'][] = $link;
                    }
                }
                if ($state['activity']) {
                    $result['tool_activity'] = $state['activity'];
                }
                return $result;
            }
            $localCalls = array_filter($state['activity'], static fn($row) => $row['name'] !== 'web_search_openai');
            if (++$state['round'] > 3 || count($localCalls) + count($calls) > MAX_TOOL_CALLS) {
                throw new Problem('Das Limit für Tool-Aufrufe pro Antwort wurde erreicht.', 502);
            }
            if ($responses) {
                array_push($state['replay'], ...$reply['replay']);
            } else {
                $state['replay'][] = ['role' => 'assistant', 'content' => $reply['content'] === '' ? null : $reply['content'],
                    'tool_calls' => $calls];
            }
            $state['calls'] = $calls;
            if (trim($reply['content']) !== '') {
                $state['answer'] .= "\n\n";
                if ($onDelta) {
                    $onDelta("\n\n");
                }
            }
        }
        foreach ($state['calls'] as $call) {
            if (!isset($tools[$call['function']['name']])) {
                throw new Problem('Das Modell hat ein nicht freigegebenes Tool angefordert.', 502);
            }
        }
        while ($state['calls']) {
            $call = $state['calls'][0];
            $name = $call['function']['name'];
            $tool = $tools[$name];
            $row = ['step' => count($state['activity']), 'name' => $name, 'label' => $tool['label'],
                'arguments_json' => $call['function']['arguments']];
            if (!empty($tool['confirm']) && $decision === null) {
                if (!$checkpoint) {
                    throw new Problem('Bestätigung erforderlich.', 409);
                }
                $checkpoint($state, $row);
                return ['waiting' => true];
            }
            if ($decision === 'deny') {
                $row += ['status' => 'denied', 'result_json' => json_encode(['error' => [
                    'code' => 'user_denied', 'message' => 'The user denied this tool call.']], JSON_THROW_ON_ERROR)];
            } else {
                if ($onTool) {
                    $onTool($row + ['status' => 'running']);
                }
                $started = hrtime(true);
                $execute = static fn(): array => executeChatTool($tool, $row['arguments_json'], $context);
                $row += isset($context['authorize']) ? $context['authorize']($execute) : $execute();
                if ($name === 'web_fetch' && $row['status'] === 'done') {
                    $row['source_url'] = json_decode($row['result_json'], true, 64, JSON_THROW_ON_ERROR)['url'];
                }
                $row['duration_ms'] = (hrtime(true) - $started) / 1e6;
            }
            $decision = null;
            array_shift($state['calls']);
            $state['activity'][] = $row;
            $state['replay'][] = $responses
                ? ['type' => 'function_call_output', 'call_id' => $call['id'], 'output' => $row['result_json']]
                : ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $row['result_json']];
            // A retry after a broken model connection must replay the result, not the write.
            $durable = $durable || !empty($tool['writes']);
            if ($durable && $checkpoint) {
                $checkpoint($state, null);
            }
            if ($onTool) {
                $onTool($row);
            }
        }
    }
}
