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

function showChatMessage(composer, nickname, content, userMessage = false) {
    const article = document.createElement('article');
    article.className = userMessage ? 'message message-user' : 'message';
    const title = document.createElement('h2');
    title.textContent = nickname;
    const paragraph = document.createElement('div');
    const text = document.createTextNode(content);
    paragraph.append(text);
    article.append(title, paragraph);
    composer.before(article);
    return text;
}

const sendForm = document.querySelector('form[data-send]');
if (sendForm) {
    const conversation = sendForm.closest('[data-chat-url]');
    const composer = sendForm.closest('.composer');
    const button = sendForm.querySelector('button');
    const errorBox = composer.querySelector('[data-stream-error]');
    const action = sendForm.elements.namedItem('action');
    const input = sendForm.elements.namedItem('message');
    let partial = null;

    sendForm.addEventListener('submit', async (event) => {
        if (button.disabled) {
            event.preventDefault();
            return;
        }
        button.disabled = true;
        button.textContent = 'Warte auf Antwort …';
        if (typeof ReadableStream === 'undefined' || typeof TextDecoder === 'undefined') return;
        event.preventDefault();
        composer.querySelector('.feedback:not([data-stream-error])')?.remove();
        errorBox.hidden = true;
        let nickname = '';
        let failure = 'Die Verbindung wurde unterbrochen. Bitte versuche es erneut.';
        try {
            const response = await fetch(sendForm.getAttribute('action'), {
                method: 'POST', headers: {Accept: 'text/event-stream'}, body: new URLSearchParams(new FormData(sendForm)),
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
                            showChatMessage(composer, conversation.dataset.chatUser, event.message, true);
                        }
                        action.value = 'retry';
                        input.disabled = true;
                        input.closest('label').hidden = true;
                        composer.scrollIntoView({block: 'nearest'});
                    } else if (event.type === 'delta') {
                        const nearBottom = window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 120;
                        partial ??= showChatMessage(composer, nickname, '');
                        partial.appendData(event.text);
                        if (nearBottom) composer.scrollIntoView({block: 'nearest'});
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
        button.textContent = action.value === 'retry' ? 'Antwort erneut versuchen' : 'Senden';
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) window.location.reload();
    });
}
for (const form of document.querySelectorAll('form[data-confirm]')) {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
}
const lastMessage = document.querySelector('.message:last-of-type');
if (lastMessage) lastMessage.scrollIntoView({block: 'nearest'});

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
