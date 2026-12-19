<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

// Only server code can register a handler. The provider and the persona supply names, never callbacks.
function toolCatalog(): array
{
    return [
        'get_current_datetime' => [
            'label' => 'Datum und Uhrzeit',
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
    // The browser supplies a zone, never the clock. Do not send the IANA location to the model.
    $zones = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
    $zone = $context['timezone'] ?? '';
    if (!in_array($zone, $zones, true)) {
        $zone = $context['default_timezone'] ?? 'UTC';
    }
    $now = new DateTimeImmutable('now', new DateTimeZone($zone));
    $value = $now->format(DateTimeInterface::ATOM);
    return ['content' => $value, 'detail' => ['datetime' => $value, 'timezone' => $zone]];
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

// Only the explicitly public detail enters the UI and chat file. Arguments and protocol IDs do not.
function executeChatTool(array $tool, string $arguments, array $context): array
{
    try {
        $args = json_decode($arguments, false, 16, JSON_THROW_ON_ERROR);
        if (!$args instanceof stdClass) {
            throw new InvalidArgumentException();
        }
        $result = ($tool['run'])($args, $context);
        return ['status' => 'done', 'content' => $result['content'], 'detail' => $result['detail']];
    } catch (JsonException | InvalidArgumentException) {
        $error = 'Ungültige Tool-Argumente.';
    } catch (Throwable $failure) {
        error_log('Chat1 tool failed: ' . get_class($failure));
        $error = 'Tool konnte nicht ausgeführt werden.';
    }
    return ['status' => 'error', 'content' => json_encode(['error' => $error], JSON_THROW_ON_ERROR), 'detail' => $error];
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
            $row = ['step' => count($activity), 'name' => $name, 'label' => $tool['label']];
            if ($onTool !== null) {
                $onTool($row + ['status' => 'running']);
            }
            $started = hrtime(true);
            $output = executeChatTool($tool, $call['function']['arguments'], $context);
            $row['duration_ms'] = (hrtime(true) - $started) / 1e6;
            $row += ['status' => $output['status'], 'detail' => $output['detail']];
            $activity[] = $row;
            if ($onTool !== null) {
                $onTool($row);
            }
            if ($responses) {
                $payload['input'][] = ['type' => 'function_call_output', 'call_id' => $call['id'], 'output' => $output['content']];
            } else {
                $payload['messages'][] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $output['content']];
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
