/**
 * "?" buttons next to Analytics chart titles (partials/ui/chart-help.blade.php).
 * Opens one small shared dialog with the chart's description. Text is set with textContent only.
 */
let dialog = null;

function ensureDialog() {
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.className = 'ui-dialog chart-help-dialog';
    dialog.setAttribute('aria-labelledby', 'chart-help-title');
    const head = document.createElement('header');
    head.className = 'ui-dialog__head';
    const title = document.createElement('h2');
    title.id = 'chart-help-title';
    title.className = 'ui-dialog__title';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'ui-dialog__close';
    close.setAttribute('aria-label', 'Close');
    close.textContent = '×';
    close.addEventListener('click', () => dialog.close());
    head.append(title, close);
    const body = document.createElement('div');
    body.className = 'ui-dialog__body';
    dialog.append(head, body);
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    document.body.append(dialog);
    return dialog;
}

document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-chart-help]');
    if (!button) return;
    event.preventDefault();
    event.stopPropagation();
    let paragraphs = [];
    try {
        paragraphs = JSON.parse(button.dataset.helpText || '[]');
    } catch {
        paragraphs = [];
    }
    const d = ensureDialog();
    d.querySelector('.ui-dialog__title').textContent = button.dataset.helpTitle || 'About this chart';
    d.querySelector('.ui-dialog__body').replaceChildren(...paragraphs.map((text) => Object.assign(document.createElement('p'), { textContent: text })));
    d.showModal();
});
