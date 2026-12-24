<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function responsesPayload(array $agent, array $messages, string $prompt, bool $stream): array
{
    // Chat1 owns the conversation and applies its visibility window on every new turn.
    $payload = ['model' => $agent['model'], 'input' => $messages, 'stream' => $stream, 'store' => false];
    if ($prompt !== '') {
        $payload['instructions'] = $prompt;
    }
    if ($agent['max_tokens'] !== null) {
        $payload['max_output_tokens'] = (int) $agent['max_tokens'];
    }
    if ($agent['reasoning_effort'] !== null) {
        $payload['reasoning'] = ['effort' => $agent['reasoning_effort']];
    }
    return $payload;
}

/** Convert the final output to the same validated tool calls as Chat Completions. */
function responsesRound(mixed $response): array
{
    if (($response['status'] ?? '') === 'incomplete'
        && ($response['incomplete_details']['reason'] ?? '') === 'max_output_tokens') {
        throw new Problem('Die Antwort hat das Tokenlimit erreicht. Bitte prüfe das Antwortlimit des Agenten.', 502);
    }
    $output = $response['output'] ?? null;
    if (($response['status'] ?? '') !== 'completed' || !is_array($output) || !array_is_list($output)) {
        throw new Problem('Die Responses API hat die Antwort nicht abgeschlossen.', 502);
    }
    $calls = [];
    $text = '';
    $replay = [];
    $searches = $annotations = $links = [];
    foreach ($output as $item) {
        $type = $item['type'] ?? '';
        if ($type === 'reasoning') {
            // Opaque state is needed only for a follow-up within this turn, never for the chat file.
            $replay[] = $item;
            continue;
        }
        if ($type === 'web_search_call') {
            $searches[] = $item;
            $replay[] = $item;
            continue;
        }
        if (($item['status'] ?? 'completed') !== 'completed') {
            throw new Problem('Unvollständiges Ausgabeelement der Responses API.', 502);
        }
        if ($type === 'function_call') {
            $calls[] = ['type' => 'function', 'id' => $item['call_id'] ?? null, 'function' => [
                'name' => $item['name'] ?? null, 'arguments' => $item['arguments'] ?? null,
            ]];
            $replay[] = $item;
        } elseif ($type === 'message' && ($item['role'] ?? '') === 'assistant' && is_array($item['content'] ?? null)) {
            foreach ($item['content'] as $part) {
                $value = match ($part['type'] ?? '') {
                    'output_text' => $part['text'] ?? null,
                    'refusal' => $part['refusal'] ?? null,
                    default => null,
                };
                if (is_string($value)) {
                    if (!empty($part['annotations'])) {
                        array_push($annotations, ...$part['annotations']);
                        array_push($links, ...webAnnotations($part['annotations'], iconv_strlen($text, 'UTF-8'), $value));
                    }
                    $text .= $value;
                }
            }
            $replay[] = $item;
        }
    }
    $round = modelRound($text, $calls, $calls ? 'tool_calls' : 'stop');
    if ($calls) {
        $round['replay'] = $replay;
    }
    return $round + ['searches' => $searches, 'annotations' => $annotations, 'citations' => $links,
        'trim_start' => $calls ? 0 : iconv_strlen($text, 'UTF-8') - iconv_strlen(ltrim($text), 'UTF-8')];
}

/** @param resource $stream */
function readResponsesStream($stream, callable $onDelta, ?callable $progress = null): array
{
    $sent = '';
    $seen = [];
    foreach (modelStreamEvents($stream) as $event) {
        $type = $event['type'] ?? '';
        if ($progress && ($type === 'response.web_search_call.in_progress'
            || ($type === 'response.output_item.added' && ($event['item']['type'] ?? '') === 'web_search_call'))) {
            $id = $event['item_id'] ?? $event['item']['id'] ?? $event['output_index'] ?? 0;
            if (!isset($seen[$id])) {
                $progress(count($seen));
                $seen[$id] = true;
            }
        }
        if ($type === 'response.output_text.delta' || $type === 'response.refusal.delta') {
            $delta = $event['delta'] ?? null;
            if (!is_string($delta) || strlen($sent) + strlen($delta) > 80000) {
                break;
            }
            $sent .= $delta;
            $onDelta($delta);
        } elseif ($type === 'response.completed' || $type === 'response.incomplete') {
            // Never execute partial arguments or an item.done from an interrupted response.
            $round = responsesRound($event['response'] ?? null);
            $remaining = substr($round['content'], strlen($sent));
            if ($remaining !== '' && str_starts_with($round['content'], $sent)) {
                $onDelta($remaining);
            }
            return $round;
        } elseif ($type === 'response.failed' || $type === 'error') {
            break;
        }
    }
    throw new Problem('Die Responses API hat die Antwort unterbrochen. Bitte erneut versuchen.', 502);
}
