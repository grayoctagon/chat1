<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function e(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pageHeader(string $title): void
{
    ?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · Chat1</title>
    <link rel="stylesheet" href="./assets/chat.css">
    <script defer src="./assets/chat.js"></script>
</head>
<body>
    <?php
}

function pageFooter(): void
{
    echo "</body>\n</html>\n";
}

function actionFields(string $csrf, string $action): void
{
    ?>
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <?php
}

function feedback(?string $error, ?string $notice = null): void
{
    if ($error !== null) {
        echo '<p class="feedback" role="alert">' . e($error) . '</p>';
    } elseif ($notice !== null) {
        echo '<p class="feedback" role="status">' . e($notice) . '</p>';
    }
}

function loginPage(string $csrf, ?string $error): void
{
    pageHeader('Anmelden');
    ?>
    <main class="login">
        <p class="brand">Chat1</p>
        <h1>Anmelden</h1>
        <?php feedback($error); ?>
        <form class="stack" action="./" method="post">
            <?php actionFields($csrf, 'login'); ?>
            <label>Benutzername<input name="username" required autocomplete="username" maxlength="128"></label>
            <label>Passwort<input type="password" name="password" required autocomplete="current-password" maxlength="72"></label>
            <button type="submit" class="primary">Anmelden</button>
        </form>
    </main>
    <?php
    pageFooter();
}

function chatPage(array $user, string $csrf, array $agents, array $list, ?array $chat, bool $settings,
    ?array $edit, array $endpoints, ?string $error, ?string $notice): void
{
    pageHeader($settings ? 'Einstellungen' : ($chat['title'] ?? 'Chats'));
    ?>
    <div class="layout">
        <aside class="sidebar" aria-label="Chat-Navigation">
            <div class="sidebar-top">
                <a class="brand" href="./">Chat1</a>
                <?php if ($agents === []): ?>
                    <a class="button primary" href="./?view=settings#agents">Agent einrichten</a>
                <?php else: ?>
                    <form action="./" method="post" class="new-chat stack">
                        <?php actionFields($csrf, 'create_chat'); ?>
                        <label>Agent für neuen Chat<select name="agent_id">
                            <?php foreach ($agents as $agent): ?>
                                <option value="<?= e($agent['id']) ?>"><?= e($agent['nickname']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <button class="primary">Neuer Chat</button>
                    </form>
                <?php endif; ?>
            </div>
            <nav class="history" aria-label="Chatverlauf">
                <h2>Chats</h2>
                <?php if ($list === []): ?><p>Keine Chats vorhanden.</p><?php endif; ?>
                <?php foreach ($list as $item): ?>
                    <a href="./?chat=<?= e($item['id']) ?>"<?= ($chat['id'] ?? '') === $item['id'] ? ' aria-current="page"' : '' ?>><?= e($item['title']) ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="account">
                <span><?= e($user['username']) ?></span>
                <a href="./?view=settings"<?= $settings ? ' aria-current="page"' : '' ?>>Einstellungen</a>
                <form action="./" method="post">
                    <?php actionFields($csrf, 'logout'); ?>
                    <button class="quiet">Abmelden</button>
                </form>
            </div>
        </aside>
        <main class="workspace">
            <?php if ($settings): ?>
                <div class="content settings">
                    <h1>Einstellungen</h1>
                    <?php feedback($error, $notice); ?>
                    <?php settingsContent($csrf, $agents, $edit, $endpoints); ?>
                </div>
            <?php elseif ($chat !== null): ?>
                <?php conversation($user, $csrf, $chat, $agents, $error); ?>
            <?php else: ?>
                <div class="content empty">
                    <?php feedback($error); ?>
                    <h1>Deine Chats</h1>
                    <p><?= $agents === [] ? 'Richte einen Agenten ein, um deinen ersten Chat zu starten.' : 'Wähle links einen Chat oder starte einen neuen.' ?></p>
                </div>
            <?php endif; ?>
        </main>
    </div>
    <?php
    pageFooter();
}

function conversation(array $user, string $csrf, array $chat, array $agents, ?string $error): void
{
    $participant = $chat['participants'][1];
    $agent = findAgent($agents, $participant['id']);
    $pending = $chat['messages'][array_key_last($chat['messages'])] ?? null;
    ?>
    <header class="chat-header"><h1><?= e($chat['title']) ?></h1><p><?= e($agent['nickname'] ?? $participant['nickname']) ?></p></header>
    <div class="content conversation">
        <?php if ($chat['messages'] === []): ?><p class="hint">Schreib eine Nachricht, um den Chat zu beginnen.</p><?php endif; ?>
        <?php foreach ($chat['messages'] as $message): ?>
            <article class="message <?= $message['role'] === 'user' ? 'message-user' : '' ?>">
                <h2><?= e($message['role'] === 'user' ? $user['username'] : $message['nickname']) ?></h2>
                <div><?= e($message['content']) ?></div>
            </article>
        <?php endforeach; ?>
        <div class="composer">
            <?php feedback($error); ?>
            <?php if ($agent === null): ?>
                <p class="hint">Der Agent wurde entfernt. Der Chatverlauf bleibt verfügbar.</p>
            <?php elseif (($pending['role'] ?? '') === 'user'): ?>
                <form action="./" method="post" class="stack" data-send>
                    <?php actionFields($csrf, 'retry'); ?>
                    <input type="hidden" name="chat_id" value="<?= e($chat['id']) ?>">
                    <input type="hidden" name="turn_id" value="<?= e($pending['id']) ?>">
                    <button class="primary">Antwort erneut versuchen</button>
                </form>
            <?php else: ?>
                <form action="./" method="post" class="stack" data-send>
                    <?php actionFields($csrf, 'send'); ?>
                    <input type="hidden" name="chat_id" value="<?= e($chat['id']) ?>">
                    <input type="hidden" name="turn_id" value="<?= bin2hex(random_bytes(16)) ?>">
                    <label>Nachricht<textarea required name="message" rows="3" maxlength="12000" placeholder="Nachricht schreiben"></textarea></label>
                    <button class="primary">Senden</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

function settingsContent(string $csrf, array $agents, ?array $edit, array $endpoints): void
{
    ?>
    <section id="agents" class="panel">
        <h2>Agenten</h2>
        <?php if ($agents !== []): ?>
            <ul class="agent-list">
                <?php foreach ($agents as $agent): ?>
                    <li><span><strong><?= e($agent['nickname']) ?></strong> <span class="hint"><?= e($agent['model']) ?></span></span>
                        <a href="./?view=settings&amp;agent=<?= e($agent['id']) ?>#agent-form">Bearbeiten</a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <form action="./" method="post" class="stack" id="agent-form">
            <h3><?= $edit === null ? 'Agent hinzufügen' : 'Agent bearbeiten' ?></h3>
            <?php actionFields($csrf, 'save_agent'); ?>
            <input type="hidden" name="agent_id" value="<?= e($edit['id'] ?? '') ?>">
            <div class="field-grid">
                <label>Nickname<input name="nickname" required maxlength="60" value="<?= e($edit['nickname'] ?? '') ?>"></label>
                <label>Modell<input name="model" required maxlength="160" value="<?= e($edit['model'] ?? '') ?>"></label>
                <label>Protokoll<select name="protocol"><option value="openai">OpenAI-kompatible API</option></select></label>
                <label>Endpunkt-URL<input name="endpoint" type="url" list="endpoints" required maxlength="1024" value="<?= e($edit['endpoint'] ?? '') ?>" placeholder="http://localhost:8080/v1/chat/completions"></label>
                <datalist id="endpoints"><?php foreach ($endpoints as $endpoint): ?><option value="<?= e($endpoint) ?>"><?php endforeach; ?></datalist>
            </div>
            <label>API-Token<input name="api_token" type="password" maxlength="2048" autocomplete="new-password" placeholder="<?= ($edit['api_token'] ?? '') !== '' ? 'Gespeichert – leer lassen zum Behalten' : 'Optional' ?>"></label>
            <?php if (($edit['api_token'] ?? '') !== ''): ?>
                <label class="check"><input type="checkbox" name="clear_token" value="1">Gespeicherten Token entfernen</label>
            <?php endif; ?>
            <div class="field-grid">
                <div class="stack option">
                    <label class="check"><input name="thinking_enabled" type="checkbox" value="1"<?= isset($edit['reasoning_effort']) ? ' checked' : '' ?>>Thinking-Level übermitteln</label>
                    <select aria-label="Thinking-Level" name="reasoning_effort">
                        <?php foreach (['low' => 'Niedrig', 'medium' => 'Mittel', 'high' => 'Hoch'] as $key => $label): ?>
                            <option value="<?= $key ?>"<?= ($edit['reasoning_effort'] ?? 'medium') === $key ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="stack option">
                    <label class="check"><input name="max_tokens_enabled" type="checkbox" value="1"<?= isset($edit['max_tokens']) ? ' checked' : '' ?>>Antwortlimit überschreiben</label>
                    <input aria-label="Maximale Antwort-Tokens" name="max_tokens" type="number" min="1" max="8192" value="<?= (int) ($edit['max_tokens'] ?? 2048) ?>">
                </div>
            </div>
            <div class="actions"><button class="primary">Agent speichern</button>
                <?php if ($edit !== null): ?><a href="./?view=settings#agents">Abbrechen</a><?php endif; ?></div>
        </form>
        <?php if ($edit !== null): ?>
            <form action="./" method="post" class="remove-agent" data-confirm="Agent entfernen? Bestehende Chatverläufe bleiben erhalten.">
                <?php actionFields($csrf, 'delete_agent'); ?>
                <input type="hidden" name="agent_id" value="<?= e($edit['id']) ?>">
                <button>Agent entfernen</button>
            </form>
        <?php endif; ?>
    </section>
    <section class="panel" id="password">
        <h2>Passwort ändern</h2>
        <form action="./" method="post" class="stack">
            <?php actionFields($csrf, 'change_password'); ?>
            <label>Aktuelles Passwort<input required type="password" name="current_password" maxlength="72" autocomplete="current-password"></label>
            <div class="field-grid">
                <label>Neues Passwort<input required type="password" name="new_password" minlength="12" maxlength="72" autocomplete="new-password"></label>
                <label>Neues Passwort wiederholen<input required type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password"></label>
            </div>
            <button class="primary">Passwort ändern</button>
        </form>
    </section>
    <?php
}
