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
    <script defer src="./assets/chat.js?v=2"></script>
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
            <label>Passwort<input type="password" name="password" required autocomplete="current-password" maxlength="<?= PASSWORD_MAX_BYTES ?>"></label>
            <button type="submit" class="primary">Anmelden</button>
        </form>
    </main>
    <?php
    pageFooter();
}

function chatPage(array $user, string $csrf, array $agents, array $list, ?array $chat, bool $settings,
    ?array $edit, array $config, ?string $error, ?string $notice): void
{
    $availableAgents = array_filter($agents, static fn(array $agent): bool => agentAvailableForNewChat($agent, $config));
    pageHeader($settings ? 'Einstellungen' : ($chat['title'] ?? 'Chats'));
    ?>
    <div class="layout">
        <aside class="sidebar" aria-label="Chat-Navigation">
            <div class="sidebar-top">
                <a class="brand" href="./">Chat1</a>
                <?php if ($availableAgents === []): ?>
                    <a class="button primary" href="./?view=settings#agents">Agent einrichten</a>
                <?php else: ?>
                    <form action="./" method="post" class="new-chat stack">
                        <?php actionFields($csrf, 'create_chat'); ?>
                        <label>Agent für neuen Chat<select name="agent_id">
                            <?php foreach ($availableAgents as $agent): ?>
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
                    <?php if (password_verify('changeme', $user['password_hash'])): ?>
                        <p class="feedback password-warning" role="alert">⚠️ Unsicheres Passwort: Sie verwenden das Standardpasswort, bitte ändern Sie es jetzt! ⚠️</p>
                    <?php endif; ?>
                    <?php feedback($error, $notice); ?>
                    <?php settingsContent($user, $csrf, $agents, $edit, $config); ?>
                </div>
            <?php elseif ($chat !== null): ?>
                <?php conversation($user, $csrf, $chat, $agents, $config, $error); ?>
            <?php else: ?>
                <div class="content empty">
                    <?php feedback($error); ?>
                    <h1>Deine Chats</h1>
                    <p><?= $availableAgents === [] ? 'Richte einen Agenten ein, um deinen ersten Chat zu starten.' : 'Wähle links einen Chat oder starte einen neuen.' ?></p>
                </div>
            <?php endif; ?>
        </main>
    </div>
    <?php
    pageFooter();
}

function conversation(array $user, string $csrf, array $chat, array $agents, array $config, ?string $error): void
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
            <?php elseif (agentProblems($agent, $config) !== []): ?>
                <p class="hint">Dieser Agent ist noch nicht einsatzbereit. <a href="./?view=settings&amp;agent=<?= e($agent['id']) ?>#agent-form">Agent bearbeiten</a></p>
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

function settingsContent(array $user, string $csrf, array $agents, ?array $edit, array $config): void
{
    ?>
    <section id="profile" class="panel">
        <h2>Profil</h2>
        <form action="./" method="post" class="stack">
            <?php actionFields($csrf, 'save_profile'); ?>
            <label>Benutzername<input name="new_username" required maxlength="128" autocomplete="username" value="<?= e($user['username']) ?>"></label>
            <p class="hint">Diesen Namen verwendest du zur Anmeldung. Er erscheint auch im Chat.</p>
            <button class="primary">Profil speichern</button>
        </form>
    </section>
    <?php agentList($csrf, $agents, $config); ?>
    <?php if ($edit !== null) agentEditor($csrf, $edit, $config); ?>
    <section class="panel" id="password">
        <h2>Passwort ändern</h2>
        <p class="hint">Neues Passwort: <?= PASSWORD_MIN_BYTES ?>–<?= PASSWORD_MAX_BYTES ?> UTF-8-Bytes.</p>
        <form action="./" method="post" class="stack">
            <?php actionFields($csrf, 'change_password'); ?>
            <label>Aktuelles Passwort<input required type="password" name="current_password" maxlength="<?= PASSWORD_MAX_BYTES ?>" autocomplete="current-password"></label>
            <div class="field-grid">
                <label>Neues Passwort<input required type="password" name="new_password" maxlength="<?= PASSWORD_MAX_BYTES ?>" autocomplete="new-password"></label>
                <label>Neues Passwort wiederholen<input required type="password" name="confirm_password" maxlength="<?= PASSWORD_MAX_BYTES ?>" autocomplete="new-password"></label>
            </div>
            <button class="primary">Passwort ändern</button>
        </form>
    </section>
    <?php
}

function agentList(string $csrf, array $agents, array $config): void
{
    ?>
    <section id="agents" class="panel">
        <header class="panel-header">
            <h2>Agenten</h2>
            <form action="./" method="post">
                <?php actionFields($csrf, 'create_agent'); ?>
                <button class="primary">Agent hinzufügen</button>
            </form>
        </header>
        <?php if ($agents === []): ?>
            <p class="hint">Noch keine Agenten vorhanden.</p>
        <?php else: ?>
            <div class="agent-table-wrap">
                <table class="agent-table" aria-label="Deine Agenten">
                    <thead><tr><th scope="col">Nickname</th><th scope="col">Modell</th><th scope="col">Status</th><th scope="col">Aktionen</th></tr></thead>
                    <tbody>
                        <?php foreach ($agents as $agent): ?>
                            <tr>
                                <th scope="row"><?= e($agent['nickname'] !== '' ? $agent['nickname'] : 'Agent ohne Namen') ?></th>
                                <td><?= e($agent['model'] !== '' ? $agent['model'] : '–') ?></td>
                                <td><?= agentAvailableForNewChat($agent, $config) ? 'Einsatzbereit' : 'Entwurf' ?></td>
                                <td>
                                    <div class="agent-actions">
                                        <a href="./?view=settings&amp;agent=<?= e($agent['id']) ?>#agent-form">Bearbeiten</a>
                                        <form action="./" method="post" data-confirm="Agent löschen? Bestehende Chatverläufe bleiben erhalten.">
                                            <?php actionFields($csrf, 'delete_agent'); ?>
                                            <input type="hidden" name="agent_id" value="<?= e($agent['id']) ?>">
                                            <button class="quiet">Löschen</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <?php
}

function agentEditor(string $csrf, array $agent, array $config): void
{
    $problems = agentProblems($agent, $config);
    $suggestedEndpoints = array_unique([
        'https://api.openai.com/v1/chat/completions',
        ...($config['allowed_agent_endpoints'] ?? []),
    ]);
    ?>
    <section class="panel agent-editor" id="agent-form">
        <h2>Agent bearbeiten</h2>
        <form action="./" method="post" class="stack" novalidate>
            <?php actionFields($csrf, 'save_agent'); ?>
            <input type="hidden" name="agent_id" value="<?= e($agent['id']) ?>">
            <label class="check"><input type="checkbox" name="is_draft" value="1"<?= !agentAvailableForNewChat($agent, $config) ? ' checked' : '' ?>>Ist Entwurf</label>
            <p class="hint">Entwürfe lassen sich jederzeit speichern. Für neue Chats muss der Agent vollständig sein und „Ist Entwurf“ ausgeschaltet sein.</p>
            <?php if ($problems !== []): ?>
                <ul class="agent-problems hint"><?php foreach ($problems as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <div class="field-grid">
                <label>Nickname<input name="nickname" maxlength="60" value="<?= e($agent['nickname']) ?>"></label>
                <div class="model-field">
                    <div class="model-field-label">
                        <label for="agent-model">Modell</label>
                        <button type="button" class="model-info" data-model-info hidden aria-haspopup="dialog"
                            aria-controls="agent-models" aria-label="Verfügbare Modelle anzeigen" title="Verfügbare Modelle anzeigen">ℹ️</button>
                    </div>
                    <input id="agent-model" name="model" maxlength="160" value="<?= e($agent['model']) ?>">
                </div>
                <label>Protokoll<select name="protocol"><option value="openai">OpenAI-kompatible API</option></select></label>
                <label>Endpunkt-URL<input name="endpoint" inputmode="url" list="endpoints" maxlength="1024" value="<?= e($agent['endpoint']) ?>"></label>
                <datalist id="endpoints">
                    <?php foreach ($suggestedEndpoints as $endpoint): ?>
                        <option value="<?= e($endpoint) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>
            <label>API-Token<input name="api_token" type="password" maxlength="2048" autocomplete="new-password" placeholder="<?= $agent['api_token'] !== '' ? 'Gespeichert – leer lassen zum Behalten' : 'Optional' ?>"></label>
            <?php if ($agent['api_token'] !== ''): ?>
                <label class="check"><input type="checkbox" name="clear_token" value="1">Gespeicherten Token entfernen</label>
            <?php endif; ?>
            <div class="field-grid">
                <div class="stack option">
                    <label class="check"><input name="thinking_enabled" type="checkbox" value="1"<?= isset($agent['reasoning_effort']) ? ' checked' : '' ?>>Thinking-Level übermitteln</label>
                    <select aria-label="Thinking-Level" name="reasoning_effort">
                        <?php foreach (['low' => 'Niedrig', 'medium' => 'Mittel', 'high' => 'Hoch'] as $key => $label): ?>
                            <option value="<?= $key ?>"<?= ($agent['reasoning_effort'] ?? 'medium') === $key ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="stack option">
                    <label class="check"><input name="max_tokens_enabled" type="checkbox" value="1"<?= isset($agent['max_tokens']) ? ' checked' : '' ?>>Antwortlimit überschreiben</label>
                    <input aria-label="Maximale Antwort-Tokens" name="max_tokens" inputmode="numeric" maxlength="8" value="<?= e((string) ($agent['max_tokens'] ?? 2048)) ?>">
                </div>
            </div>
            <div class="actions"><button class="primary">Agent speichern</button><a href="./?view=settings#agents">Schließen</a></div>
        </form>
        <dialog id="agent-models" class="model-dialog" aria-labelledby="agent-models-heading">
            <div class="panel-header">
                <h2 id="agent-models-heading">Verfügbare Modelle</h2>
                <form method="dialog"><button type="submit" autofocus>Schließen</button></form>
            </div>
            <p data-model-status role="status"></p>
            <table class="agent-table model-table" hidden>
                <thead><tr><th scope="col">Modell-ID</th><th scope="col">Input</th><th scope="col">Output</th></tr></thead>
                <tbody></tbody>
            </table>
            <p class="hint" data-model-prices hidden>USD je 1 Mio. Text-Tokens. „–“ bedeutet: kein Preis verfügbar.</p>
            <p class="hint" data-openai-prices hidden>
                OpenAI liefert keine Preise über die Modellliste. Angezeigt werden verfügbare Standard-Listenpreise
                für kurze Kontexte (Stand: 13.12.2026). <a href="https://developers.openai.com/api/docs/pricing">Aktuelle OpenAI-Preise</a>
            </p>
        </dialog>
    </section>
    <?php
}
