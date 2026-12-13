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
require __DIR__ . '/app/agents.php';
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

function streamChatTurn(array $user, string $chatId, bool $retry, array $config): never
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
        echo 'data: ', json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n\n";
        flush();
    };
    try {
        sendTurn($user, $chatId, $retry, $config, $emit);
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
    $modelLookup = $method === 'POST' && ($_POST['action'] ?? null) === 'list_agent_models';
    $chatStream = $method === 'POST' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'text/event-stream'
        && in_array($_POST['action'] ?? null, ['send', 'retry'], true);
    $settings = ($_GET['view'] ?? null) === 'settings';
    $chatId = is_string($_GET['chat'] ?? null) ? $_GET['chat'] : '';
    $notice = null;
    $error = null;
    try {
        if ($method === 'POST') {
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) {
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
            if ($user === null) {
                throw new Problem('Bitte melde dich zuerst an.', 401);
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
                case 'create_agent':
                    $settings = true;
                    $agentId = createAgent($user['id']);
                    redirect('?view=settings&agent=' . $agentId . '#agent-form');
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
                    redirect('?chat=' . createChat($user, $config));
                case 'send':
                case 'retry':
                    $chatId = field('chat_id', 32);
                    session_write_close();
                    if ($chatStream) {
                        streamChatTurn($user, $chatId, $action === 'retry', $config);
                    }
                    sendTurn($user, $chatId, $action === 'retry', $config);
                    redirect('?chat=' . $chatId);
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
                'agent' => 'Agent gespeichert.', 'removed' => 'Agent entfernt.', default => null,
            };
        }
    } catch (Problem $failure) {
        if ($modelLookup || $chatStream) {
            jsonResponse(['error' => $failure->getMessage()], $failure->getCode());
        }
        http_response_code($failure->getCode());
        $error = $failure->getMessage();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if ($user === null) {
        loginPage($csrf, $error);
        exit;
    }
    $chat = null;
    if (!$settings && $chatId !== '') {
        try {
            $chat = readJson(chatPath($user['id'], $chatId));
        } catch (Problem $failure) {
            http_response_code($failure->getCode());
            $error ??= $failure->getMessage();
        }
    }
    $ownedAgents = agents($user['id']);
    $edit = is_string($_GET['agent'] ?? null) ? findAgent($ownedAgents, $_GET['agent']) : null;
    chatPage($user, $csrf, $ownedAgents, listChats($user['id']), $chat, $settings, $edit,
        $config, $error, $notice);
} catch (Throwable $failure) {
    error_log('Chat1 request failed: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
    http_response_code(500);
    pageHeader('Anwendung nicht verfügbar');
    echo '<main class="login"><h1>Chat1</h1><p>Die Anwendung ist gerade nicht verfügbar.</p></main>';
    pageFooter();
}
