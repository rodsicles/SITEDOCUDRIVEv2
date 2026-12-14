/**
 * Engagement and activity (partials/engagement-analytics.blade.php):
 * weekly line (4 wks / 12 wks / S.Y.), breakdown donut, people table
 * (role filter, search, sort, show all) and the person dialog.
 * Text from the page is set with textContent only.
 */
import Chart from './chart-loader.js';

const css = (name, fallback) => getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
const fade = (hex, alpha) => {
    const m = /^#?([0-9a-f]{6})$/i.exec(hex);
    if (!m) return hex;
    const n = parseInt(m[1], 16);
    return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
};
const colors = () => {
    const primary = css('--site-primary', '#0d5c3b');
    return {
        primary,
        area: fade(primary, 0.08),
        muted: css('--site-muted', '#68766f'),
        text: css('--site-text', '#16241d'),
        grid: css('--site-border', '#d9e2dd'),
        // Calm donut: shades of the primary green, then gray for "Other".
        donut: [primary, fade(primary, 0.75), fade(primary, 0.55), fade(primary, 0.38), fade(primary, 0.22), css('--site-border-strong', '#9fb8aa')],
    };
};

const PEOPLE_LIMIT = 8;

function lineOptions(c, tooltipLabel) {
    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        interaction: { mode: 'index', intersect: false },
        plugins: { legend: { display: false }, tooltip: { callbacks: { label: tooltipLabel } } },
        scales: {
            x: { ticks: { color: c.text, maxRotation: 0, autoSkipPadding: 14, font: { size: 11 } }, grid: { display: false } },
            y: { beginAtZero: true, ticks: { color: c.muted, precision: 0, maxTicksLimit: 4, font: { size: 11 } }, grid: { color: c.grid } },
        },
    };
}

function weeklyChart(canvas) {
    const data = JSON.parse(canvas.dataset.chart || '{}');
    const c = colors();
    const slice = (range) => {
        const n = range === 'all' ? data.labels.length : Math.min(Number(range), data.labels.length);
        const from = data.labels.length - n;
        const actions = data.actions.slice(from);
        const avg = actions.length ? Math.round((actions.reduce((a, b) => a + b, 0) / actions.length) * 10) / 10 : 0;
        return { labels: data.labels.slice(from), actions, users: data.users.slice(from), avg };
    };
    let view = slice(canvas.dataset.range || 'all');
    const chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels: view.labels,
            datasets: [
                { label: 'Actions', data: view.actions, borderColor: c.primary, backgroundColor: c.area, fill: true, borderWidth: 2, pointRadius: view.labels.length > 16 ? 0 : 3, pointHoverRadius: 4, cubicInterpolationMode: 'monotone' },
                { label: 'Average', data: view.labels.map(() => view.avg), borderColor: c.muted, borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0, fill: false },
            ],
        },
        options: lineOptions(c, (ctx) => {
            if (ctx.datasetIndex === 1) return `Average: ${ctx.parsed.y}`;
            const users = data.showUsers ? ` · ${view.users[ctx.dataIndex]} active users` : '';
            return `${ctx.parsed.y} actions${users}`;
        }),
    });
    const figure = canvas.closest('.engage-chart');
    figure?.querySelectorAll('[data-engage-range]').forEach((button) => {
        button.addEventListener('click', () => {
            figure.querySelectorAll('[data-engage-range]').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
            view = slice(button.dataset.engageRange);
            chart.data.labels = view.labels;
            chart.data.datasets[0].data = view.actions;
            chart.data.datasets[0].pointRadius = view.labels.length > 16 ? 0 : 3;
            chart.data.datasets[1].data = view.labels.map(() => view.avg);
            chart.update();
        });
    });
}

function donutChart(canvas) {
    const data = JSON.parse(canvas.dataset.chart || '{}');
    const c = colors();
    const fills = data.labels.map((label, i) => (label === 'Other' ? c.donut[5] : c.donut[Math.min(i, 4)]));
    canvas.closest('.engage-chart')?.querySelectorAll('[data-swatch]').forEach((swatch) => {
        swatch.style.background = fills[Number(swatch.dataset.swatch)] || c.donut[5];
    });
    new Chart(canvas, {
        type: 'doughnut',
        data: { labels: data.labels, datasets: [{ data: data.values, backgroundColor: fills, borderWidth: 2, borderColor: css('--site-surface', '#ffffff') }] },
        options: { responsive: true, maintainAspectRatio: false, animation: false, cutout: '64%', plugins: { legend: { display: false } } },
    });
}

function peopleTable(root) {
    const tbody = root.querySelector('tbody');
    const rows = [...tbody.querySelectorAll('[data-row]')];
    const search = root.querySelector('[data-engage-search]');
    const more = root.querySelector('[data-engage-more]');
    const count = root.querySelector('[data-engage-count]');
    let role = '';
    let expanded = false;
    let sortKey = 'actions';
    let sortDir = -1;

    const apply = () => {
        const q = (search?.value || '').trim().toLowerCase();
        const matched = rows.filter((row) => (!role || row.dataset.role === role) && (!q || row.dataset.search.includes(q)));
        matched.sort((a, b) => {
            const x = a.dataset[sortKey] ?? '';
            const y = b.dataset[sortKey] ?? '';
            const nx = Number(x);
            const ny = Number(y);
            const cmp = x !== '' && y !== '' && !Number.isNaN(nx) && !Number.isNaN(ny) ? nx - ny : String(x).localeCompare(String(y));
            return cmp * sortDir;
        });
        rows.forEach((row) => { row.hidden = true; });
        matched.forEach((row, i) => {
            tbody.append(row);
            row.hidden = !expanded && i >= PEOPLE_LIMIT;
        });
        const shown = expanded ? matched.length : Math.min(matched.length, PEOPLE_LIMIT);
        if (count) count.textContent = matched.length ? `Showing ${shown} of ${matched.length}` : 'No people match.';
        if (more) {
            more.hidden = matched.length <= PEOPLE_LIMIT;
            more.textContent = expanded ? 'Show fewer' : `Show all ${matched.length}`;
        }
    };

    root.querySelectorAll('[data-engage-role]').forEach((button) => {
        button.addEventListener('click', () => {
            role = button.dataset.engageRole;
            root.querySelectorAll('[data-engage-role]').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
            const exportLink = document.querySelector('[data-engage-export]');
            if (exportLink) {
                const url = new URL(exportLink.href, window.location.origin);
                role ? url.searchParams.set('role', role) : url.searchParams.delete('role');
                exportLink.href = url.toString();
            }
            apply();
        });
    });
    root.querySelectorAll('[data-engage-sort]').forEach((button) => {
        button.addEventListener('click', () => {
            const key = button.dataset.engageSort;
            // Text columns start A–Z, number columns start highest first; "last" means most recent first.
            sortDir = key === sortKey ? -sortDir : (key === 'name' || key === 'status' ? 1 : -1);
            sortKey = key;
            root.querySelectorAll('[data-engage-sort]').forEach((b) => b.removeAttribute('aria-sort'));
            button.setAttribute('aria-sort', sortDir === 1 ? 'ascending' : 'descending');
            apply();
        });
    });
    search?.addEventListener('input', apply);
    more?.addEventListener('click', () => {
        expanded = !expanded;
        apply();
    });
    apply();
}

function personDialog(root) {
    const dialog = document.querySelector('[data-engage-dialog]');
    const dataNode = document.querySelector('[data-engage-data]');
    if (!dialog || !dataNode) return;
    let data;
    try {
        data = JSON.parse(dataNode.textContent || '{}');
    } catch {
        return;
    }
    const c = colors();
    let chart = null;
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog || event.target.closest('[data-dialog-close]')) dialog.close();
    });
    root.addEventListener('click', (event) => {
        const button = event.target.closest('[data-engage-person]');
        if (!button) return;
        const id = button.dataset.engagePerson;
        const person = data.people?.[id];
        if (!person) return;
        dialog.querySelector('[data-engage-title]').textContent = person.name;
        dialog.querySelector('[data-engage-subtitle]').textContent = `${person.role} · ${person.program} · ${person.status} · last active ${person.last}`;
        const list = dialog.querySelector('[data-engage-recent]');
        const recent = data.recent?.[id] || [];
        list.replaceChildren(...(recent.length ? recent.map((item) => {
            const li = document.createElement('li');
            const text = document.createElement('span');
            text.textContent = item.text;
            const when = document.createElement('time');
            when.textContent = item.when;
            li.append(text, when);
            return li;
        }) : [Object.assign(document.createElement('li'), { textContent: 'No recorded activity.' })]));
        dialog.showModal();
        const canvas = dialog.querySelector('[data-engage-person-chart]');
        chart?.destroy();
        chart = new Chart(canvas, {
            type: 'line',
            data: { labels: data.weeks, datasets: [{ label: 'Actions', data: person.weekly, borderColor: c.primary, backgroundColor: c.area, fill: true, borderWidth: 2, pointRadius: 2, cubicInterpolationMode: 'monotone' }] },
            options: lineOptions(c, (ctx) => `${ctx.parsed.y} actions`),
        });
    });
}

// KPI tiles with a period switch (Uploaded: S.Y. / 1st / 2nd Sem).
document.querySelectorAll('[data-engage-switch]').forEach((tile) => {
    tile.querySelectorAll('[data-engage-pick]').forEach((button) => {
        button.addEventListener('click', () => {
            const key = button.dataset.engagePick;
            tile.querySelectorAll('[data-engage-pick]').forEach((b) => b.setAttribute('aria-pressed', String(b === button)));
            tile.querySelectorAll('[data-engage-pane]').forEach((pane) => { pane.hidden = pane.dataset.engagePane !== key; });
        });
    });
});

document.querySelectorAll('[data-engage-chart="weekly"]').forEach(weeklyChart);
document.querySelectorAll('[data-engage-chart="donut"]').forEach(donutChart);
document.querySelectorAll('[data-engage-people]').forEach((root) => {
    peopleTable(root);
    personDialog(root);
});
