<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

// Only server code can register a handler. The provider and the persona supply names, never callbacks.
function toolCatalog(): array
{
    return [
        'get_current_datetime' => [
            'label' => 'Datum und Uhrzeit',
            'success' => 'abgerufen',
            'description' => 'Get the current date and time in the asking user’s time zone, as ISO 8601 with UTC offset. '
                . 'Use for questions about the current date or time, not for formatting a given date.',
            'parameters' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
            'run' => 'currentDateTimeTool',
        ],
    ];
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
    $names = $personas[$agent['persona_id'] ?? '']['tools'] ?? [];
    return array_filter(toolCatalog(), static fn(string $name): bool =>
        in_array($name, $names, true), ARRAY_FILTER_USE_KEY);
}

function toolSchemas(array $tools, bool $responses): array
{
    $schemas = [];
    foreach ($tools as $name => $tool) {
        $function = [
            'name' => $name, 'description' => $tool['description'], 'parameters' => $tool['parameters'],
        ];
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
        return ['status' => 'done', 'result_json' => json_encode($result,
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

/** One assistant reply may take several model rounds. Only its final text and public activity persist. */
function toolConversation(array $payload, array $tools, array $context, callable $request,
    ?callable $onDelta, ?callable $onTool): array
{
    $responses = isset($payload['input']);
    if ($tools) {
        $payload['tools'] = toolSchemas($tools, $responses);
    }
    $activity = [];
    $answer = '';
    for ($round = 0; ; ++$round) {
        $reply = $request($payload, $onDelta);
        $answer .= $reply['content'];
        if (strlen($answer) > 80000) {
            throw new Problem('Die Modellantwort ist zu lang.', 502);
        }
        $calls = $reply['tool_calls'];
        if (!$calls) {
            $result = ['content' => completionText($answer)];
            if ($activity) {
                $result['tool_activity'] = $activity;
            }
            return $result;
        }
        if ($round >= 3 || count($activity) + count($calls) > MAX_TOOL_CALLS) {
            throw new Problem('Das Limit für Tool-Aufrufe pro Antwort wurde erreicht.', 502);
        }
        // Check the entire batch before executing any of its calls.
        foreach ($calls as $call) {
            if (!isset($tools[$call['function']['name']])) {
                throw new Problem('Das Modell hat ein nicht freigegebenes Tool angefordert.', 502);
            }
        }
        if ($responses) {
            array_push($payload['input'], ...$reply['replay']);
        } else {
            $payload['messages'][] = ['role' => 'assistant', 'content' => $reply['content'] === '' ? null : $reply['content'],
                'tool_calls' => $calls];
        }
        foreach ($calls as $call) {
            $name = $call['function']['name'];
            $tool = $tools[$name];
            // Store the original JSON strings so a file round-trip cannot turn {} into [].
            $row = ['step' => count($activity), 'name' => $name, 'label' => $tool['label'],
                'arguments_json' => $call['function']['arguments']];
            if ($onTool !== null) {
                $onTool($row + ['status' => 'running']);
            }
            $started = hrtime(true);
            $row += executeChatTool($tool, $row['arguments_json'], $context);
            $row['duration_ms'] = (hrtime(true) - $started) / 1e6;
            $activity[] = $row;
            if ($onTool !== null) {
                $onTool($row);
            }
            if ($responses) {
                $payload['input'][] = ['type' => 'function_call_output', 'call_id' => $call['id'], 'output' => $row['result_json']];
            } else {
                $payload['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $row['result_json']];
            }
        }
        if (trim($reply['content']) !== '') {
            $answer .= "\n\n";
            if ($onDelta !== null) {
                $onDelta("\n\n");
            }
        }
    }
}
