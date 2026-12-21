// Both the settings panels and the standalone app use the same library.
for (const body of document.querySelectorAll('.record-body')) {
    const section = body.closest('.record-library');
    const persona = body.querySelector('select');
    const tabs = [...body.querySelectorAll('[role=tab]')];
    const search = body.querySelector('input[type=search]');
    const exportButton = body.querySelector('[data-export]');
    const upload = body.querySelector('[data-import]');
    const error = body.querySelector('[role=alert]');
    const notice = upload.parentElement.querySelector('[role=status]');
    let active = tabs[0];
    let entries = [];
    let request;

    function panel(tab) {
        return document.getElementById(tab.getAttribute('aria-controls'));
    }

    function showEntries() {
        if (active.dataset.tab === 'transfer') return;
        const view = panel(active);
        const query = active.dataset.tab === 'search' ? search.value.trim().toLowerCase() : '';
        const found = query ? entries.filter(item =>
            item.title.toLowerCase().includes(query) || item.content.toLowerCase().includes(query)) : entries;
        view.querySelector('[role=status]').textContent = found.length
            ? found.length + (found.length === 1 ? ' Eintrag' : ' Einträge')
            : (query ? 'Keine Treffer.' : 'Noch keine Einträge vorhanden.');
        const rows = document.createDocumentFragment();
        for (const item of found) {
            const row = document.createElement('details');
            row.className = 'record-entry';
            const title = document.createElement('summary');
            title.textContent = item.title;
            const content = document.createElement('p');
            content.textContent = item.content;
            const id = document.createElement('code');
            id.textContent = 'ID: ' + item.id;
            row.append(title, content, id);
            rows.append(row);
        }
        view.querySelector('[data-entries]').replaceChildren(rows);
    }

    function selectTab(tab) {
        active = tab;
        for (const option of tabs) {
            const selected = option === active;
            option.setAttribute('aria-selected', String(selected));
            option.tabIndex = selected ? 0 : -1;
            panel(option).hidden = !selected;
        }
        if (active.dataset.tab === 'search') search.focus();
        showEntries();
    }

    for (const [index, tab] of tabs.entries()) {
        tab.addEventListener('click', () => selectTab(tab));
        tab.addEventListener('keydown', event => {
            const next = {ArrowRight: (index + 1) % tabs.length, ArrowLeft: (index + tabs.length - 1) % tabs.length,
                Home: 0, End: tabs.length - 1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            tabs[next].focus();
            selectTab(tabs[next]);
        });
    }

    async function records(file, signal) {
        const data = new FormData();
        data.set('action', file ? 'records_import' : 'records_list');
        data.set('csrf', body.dataset.csrf);
        data.set('group', section.dataset.group);
        if (persona) data.set('persona_id', persona.value);
        if (file) data.set('archive', file);
        const response = await fetch('./', {method: 'POST', body: data, signal});
        if (response.status === 413) throw new Error('Die JSON-Datei darf höchstens 1 MB groß sein.');
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Anfrage fehlgeschlagen.');
        return result;
    }

    function report(problem) {
        error.textContent = problem instanceof SyntaxError ? 'Unerwartete Antwort. Bitte Seite neu laden.' : problem.message;
        error.hidden = false;
    }

    async function refresh() {
        request?.abort();
        const controller = new AbortController();
        request = controller;
        entries = [];
        error.hidden = true;
        for (const view of body.querySelectorAll('[data-entries]')) {
            view.replaceChildren();
            view.parentElement.querySelector('[role=status]').textContent = 'Wird geladen …';
        }
        try {
            const archive = await records(null, controller.signal);
            if (request !== controller) return;
            entries = archive[section.id];
            showEntries();
        } catch (problem) {
            if (request === controller) {
                for (const view of body.querySelectorAll('[data-entries]')) view.previousElementSibling.textContent = '';
                report(problem);
            }
        }
    }

    // Keep the transfer target fixed until the server has responded.
    async function transfer(file) {
        error.hidden = true;
        notice.textContent = '';
        const controls = [persona, exportButton, ...upload.elements].filter(Boolean);
        controls.forEach(control => control.disabled = true);
        try {
            if (file && file.size > 1000000) throw new Error('Die JSON-Datei darf höchstens 1 MB groß sein.');
            const result = await records(file);
            if (file) {
                upload.reset();
                notice.textContent = result.imported + ' importiert, ' + result.skipped + ' übersprungen.';
                await refresh();
            } else {
                const blob = new Blob([JSON.stringify(result, null, 2) + '\n'], {type: 'application/json'});
                const link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = section.id + (persona ? '-' + persona.value : '') + '.json';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 30000);
            }
        } catch (problem) {
            report(problem);
        } finally {
            controls.forEach(control => control.disabled = false);
        }
    }

    exportButton.addEventListener('click', () => transfer(null));
    upload.addEventListener('submit', event => {
        event.preventDefault();
        const file = upload.elements.archive.files[0];
        if (file) transfer(file);
    });
    search.addEventListener('input', showEntries);
    persona?.addEventListener('change', () => {
        upload.reset();
        notice.textContent = '';
        refresh();
    });
    if (section instanceof HTMLDetailsElement) {
        section.addEventListener('toggle', () => {
            if (section.open) refresh();
        });
    } else {
        refresh();
    }
}
