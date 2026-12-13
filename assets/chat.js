for (const form of document.querySelectorAll('form[data-send]')) {
    form.addEventListener('submit', () => {
        const button = form.querySelector('button');
        button.disabled = true;
        button.textContent = 'Warte auf Antwort …';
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
