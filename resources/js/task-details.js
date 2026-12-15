/**
 * Task details dialog: clicking an underlined task title (partials/task-title-button.blade.php)
 * shows the full title, description and details. All text is set with textContent.
 */
const dialog = document.getElementById('taskDetailsDialog');

function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
}

function statusBadge(task) {
    const tone = task.status === 'Completed' ? 'badge-success' : (task.status === 'In Progress' ? 'badge-warning' : 'badge-danger');
    const wrap = el('span', 'task-details__badges');
    wrap.append(el('span', `badge ${tone}`, task.status));
    if (task.overdue) wrap.append(el('span', 'badge badge-danger', 'Overdue'));
    if (task.locked) wrap.append(el('span', 'badge badge-danger', 'Submission locked'));
    return wrap;
}

function open(button) {
    let task;
    try {
        task = JSON.parse(button.dataset.taskDetails || '{}');
    } catch {
        return;
    }
    dialog.querySelector('#taskDetailsTitle').textContent = task.title || 'Untitled task';

    const meta = dialog.querySelector('[data-task-meta]');
    const rows = [
        ['Status', statusBadge(task)],
        ['Assigned by', task.assignedBy],
        ['Assigned to', task.assignedTo],
        ['Due date', task.due || 'No due date'],
        ['Late submission', task.allowLate ? 'Allowed after the due date' : 'Not allowed after the due date'],
        ['Created', task.created],
    ].filter(([, value]) => value);
    meta.replaceChildren(...rows.flatMap(([label, value]) => {
        const dd = el('dd');
        if (value instanceof Node) dd.append(value); else dd.textContent = value;
        return [el('dt', '', label), dd];
    }));

    const description = dialog.querySelector('[data-task-description]');
    description.textContent = task.description && task.description.trim() ? task.description : 'No description.';
    description.classList.toggle('is-empty', !(task.description && task.description.trim()));

    const files = dialog.querySelector('[data-task-files]');
    const list = task.attachments || [];
    files.replaceChildren(...list.map((file) => {
        const li = el('li');
        const a = el('a', 'task-details__file');
        a.href = file.url;
        a.append(el('i', 'fas fa-paperclip'), document.createTextNode(` ${file.name}`));
        li.append(a);
        return li;
    }));
    if (!list.length) files.append(el('li', 'task-details__empty', 'No attachments.'));

    dialog.showModal();
}

if (dialog) {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-task-details]');
        if (button) {
            event.preventDefault();
            open(button);
        }
    });
    dialog.querySelectorAll('[data-task-close]').forEach((b) => b.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
}
