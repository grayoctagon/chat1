// Both the settings panels and the standalone app use the same library.
for (const body of document.querySelectorAll('.record-body')) {
    const section = body.closest('.record-library');
    const persona = body.querySelector('select');
    const tabs = [...body.querySelectorAll('[role=tab]')];
    const add = body.querySelector('.record-add');
    const draft = body.querySelector('.record-new');
    const search = body.querySelector('input[type=search]');
    const transfers = [...body.querySelectorAll('[data-transfer]')];
    const error = body.querySelector('[role=alert]');
    const rowTemplate = body.querySelector('[data-record-row]');
    const trashActions = body.querySelector('[data-trash-actions]');
    const editorTemplate = body.querySelector('[data-record-editor]');
    let active = tabs[0];
    let entries = [];
    let request;
    let trashRequest;

    function panel(tab) {
        return document.getElementById(tab.getAttribute('aria-controls'));
    }

    function displayTimestamps(stamp, item) {
        stamp.replaceChildren();
        if (item.created_at) {
            const time = document.createElement('time');
            time.dateTime = item.created_at;
            time.textContent = localIsoTime(item.created_at);
            stamp.append(time);
        } else {
            stamp.textContent = 'Erstelldatum unbekannt';
        }
        if (item.edited_at) {
            const star = document.createElement('button');
            star.type = 'button';
            star.className = 'record-modified';
            star.textContent = '*';
            star.dataset.edited = localIsoTime(item.edited_at);
            star.setAttribute('aria-label', 'Zuletzt bearbeitet: ' + star.dataset.edited);
            star.addEventListener('click', event => {
                event.preventDefault();
                star.focus();
            });
            stamp.append(star);
        }
    }

    function openEditor(row, item, onSave, onCancel) {
        const form = editorTemplate.content.firstElementChild.cloneNode(true);
        const {title, content} = form.elements;
        title.value = item?.title ?? '';
        content.value = item?.content ?? '';
        row.replaceChildren(form);
        title.focus();
        form.querySelector('[data-cancel]').addEventListener('click', onCancel);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const scope = request;
            const data = new FormData(form);
            if (item) data.set('id', item.id);
            const alert = form.querySelector('[role=alert]');
            alert.hidden = true;
            for (const control of form.elements) control.disabled = true;
            try {
                const saved = await records(item ? 'records_update' : 'records_create', data);
                if (scope === request) onSave(saved);
            } catch (problem) {
                report(problem, alert);
                for (const control of form.elements) control.disabled = false;
            }
        });
    }

    add.addEventListener('click', () => {
        if (draft.firstElementChild) {
            draft.querySelector('input').focus();
            return;
        }
        openEditor(draft, null, saved => {
            draft.replaceChildren();
            entries.push(saved);
            selectTab(tabs[0]);
            saved.row.querySelector('details').open = true;
            saved.row.querySelector('summary').focus();
        }, () => {
            draft.replaceChildren();
            add.focus();
        });
    });

    async function moveRecord(item, action, row) {
        if (action === 'records_delete' && !window.confirm('„' + item.title + '“ in den Papierkorb verschieben?')) return;
        if (action === 'records_purge' && !window.confirm('„' + item.title + '“ endgültig löschen? Das kann nicht rückgängig gemacht werden.')) return;
        const scope = request;
        const data = new FormData();
        data.set('id', item.id);
        const controls = row.querySelectorAll('button');
        controls.forEach(button => button.disabled = true);
        error.hidden = true;
        try {
            await records(action, data);
            if (request !== scope) return;
            entries = entries.filter(entry => entry.id !== item.id);
            row.remove();
            if (action === 'records_restore') entries.push(item);
            if (active.dataset.tab === 'trash') await loadTrash();
            else showEntries();
        } catch (problem) {
            if (scope === request) report(problem);
        } finally {
            controls.forEach(button => button.disabled = false);
        }
    }

    function entryRow(item, inTrash = false) {
        const row = rowTemplate.content.firstElementChild.cloneNode(true);
        const details = row.querySelector('details');
        const actions = row.querySelector('.record-actions');
        const edit = row.querySelector('.record-edit');
        const remove = row.querySelector('.record-delete');
        function display() {
            details.querySelector('.record-title').textContent = item.title;
            displayTimestamps(details.querySelector('.record-stamp'), item);
            details.querySelector('p').textContent = item.content;
            details.querySelector('code').textContent = 'ID: ' + item.id;
            edit.setAttribute('aria-label', 'Bearbeiten: ' + item.title);
            remove.setAttribute('aria-label', 'In den Papierkorb verschieben: ' + item.title);
            row.replaceChildren(details, actions);
        }
        display();
        if (inTrash) {
            const buttons = trashActions.content.firstElementChild.cloneNode(true);
            actions.replaceWith(buttons);
            buttons.querySelector('[data-restore]').addEventListener('click', () => moveRecord(item, 'records_restore', row));
            buttons.querySelector('[data-purge]').addEventListener('click', () => moveRecord(item, 'records_purge', row));
            return row;
        }
        remove.addEventListener('click', () => moveRecord(item, 'records_delete', row));
        edit.addEventListener('click', () => {
            openEditor(row, item, saved => {
                item.title = saved.title;
                item.content = saved.content;
                item.edited_at = saved.edited_at;
                const visible = panel(active).contains(row);
                details.open = true;
                display();
                if (active.dataset.tab === 'search') showEntries();
                if (visible) (row.isConnected ? edit : search).focus();
            }, () => {
                display();
                edit.focus();
            });
        });
        return row;
    }

    // Trash is loaded on demand, never as part of the active list or search.
    async function loadTrash() {
        trashRequest?.abort();
        const controller = new AbortController();
        trashRequest = controller;
        const view = panel(active);
        const status = view.querySelector('[role=status]');
        const rows = view.querySelector('[data-entries]');
        rows.replaceChildren();
        status.textContent = 'Wird geladen …';
        try {
            const result = await records('records_trash', new FormData(), controller.signal);
            if (controller.signal.aborted) return;
            const deleted = result[section.id + '_trash'];
            const ids = new Set(deleted.map(item => item.id));
            entries = entries.filter(item => !ids.has(item.id));
            status.textContent = deleted.length ? entryCount(deleted.length) : 'Der Papierkorb ist leer.';
            rows.replaceChildren(...deleted.map(item => entryRow(item, true)));
        } catch (problem) {
            if (!controller.signal.aborted) {
                status.textContent = '';
                report(problem);
            }
        }
    }

    function entryCount(count) {
        return count + (count === 1 ? ' Eintrag' : ' Einträge');
    }

    function showEntries() {
        if (active.dataset.tab === 'transfer' || active.dataset.tab === 'trash') return;
        const view = panel(active);
        const query = active.dataset.tab === 'search' ? search.value.trim().toLowerCase() : '';
        const found = query ? entries.filter(item =>
            item.title.toLowerCase().includes(query) || item.content.toLowerCase().includes(query)) : entries;
        view.querySelector('[role=status]').textContent = found.length
            ? entryCount(found.length)
            : (query ? 'Keine Treffer.' : 'Noch keine Einträge vorhanden.');
        const rows = document.createDocumentFragment();
        for (const item of found) {
            // Reuse the same row so switching tabs or filtering preserves unsaved edits.
            item.row ??= entryRow(item);
            rows.append(item.row);
        }
        view.querySelector('[data-entries]').replaceChildren(rows);
    }

    function selectTab(tab) {
        trashRequest?.abort();
        active = tab;
        for (const option of tabs) {
            const selected = option === active;
            option.setAttribute('aria-selected', String(selected));
            option.tabIndex = selected ? 0 : -1;
            panel(option).hidden = !selected;
        }
        if (active.dataset.tab === 'search') search.focus();
        if (active.dataset.tab === 'trash') return loadTrash();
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

    async function records(action, data = new FormData(), signal) {
        data.set('action', action);
        data.set('csrf', body.dataset.csrf);
        data.set('group', section.dataset.group);
        if (persona) data.set('persona_id', persona.value);
        const response = await fetch('./', {method: 'POST', body: data, signal});
        if (response.status === 413) throw new Error('Die JSON-Datei darf höchstens 1 MB groß sein.');
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Anfrage fehlgeschlagen.');
        return result;
    }

    function report(problem, target = error) {
        target.textContent = problem instanceof SyntaxError ? 'Unerwartete Antwort. Bitte Seite neu laden.' : problem.message;
        target.hidden = false;
    }

    async function refresh() {
        request?.abort();
        trashRequest?.abort();
        const controller = new AbortController();
        request = controller;
        add.disabled = true;
        draft.replaceChildren();
        entries = [];
        error.hidden = true;
        for (const view of body.querySelectorAll('[data-entries]')) {
            view.replaceChildren();
            view.parentElement.querySelector('[role=status]').textContent = 'Wird geladen …';
        }
        try {
            const archive = await records('records_list', new FormData(), controller.signal);
            if (request !== controller) return;
            entries = archive[section.id];
            add.disabled = false;
            if (active.dataset.tab === 'trash') await loadTrash();
            else showEntries();
        } catch (problem) {
            if (request === controller) {
                for (const view of body.querySelectorAll('[data-entries]')) view.previousElementSibling.textContent = '';
                report(problem);
            }
        }
    }

    // Keep the transfer target fixed until the server has responded.
    async function transfer(area, file) {
        const inTrash = area.dataset.transfer === 'trash';
        const key = section.id + (inTrash ? '_trash' : '');
        const notice = area.querySelector('[role=status]');
        error.hidden = true;
        notice.textContent = '';
        const controls = [persona, ...body.querySelectorAll('[data-transfer] :is(button,input)')].filter(Boolean);
        controls.forEach(control => control.disabled = true);
        try {
            if (file && file.size > 1000000) throw new Error('Die JSON-Datei darf höchstens 1 MB groß sein.');
            const data = new FormData();
            if (file) data.set('archive', file);
            const action = inTrash ? (file ? 'records_import_trash' : 'records_trash') : (file ? 'records_import' : 'records_list');
            const result = await records(action, data);
            if (file) {
                area.querySelector('form').reset();
                notice.textContent = result.imported + ' importiert, ' + result.skipped + ' übersprungen.';
                if (!inTrash) await refresh();
                else if (active.dataset.tab === 'trash') await loadTrash();
            } else {
                // Archives stay compatible with version 1; imports create new local entries.
                result[key] = result[key].map(({id, title, content}) => ({id, title, content}));
                const blob = new Blob([JSON.stringify(result, null, 2) + '\n'], {type: 'application/json'});
                const link = document.createElement('a');
                link.href = URL.createObjectURL(blob);
                link.download = key + (persona ? '-' + persona.value : '') + '.json';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 30000);
            }
        } catch (problem) {
            report(problem);
        } finally {
            controls.forEach(control => control.disabled = false);
        }
    }

    for (const area of transfers) {
        area.querySelector('[data-export]').addEventListener('click', () => transfer(area, null));
        area.querySelector('[data-import]').addEventListener('submit', event => {
            event.preventDefault();
            const file = event.currentTarget.elements.archive.files[0];
            if (file) transfer(area, file);
        });
    }
    search.addEventListener('input', showEntries);
    persona?.addEventListener('change', () => {
        for (const area of transfers) {
            area.querySelector('form').reset();
            area.querySelector('[role=status]').textContent = '';
        }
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
