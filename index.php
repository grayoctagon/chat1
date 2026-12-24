<?php
declare(strict_types=1);

define('CHAT1', true);
define('CHAT1_DATA', __DIR__ . '/data');
umask(0007);
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
require __DIR__ . '/app/storage.php';
require __DIR__ . '/app/auth.php';
require __DIR__ . '/app/tools.php';
require __DIR__ . '/app/record_library.php';
require __DIR__ . '/app/personas.php';
require __DIR__ . '/app/agents.php';
require __DIR__ . '/app/responses.php';
require __DIR__ . '/app/permissions.php';
require __DIR__ . '/app/chats.php';
require __DIR__ . '/app/views.php';

function redirect(string $query = ''): never
{
    header('Location: ./' . $query, true, 303);
    exit;
}

function jsonResponse(array $data, int $status = 200): never
{
    $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    header('Content-Type: application/json; charset=UTF-8');
    http_response_code($status);
    echo $body;
    exit;
}

function streamChatTurn(?array $user, string $owner, string $chatId, string $share, bool $retry, array $config): never
{
    header('Content-Type: text/event-stream; charset=UTF-8');
    header('Cache-Control: no-store, no-transform');
    header('X-Accel-Buffering: no');
    ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) {
        apache_setenv('no-gzip', '1');
    }
    while (ob_get_level() > 0 && @ob_end_clean()) {
        // Clear removable PHP output buffers before flushing events.
    }
    $emit = static function (array $event): void {
        if ($event['type'] === 'tool') {
            // Large results become available via the permission-checked detail endpoint after saving.
            $deferred = strlen($event['activity']['result_json'] ?? '') > TOOL_INLINE_BYTES;
            if ($deferred) {
                unset($event['activity']['result_json']);
            }
            $event['activity'] = toolActivityView($event['activity']);
            if ($deferred) {
                $event['activity']['detail'] = 'Details nach Abschluss der Antwort verfügbar.';
            }
        }
        echo 'data: ', json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n\n";
        flush();
    };
    try {
        sendTurn($user, $owner, $chatId, $share, $retry, $config, $emit);
        $emit(['type' => 'done']);
    } catch (Problem $failure) {
        $emit(['type' => 'error', 'message' => $failure->getMessage()]);
    } catch (Throwable $failure) {
        error_log('Chat1 request failed: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
        $emit(['type' => 'error', 'message' => 'Die Antwort konnte nicht abgeschlossen werden. Bitte versuche es erneut.']);
    }
    exit;
}

try {
    $config = readJson(CHAT1_DATA . '/system.json');
    $secure = ($config['session_cookie_secure'] ?? true) !== false;
    if ($secure) {
        // The browser knows the outer scheme even when TLS terminates at the proxy.
        header('Content-Security-Policy: form-action https:', false);
    }
    startSession($secure);
    $user = sessionUser();
    $csrf = $_SESSION['csrf'];
    $method = $_SERVER['REQUEST_METHOD'];
    $libraryRequest = $method === 'POST' && in_array($_POST['action'] ?? null, RECORD_LIBRARY_ACTIONS, true);
    $modelLookup = $method === 'POST' && ($_POST['action'] ?? null) === 'list_agent_models';
    $historyEdit = $method === 'POST' && in_array($_POST['action'] ?? null, ['rename_chat', 'delete_chat'], true);
    $chatStream = $method === 'POST' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'text/event-stream'
        && in_array($_POST['action'] ?? null, ['send', 'retry', 'tool_decision'], true);
    $settings = ($_GET['view'] ?? null) === 'settings';
    $notes = ($_GET['view'] ?? null) === 'notes';
    $updates = ($_GET['view'] ?? null) === 'chat_updates';
    $chatId = is_string($_GET['chat'] ?? null) ? $_GET['chat'] : '';
    $owner = is_string($_GET['owner'] ?? null) ? $_GET['owner'] : ($user['id'] ?? '');
    $share = is_string($_GET['share'] ?? null) ? $_GET['share'] : '';
    $notice = null;
    $error = null;
    $accessTab = null;
    $editPersona = null;
    try {
        if ($method === 'POST') {
            $maxRequest = in_array($_POST['action'] ?? null, RECORD_IMPORT_ACTIONS, true) ? RECORD_IMPORT_BYTES + 8192 : 65536;
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxRequest) {
                throw new Problem('Die Anfrage ist zu groß.', 413);
            }
            if (!hash_equals($csrf, field('csrf', 64))) {
                throw new Problem('Die Formularsitzung ist abgelaufen. Bitte erneut versuchen.', 403);
            }
            $action = field('action', 30);
            if ($action === 'login' && $user === null) {
                login();
                redirect();
            }
            if ($action === 'claim_share') {
                $owner = field('chat_owner', 128);
                $chatId = field('chat_id', 32);
                $share = field('share_id', 32);
                claimChatShare($owner, $chatId, $share, field('token', 64));
                redirect(chatUrl($owner, $chatId, $share));
            }
            if ($user === null && !in_array($action, ['send', 'retry'], true)) {
                throw new Problem('Bitte melde dich zuerst an.', 401);
            }
            if ($libraryRequest) {
                session_write_close();
                jsonResponse(recordLibrary($user['id'], $action));
            }
            switch ($action) {
                case 'logout':
                    logout();
                    redirect();
                case 'save_profile':
                    $settings = true;
                    saveProfile($user);
                    redirect('?view=settings&saved=profile#profile');
                case 'change_password':
                    $settings = true;
                    changePassword($user);
                    redirect('?view=settings&saved=password');
                case 'save_persona':
                    $settings = true;
                    $editPersona = personaInput();
                    savePersona($user['id'], $editPersona);
                    redirect('?view=settings&saved=persona#personas');
                case 'duplicate_persona':
                    $settings = true;
                    $withMemories = match (field('copy_memories', 1)) {
                        '1' => true, '0' => false,
                        default => throw new Problem('Bitte auswählen, ob Memories kopiert werden sollen.', 422),
                    };
                    duplicatePersona($user['id'], field('persona_id', 32), $withMemories, $config['timezone'] ?? 'Europe/Vienna');
                    redirect('?view=settings&saved=persona_duplicated#personas');
                case 'delete_persona':
                    $settings = true;
                    deletePersona($user['id'], field('persona_id', 32));
                    redirect('?view=settings&saved=persona_removed#personas');
                case 'create_agent':
                    $settings = true;
                    $agentId = createAgent($user['id']);
                    redirect('?view=settings&agent=' . $agentId . '#agent-form');
                case 'duplicate_agent':
                    $settings = true;
                    createAgent($user['id'], field('agent_id', 32), $config['timezone'] ?? 'Europe/Vienna');
                    redirect('?view=settings&saved=duplicated#agents');
                case 'save_agent':
                    $settings = true;
                    $agentId = field('agent_id', 32);
                    saveAgent($user['id'], $agentId, $config);
                    redirect('?view=settings&agent=' . $agentId . '&saved=agent#agent-form');
                case 'delete_agent':
                    $settings = true;
                    deleteAgent($user['id'], field('agent_id', 32));
                    redirect('?view=settings&saved=removed#agents');
                case 'list_agent_models':
                    session_write_close();
                    jsonResponse(discoverAgentModels($user['id'], $config));
                case 'create_chat':
                    // Older open tabs submit a single ID instead of a checkbox list.
                    redirect('?chat=' . createChat($user, $config, (array) ($_POST['agent_id'] ?? [])));
                case 'create_group':
                    redirect('?chat=' . createChat($user, $config, []));
                case 'rename_chat':
                case 'delete_chat':
                    jsonResponse(editOwnedChat($user, field('chat_owner', 128), field('chat_id', 32), $action));
                case 'add_member':
                case 'add_chat_agent':
                case 'remove_participant':
                case 'create_share':
                case 'revoke_share':
                    $owner = $user['id'];
                    $chatId = field('chat_id', 32);
                    $accessTab = match ($action) {
                        'add_member' => 'account', 'create_share' => 'link', 'add_chat_agent' => 'agent',
                        default => 'existing',
                    };
                    $link = changeChatAccess($user, $chatId, $action, $config);
                    if ($link !== null) {
                        $_SESSION['new_chat_share'] = ['owner' => $owner, 'chat' => $chatId, 'link' => $link];
                    }
                    redirect(chatUrl($owner, $chatId) . '#chat-access');
                case 'send':
                case 'retry':
                case 'tool_decision':
                    $chatId = field('chat_id', 32);
                    $owner = field('chat_owner', 128) ?: ($user['id'] ?? '');
                    $share = field('share_id', 32);
                    $access = chatAccess(readJson(chatPath($owner, $chatId)), $user, $share);
                    if (!$access['write']) {
                        throw new Problem('Diese Freigabe erlaubt nur Lesen.', 403);
                    }
                    session_write_close();
                    if ($chatStream) {
                        streamChatTurn($user, $owner, $chatId, $share, $action !== 'send', $config);
                    }
                    sendTurn($user, $owner, $chatId, $share, $action !== 'send', $config);
                    redirect(chatUrl($owner, $chatId, $share));
                default:
                    throw new Problem('Unbekannte Aktion.', 400);
            }
        } elseif ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD, POST');
            throw new Problem('Methode nicht erlaubt.', 405);
        }
        if ($settings && $user !== null) {
            $notice = match ($_GET['saved'] ?? '') {
                'profile' => 'Profil gespeichert.', 'password' => 'Passwort geändert.',
                'persona' => 'Persona gespeichert.', 'persona_removed' => 'Persona entfernt.',
                'persona_duplicated' => 'Persona dupliziert.',
                'agent' => 'Agent gespeichert.', 'duplicated' => 'Agent dupliziert.',
                'removed' => 'Agent entfernt.', default => null,
            };
        }
    } catch (Problem $failure) {
        if ($modelLookup || $chatStream || $historyEdit || $libraryRequest) {
            jsonResponse(['error' => $failure->getMessage()], $failure->getCode());
        }
        http_response_code($failure->getCode());
        $error = $failure->getMessage();
    }
    $chat = null;
    $access = null;
    $claimPending = $share !== '' && !isset($_SESSION['chat_shares'][$owner . ':' . $chatId . ':' . $share]);
    if (!$settings && !$notes && ($chatId !== '' || $updates) && (!$claimPending || $updates) && ($user !== null || $share !== '' || $updates)) {
        try {
            $candidate = readJson(chatPath($owner, $chatId));
            $access = chatAccess($candidate, $user, $share);
            $chat = $candidate;
        } catch (Problem $failure) {
            if ($updates) {
                jsonResponse(['error' => $failure->getMessage()], $failure->getCode());
            }
            http_response_code($failure->getCode());
            $error ??= $failure->getMessage();
        }
    }
    if ($updates) {
        if ($chat === null) {
            jsonResponse(['error' => 'Dieser Chat ist nicht verfügbar.'], 404);
        }
        session_write_close();
        $visible = visibleChatMessages($chat, $access);
        // Re-evaluate the session, grant and history window on each lazy read.
        if (isset($_GET['tool_message'])) {
            foreach ($visible as $message) {
                if ($message['id'] !== $_GET['tool_message']) {
                    continue;
                }
                $step = filter_var($_GET['step'] ?? null, FILTER_VALIDATE_INT);
                if ($step !== false && isset($message['tool_activity'][$step])) {
                    try {
                        $row = loadToolRow(chatPath($owner, $chatId), $message['tool_activity'][$step]);
                        jsonResponse(['detail' => toolActivityView($row)['detail']]);
                    } catch (Problem $failure) {
                        jsonResponse(['error' => $failure->getMessage()], $failure->getCode());
                    }
                }
            }
            jsonResponse(['error' => 'Tool-Ergebnis nicht gefunden.'], 404);
        }
        $title = chatTitle($chat, $access);
        $approvals = chatApprovals($chat, $access);
        $waiting = isset($chat['tool_turns'][pendingChatTurn($chat, $access)]['approval']);
        $version = hash('sha256', json_encode([$title, array_column($visible, 'id'), array_column($approvals, 'id'), $waiting], JSON_THROW_ON_ERROR));
        if (($_GET['version'] ?? null) === $version) {
            http_response_code(204);
            exit;
        }
        $messages = array_map(static fn(array $m): array => [
            'id' => $m['id'], 'nickname' => chatMessageNickname($chat, $m), 'citations' => $m['citations'] ?? [],
            'content' => $m['content'], 'role' => $m['role'], 'created_at' => $m['created_at'],
        ] + (isset($m['tool_activity']) ? ['tool_activity' => array_map('toolActivityView', $m['tool_activity'])] : []), $visible);
        jsonResponse(compact('version', 'title', 'messages', 'approvals', 'waiting'));
    }
    $newLink = null;
    $createdShare = $_SESSION['new_chat_share'] ?? null;
    if (($access['manage'] ?? false) && $createdShare !== null
        && $createdShare['owner'] === $owner && $createdShare['chat'] === $chatId) {
        $newLink = $createdShare['link'];
        unset($_SESSION['new_chat_share']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if ($share !== '' && !$settings && !$notes) {
        sharedChatPage($csrf, $chat, $access, $owner, $chatId, $share, $config, $error);
        exit;
    }
    if ($user === null) {
        loginPage($csrf, $error);
        exit;
    }
    $preferences = userSettings($user['id']);
    $ownedAgents = $preferences['agents'] ?? [];
    $personas = array_column($preferences['personas'] ?? [], null, 'id');
    if ($settings && is_string($_GET['persona'] ?? null) && $editPersona === null) {
        $editPersona = $_GET['persona'] === 'new'
            ? ['id' => 'new', 'name' => '', 'description' => '', 'system_prompt' => '']
            : ($personas[$_GET['persona']] ?? null);
    }
    $edit = is_string($_GET['agent'] ?? null) ? findAgent($ownedAgents, $_GET['agent']) : null;
    chatPage($user, $csrf, $ownedAgents, listChats($user), $chat, $settings, $edit,
        $config, $error, $notice, $access, $newLink, $accessTab, $personas, $editPersona, $notes);
} catch (Throwable $failure) {
    error_log('Chat1 request failed: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
    http_response_code(500);
    pageHeader('Anwendung nicht verfügbar');
    echo '<main class="login"><h1>Chat1</h1><p>Die Anwendung ist gerade nicht verfügbar.</p></main>';
    pageFooter();
}
