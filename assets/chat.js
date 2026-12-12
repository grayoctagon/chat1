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
