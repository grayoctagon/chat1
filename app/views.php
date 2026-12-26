<?php
declare(strict_types=1);
if (!defined('CHAT1')) { http_response_code(404); exit; }

function e(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function assetUrl(string $file): string
{
    $version = hash_file('sha256', __DIR__ . '/../assets/' . $file);
    return './assets/' . $file . ($version === false ? '' : '?v=' . substr($version, 0, 16));
}

/** Format validated JSON without parsing numbers into floats or changing object and array types. */
function prettyToolJson(string $json): string
{
    $depth = 0;
    // Keep strings (including their escape sequences) intact. Only change whitespace around delimiters.
    $tokens = '~"(?:[^"\\\\]++|\\\\.)*+"|\{\s*\}|\[\s*\]|[][{}:,]|\s+~';
    return preg_replace_callback($tokens, static function (array $match) use (&$depth): string {
        $token = $match[0];
        return match ($token[0]) {
            '"' => $token,
            '{', '[' => strlen($token) > 1 ? $token[0] . substr($token, -1) : $token . "\n" . str_repeat('  ', ++$depth),
            '}', ']' => "\n" . str_repeat('  ', --$depth) . $token,
            ',' => ",\n" . str_repeat('  ', $depth),
            ':' => ': ',
            default => '',
        };
    }, $json) ?? $json;
}

/** Use one presentation for the initial page, streaming and subsequent live updates. */
function toolActivityView(array $activity): array
{
    if (!isset($activity['arguments_json'])) {
        $activity = legacyToolActivity($activity);
    }
    $name = $activity['name'];
    $status = $activity['status'];
    $args = $activity['arguments_json'];
    $result = $activity['result_json'] ?? 'null';
    // Invalid calls still have a useful diagnostic: show the original input as a JSON string.
    if (!json_validate($args, 64)) {
        $args = json_encode($args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $json = prettyToolJson('{"tool":' . json_encode($name, JSON_THROW_ON_ERROR) .
        ',"arguments":' . $args . ',"result":' . $result . '}');
    $state = match ($status) {
        'running' => 'läuft …',
        'pending' => 'wartet auf Bestätigung',
        'denied' => 'abgelehnt',
        'done' => (toolCatalog()[$name]['success'] ?? 'erledigt') . ' ✓',
        default => 'fehlgeschlagen ✕',
    };
    $ms = $activity['duration_ms'] ?? null;
    $duration = $ms === null ? '' : ' · ' . ($ms < 1 ? '<1' : round($ms)) . ' ms';
    return ['step' => $activity['step'], 'status' => $status, 'name' => $name, 'label' => $activity['label'],
        'summary' => '🔧 ' . $activity['label'] . ' ' . $state, 'duration' => $duration, 'detail' => isset($activity['result_ref']) ? null : $json];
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
    <link rel="stylesheet" href="<?= e(assetUrl('chat.css')) ?>">
    <script defer src="<?= e(assetUrl('chat.js')) ?>"></script>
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
    ?array $edit, array $config, ?string $error, ?string $notice, ?array $access, ?string $newLink, ?string $accessTab,
    array $personas = [], ?array $editPersona = null, bool $notes = false): void
{
    $availableAgents = array_values(array_filter($agents, static fn(array $agent): bool => agentAvailableForNewChat($agent, $config)));
    $newChatTitle = $availableAgents ? 'Neuer Chat mit ' . $availableAgents[0]['nickname'] : 'Neuer Chat ohne Agent';
    pageHeader(match (true) {
        $settings => 'Einstellungen',
        $notes => 'Notizen',
        $chat !== null => chatTitle($chat, $access),
        default => 'Chats',
    });
    ?>
    <div class="layout">
        <aside class="sidebar" id="sidebar" aria-label="Chat-Navigation">
            <div class="sidebar-top">
                <div class="sidebar-brand">
                    <a class="brand" href="./">Chat1</a>
                    <button type="button" class="sidebar-toggle" title="Seitenleiste umschalten"
                        aria-label="Seitenleiste umschalten" aria-controls="sidebar" aria-expanded="true" hidden>❮</button>
                </div>
                <form action="./" method="post" class="new-chat">
                    <?php actionFields($csrf, 'create_chat'); ?>
                    <button type="submit" class="primary" title="<?= e($newChatTitle) ?>">Neuer Chat</button>
                    <button type="button" popovertarget="new-chat-agents" aria-label="Agenten auswählen"
                        title="<?= e($newChatTitle) ?>">☰</button>
                    <div id="new-chat-agents" class="agent-picker" popover role="group" aria-label="Agenten für neuen Chat">
                        <?php if (!$availableAgents): ?>
                            <p class="hint">Keine einsatzbereiten Agenten vorhanden.</p>
                        <?php endif; ?>
                        <?php foreach ($availableAgents as $index => $agent): ?>
                            <label class="check">
                                <input type="checkbox" name="agent_id[]" value="<?= e($agent['id']) ?>"<?= $index === 0 ? ' checked' : '' ?>>
                                <span><?= e($agent['nickname']) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </form>
            </div>
            <nav class="sidebar-apps" aria-label="Apps">
                <h2>Apps</h2>
                <div class="app-links">
                    <a href="./?view=notes" title="Notizen" aria-label="Notizen"<?= $notes ? ' aria-current="page"' : '' ?>>📋</a>
                </div>
            </nav>
            <nav class="history" aria-label="Chatverlauf" data-csrf="<?= e($csrf) ?>">
                <h2>Chats</h2>
                <p data-history-empty<?= $list === [] ? '' : ' hidden' ?>>Keine Chats vorhanden.</p>
                <?php foreach ($list as $index => $item):
                    $url = './' . chatUrl($item['owner_id'], $item['id']);
                    $current = ($chat['id'] ?? '') === $item['id'] && $chat['owner_id'] === $item['owner_id'];
                    $own = $item['owner_id'] === $user['id'];
                    ?>
                    <div class="history-item">
                        <a class="history-link" href="<?= e($url) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= e($item['title']) ?></a>
                        <button type="button" class="history-trigger" popovertarget="history-<?= $index ?>"
                            aria-label="Menü: <?= e($item['title']) ?>" hidden>☰</button>
                        <div class="history-menu" id="history-<?= $index ?>" popover>
                            <a href="<?= e($url) ?>" target="_blank" rel="noopener">In neuem Tab öffnen</a>
                            <button type="button" data-edit="rename_chat"<?= $own ? '' : ' disabled title="Nur der Owner kann den Chat umbenennen."' ?>>Umbenennen</button>
                            <button type="button" data-edit="delete_chat"<?= $own ? '' : ' disabled title="Nur der Owner kann den Chat löschen."' ?>>Löschen</button>
                        </div>
                    </div>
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
                    <?php settingsContent($user, $csrf, $agents, $edit, $config, $personas, $editPersona); ?>
                </div>
            <?php elseif ($notes): ?>
                <header class="chat-header"><h1>Notizen</h1></header>
                <div class="content workspace-scroll">
                    <?php feedback($error); ?>
                    <?php recordPanel($csrf, 'note', [], true); ?>
                </div>
            <?php elseif ($chat !== null): ?>
                <?php conversation($csrf, $chat, $access, $chat['owner_id'] === $user['id'] ? $agents : agents($chat['owner_id']), $config, $error, '', $newLink, $accessTab); ?>
            <?php else: ?>
                <div class="content empty">
                    <?php feedback($error); ?>
                    <h1>Deine Chats</h1>
                    <p>Wähle einen Chat oder starte einen neuen.</p>
                </div>
            <?php endif; ?>
        </main>
    </div>
    <?php if ($settings || $notes): ?>
        <script defer src="<?= e(assetUrl('record-library.js')) ?>"></script>
    <?php endif; ?>
    <?php
    pageFooter();
}

function chatReferenceFields(array $chat, string $share = ''): void
{
    ?>
    <input type="hidden" name="chat_id" value="<?= e($chat['id']) ?>">
    <input type="hidden" name="chat_owner" value="<?= e($chat['owner_id']) ?>">
    <input type="hidden" name="share_id" value="<?= e($share) ?>">
    <?php
}

function approvalForm(string $csrf, array $chat, ?array $item): void
{
    ?>
    <form action="./" method="post" class="approval stack" data-approval>
        <?php actionFields($csrf, 'tool_decision'); chatReferenceFields($chat); ?>
        <input type="hidden" name="turn_id" value="<?= e($item['turn'] ?? '') ?>">
        <input type="hidden" name="approval_id" value="<?= e($item['id'] ?? '') ?>">
        <strong><?= e($item ? $item['agent'] . ' · Anfrage von ' . $item['writer'] : '') ?></strong>
        <p><?= e($item['request']['summary'] ?? '') ?></p>
        <pre><code><?= e($item['request']['detail'] ?? '') ?></code></pre>
        <div class="actions">
            <button type="submit" class="primary" name="decision" value="allow">Erlauben</button>
            <button type="submit" name="decision" value="deny">Ablehnen</button>
        </div>
    </form>
    <?php
}

function conversation(string $csrf, array $chat, array $access, array $agents, array $config, ?string $error,
    string $share, ?string $newLink = null, ?string $accessTab = null): void
{
    $directAgent = directChatAgentId($chat);
    $agent = $directAgent === null ? null : findAgent($agents, $directAgent);
    $mentions = [];
    if ($directAgent === null && $access['write']) {
        foreach (chatAgentIds($chat) as $agentId) {
            $candidate = findAgent($agents, $agentId);
            if ($candidate !== null && agentAvailableForNewChat($candidate, $config)) {
                $mentions[] = '@' . $candidate['nickname'];
            }
        }
    }
    $messages = visibleChatMessages($chat, $access);
    $pending = pendingChatTurn($chat, $access);
    $waiting = isset($chat['tool_turns'][$pending]['approval']);
    $url = './' . chatUrl($chat['owner_id'], $chat['id'], $share);
    $updates = $url . '&view=chat_updates';
    ?>
    <header class="chat-header">
        <h1><?= e(chatTitle($chat, $access)) ?></h1>
        <?php if ($access['manage']): ?>
            <button type="button" class="share-trigger" data-share-open aria-haspopup="dialog" aria-controls="chat-access">Teilen 📤</button>
        <?php endif; ?>
    </header>
    <?php if ($access['manage']): ?>
        <?php chatAccessDialog($csrf, $chat, $agents, $config, $newLink, $accessTab, $accessTab !== null ? $error : null); ?>
    <?php endif; ?>
    <div class="content conversation workspace-scroll" data-chat-user="<?= e($access['nickname']) ?>"
        data-chat-url="<?= e($url) ?>" data-chat-updates="<?= e($updates) ?>">
        <div data-chat-messages>
            <?php if ($messages === []): ?>
                <p class="hint" data-empty-conversation>Keine sichtbaren Nachrichten.</p>
            <?php endif; ?>
            <?php foreach ($messages as $message): ?>
                <article data-message-id="<?= e($message['id']) ?>" class="message <?= $message['role'] === 'user' ? 'message-user' : '' ?>">
                    <h2><?= e(chatMessageNickname($chat, $message)) ?></h2>
                    <time datetime="<?= e($message['created_at']) ?>"><?= e($message['created_at']) ?></time>
                    <?php foreach ($message['tool_activity'] ?? [] as $activity): ?>
                        <?php $toolView = toolActivityView($activity); ?>
                        <details class="tool-call" data-status="<?= e($toolView['status']) ?>"
                            <?php if ($toolView['detail'] === null): ?>data-load-step="<?= (int) $toolView['step'] ?>"<?php endif; ?>>
                            <summary><span><?= e($toolView['summary']) ?></span><span><?= e($toolView['duration']) ?></span></summary>
                            <pre><code><?= e($toolView['detail'] ?? '') ?></code></pre>
                        </details>
                    <?php endforeach; ?>
                    <div<?php if (!empty($message['citations'])): ?> data-citations="<?= e(json_encode($message['citations'], JSON_THROW_ON_ERROR)) ?>"<?php endif; ?>><?= e($message['content']) ?></div>
                </article>
            <?php endforeach; ?>
        </div>
        <div data-stream-preview></div>
        <?php if ($access['manage']): ?>
            <div data-approvals aria-live="polite">
                <?php foreach (chatApprovals($chat, $access) as $item) approvalForm($csrf, $chat, $item); ?>
            </div>
            <template id="approval-template"><?php approvalForm($csrf, $chat, null); ?></template>
        <?php endif; ?>
        <div class="composer">
            <?php if ($accessTab === null): ?><?php feedback($error); ?><?php endif; ?>
            <p class="feedback" data-stream-error role="alert" hidden></p>
            <?php if (!$access['write']): ?>
                <p class="hint">Diese Freigabe erlaubt nur Lesen.</p>
            <?php elseif ($directAgent !== null && ($agent === null || agentProblems($agent, $config) !== [])): ?>
                <p class="hint">Dieser Agent ist nicht einsatzbereit. Der Verlauf bleibt verfügbar.</p>
            <?php else: ?>
                <?php if ($mentions !== []): ?>
                    <p class="hint">Agenten erwähnen: <?= e(implode(', ', $mentions)) ?></p>
                <?php endif; ?>
                <form action="./" method="post" class="stack" data-send<?= $waiting ? ' data-waiting' : '' ?>>
                    <?php actionFields($csrf, $pending === null ? 'send' : 'retry'); ?>
                    <?php chatReferenceFields($chat, $share); ?>
                    <input type="hidden" name="turn_id" value="<?= e($pending ?? bin2hex(random_bytes(16))) ?>">
                    <input type="hidden" name="timezone" value="">
                    <label<?= $pending !== null ? ' hidden' : '' ?>>Nachricht<textarea required name="message" rows="3"
                        maxlength="12000" placeholder="Nachricht schreiben"<?= $pending !== null ? ' disabled' : '' ?>></textarea></label>
                    <button class="primary"<?= $waiting ? ' disabled' : '' ?>><?= $waiting ? 'Wartet auf Bestätigung' : ($pending === null ? 'Senden' : 'Antwort erneut versuchen') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

function sharedChatPage(string $csrf, ?array $chat, ?array $access, string $owner, string $id, string $share,
    array $config, ?string $error): void
{
    pageHeader($chat === null ? 'Chat-Freigabe' : chatTitle($chat, $access));
    if ($chat === null) {
        ?>
        <main class="login">
            <h1>Chat-Freigabe öffnen</h1>
            <?php feedback($error); ?>
            <form action="./" method="post" class="stack" data-claim-share>
                <?php actionFields($csrf, 'claim_share'); ?>
                <?php chatReferenceFields(['owner_id' => $owner, 'id' => $id], $share); ?>
                <label>Freigabe-Token<input required name="token" maxlength="64" autocomplete="off"></label>
                <button class="primary">Freigabe öffnen</button>
            </form>
        </main>
        <?php
    } else {
        ?><main class="workspace"><?php
        conversation($csrf, $chat, $access, agents($owner), $config, $error, $share);
        ?></main><?php
    }
    pageFooter();
}

function historyFields(bool $withEnd = false): void
{
    ?>
    <label class="check"><input type="checkbox" name="include_history" value="1" checked>Bisherigen Verlauf freigeben</label>
    <label>Verlauf ab (optional)<input type="datetime-local" name="not_before"></label>
    <?php if ($withEnd): ?>
        <label>Verlauf bis (optional; nur bei Nur-Lesen-Links)<input type="datetime-local" name="not_after"></label>
    <?php endif;
}

function chatAccessDialog(string $csrf, array $chat, array $agents, array $config, ?string $newLink,
    ?string $activeTab, ?string $error): void
{
    $available = array_filter($agents, static fn(array $agent): bool =>
        agentAvailableForNewChat($agent, $config) && !in_array($agent['id'], chatAgentIds($chat), true));
    $timezone = new DateTimeZone($config['timezone'] ?? 'Europe/Vienna');
    $tabs = ['existing' => 'Bestehende Freigaben', 'account' => 'Konto hinzufügen',
        'link' => 'Freigabelink erstellen', 'agent' => 'KI-Agent hinzufügen'];
    ?>
    <dialog class="share-dialog" id="chat-access" aria-labelledby="share-dialog-title"
        data-share-tab="<?= e($activeTab ?? 'existing') ?>"<?= $activeTab !== null || $newLink !== null ? ' data-share-reopen' : '' ?>>
        <div class="panel-header">
            <h2 id="share-dialog-title">Teilnehmer und Freigaben</h2>
            <form method="dialog"><button>Schließen</button></form>
        </div>
        <div class="share-tabs" role="tablist" aria-label="Freigabeeinstellungen">
            <?php foreach ($tabs as $id => $label): ?>
                <button type="button" role="tab" id="share-tab-<?= e($id) ?>" aria-controls="share-panel-<?= e($id) ?>"
                    aria-selected="<?= $id === 'existing' ? 'true' : 'false' ?>"
                    tabindex="<?= $id === 'existing' ? '0' : '-1' ?>"><?= e($label) ?></button>
            <?php endforeach; ?>
        </div>
        <?php feedback($error); ?>
        <section id="share-panel-existing" role="tabpanel" aria-labelledby="share-tab-existing" tabindex="0">
            <?php if ($newLink !== null): ?>
                <p class="feedback">Link erstellt: <a data-new-share href="./<?= e($newLink) ?>">Freigabelink</a></p>
            <?php endif; ?>
            <?php chatAccessTable($csrf, $chat, $timezone); ?>
            <p class="hint share-timezone">Zeitangaben: <?= e($timezone->getName()) ?></p>
            <p class="hint" data-share-copy-status role="status"></p>
            <label data-share-copy-fallback hidden>Freigabe-URL<input type="url" readonly></label>
        </section>
        <section id="share-panel-account" role="tabpanel" aria-labelledby="share-tab-account" hidden>
            <form action="./" method="post" class="stack share-form">
                <?php actionFields($csrf, 'add_member'); ?>
                <?php chatReferenceFields($chat); ?>
                <label>Benutzername<input required name="username" maxlength="128"></label>
                <?php historyFields(); ?>
                <p class="hint">Zeitangaben: <?= e($timezone->getName()) ?></p>
                <button class="primary">Konto hinzufügen</button>
            </form>
        </section>
        <section id="share-panel-link" role="tabpanel" aria-labelledby="share-tab-link" hidden>
            <form action="./" method="post" class="stack share-form" data-share-link-form>
                <?php actionFields($csrf, 'create_share'); ?>
                <?php chatReferenceFields($chat); ?>
                <label>Zugriff<select name="share_kind"><option value="read">Nur lesen</option>
                    <option value="guest">Gast: lesen und schreiben</option></select></label>
                <label>Nickname (für Nur-Lesen-Links optional)<input name="nickname" maxlength="60"></label>
                <?php historyFields(true); ?>
                <p class="hint">Zeitangaben: <?= e($timezone->getName()) ?></p>
                <button class="primary">Link erstellen</button>
            </form>
        </section>
        <section id="share-panel-agent" role="tabpanel" aria-labelledby="share-tab-agent" tabindex="0" hidden>
            <?php if ($available === []): ?>
                <p class="hint">Keine weiteren einsatzbereiten KI-Agenten verfügbar.</p>
            <?php else: ?>
                <form action="./" method="post" class="stack share-form">
                    <?php actionFields($csrf, 'add_chat_agent'); ?>
                    <?php chatReferenceFields($chat); ?>
                    <label>KI-Agent<select name="participant_id">
                        <?php foreach ($available as $agent): ?>
                            <option value="<?= e($agent['id']) ?>"><?= e($agent['nickname']) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <button class="primary">KI-Agent hinzufügen</button>
                </form>
            <?php endif; ?>
        </section>
    </dialog>
    <?php
}

function chatAccessTable(string $csrf, array $chat, DateTimeZone $timezone): void
{
    $shares = $chat['shares'] ?? [];
    $key = $shares !== [] ? shareLinkKey(true) : null;
    ?>
    <div class="share-table-wrap" tabindex="0" role="region" aria-label="Bestehende Freigaben">
        <table class="share-table">
            <thead><tr>
                <th scope="col">Nickname</th><th scope="col">Typ</th><th scope="col">Berechtigung</th>
                <th scope="col">Verlauf ab</th><th scope="col">Verlauf bis</th><th scope="col">Aktionen</th>
            </tr></thead>
            <tbody>
                <?php foreach ($chat['participants'] as $participant): ?>
                    <?php
                    $isAgent = $participant['type'] === 'agent';
                    $isOwner = !$isAgent && $participant['id'] === $chat['owner_id'];
                    ?>
                    <tr>
                        <th scope="row"><?= e($participant['nickname'] ?? 'Owner') ?></th>
                        <td><?= $isAgent ? 'KI-Agent' : 'Plattformkonto' ?></td>
                        <td><?= $isOwner ? 'Owner' : ($isAgent ? 'Antworten' : 'Lesen und schreiben') ?></td>
                        <td><?= e(historyLimitLabel($participant['window']['not_before'] ?? null, $timezone)) ?></td>
                        <td><?= e(historyLimitLabel($participant['window']['not_after'] ?? null, $timezone)) ?></td>
                        <td>
                            <?php if (!$isOwner): ?>
                                <form action="./" method="post">
                                    <?php actionFields($csrf, 'remove_participant'); ?>
                                    <?php chatReferenceFields($chat); ?>
                                    <input type="hidden" name="participant_type" value="<?= e($participant['type']) ?>">
                                    <input type="hidden" name="participant_id" value="<?= e($participant['id']) ?>">
                                    <button>Entfernen</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($shares as $id => $grant): ?>
                    <?php $guest = $grant['kind'] === 'guest'; ?>
                    <tr>
                        <th scope="row"><?= e($grant['nickname']) ?></th>
                        <td><?= $guest ? 'Gastlink' : 'Nur-Lesen-Link' ?></td>
                        <td><?= $guest ? 'Lesen und schreiben' : 'Nur lesen' ?></td>
                        <td><?= e(historyLimitLabel($grant['window']['not_before'] ?? null, $timezone)) ?></td>
                        <td><?= e(historyLimitLabel($grant['window']['not_after'] ?? null, $timezone)) ?></td>
                        <td><div class="share-row-actions">
                            <button type="button" class="share-copy" title="Freigabe URL kopieren" aria-label="Freigabe URL kopieren"
                                data-copy-share="./<?= e(shareUrl($chat, $id, shareLinkToken($chat, $id, $key))) ?>">📋</button>
                            <form action="./" method="post">
                                <?php actionFields($csrf, 'revoke_share'); ?>
                                <?php chatReferenceFields($chat, $id); ?>
                                <button>Widerrufen</button>
                            </form>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

function historyLimitLabel(?string $value, DateTimeZone $timezone): string
{
    return $value === null ? 'Offen' : (new DateTimeImmutable($value))->setTimezone($timezone)->format('d.m.Y H:i');
}

function settingsContent(array $user, string $csrf, array $agents, ?array $edit, array $config,
    array $personas, ?array $editPersona): void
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
    <?php agentList($csrf, $agents, $config, $personas); ?>
    <?php if ($edit !== null) agentEditor($csrf, $edit, $config, $personas); ?>
    <?php personaList($csrf, $personas, $agents); ?>
    <?php if ($editPersona !== null) personaEditor($csrf, $editPersona); ?>
    <?php recordPanel($csrf, 'memory', $personas); ?>
    <?php recordPanel($csrf, 'note', []); ?>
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

function recordPanel(string $csrf, string $group, array $personas, bool $standalone = false): void
{
    $memory = $group === 'memory';
    $id = $memory ? 'memories' : 'notes';
    $label = $memory ? 'Memories' : 'Notizen';
    $tabs = ['list' => 'Auflisten', 'search' => 'Suche', 'transfer' => 'Export/Import', 'trash' => 'Papierkorb'];
    ?>
    <?php if ($standalone): ?>
        <section class="record-library" id="<?= $id ?>" data-group="<?= $group ?>" aria-label="<?= $label ?>">
    <?php else: ?>
        <details class="panel record-library" id="<?= $id ?>" data-group="<?= $group ?>">
            <summary><h2><?= $label ?></h2></summary>
    <?php endif; ?>
        <?php if ($memory && !$personas): ?>
            <p class="hint">Keine Persona vorhanden. <a href="./?view=settings&amp;persona=new#persona-form">Persona anlegen</a></p>
        <?php else: ?>
            <div class="record-body" data-csrf="<?= e($csrf) ?>">
                <template data-record-row>
                    <div class="record-row">
                        <details class="record-entry">
                            <summary>
                                <span class="record-title"></span>
                                <span class="record-stamp"></span>
                            </summary>
                            <p></p><code></code>
                        </details>
                        <div class="record-actions">
                            <button class="record-edit" type="button" title="Bearbeiten">✏️</button>
                            <button class="record-delete" type="button" title="In den Papierkorb verschieben">🗑️</button>
                        </div>
                    </div>
                </template>
                <template data-trash-actions>
                    <div class="actions trash-actions">
                        <button type="button" data-restore>Wiederherstellen</button>
                        <button type="button" data-purge>Endgültig löschen</button>
                    </div>
                </template>
                <template data-record-editor>
                    <form class="stack record-editor">
                        <label>Titel<input name="title" required></label>
                        <label>Inhalt<textarea name="content" rows="6" required></textarea></label>
                        <p class="feedback" role="alert" hidden></p>
                        <div class="actions">
                            <button class="primary" type="submit">Speichern</button>
                            <button type="button" data-cancel>Abbrechen</button>
                        </div>
                    </form>
                </template>
                <?php if ($memory): ?>
                    <label class="record-scope">Persona
                        <select name="persona_id">
                            <?php foreach ($personas as $persona): ?>
                                <option value="<?= e($persona['id']) ?>"><?= e($persona['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <div class="record-tabs">
                    <div role="tablist" aria-label="<?= $label ?>">
                        <?php foreach ($tabs as $tab => $text): ?>
                            <button type="button" role="tab" data-tab="<?= $tab ?>" id="<?= $id ?>-tab-<?= $tab ?>"
                                aria-controls="<?= $id ?>-<?= $tab ?>" aria-selected="<?= $tab === 'list' ? 'true' : 'false' ?>"
                                tabindex="<?= $tab === 'list' ? '0' : '-1' ?>"><?= $text ?></button>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="record-add" title="Element hinzufügen" aria-label="Element hinzufügen">✚</button>
                </div>
                <div class="record-row record-new"></div>
                <?php foreach (['list','search','trash'] as $tab): ?>
                    <section role="tabpanel" id="<?= $id ?>-<?= $tab ?>" aria-labelledby="<?= $id ?>-tab-<?= $tab ?>"<?= $tab !== 'list' ? ' hidden' : '' ?>>
                        <?php if ($tab === 'search'): ?>
                            <label>In Titel und Inhalt suchen<input type="search" autocomplete="off" placeholder="Suchbegriff eingeben"></label>
                        <?php endif; ?>
                        <p class="hint" role="status"></p>
                        <div data-entries></div>
                    </section>
                <?php endforeach; ?>
                <section role="tabpanel" id="<?= $id ?>-transfer" aria-labelledby="<?= $id ?>-tab-transfer" hidden>
                    <p class="hint"><?= $memory ? 'Nur für die gewählte Persona.' : 'Nur für deine persönlichen Notizen.' ?>
                        Der Import vergibt neue IDs und überspringt identische Titel-Inhalt-Paare im Ziel.</p>
                    <?php foreach (['active' => 'Aktive Einträge', 'trash' => 'Papierkorb'] as $target => $heading): ?>
                        <section data-transfer="<?= $target ?>">
                            <h3><?= $heading ?></h3>
                            <?php if ($target === 'trash'): ?>
                                <p class="hint">Gelöschte Einträge bleiben beim Import im Papierkorb.</p>
                            <?php endif; ?>
                            <button type="button" data-export><?= $target === 'trash' ? 'Papierkorb' : 'JSON' ?> exportieren</button>
                            <form class="stack" data-import>
                                <label>JSON-Datei (max. 1 MB)<input type="file" name="archive" accept=".json,application/json" required></label>
                                <button class="primary" type="submit"><?= $target === 'trash' ? 'Papierkorb' : 'JSON' ?> importieren</button>
                            </form>
                            <p class="hint" role="status"></p>
                        </section>
                    <?php endforeach; ?>
                </section>
                <p class="feedback" role="alert" hidden></p>
            </div>
        <?php endif; ?>
    <?= $standalone ? '</section>' : '</details>' ?>
    <?php
}

function personaList(string $csrf, array $personas, array $agents): void
{
    $assigned = [];
    foreach ($agents as $agent) {
        if (isset($agent['persona_id'])) {
            $assigned[$agent['persona_id']][] = $agent['nickname'] !== '' ? $agent['nickname'] : 'Agent ohne Namen';
        }
    }
    ?>
    <section id="personas" class="panel">
        <header class="panel-header">
            <h2>Personas</h2>
            <a class="button primary" href="./?view=settings&amp;persona=new#persona-form">Persona hinzufügen</a>
        </header>
        <?php if (!$personas): ?>
            <p class="hint">Mit einer Persona kannst du denselben Systemprompt für mehrere Agenten verwenden.</p>
        <?php else: ?>
            <div class="agent-table-wrap">
                <table class="agent-table persona-table" aria-label="Deine Personas">
                    <thead><tr><th scope="col">Name</th><th scope="col">Agenten</th><th scope="col">Aktionen</th></tr></thead>
                    <tbody>
                        <?php foreach ($personas as $persona): ?>
                            <tr>
                                <th scope="row">
                                    <?= e($persona['name']) ?>
                                    <?php if ($persona['description'] !== ''): ?>
                                        <p class="hint"><?= e($persona['description']) ?></p>
                                    <?php endif; ?>
                                </th>
                                <td><?= e(implode(', ', $assigned[$persona['id']] ?? ['–'])) ?></td>
                                <td>
                                    <div class="agent-actions">
                                        <a href="./?view=settings&amp;persona=<?= e($persona['id']) ?>#persona-form">Bearbeiten</a>
                                        <button class="quiet" type="button" aria-haspopup="dialog" aria-controls="duplicate-persona"
                                            data-duplicate-persona="<?= e($persona['id']) ?>" data-name="<?= e($persona['name']) ?>">Duplizieren</button>
                                        <form action="./" method="post" data-confirm="Persona „<?= e($persona['name']) ?>“ löschen? Die zugeordneten Agenten bleiben mit ihren eigenen Systemprompts erhalten.">
                                            <?php actionFields($csrf, 'delete_persona'); ?>
                                            <input type="hidden" name="persona_id" value="<?= e($persona['id']) ?>">
                                            <button class="quiet">Löschen</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <dialog class="model-dialog" id="duplicate-persona" aria-labelledby="duplicate-persona-title" aria-describedby="duplicate-persona-question">
                <h2 id="duplicate-persona-title">Persona duplizieren</h2>
                <form action="./" method="post" class="stack">
                    <?php actionFields($csrf, 'duplicate_persona'); ?>
                    <input type="hidden" name="persona_id">
                    <p id="duplicate-persona-question">Möchtest du die Memories von „<strong data-copy-name></strong>“ mitkopieren?</p>
                    <p class="hint">Die Kopie übernimmt keine Agenten. Kopierte Memories sind unabhängig vom Original. Der Papierkorb bleibt außen vor.</p>
                    <div class="actions">
                        <button type="submit" name="copy_memories" value="1">Mit Memories</button>
                        <button type="submit" name="copy_memories" value="0">Ohne Memories</button>
                        <button type="button" data-cancel autofocus>Abbrechen</button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>
    </section>
    <?php
}

function personaEditor(string $csrf, array $persona): void
{
    ?>
    <section class="panel agent-editor" id="persona-form">
        <h2><?= $persona['id'] === 'new' ? 'Neue Persona' : 'Persona bearbeiten' ?></h2>
        <form action="./" method="post" enctype="multipart/form-data" class="stack">
            <?php actionFields($csrf, 'save_persona'); ?>
            <input type="hidden" name="persona_id" value="<?= e($persona['id']) ?>">
            <label>Name<input name="name" required maxlength="80" value="<?= e($persona['name']) ?>"></label>
            <label>Beschreibung (optional)<input name="description" maxlength="500" value="<?= e($persona['description']) ?>"></label>
            <p class="hint">Name und Beschreibung dienen nur der Übersicht und werden nicht an das Modell gesendet.</p>
            <label>Systemprompt<textarea name="system_prompt" rows="7" maxlength="12000"><?= e($persona['system_prompt']) ?></textarea></label>
            <p class="hint">Änderungen gelten ab der nächsten Anfrage für alle zugeordneten Agenten, auch in bestehenden Chats.</p>
            <fieldset class="persona-tools">
                <legend>Tools</legend>
                <p class="hint">Nur der Chat-Owner kann Aufrufe bestätigen. Ergebnisse sind im Chatverlauf sichtbar.</p>
                <?php foreach (personaToolGroups() as $key => $group): ?>
                    <details class="tool-group" data-intro="<?= e($group['intro']) ?>"
                        <?php if (isset($group['joint_hint'])): ?>data-joint-hint="<?= e($group['joint_hint']) ?>"<?php endif; ?>>
                        <summary><?= e($group['label']) ?></summary>
                        <?php foreach ($group['tools'] as $name => $label):
                            $mode = !in_array($name, $persona['tools'] ?? [], true) ? 'off'
                                : (in_array($name, $persona['confirm_tools'] ?? [], true) ? 'confirm' : 'auto'); ?>
                            <?php if ($name === 'web_search_openai'): ?>
                                <label class="check web-search-option">
                                    <input type="checkbox" name="tool_modes[web_search_openai]" value="auto" data-hint="<?= e($group['hints'][$name]) ?>"<?= $mode !== 'off' ? ' checked' : '' ?>>
                                    Websuche über OpenAI (web_search_openai)
                                </label>
                                <p class="hint">Ohne Einzelbestätigung. Nur an offiziellen OpenAI-Endpunkten. Bei Responses entscheidet das Modell; bei Chat Completions nur mit gpt-5-search-api (sucht immer). Andere Modelle bleiben unverändert. Es können Kosten entstehen.</p>
                                <?php continue; ?>
                            <?php endif; ?>
                            <label class="tool-mode">
                                <span><?= e(explode(' · ', $label, 2)[1] ?? $label) ?><small><?= e($name) ?></small></span>
                                <select name="tool_modes[<?= e($name) ?>]" data-hint="<?= e($group['hints'][$name]) ?>">
                                    <?php foreach (['off' => 'Deaktiviert', 'confirm' => 'Mit Bestätigung', 'auto' => 'Automatisch'] as $value => $text): ?>
                                        <option value="<?= $value ?>"<?= $mode === $value ? ' selected' : '' ?>><?= $text ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endforeach; ?>
                        <?php if ($key === 'memory'): ?>
                            <label class="check"><input type="checkbox" name="memory_start" value="1"<?= !empty($persona['memory_start']) ? ' checked' : '' ?>>
                                Beim Chatstart automatisch Memories auflisten</label>
                            <p class="hint">Wie „Auflisten“: IDs und Titel, ohne Inhalte. Einmal pro neuem Chat, unabhängig vom Zugriff des Agenten auf „Auflisten“.</p>
                        <?php endif; ?>
                        <div class="prompt-option">
                            <label class="check"><input type="checkbox" name="append_groups[]" value="<?= e($key) ?>"<?= in_array($key, $persona['append_groups'] ?? [], true) ? ' checked' : '' ?>>
                                Beschreibung an Systemprompt anhängen</label>
                            <button type="button" class="model-info" data-tool-info="<?= e($key) ?>" aria-haspopup="dialog"
                                aria-label="Prompt-Zusatz für <?= e($group['label']) ?> anzeigen">ℹ️</button>
                        </div>
                        <div class="hint tool-tooltip" role="tooltip" hidden></div>
                    </details>
                <?php endforeach; ?>
            </fieldset>
            <div class="actions"><button class="primary">Persona speichern</button><a href="./?view=settings#personas">Abbrechen</a></div>
        </form>
        <dialog class="model-dialog" id="tool-description" aria-labelledby="tool-heading">
            <div class="panel-header"><h2 id="tool-heading">Zusatz zum Systemprompt</h2>
                <form method="dialog"><button>Schließen</button></form></div>
            <textarea rows="12" readonly aria-label="Prompt-Zusatz"></textarea>
            <button type="button" data-copy-description>Kopieren</button>
            <p class="hint" role="status"></p>
        </dialog>
    </section>
    <?php
}

function agentList(string $csrf, array $agents, array $config, array $personas): void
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
                                <th scope="row">
                                    <?= e($agent['nickname'] !== '' ? $agent['nickname'] : 'Agent ohne Namen') ?>
                                    <?php if (isset($personas[$agent['persona_id'] ?? ''])): ?>
                                        <p class="hint">Persona: <?= e($personas[$agent['persona_id']]['name']) ?></p>
                                    <?php endif; ?>
                                </th>
                                <td><?= e($agent['model'] !== '' ? $agent['model'] : '–') ?></td>
                                <td><?= agentAvailableForNewChat($agent, $config) ? 'Einsatzbereit' : 'Entwurf' ?></td>
                                <td>
                                    <div class="agent-actions">
                                        <a href="./?view=settings&amp;agent=<?= e($agent['id']) ?>#agent-form">Bearbeiten</a>
                                        <form action="./" method="post">
                                            <?php actionFields($csrf, 'duplicate_agent'); ?>
                                            <input type="hidden" name="agent_id" value="<?= e($agent['id']) ?>">
                                            <button class="quiet">Duplizieren</button>
                                        </form>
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

function agentEditor(string $csrf, array $agent, array $config, array $personas): void
{
    $problems = agentProblems($agent, $config);
    $hasPersona = isset($personas[$agent['persona_id'] ?? '']);
    $suggestedEndpoints = array_unique([
        OPENAI_ENDPOINTS[$agent['protocol']] ?? OPENAI_ENDPOINTS['openai'],
        ...($config['allowed_agent_endpoints'] ?? []),
    ]);
    ?>
    <section class="panel agent-editor" id="agent-form">
        <h2>Agent bearbeiten</h2>
        <form action="./" method="post" enctype="multipart/form-data" class="stack" novalidate>
            <?php actionFields($csrf, 'save_agent'); ?>
            <input type="hidden" name="agent_id" value="<?= e($agent['id']) ?>">
            <label class="check"><input type="checkbox" name="is_draft" value="1"<?= !agentAvailableForNewChat($agent, $config) ? ' checked' : '' ?>>Ist Entwurf</label>
            <p class="hint">Entwürfe lassen sich jederzeit speichern. Für neue Chats muss der Agent vollständig sein und „Ist Entwurf“ ausgeschaltet sein.</p>
            <?php if ($problems !== []): ?>
                <ul class="agent-problems hint"><?php foreach ($problems as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <div class="field-grid">
                <label>Nickname<input name="nickname" maxlength="<?= max(60, strlen($agent['nickname'])) ?>" value="<?= e($agent['nickname']) ?>"></label>
                <div class="model-field">
                    <div class="model-field-label">
                        <label for="agent-model">Modell</label>
                        <button type="button" class="model-info" data-model-info hidden aria-haspopup="dialog"
                            aria-controls="agent-models" aria-label="Verfügbare Modelle anzeigen" title="Verfügbare Modelle anzeigen">ℹ️</button>
                    </div>
                    <input id="agent-model" name="model" maxlength="160" value="<?= e($agent['model']) ?>">
                </div>
                <label>Protokoll
                    <select name="protocol">
                        <?php foreach (['openai' => 'OpenAI – Chat Completions', 'responses' => 'OpenAI – Responses API'] as $key => $label): ?>
                            <option value="<?= $key ?>" data-endpoint="<?= e(OPENAI_ENDPOINTS[$key]) ?>"<?= $agent['protocol'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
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
            <label>Persona
                <select name="persona_id">
                    <option value="">Ohne Persona</option>
                    <?php foreach ($personas as $persona): ?>
                        <option value="<?= e($persona['id']) ?>"<?= ($agent['persona_id'] ?? null) === $persona['id'] ? ' selected' : '' ?>><?= e($persona['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label<?= $hasPersona ? ' hidden' : '' ?>>Eigener Systemprompt (optional)
                <textarea name="system_prompt" rows="5" maxlength="12000"<?= $hasPersona ? ' disabled' : '' ?>><?= e($agent['system_prompt'] ?? '') ?></textarea>
            </label>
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
