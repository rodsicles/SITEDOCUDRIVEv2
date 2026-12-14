/**
 * "?" help bubbles (partials/ui/help.blade.php).
 * One shared bubble opens above the clicked "?" (below when there is no room), stays inside the viewport,
 * and closes on a second click, an outside click, Esc, or when another "?" opens. Text is set with textContent only.
 */
const GAP = 8;
const EDGE = 8;
let bubble = null;
let current = null;

function ensureBubble() {
    if (bubble) return bubble;
    bubble = document.createElement('div');
    bubble.className = 'help-bubble';
    bubble.id = 'help-bubble';
    bubble.setAttribute('role', 'tooltip');
    bubble.hidden = true;
    const title = document.createElement('strong');
    title.className = 'help-bubble__title';
    const text = document.createElement('p');
    text.className = 'help-bubble__text';
    const arrow = document.createElement('span');
    arrow.className = 'help-bubble__arrow';
    arrow.setAttribute('aria-hidden', 'true');
    bubble.append(title, text, arrow);
    document.body.append(bubble);
    return bubble;
}

function place() {
    if (!current || !bubble) return;
    const r = current.getBoundingClientRect();
    if (r.bottom < 0 || r.top > window.innerHeight) {
        close(false);
        return;
    }
    const b = bubble.getBoundingClientRect();
    const vw = document.documentElement.clientWidth;
    const centre = r.left + r.width / 2;
    const left = Math.min(Math.max(centre - b.width / 2, EDGE), vw - b.width - EDGE);
    const above = r.top - b.height - GAP >= EDGE;
    const top = above ? r.top - b.height - GAP : r.bottom + GAP;
    bubble.style.left = `${Math.round(left)}px`;
    bubble.style.top = `${Math.round(top)}px`;
    bubble.dataset.side = above ? 'top' : 'bottom';
    bubble.style.setProperty('--arrow-x', `${Math.round(centre - left)}px`);
}

function close(returnFocus = false) {
    if (!current) return;
    const button = current;
    current.setAttribute('aria-expanded', 'false');
    current.removeAttribute('aria-describedby');
    current = null;
    if (bubble) bubble.hidden = true;
    if (returnFocus) button.focus();
}

function open(button) {
    const b = ensureBubble();
    if (current) close(false);
    // A native modal <dialog> sits in the top layer; the bubble must live inside it to show above it.
    const host = button.closest('dialog') || document.body;
    if (b.parentElement !== host) host.append(b);
    b.querySelector('.help-bubble__title').textContent = button.dataset.helpTitle || '';
    b.querySelector('.help-bubble__text').textContent = button.dataset.helpText || '';
    b.hidden = false;
    current = button;
    button.setAttribute('aria-expanded', 'true');
    button.setAttribute('aria-describedby', b.id);
    place();
}

document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-help]');
    if (button) {
        event.preventDefault();
        event.stopPropagation();
        if (current === button) close(false);
        else open(button);
        return;
    }
    if (current && !(bubble && bubble.contains(event.target))) close(false);
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && current) {
        event.stopPropagation();
        close(true);
    }
}, true);

window.addEventListener('resize', place);
window.addEventListener('scroll', place, true);
