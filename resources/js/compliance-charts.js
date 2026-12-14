/**
 * Submission compliance charts (partials/compliance-analytics.blade.php).
 * Data comes from data-chart JSON; colours come from --site-* tokens.
 * Clicking a stacked status segment opens the people list filtered to it.
 */
import Chart from './chart-loader.js';

const css = (name, fallback) => getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;

const palette = () => ({
    on_time: css('--site-primary', '#0b6e3a'),
    late: css('--site-warning', '#b45309'),
    not_yet_due: css('--site-info', '#2563eb'),
    not_submitted: css('--site-danger', '#b91c1c'),
    pending: css('--site-border-strong', '#9ca3af'),
    submitted: css('--site-info', '#2563eb'),
    changes_requested: css('--site-warning', '#b45309'),
    approved: css('--site-primary', '#0b6e3a'),
    exempt: css('--site-muted', '#6b7280'),
    overdue: css('--site-danger', '#b91c1c'),
    text: css('--site-text', '#1f2937'),
    grid: css('--site-border', '#e5e7eb'),
});

const statusLinkFilter = { on_time: 'submitted', late: 'late', not_yet_due: 'not_submitted', not_submitted: 'not_submitted' };

function baseOptions(colors, stacked) {
    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        plugins: {
            legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 12 } },
            tooltip: { mode: stacked ? 'index' : 'nearest', intersect: false },
        },
        scales: stacked ? {
            x: { stacked: true, ticks: { color: colors.text }, grid: { display: false } },
            y: { stacked: true, beginAtZero: true, ticks: { color: colors.text, precision: 0 }, grid: { color: colors.grid } },
        } : undefined,
    };
}

function render(canvas) {
    let data;
    try {
        data = JSON.parse(canvas.dataset.chart || '{}');
    } catch {
        return;
    }
    const colors = palette();
    const kind = canvas.dataset.complianceChart;

    if (kind === 'status' || kind === 'requests') {
        const chart = new Chart(canvas, {
            type: 'bar',
            data: {
                labels: data.labels,
                datasets: data.series.map((s) => ({ label: s.label, data: s.values, backgroundColor: colors[s.key], borderWidth: 0, maxBarThickness: 48 })),
            },
            options: baseOptions(colors, true),
        });
        if (kind === 'status' && canvas.dataset.link) {
            canvas.style.cursor = 'pointer';
            canvas.addEventListener('click', (event) => {
                const hit = chart.getElementsAtEventForMode(event, 'nearest', { intersect: true }, false)[0];
                if (!hit) return;
                const key = data.keys[hit.index];
                const status = data.series[hit.datasetIndex].key;
                const url = new URL(canvas.dataset.link, window.location.origin);
                const set = (name, value) => (value ? url.searchParams.set(name, value) : url.searchParams.delete(name));
                set('term', key.term);
                set('item', key.item);
                set('status', statusLinkFilter[status]);
                window.location.assign(url.toString());
            });
        }
        return;
    }

    if (kind === 'donut') {
        new Chart(canvas, {
            type: 'doughnut',
            data: { labels: data.labels, datasets: [{ data: data.values, backgroundColor: data.keys.map((k) => colors[k]), borderWidth: 0 }] },
            options: { responsive: true, maintainAspectRatio: false, animation: false, cutout: '62%', plugins: { legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 12 } } } },
        });
        return;
    }

    if (kind === 'program' || kind === 'timing') {
        const options = baseOptions(colors, false);
        options.plugins.legend = { display: false };
        options.scales = {
            x: { ticks: { color: colors.text }, grid: { display: false } },
            y: { beginAtZero: true, max: kind === 'program' ? 100 : undefined, ticks: { color: colors.text, precision: 0, callback: (v) => (kind === 'program' ? `${v}%` : v) }, grid: { color: colors.grid } },
        };
        new Chart(canvas, {
            type: 'bar',
            data: { labels: data.labels, datasets: [{ label: kind === 'program' ? 'Completion %' : 'Files', data: data.values, backgroundColor: colors.on_time, borderWidth: 0, maxBarThickness: 48 }] },
            options,
        });
    }
}

document.querySelectorAll('[data-compliance-chart]').forEach(render);
