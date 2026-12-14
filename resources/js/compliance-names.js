/**
 * "Who submitted" panel on Analytics:
 * - switch semester / term panes without reloading (panel and full-list modal keep separate state);
 * - "See full list" opens a centered modal with the same tabs and lists;
 * - clicking a name opens a centered modal with that person's subjects and TOS / TOQ / TG / LB status.
 * Person data comes from the JSON block rendered with the page (same scope as the page itself).
 */
const STATUS_CLASS = {
    on_time: 'is-done',
    late: 'is-late',
    not_yet_due: 'is-pending',
    not_submitted: 'is-missing',
};

const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
};

/** Tab state is read from the buttons on every click, so a re-filled modal body stays in sync. */
const bindSwitches = (root) => {
    const state = {};
    const render = () => {
        root.querySelectorAll('[data-names-semester]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.namesSemester === state.semester)));
        root.querySelectorAll('[data-names-section]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.namesSection === state.section)));
        root.querySelectorAll('[data-names-pane]').forEach((pane) => {
            pane.hidden = pane.dataset.namesPane !== `${state.semester}|${state.section}`;
        });
    };
    root.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-names-semester], button[data-names-section]');
        if (!button || !root.contains(button)) return;
        state.semester = root.querySelector('[data-names-semester][aria-pressed="true"]')?.dataset.namesSemester;
        state.section = root.querySelector('[data-names-section][aria-pressed="true"]')?.dataset.namesSection;
        if (button.dataset.namesSemester) state.semester = button.dataset.namesSemester;
        if (button.dataset.namesSection) state.section = button.dataset.namesSection;
        render();
    });
};

/** Close on ×, Esc (native) and a click on the backdrop. */
const wireDialog = (dialog) => {
    dialog.addEventListener('click', (event) => {
        if (event.target.closest('[data-dialog-close]') || event.target === dialog) dialog.close();
    });
};

const dueBadge = (state) => {
    if (state === 'near') return el('span', 'compliance-due compliance-due--near', 'Near due date');
    if (state === 'past') return el('span', 'compliance-due compliance-due--past', 'Past due date');
    return null;
};

const renderPerson = (dialog, person) => {
    dialog.querySelector('[data-person-title]').textContent = person.name;
    const subtitle = dialog.querySelector('[data-person-subtitle]');
    const loadNote = person.assigned ? ' · no load · using assigned courses' : (person.noLoad ? ' · no load on file' : '');
    subtitle.textContent = `${person.program || 'No program'} · ${person.context}${loadNote}`;
    const badge = dueBadge(person.dueState);
    if (badge) subtitle.append(' ', badge);

    const body = dialog.querySelector('[data-person-body]');
    body.replaceChildren();
    if (person.assigned) {
        body.append(el('p', 'compliance-person__hint', 'No finalized Teacher’s Load for this semester, so the courses assigned on this person’s profile are checked.'));
    } else if (person.noLoad) {
        body.append(el('p', 'compliance-person__hint', 'No finalized Teacher’s Load and no assigned courses for this semester, so files are checked by any upload for each item.'));
    }
    if (!person.subjects.length) {
        body.append(el('p', 'compliance-names__none', 'No files are expected for this view.'));
        return;
    }
    person.subjects.forEach((subject) => {
        const card = el('section', 'compliance-person__subject');
        const head = el('div', 'compliance-person__subject-head');
        if (subject.course) head.append(el('strong', null, subject.course));
        if (subject.title) head.append(el('span', null, subject.title));
        if (subject.semesterUnset) head.append(el('em', 'compliance-person__flag', 'semester not set'));
        card.append(head);
        const list = el('ul', 'compliance-person__files');
        subject.files.forEach((file) => {
            const row = el('li', `compliance-person__file ${STATUS_CLASS[file.status] || ''}`);
            row.append(el('span', 'compliance-person__item', file.item));
            row.append(el('span', 'compliance-person__status', file.label));
            if (file.note) row.append(el('span', 'compliance-person__note', file.note));
            if (file.url) {
                const link = el('a', 'compliance-person__link', 'Open folder');
                link.href = file.url;
                row.append(link);
            }
            list.append(row);
        });
        card.append(list);
        body.append(card);
    });
};

document.querySelectorAll('[data-compliance-names]').forEach((panel) => {
    bindSwitches(panel);

    let data = {};
    try {
        data = JSON.parse(panel.querySelector('[data-names-data]')?.textContent || '{}');
    } catch (err) {
        console.error('Who-submitted data could not be read', err);
    }

    const personDialog = panel.parentElement.querySelector('[data-names-person-dialog]');
    const fullDialog = panel.parentElement.querySelector('[data-names-full-dialog]');
    [personDialog, fullDialog].forEach((dialog) => dialog && wireDialog(dialog));

    const openPerson = (key) => {
        const person = data[key];
        if (!person || !personDialog) return;
        renderPerson(personDialog, person);
        if (!personDialog.open) personDialog.showModal();
    };

    // Names in the panel and in the full-list modal.
    [panel, fullDialog].forEach((root) => root?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-names-person]');
        if (button) openPerson(button.dataset.namesPerson);
    }));

    // Full-list search: hide names whose name, program or subject tags do not contain the query (all panes).
    const fullSearch = fullDialog?.querySelector('[data-full-search]');
    const applySearch = () => {
        const body = fullDialog.querySelector('[data-full-body]');
        const query = (fullSearch?.value || '').trim().toLowerCase();
        body.querySelectorAll('.compliance-names__col').forEach((col) => {
            const items = [...col.querySelectorAll('li')].filter((li) => li.querySelector('[data-names-person]'));
            let shown = 0;
            items.forEach((li) => {
                const match = !query || li.textContent.replace(/\s+/g, ' ').toLowerCase().includes(query);
                li.hidden = !match;
                if (match) shown += 1;
            });
            const heading = col.querySelector('[data-col-heading]');
            if (heading) {
                const total = heading.dataset.colCount;
                heading.textContent = `${heading.dataset.colHeading} (${query ? `${shown} of ${total}` : total})`;
            }
            col.querySelector('.compliance-names__nomatch')?.remove();
            if (query && items.length && !shown) {
                const ul = col.querySelector('ul');
                ul?.append(el('li', 'compliance-names__none compliance-names__nomatch', 'No matches'));
            }
        });
    };
    fullSearch?.addEventListener('input', applySearch);

    // Full list: copy the current tabs and panes into the modal, without the panel's short scroll limit.
    let fullBound = false;
    panel.querySelector('[data-names-full]')?.addEventListener('click', (event) => {
        if (!fullDialog) return;
        event.preventDefault();
        const body = fullDialog.querySelector('[data-full-body]');
        body.replaceChildren(...[...panel.querySelectorAll('.compliance-names__switch, [data-names-pane]')].map((node) => node.cloneNode(true)));
        body.querySelectorAll('[id]').forEach((node) => node.removeAttribute('id'));
        if (!fullBound) {
            bindSwitches(body);
            fullBound = true;
        }
        if (fullSearch) fullSearch.value = '';
        applySearch();
        fullDialog.showModal();
        fullSearch?.focus();
    });
});
