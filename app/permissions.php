<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function chatUrl(string $owner, string $chat, string $share = ''): string
{
    return '?chat=' . rawurlencode($chat) . '&owner=' . rawurlencode($owner)
        . ($share === '' ? '' : '&share=' . rawurlencode($share));
}

function shareSessionKey(array $chat, string $share): string
{
    return $chat['owner_id'] . ':' . $chat['id'] . ':' . $share;
}

function shareLinkKey(bool $create = false): ?string
{
    $path = CHAT1_DATA . '/share-links.json';
    if (!is_file($path)) {
        if (!$create) {
            return null;
        }
        locked(CHAT1_DATA . '/share-links.lock', static function () use ($path): void {
            if (!is_file($path)) {
                writeJson($path, ['key' => bin2hex(random_bytes(32))]);
            }
        });
    }
    $key = readJson($path)['key'] ?? '';
    if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key)) {
        throw new RuntimeException('Ungültiger Schlüssel für Freigabelinks.');
    }
    return $key;
}

function shareLinkToken(array $chat, string $share, string $key): string
{
    return hash_hmac('sha256', 'chat1/share-link/v1:' . shareSessionKey($chat, $share), $key);
}

function shareUrl(array $chat, string $share, string $token): string
{
    return chatUrl($chat['owner_id'], $chat['id'], $share) . '#token=' . $token;
}

function chatAccess(array $chat, ?array $account, string $share): array
{
    if ($share !== '') {
        $grant = $chat['shares'][$share] ?? null;
        $proof = $_SESSION['chat_shares'][shareSessionKey($chat, $share)] ?? '';
        if ($grant !== null && hash_equals($grant['token_hash'], $proof)) {
            return $grant['window'] + [
                'manage' => false, 'write' => $grant['kind'] === 'guest', 'id' => $share,
                'type' => $grant['kind'], 'nickname' => $grant['nickname'],
            ];
        }
    } elseif ($account !== null) {
        if ($chat['owner_id'] === $account['id']) {
            return ['manage' => true, 'write' => true, 'id' => $account['id'],
                'type' => 'user', 'nickname' => $account['username']];
        }
        foreach ($chat['participants'] as $participant) {
            if ($participant['type'] === 'user' && $participant['id'] === $account['id']) {
                return ($participant['window'] ?? []) + [
                    'manage' => false, 'write' => true, 'id' => $account['id'],
                    'type' => 'user', 'nickname' => $account['username'],
                ];
            }
        }
    }
    throw new Problem('Dieser Chat oder diese Freigabe ist nicht verfügbar.', 404);
}

function normalizedChatTime(string $value): string
{
    return strlen($value) === 20 ? substr($value, 0, -1) . '.000000Z' : $value;
}

function chatTime(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
}

function messageInWindow(array $message, array $window): bool
{
    $at = normalizedChatTime($message['created_at']);
    return $at >= ($window['not_before'] ?? '') && $at <= ($window['not_after'] ?? '9999');
}

function visibleChatMessages(array $chat, array $access): array
{
    return array_values(array_filter($chat['messages'], static fn(array $message): bool => messageInWindow($message, $access)));
}

function chatTitle(array $chat, array $access): string
{
    // The title is an excerpt of the first message and must respect history access too.
    return $chat['messages'] === [] || messageInWindow($chat['messages'][0], $access)
        ? $chat['title'] : 'Geteilter Chat';
}

function historyDate(string $name, DateTimeZone $timezone): ?string
{
    $raw = field($name, 16);
    if ($raw === '') {
        return null;
    }
    $value = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, $timezone);
    if ($value === false || $value->format('Y-m-d\TH:i') !== $raw) {
        throw new Problem('Bitte einen gültigen Zeitpunkt für den Verlauf angeben.', 422);
    }
    return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

function historyWindow(array $config, bool $readOnly): array
{
    $zone = new DateTimeZone($config['timezone'] ?? 'Europe/Vienna');
    $begin = historyDate('not_before', $zone);
    $end = $readOnly ? historyDate('not_after', $zone) : null;
    if (field('include_history', 1) !== '1') {
        $begin = max($begin ?? '', chatTime());
    }
    if ($begin !== null && $end !== null && $begin > $end) {
        throw new Problem('Die Untergrenze darf nicht nach der Obergrenze liegen.', 422);
    }
    return ['not_before' => $begin, 'not_after' => $end];
}

function claimChatShare(string $owner, string $id, string $share, string $token): void
{
    $chat = readJson(chatPath($owner, $id));
    $grant = $chat['shares'][$share] ?? null;
    if ($grant === null || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
        throw new Problem('Dieser Chat oder diese Freigabe ist nicht verfügbar.', 404);
    }
    if (!hash_equals($grant['token_hash'], hash('sha256', $token))) {
        // Legacy grants keep accepting their original token and can also be copied again.
        $key = shareLinkKey();
        if ($key === null || !hash_equals(shareLinkToken($chat, $share, $key), $token)) {
            throw new Problem('Dieser Chat oder diese Freigabe ist nicht verfügbar.', 404);
        }
    }
    session_regenerate_id(true);
    $_SESSION['chat_shares'][shareSessionKey($chat, $share)] = $grant['token_hash'];
}

function changeChatAccess(array $account, string $id, string $action, array $config): ?string
{
    $path = chatPath($account['id'], $id);
    return locked($path . '.lock', static function () use ($account, $path, $id, $action, $config): ?string {
        $chat = readJson($path);
        if (!chatAccess($chat, $account, '')['manage']) {
            throw new Problem('Dieser Chat oder diese Freigabe ist nicht verfügbar.', 404);
        }
        $last = array_key_last($chat['messages']);
        if (!isGroupChat($chat) && ($chat['messages'][$last]['role'] ?? '') === 'user'
            && !isset($chat['messages'][$last]['reply_agents'])) {
            $chat['messages'][$last]['reply_agents'] = chatAgentIds($chat);
        }
        $link = null;
        if ($action === 'add_member') {
            $name = trim(field('username', 128));
            $member = null;
            foreach (readJson(CHAT1_DATA . '/users.json')['users'] as $user) {
                if (strcasecmp($user['username'], $name) === 0) {
                    $member = $user;
                    break;
                }
            }
            if ($member === null) {
                throw new Problem('Dieses Plattformkonto wurde nicht gefunden.', 422);
            }
            $chat = addChatParticipant($chat, 'user', $member['id'], $member['username'], historyWindow($config, false));
        } elseif ($action === 'add_chat_agent') {
            $agent = findAgent(agents($account['id']), field('participant_id', 32));
            if ($agent === null || !agentAvailableForNewChat($agent, $config)) {
                throw new Problem('Bitte einen eigenen, einsatzbereiten Agenten auswählen.', 422);
            }
            $chat = addChatParticipant($chat, 'agent', $agent['id'], $agent['nickname'], []);
        } elseif ($action === 'remove_participant') {
            $type = field('participant_type', 5);
            $participant = field('participant_id', 128);
            $before = count($chat['participants']);
            $chat['participants'] = array_values(array_filter(
                $chat['participants'],
                static fn(array $entry): bool => $entry['type'] !== $type || $entry['id'] !== $participant
                    || ($type === 'user' && $participant === $account['id'])
            ));
            if ($type === 'agent' && count($chat['participants']) !== $before) {
                $chat['mode'] = 'group';
            }
        } elseif ($action === 'create_share') {
            $kind = field('share_kind', 5);
            $nickname = trim(field('nickname', 60));
            if (!in_array($kind, ['guest', 'read'], true) || ($kind === 'guest' && $nickname === '')
                || preg_match('/[\x00-\x1f\x7f]/', $nickname)) {
                throw new Problem('Bitte Freigabetyp und gegebenenfalls Gast-Nickname angeben.', 422);
            }
            do {
                $share = bin2hex(random_bytes(16));
            } while (isset($chat['shares'][$share]));
            $token = shareLinkToken($chat, $share, shareLinkKey(true));
            $chat['shares'][$share] = ['kind' => $kind, 'nickname' => $nickname !== '' ? $nickname : 'Nur lesen',
                'token_hash' => hash('sha256', $token), 'window' => historyWindow($config, $kind === 'read')];
            if ($kind === 'guest') {
                $chat['mode'] = 'group';
            }
            $link = shareUrl($chat, $share, $token);
        } elseif ($action === 'revoke_share') {
            unset($chat['shares'][field('share_id', 32)]);
        }
        writeJson($path, $chat);
        return $link;
    }, true);
}

function addChatParticipant(array $chat, string $type, string $id, string $nickname, array $window): array
{
    foreach ($chat['participants'] as $participant) {
        if ($participant['type'] === $type && $participant['id'] === $id) {
            throw new Problem('Dieser Teilnehmer ist schon im Chat.', 409);
        }
    }
    $chat['participants'][] = ['type' => $type, 'id' => $id, 'nickname' => $nickname, 'window' => $window];
    $chat['mode'] = 'group';
    return $chat;
}
