async function* chatEvents(body) {
    const reader = body.getReader();
    const decoder = new TextDecoder();
    let remaining = '';
    try {
        while (true) {
            const {done, value} = await reader.read();
            if (done) return;
            const lines = (remaining + decoder.decode(value, {stream: true})).split('\n');
            remaining = lines.pop();
            for (const line of lines) {
                if (line.startsWith('data: ')) yield JSON.parse(line.slice(6));
            }
        }
    } finally {
        reader.releaseLock();
    }
}

function localIsoTime(utc) {
    const date = new Date(utc);
    if (Number.isNaN(date.getTime())) return utc;
    // Use the browser's offset at the event, not today's daylight saving offset.
    const offset = -date.getTimezoneOffset();
    const local = new Date(date.getTime() + offset * 60000).toISOString().slice(0, 19);
    const two = value => String(value).padStart(2, '0');
    const minutes = Math.abs(offset);
    return local + (offset < 0 ? '-' : '+') + two(Math.floor(minutes / 60)) + ':' + two(minutes % 60);
}

function setMessageTime(time, utc) {
    time.dateTime = utc;
    time.textContent = localIsoTime(utc);
}

function showChatMessage(timeline, nickname, content, createdAt, userMessage = false) {
    const article = document.createElement('article');
    article.className = userMessage ? 'message message-user' : 'message';
    const title = document.createElement('h2');
    title.textContent = nickname;
    const time = document.createElement('time');
    setMessageTime(time, createdAt);
    const paragraph = document.createElement('div');
    const text = document.createTextNode(content);
    paragraph.append(text);
    article.append(title, time, paragraph);
    timeline.append(article);
    return text;
}

function showToolActivity(text, activity) {
    const paragraph = text.parentElement;
    let row = paragraph.parentElement.querySelectorAll('.tool-call')[activity.step];
    if (!row) {
        row = document.createElement('details');
        row.className = 'tool-call';
        const summary = document.createElement('summary');
        summary.append(document.createElement('span'), document.createElement('span'));
        const pre = document.createElement('pre');
        pre.append(document.createElement('code'));
        row.append(summary, pre);
        paragraph.before(row);
    }
    row.dataset.status = activity.status;
    row.querySelector('summary span:first-child').textContent = activity.summary;
    row.querySelector('summary span:last-child').textContent = activity.duration;
    if (activity.detail === null) row.dataset.loadStep = activity.step;
    row.querySelector('code').textContent = activity.detail ?? '';
}

// Keep sidebar popovers in the viewport, including inside the scrollable history.
function placeSidebarMenu(trigger, menu) {
    if (!menu.matches(':popover-open')) return;
    const rect = trigger.getBoundingClientRect();
    const below = rect.bottom + menu.offsetHeight <= window.innerHeight;
    menu.style.top = Math.max(0, below ? rect.bottom : rect.top - menu.offsetHeight) + 'px';
    menu.style.left = Math.max(0, rect.right - menu.offsetWidth) + 'px';
}

const newChat = document.querySelector('.new-chat');
if (newChat) {
    const picker = newChat.querySelector('.agent-picker');
    const trigger = newChat.querySelector('[popovertarget]');
    const updateTitle = () => {
        const names = Array.from(picker.querySelectorAll('input:checked'), input => input.labels[0].textContent.trim());
        const title = names.length ? 'Neuer Chat mit ' + names.join(', ') : 'Neuer Chat ohne Agent';
        for (const button of newChat.querySelectorAll('button')) button.title = title;
    };
    picker.addEventListener('change', updateTitle);
    window.addEventListener('pageshow', updateTitle);
    picker.addEventListener('toggle', () => placeSidebarMenu(trigger, picker));
}

const historyList = document.querySelector('.history');

function setChatTitle(link, title) {
    if (link) {
        link.textContent = title;
        link.parentElement.querySelector('.history-trigger').setAttribute('aria-label', 'Menü: ' + title);
    }
    if (!link || link.hasAttribute('aria-current')) {
        document.querySelector('.chat-header h1').textContent = title;
        document.title = title + ' · Chat1';
    }
}

function removeHistoryItem(item) {
    if (!item) return;
    item.remove();
    historyList.querySelector('[data-history-empty]').hidden = !!historyList.querySelector('.history-item');
}

if (historyList && typeof HTMLElement.prototype.showPopover === 'function') {
    for (const item of historyList.querySelectorAll('.history-item')) {
        const trigger = item.querySelector('.history-trigger');
        const menu = item.querySelector('.history-menu');
        const link = item.querySelector('.history-link');
        trigger.hidden = false;
        menu.addEventListener('toggle', () => placeSidebarMenu(trigger, menu));
        menu.addEventListener('click', async (event) => {
            menu.hidePopover();
            const action = event.target.dataset.edit;
            if (!action || trigger.disabled) return;
            const chat = new URL(link.href).searchParams;
            const body = new URLSearchParams({
                action, csrf: historyList.dataset.csrf, chat_id: chat.get('chat'), chat_owner: chat.get('owner'),
            });
            if (action === 'rename_chat') {
                const title = window.prompt('Neuer Chat-Titel:', link.textContent)?.trim();
                if (!title || title === link.textContent) return;
                body.set('title', title);
            } else if (action !== 'delete_chat' ||
                !window.confirm('Chat „' + link.textContent + '“ für alle Teilnehmer endgültig löschen?')) {
                return;
            }
            trigger.disabled = true;
            try {
                const response = await fetch('./', {method: 'POST', body});
                const result = await response.json();
                if (!response.ok) {
                    window.alert(result.error);
                } else if (action === 'rename_chat') {
                    setChatTitle(link, result.title);
                } else if (link.hasAttribute('aria-current')) {
                    window.location.replace('./');
                } else {
                    removeHistoryItem(item);
                }
            } catch {
                window.alert('Die Änderung konnte nicht bestätigt werden. Bitte lade die Seite neu.');
            } finally {
                trigger.disabled = false;
            }
        });
    }
    const closeSidebarMenu = () => document.querySelector('.sidebar :popover-open')?.hidePopover();
    window.addEventListener('resize', closeSidebarMenu);
    window.addEventListener('scroll', closeSidebarMenu);
    historyList.addEventListener('scroll', closeSidebarMenu);
}

const conversation = document.querySelector('[data-chat-url]');
const timeline = conversation?.querySelector('[data-chat-messages]');
const preview = conversation?.querySelector('[data-stream-preview]');
const sendForm = conversation?.querySelector('form[data-send]');

if (conversation) {
    for (const time of timeline.querySelectorAll('time')) setMessageTime(time, time.dateTime);
}

if (conversation || document.querySelector('.record-body')) {
    // Touch browsers can keep :hover active even after tapping elsewhere.
    const surface = document.documentElement;
    document.addEventListener('pointerover', event => {
        const touch = event.pointerType !== 'mouse';
        if (touch === surface.classList.contains('using-touch')) return;
        surface.classList.toggle('using-touch', touch);
        surface.querySelector('.is-tapped')?.classList.remove('is-tapped');
    });
    document.addEventListener('pointerup', event => {
        if (event.pointerType === 'mouse') return;
        surface.querySelector('.is-tapped')?.classList.remove('is-tapped');
        event.target.closest('.message, .record-row')?.classList.add('is-tapped');
    });
}

// Insert sources at provider offsets, measured in Unicode code points, not UTF-16 units.
// Article text and fetched HTML are never interpreted as markup.
function linkSources(paragraph, citations) {
    if (!citations?.length) return;
    const chars = Array.from(paragraph.textContent);
    const fragment = document.createDocumentFragment();
    let position = 0;
    const seen = new Set();
    for (const citation of [...citations].sort((a, b) => a.at - b.at)) {
        let url;
        try { url = new URL(citation.url); } catch { continue; }
        if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) continue;
        const at = Math.min(chars.length, Math.max(position, citation.at));
        const key = at + ':' + url.href;
        if (seen.has(key)) continue;
        seen.add(key);
        fragment.append(chars.slice(position, at).join(''));
        const link = document.createElement('a');
        link.className = 'source-link';
        link.href = url.href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.title = citation.title || url.href;
        link.textContent = url.hostname;
        fragment.append(link);
        position = at;
    }
    fragment.append(chars.slice(position).join(''));
    paragraph.replaceChildren(fragment);
}
for (const paragraph of timeline?.querySelectorAll('[data-citations]') ?? []) {
    linkSources(paragraph, JSON.parse(paragraph.dataset.citations));
    delete paragraph.dataset.citations;
}

function syncChatMessages(messages) {
    // Keep unchanged nodes so live updates don't clear a text selection or tap.
    const existing = timeline.querySelectorAll('.message');
    let index = 0;
    while (index < existing.length && index < messages.length) {
        const article = existing[index];
        const message = messages[index];
        if (article.querySelector('time').dateTime !== message.created_at ||
            article.querySelector('h2').textContent !== message.nickname ||
            article.dataset.messageId !== message.id ||
            article.classList.contains('message-user') !== (message.role === 'user')) break;
        index++;
    }
    for (let i = index; i < existing.length; i++) existing[i].remove();
    if (messages.length) timeline.querySelector('[data-empty-conversation]')?.remove();
    const additions = document.createDocumentFragment();
    for (const message of messages.slice(index)) {
        const text = showChatMessage(additions, message.nickname, message.content, message.created_at, message.role === 'user');
        text.parentElement.closest('article').dataset.messageId = message.id;
        for (const activity of message.tool_activity ?? []) showToolActivity(text, activity);
        linkSources(text.parentElement, message.citations);
    }
    timeline.append(additions);
}

// Details use the same permission-checked URL as live updates, including shared links.
timeline?.addEventListener('toggle', async event => {
    const row = event.target;
    if (!row.matches('details[data-load-step]') || !row.open || row.dataset.loading) return;
    const url = new URL(conversation.dataset.chatUpdates, location.href);
    url.searchParams.set('tool_message', row.closest('article').dataset.messageId);
    url.searchParams.set('step', row.dataset.loadStep);
    row.dataset.loading = '1';
    const code = row.querySelector('code');
    code.textContent = 'Wird geladen …';
    try {
        const response = await fetch(url);
        const data = await response.json();
        if (!response.ok || typeof data.detail !== 'string') throw new Error();
        code.textContent = data.detail;
        delete row.dataset.loadStep;
    } catch {
        code.textContent = 'Nicht verfügbar. Zum erneuten Laden schließen und wieder öffnen.';
    } finally {
        delete row.dataset.loading;
    }
}, true);

function nearChatEnd() {
    return conversation.scrollHeight - conversation.scrollTop - conversation.clientHeight <= 120;
}

function scrollToChatEnd() {
    conversation.scrollTop = conversation.scrollHeight;
}

const sidebarToggle = document.querySelector('.sidebar-toggle');
if (sidebarToggle) {
    const sidebar = document.getElementById('sidebar');
    const brandRow = sidebarToggle.parentElement;
    const layout = sidebar.parentElement;
    const storageKey = 'chat1:sidebar-hidden:' + window.location.pathname;

    function showSidebar(visible) {
        const atEnd = conversation && nearChatEnd();
        // Move the same control outside the sidebar so the entire aside can be hidden.
        if (visible) brandRow.append(sidebarToggle);
        else layout.prepend(sidebarToggle);
        sidebar.hidden = !visible;
        sidebarToggle.textContent = visible ? '❮' : '❯';
        sidebarToggle.setAttribute('aria-expanded', String(visible));
        if (atEnd) scrollToChatEnd();
    }

    sidebarToggle.hidden = false;
    try {
        if (sessionStorage.getItem(storageKey) === '1') showSidebar(false);
    } catch { /* Storage is optional. */ }
    sidebarToggle.addEventListener('click', () => {
        showSidebar(sidebar.hidden);
        sidebarToggle.focus({preventScroll: true});
        try {
            sessionStorage.setItem(storageKey, sidebar.hidden ? '1' : '0');
        } catch { /* The toggle still works when browser storage is blocked. */ }
    });
}

function syncApprovals(items) {
    const list = conversation.querySelector('[data-approvals]');
    if (!list) return;
    const forms = [...list.querySelectorAll('form')];
    if (forms.length === items.length && forms.every((form, i) => form.elements.approval_id.value === items[i].id)) return;
    list.replaceChildren(...items.map(item => {
        const form = document.querySelector('#approval-template').content.querySelector('form').cloneNode(true);
        form.elements.turn_id.value = item.turn;
        form.elements.approval_id.value = item.id;
        form.querySelector('strong').textContent = item.agent + ' · Anfrage von ' + item.writer;
        form.querySelector('p').textContent = item.request.summary;
        form.querySelector('code').textContent = item.request.detail;
        return form;
    }));
}

if (conversation) {
    const composer = conversation.querySelector('.composer');
    const errorBox = composer.querySelector('[data-stream-error]');
    let partial = null;

    conversation.addEventListener('submit', async (event) => {
        const form = event.target;
        const approval = form.matches('[data-approval]');
        if (!approval && form !== sendForm) return;
        const button = event.submitter || form.querySelector('button');
        const action = form.elements.namedItem('action');
        const input = form.elements.namedItem('message');
        if (button.disabled || conversation.dataset.sending) {
            event.preventDefault();
            return;
        }
        try {
            if (!approval) form.elements.namedItem('timezone').value = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        } catch { /* The server uses its configured zone if unavailable. */ }
        if (typeof ReadableStream === 'undefined' || typeof TextDecoder === 'undefined') return;
        event.preventDefault();
        const body = new URLSearchParams(new FormData(form));
        if (approval) body.set('decision', button.value);
        const oldLabel = button.textContent;
        button.disabled = true;
        conversation.dataset.sending = '1';
        button.textContent = 'Warte auf Antwort …';
        composer.querySelector('.feedback:not([data-stream-error])')?.remove();
        errorBox.hidden = true;
        let nickname = '';
        let failure = 'Die Verbindung wurde unterbrochen. Bitte versuche es erneut.';
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', headers: {Accept: 'text/event-stream'}, body,
            });
            const contentType = response.headers.get('Content-Type') || '';
            if (response.ok && response.body && contentType.startsWith('text/event-stream')) {
                for await (const event of chatEvents(response.body)) {
                    if (event.type === 'start') {
                        partial?.parentElement.closest('article').remove();
                        partial = null;
                        nickname = event.nickname;
                        if (typeof event.message === 'string') {
                            conversation.querySelector('[data-empty-conversation]')?.remove();
                            showChatMessage(timeline, conversation.dataset.chatUser, event.message, event.created_at, true);
                        }
                        if (!approval && nickname !== '') {
                            action.value = 'retry';
                            input.disabled = true;
                            input.closest('label').hidden = true;
                        }
                        scrollToChatEnd();
                    } else if (event.type === 'reply') {
                        if (partial) {
                            const article = partial.parentElement.closest('article');
                            setMessageTime(article.querySelector('time'), event.previous_created_at);
                            timeline.append(article);
                        }
                        nickname = event.nickname;
                        partial = null;
                    } else if (event.type === 'delta' || event.type === 'tool') {
                        const nearBottom = nearChatEnd();
                        partial ??= showChatMessage(preview, nickname, '', event.created_at);
                        if (event.type === 'tool') showToolActivity(partial, event.activity);
                        else partial.appendData(event.text);
                        if (nearBottom) scrollToChatEnd();
                    } else if (event.type === 'done') {
                        window.location.assign(conversation.dataset.chatUrl);
                        return;
                    } else if (event.type === 'error') {
                        failure = event.message;
                        break;
                    }
                }
            } else if (contentType.startsWith('application/json')) {
                failure = (await response.json()).error || failure;
            }
        } catch {
            // A disconnected stream is treated the same as a missing completion event.
        }
        errorBox.textContent = partial ? 'Antwort unvollständig. ' + failure : failure;
        errorBox.hidden = false;
        button.disabled = false;
        delete conversation.dataset.sending;
        button.textContent = action.value === 'retry' ? 'Antwort erneut versuchen' : oldLabel;
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) window.location.reload();
    });
}

if (conversation?.dataset.chatUpdates) {
    const url = new URL(conversation.dataset.chatUpdates, window.location.href);
    let version = '';
    async function refreshChat() {
        if (!document.hidden) {
            try {
                url.searchParams.set('version', version);
                const response = await fetch(url);
                if ([401, 403, 404].includes(response.status)) {
                    removeHistoryItem(historyList?.querySelector('.history-link[aria-current]')?.closest('.history-item'));
                    timeline.replaceChildren();
                    preview.replaceChildren();
                    syncApprovals([]);
                    sendForm?.remove();
                    document.querySelector('.chat-header h1').textContent = 'Chat nicht verfügbar';
                    document.title = 'Chat nicht verfügbar · Chat1';
                    const error = conversation.querySelector('[data-stream-error]');
                    error.textContent = 'Dieser Chat oder diese Freigabe ist nicht mehr verfügbar.';
                    error.hidden = false;
                    return;
                }
                if (response.status === 200 && !conversation.dataset.sending) {
                    const data = await response.json();
                    if (!conversation.dataset.sending) {
                        const nearBottom = nearChatEnd();
                        if (sendForm && sendForm.hasAttribute('data-waiting') !== data.waiting) {
                            window.location.reload();
                            return;
                        }
                        syncApprovals(data.approvals);
                        syncChatMessages(data.messages);
                        setChatTitle(historyList?.querySelector('.history-link[aria-current]'), data.title);
                        version = data.version;
                        if (nearBottom && !accessDialog?.open) scrollToChatEnd();
                    }
                }
            } catch {
                // A temporary communication failure is retried at the next refresh.
            }
        }
        setTimeout(refreshChat, 1800);
    }
    setTimeout(refreshChat, 1800);
}

const claimForm = document.querySelector('[data-claim-share]');
const shareToken = new URLSearchParams(window.location.hash.slice(1)).get('token');
if (claimForm && /^[0-9a-f]{64}$/.test(shareToken ?? '')) {
    claimForm.elements.namedItem('token').value = shareToken;
    claimForm.requestSubmit();
}
const accessDialog = document.querySelector('#chat-access');
const shareTrigger = document.querySelector('[data-share-open]');
if (accessDialog && shareTrigger && typeof accessDialog.showModal === 'function') {
    const tabs = Array.from(accessDialog.querySelectorAll('[role="tab"]'));
    const copyStatus = accessDialog.querySelector('[data-share-copy-status]');
    const copyFallback = accessDialog.querySelector('[data-share-copy-fallback]');

    function selectShareTab(active) {
        for (const tab of tabs) {
            const selected = tab === active;
            tab.setAttribute('aria-selected', String(selected));
            tab.tabIndex = selected ? 0 : -1;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = !selected;
        }
    }

    function openAccessDialog(tab = tabs[0]) {
        selectShareTab(tab);
        accessDialog.showModal();
        tab.focus();
    }

    function isBackdropClick(event) {
        if (event.target !== accessDialog) return false;
        const {left, top, right, bottom} = accessDialog.getBoundingClientRect();
        return event.clientX < left || event.clientX >= right || event.clientY < top || event.clientY >= bottom;
    }

    let pressStartedOnBackdrop = false;
    shareTrigger.addEventListener('click', () => openAccessDialog());
    accessDialog.addEventListener('close', () => shareTrigger.focus({preventScroll: true}));
    accessDialog.addEventListener('pointerdown', (event) => {
        pressStartedOnBackdrop = isBackdropClick(event);
    });
    accessDialog.addEventListener('click', (event) => {
        if (pressStartedOnBackdrop && isBackdropClick(event)) accessDialog.close();
        pressStartedOnBackdrop = false;
    });
    for (const tab of tabs) {
        tab.addEventListener('click', () => selectShareTab(tab));
        tab.addEventListener('keydown', (event) => {
            const index = tabs.indexOf(tab);
            const next = {
                ArrowLeft: tabs[(index - 1 + tabs.length) % tabs.length],
                ArrowRight: tabs[(index + 1) % tabs.length],
                Home: tabs[0],
                End: tabs[tabs.length - 1],
            }[event.key];
            if (next) {
                event.preventDefault();
                selectShareTab(next);
                next.focus();
            }
        });
    }

    const linkForm = accessDialog.querySelector('[data-share-link-form]');
    const shareKind = linkForm.elements.namedItem('share_kind');
    const nickname = linkForm.elements.namedItem('nickname');
    const cutoff = linkForm.elements.namedItem('not_after');
    function updateShareFields() {
        const isGuest = shareKind.value === 'guest';
        nickname.required = isGuest;
        cutoff.disabled = isGuest;
        cutoff.closest('label').hidden = isGuest;
    }
    shareKind.addEventListener('change', updateShareFields);
    updateShareFields();

    for (const button of accessDialog.querySelectorAll('[data-copy-share]')) {
        button.addEventListener('click', async () => {
            const url = new URL(button.dataset.copyShare, window.location.href).href;
            copyStatus.textContent = '';
            copyFallback.hidden = true;
            try {
                await navigator.clipboard.writeText(url);
                copyStatus.textContent = 'Freigabe-URL kopiert.';
            } catch {
                const input = copyFallback.querySelector('input');
                input.value = url;
                copyFallback.hidden = false;
                input.focus();
                input.select();
                copyStatus.textContent = 'Direktes Kopieren nicht verfügbar. Der Link ist zum manuellen Kopieren markiert.';
            }
        });
    }

    if (accessDialog.hasAttribute('data-share-reopen') || window.location.hash === '#chat-access') {
        const active = document.getElementById('share-tab-' + accessDialog.dataset.shareTab);
        openAccessDialog(active ?? tabs[0]);
        if (window.location.hash === '#chat-access') {
            history.replaceState(history.state, '', window.location.pathname + window.location.search);
        }
    }
}
for (const form of document.querySelectorAll('form[data-confirm]')) {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
}
if (timeline?.querySelector('.message') && !accessDialog?.open) scrollToChatEnd();

const duplicatePersonaDialog = document.querySelector('#duplicate-persona');
if (duplicatePersonaDialog) {
    for (const button of document.querySelectorAll('[data-duplicate-persona]')) {
        button.addEventListener('click', () => {
            duplicatePersonaDialog.querySelector('[name=persona_id]').value = button.dataset.duplicatePersona;
            duplicatePersonaDialog.querySelector('[data-copy-name]').textContent = button.dataset.name;
            duplicatePersonaDialog.showModal();
        });
    }
    duplicatePersonaDialog.querySelector('[data-cancel]').addEventListener('click', () => duplicatePersonaDialog.close());
}

const personaSelect = document.querySelector('#agent-form select[name="persona_id"]');
if (personaSelect) {
    const ownPrompt = personaSelect.form.elements.namedItem('system_prompt');
    const syncPrompt = () => {
        const hasPersona = personaSelect.value !== '';
        ownPrompt.closest('label').hidden = hasPersona;
        ownPrompt.disabled = hasPersona;
    };
    personaSelect.addEventListener('change', syncPrompt);
    window.addEventListener('pageshow', syncPrompt);
    syncPrompt();
}

const protocol = document.querySelector('#agent-form select[name="protocol"]');
protocol?.addEventListener('change', () => {
    const field = protocol.form.elements.namedItem('endpoint');
    const suggestion = protocol.selectedOptions[0].dataset.endpoint;
    field.list.options[0].value = suggestion;
    // Replace a standard route only. Keep the provider, any path prefix and the query intact.
    const suffix = protocol.value === 'responses' ? '/responses' : '/chat/completions';
    field.value = field.value.trim().replace(/^(https?:\/\/[^/?#]+(?:\/[^?#]*)?)\/(?:chat\/completions|responses)\/?(?=\?|$)/i,
        (_, prefix) => prefix + suffix);
});

const modelInfo = document.querySelector('[data-model-info]');
const modelDialog = document.querySelector('#agent-models');
if (modelInfo && typeof modelDialog?.showModal === 'function') {
    const form = modelInfo.form;
    const status = modelDialog.querySelector('[data-model-status]');
    const table = modelDialog.querySelector('.model-table');
    const prices = modelDialog.querySelector('[data-model-prices]');
    const openAiPrices = modelDialog.querySelector('[data-openai-prices]');
    const priceFormat = new Intl.NumberFormat('de-AT', {minimumFractionDigits: 2, maximumFractionDigits: 8});
    const priceText = (value) => value === null ? '–' : priceFormat.format(value);
    let activeRequest;

    modelInfo.hidden = false;
    modelDialog.addEventListener('close', () => {
        if (!modelDialog.open) activeRequest?.abort();
    });
    modelInfo.addEventListener('click', async () => {
        activeRequest?.abort();
        const request = new AbortController();
        activeRequest = request;
        status.textContent = 'Modellliste wird geladen …';
        table.hidden = prices.hidden = openAiPrices.hidden = true;
        table.tBodies[0].replaceChildren();
        modelDialog.showModal();

        const fields = new FormData(form);
        const body = new URLSearchParams({action: 'list_agent_models'});
        for (const name of ['csrf', 'agent_id', 'endpoint', 'api_token', 'clear_token']) {
            if (fields.has(name)) body.set(name, fields.get(name));
        }
        try {
            const response = await fetch(form.getAttribute('action'), {method: 'POST', body, signal: request.signal});
            const data = await response.json();
            if (request.signal.aborted) return;
            if (!response.ok || !Array.isArray(data.models)) {
                status.textContent = data.error || 'Die Modellliste konnte nicht geladen werden.';
                return;
            }
            const models = data.models;
            const hasPrices = models.some(({input, output}) => input !== null || output !== null);
            for (const {id, input, output} of models) {
                const row = table.tBodies[0].insertRow();
                row.insertCell().textContent = id;
                row.insertCell().textContent = priceText(input);
                row.insertCell().textContent = priceText(output);
            }
            status.textContent = models.length === 0 ? 'Der Anbieter meldet keine Modelle.'
                : `${models.length} ${models.length === 1 ? 'Modell' : 'Modelle'} verfügbar. ${hasPrices ? '' : 'Keine Tokenpreise verfügbar.'}`.trim();
            table.hidden = models.length === 0;
            prices.hidden = !hasPrices;
            openAiPrices.hidden = !data.openai;
        } catch (error) {
            if (!request.signal.aborted) status.textContent = 'Die Modellliste konnte nicht geladen werden. Bitte erneut versuchen.';
        }
    });
}

const toolDescription = document.querySelector('#tool-description');
if (toolDescription) {
    const output = toolDescription.querySelector('textarea');
    const copy = toolDescription.querySelector('[data-copy-description]');
    const status = toolDescription.querySelector('[role=status]');
    for (const info of document.querySelectorAll('[data-tool-info]')) {
        const group = info.closest('.tool-group');
        const tooltip = group.querySelector('.tool-tooltip');
        function refreshDescription() {
            const inputs = [...group.querySelectorAll('[data-hint]')];
            const lines = inputs.filter(input => input.type === 'checkbox' ? input.checked : input.value !== 'off')
                .map(input => input.dataset.hint);
            if (group.dataset.jointHint && lines.length === inputs.length) lines.unshift(group.dataset.jointHint);
            const text = lines.length ? [group.dataset.intro, ...lines].join('\n') : '';
            tooltip.textContent = text || 'Keine Funktion aktiviert. Es wird kein Text angehängt.';
            return text;
        }
        group.addEventListener('change', refreshDescription);
        refreshDescription();
        info.addEventListener('mouseenter', () => { tooltip.hidden = false; });
        info.addEventListener('mouseleave', () => { tooltip.hidden = true; });
        info.addEventListener('click', () => {
            tooltip.hidden = true;
            output.value = refreshDescription();
            copy.disabled = !output.value;
            status.textContent = output.value ? '' : tooltip.textContent;
            toolDescription.showModal();
        });
    }
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(output.value);
            status.textContent = 'Text kopiert.';
        } catch {
            output.focus();
            output.select();
            status.textContent = 'Zum manuellen Kopieren markiert.';
        }
    });
}
