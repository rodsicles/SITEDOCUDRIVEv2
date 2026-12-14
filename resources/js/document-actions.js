/**
 * Document row actions: the "More" menu and the "Share access" dialog
 * (partials/document-row-actions.blade.php, partials/document-share-dialog.blade.php).
 * The menu is positioned with position: fixed so the table's scroll wrapper never clips it.
 * All text from the server is set with textContent.
 */
const GAP = 6;
const EDGE = 8;
let openMenu = null;

function items(menu) {
    return [...menu.querySelectorAll('.doc-menu__item')].filter((el) => !el.disabled);
}

function placeMenu(toggle, list) {
    const r = toggle.getBoundingClientRect();
    const w = list.offsetWidth;
    const h = list.offsetHeight;
    const vw = document.documentElement.clientWidth;
    const below = r.bottom + GAP + h <= window.innerHeight - EDGE || r.top - GAP - h < EDGE;
    const left = Math.min(Math.max(r.right - w, EDGE), vw - w - EDGE);
    list.style.left = `${Math.round(left)}px`;
    list.style.top = `${Math.round(below ? r.bottom + GAP : r.top - GAP - h)}px`;
    list.dataset.side = below ? 'bottom' : 'top';
}

function closeMenu(returnFocus = false) {
    if (!openMenu) return;
    const { toggle, list } = openMenu;
    list.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    toggle.classList.remove('is-open');
    openMenu = null;
    if (returnFocus) toggle.focus();
}

function openMenuFor(toggle) {
    const list = toggle.parentElement.querySelector('.doc-menu__list');
    if (!list) return;
    closeMenu();
    list.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    toggle.classList.add('is-open');
    openMenu = { toggle, list };
    placeMenu(toggle, list);
    items(list)[0]?.focus();
}

document.addEventListener('click', (event) => {
    const toggle = event.target.closest('[data-doc-menu-toggle]');
    if (toggle) {
        event.preventDefault();
        if (openMenu?.toggle === toggle) closeMenu();
        else openMenuFor(toggle);
        return;
    }
    if (!openMenu) return;
    const item = event.target.closest('.doc-menu__item');
    if (item && openMenu.list.contains(item)) {
        // Let the item's own handler run first, then close.
        setTimeout(() => closeMenu(), 0);
        return;
    }
    if (!openMenu.list.contains(event.target)) closeMenu();
});

document.addEventListener('keydown', (event) => {
    if (!openMenu) return;
    const list = items(openMenu.list);
    const index = list.indexOf(document.activeElement);
    if (event.key === 'Escape') {
        event.preventDefault();
        closeMenu(true);
    } else if (event.key === 'ArrowDown') {
        event.preventDefault();
        list[(index + 1) % list.length]?.focus();
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        list[(index - 1 + list.length) % list.length]?.focus();
    } else if (event.key === 'Home') {
        event.preventDefault();
        list[0]?.focus();
    } else if (event.key === 'End') {
        event.preventDefault();
        list[list.length - 1]?.focus();
    } else if (event.key === 'Tab') {
        closeMenu();
    }
});

window.addEventListener('resize', () => closeMenu());
window.addEventListener('scroll', (event) => {
    if (openMenu && !openMenu.list.contains(event.target)) closeMenu();
}, true);

/* ---------- Share access ---------- */
const dialog = document.getElementById('docShareDialog');
const state = { people: [], selected: new Set(), program: '', updateUrl: '', max: 200, opener: null };

function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

function q(selector) {
    return dialog.querySelector(selector);
}

function showError(message) {
    const box = q('[data-share-error]');
    box.textContent = message || '';
    box.hidden = !message;
}

function visiblePeople() {
    const role = q('[data-share-role]').value;
    const term = q('[data-share-search]').value.trim().toLowerCase();
    return state.people.filter((p) => (!state.program || p.program === state.program)
        && (!role || p.group === role)
        && (!term || p.name.toLowerCase().includes(term)));
}

function renderChips(programs) {
    const wrap = q('[data-share-programs]');
    const make = (value, label) => {
        const b = el('button', 'doc-share__chip', label);
        b.type = 'button';
        b.setAttribute('aria-pressed', String(state.program === value));
        b.addEventListener('click', () => { state.program = value; renderChips(programs); renderPeople(); });
        return b;
    };
    wrap.replaceChildren(make('', 'All'), ...programs.map((p) => make(p, p)));
}

function renderPeople() {
    const list = q('[data-share-people]');
    const shown = visiblePeople();
    list.replaceChildren(...shown.map((p) => {
        const li = el('li', 'doc-share__person');
        const label = el('label');
        const box = el('input');
        box.type = 'checkbox';
        box.checked = state.selected.has(p.id);
        box.addEventListener('change', () => {
            if (box.checked) state.selected.add(p.id); else state.selected.delete(p.id);
            renderSelected();
        });
        const text = el('span', 'doc-share__person-text');
        text.append(el('span', 'doc-share__person-name', p.name), el('span', 'doc-share__person-meta', p.group === "Dean's Office" ? "Dean's Office" : `${p.program} · ${p.group}`));
        label.append(box, text);
        li.append(label);
        return li;
    }));
    if (!shown.length) list.append(el('li', 'doc-share__empty', 'No one matches these filters.'));
    q('[data-share-shown]').textContent = `${shown.length} shown`;
    q('[data-share-select-all]').textContent = state.program ? `Select all in ${state.program}` : 'Select all shown';
}

function renderSelected() {
    const wrap = q('[data-share-selected]');
    const chosen = state.people.filter((p) => state.selected.has(p.id));
    wrap.replaceChildren(...chosen.map((p) => {
        const li = el('li', 'doc-share__tag');
        li.append(el('span', '', p.name));
        const remove = el('button', 'doc-share__remove', 'Remove');
        remove.type = 'button';
        remove.setAttribute('aria-label', `Remove ${p.name}`);
        remove.addEventListener('click', () => { state.selected.delete(p.id); renderSelected(); renderPeople(); });
        li.append(remove);
        return li;
    }));
    if (!chosen.length) wrap.append(el('li', 'doc-share__empty', 'Only you can see this file.'));
    q('[data-share-count]').textContent = `(${chosen.length})`;
}

async function openShare(button) {
    if (!dialog) return;
    state.opener = button;
    state.updateUrl = button.dataset.docShareUpdate;
    state.program = '';
    showError('');
    q('[data-share-search]').value = '';
    q('[data-share-role]').value = '';
    q('[data-share-file]').textContent = 'Loading…';
    q('[data-share-people]').replaceChildren();
    q('[data-share-selected]').replaceChildren();
    q('[data-share-save]').disabled = true;
    dialog.showModal();
    try {
        const response = await fetch(button.dataset.docShare, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || 'You cannot share this file.');
        state.people = data.people || [];
        state.selected = new Set((data.selected || []).map(Number));
        state.max = data.max || 200;
        q('[data-share-file]').textContent = data.title || '';
        renderChips(data.programs || []);
        renderPeople();
        renderSelected();
        q('[data-share-save]').disabled = false;
        q('[data-share-search]').focus();
    } catch (error) {
        q('[data-share-file]').textContent = '';
        showError(error.message);
    }
}

async function saveShare() {
    const save = q('[data-share-save]');
    if (state.selected.size > state.max) {
        showError(`You can share a file with up to ${state.max} people.`);
        return;
    }
    save.disabled = true;
    showError('');
    try {
        const response = await fetch(state.updateUrl, {
            method: 'PUT',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify({ user_ids: [...state.selected] }),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const first = data.errors ? Object.values(data.errors).flat()[0] : null;
            throw new Error(first || data.message || 'Access was not saved. Try again.');
        }
        dialog.close();
        if (typeof window.showToast === 'function') window.showToast(data.message || 'Access saved.');
    } catch (error) {
        showError(error.message);
    } finally {
        save.disabled = false;
    }
}

if (dialog) {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-doc-share]');
        if (button) {
            event.preventDefault();
            openShare(button);
        }
    });
    dialog.querySelectorAll('[data-share-close]').forEach((b) => b.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', () => state.opener?.closest('[data-doc-menu]')?.querySelector('[data-doc-menu-toggle]')?.focus());
    q('[data-share-role]').addEventListener('change', renderPeople);
    q('[data-share-search]').addEventListener('input', renderPeople);
    q('[data-share-select-all]').addEventListener('click', () => { visiblePeople().forEach((p) => state.selected.add(p.id)); renderPeople(); renderSelected(); });
    q('[data-share-clear-shown]').addEventListener('click', () => { visiblePeople().forEach((p) => state.selected.delete(p.id)); renderPeople(); renderSelected(); });
    q('[data-share-save]').addEventListener('click', saveShare);
}
