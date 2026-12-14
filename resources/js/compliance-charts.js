/**
 * Submission compliance charts (partials/compliance-analytics.blade.php).
 * Data comes from data-chart JSON; colours come from --site-* tokens.
 * Clicking a stacked status segment opens the people list filtered to it.
 */
import Chart from './chart-loader.js';

const css = (name, fallback) => getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;

// Hex token + alpha -> rgba(), so status colours stay muted (canvas cannot read color-mix()).
const fade = (hex, alpha) => {
    const m = /^#?([0-9a-f]{6})$/i.exec(hex);
    if (!m) return hex;
    const n = parseInt(m[1], 16);
    return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${alpha})`;
};

// Calm palette: one green for "done", soft amber for late, light gray for not yet due, soft red for missing.
const palette = () => ({
    on_time: css('--site-primary', '#0d5c3b'),
    late: fade(css('--site-warning', '#9a6700'), 0.55),
    not_yet_due: fade(css('--site-border-strong', '#9fb8aa'), 0.6),
    not_submitted: fade(css('--site-danger', '#b42318'), 0.45),
    primarySoft: fade(css('--site-primary', '#0d5c3b'), 0.75),
    dangerSoft: fade(css('--site-danger', '#b42318'), 0.45),
    muted: css('--site-muted', '#68766f'),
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
            legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 10, boxHeight: 10, padding: 16 } },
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
                datasets: data.series.map((s) => ({ label: s.label, data: s.values, backgroundColor: colors[s.key], borderWidth: 0, maxBarThickness: 28 })),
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

    // Program comparison: horizontal 100% stacked bars with a dashed target line.
    if (kind === 'program') {
        const targetLine = {
            id: 'targetLine',
            afterDatasetsDraw(chart) {
                const x = chart.scales.x.getPixelForValue(data.target);
                const { top, bottom } = chart.chartArea;
                const ctx = chart.ctx;
                ctx.save();
                ctx.strokeStyle = colors.muted;
                ctx.lineWidth = 1.5;
                ctx.setLineDash([6, 4]);
                ctx.beginPath();
                ctx.moveTo(x, top - 4);
                ctx.lineTo(x, bottom);
                ctx.stroke();
                ctx.setLineDash([]);
                ctx.fillStyle = colors.muted;
                ctx.font = '11px system-ui, sans-serif';
                ctx.textAlign = 'right';
                ctx.fillText(`Target ${data.target}%`, x - 4, top - 6);
                ctx.restore();
            },
        };
        new Chart(canvas, {
            type: 'bar',
            data: {
                labels: data.labels,
                datasets: data.series.map((s) => ({ label: s.label, data: s.values, backgroundColor: colors[s.key], borderWidth: 0, maxBarThickness: 18 })),
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                layout: { padding: { top: 14, right: 8 } },
                plugins: {
                    legend: { position: 'bottom', labels: { color: colors.text, boxWidth: 10, boxHeight: 10, padding: 16 } },
                    tooltip: { callbacks: { label: (c) => `${c.dataset.label}: ${c.parsed.x}%` } },
                },
                scales: {
                    x: { stacked: true, min: 0, max: 100, ticks: { color: colors.muted, stepSize: 25, callback: (v) => `${v}%` }, grid: { color: colors.grid } },
                    y: { stacked: true, ticks: { color: colors.text }, grid: { display: false } },
                },
            },
            plugins: [targetLine],
        });
        return;
    }

    // This year vs last year (per section) and daily progress: thin lines, last year dashed gray.
    if (kind === 'year' || kind === 'progress') {
        const datasets = kind === 'year'
            ? [
                { label: data.currentLabel, data: data.current, borderColor: colors.on_time, backgroundColor: colors.on_time, borderWidth: 2, pointRadius: 4, pointHoverRadius: 5, spanGaps: true, tension: 0 },
                ...(data.previous ? [{ label: data.previousLabel, data: data.previous, borderColor: colors.muted, backgroundColor: colors.muted, borderDash: [3, 3], borderWidth: 1.5, pointRadius: 3, pointStyle: 'rectRot', spanGaps: true, tension: 0 }] : []),
            ]
            : [{ label: 'Completion', data: data.values, borderColor: colors.on_time, backgroundColor: fade(css('--site-primary', '#0d5c3b'), 0.08), fill: true, borderWidth: 2, pointRadius: data.values.length > 20 ? 0 : 3, tension: 0.2 }];
        new Chart(canvas, {
            type: 'line',
            data: { labels: data.labels, datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: kind === 'year', position: 'bottom', labels: { color: colors.text, boxWidth: 10, boxHeight: 10, padding: 16, usePointStyle: true } },
                    tooltip: { callbacks: { label: (c) => `${c.dataset.label}: ${c.parsed.y === null ? '—' : `${c.parsed.y}%`}` } },
                },
                scales: {
                    x: { ticks: { color: colors.text, maxRotation: 0, autoSkipPadding: 12 }, grid: { display: false } },
                    y: { min: 0, max: 100, ticks: { color: colors.muted, stepSize: 25, callback: (v) => `${v}%` }, grid: { color: colors.grid } },
                },
            },
        });
        return;
    }

    // When files arrive / how long overdue: % columns, narrow bars, counts in the tooltip.
    if (kind === 'timing' || kind === 'aging') {
        const fills = kind === 'timing'
            ? data.late.map((late) => (late ? colors.dangerSoft : colors.primarySoft))
            : data.values.map(() => colors.dangerSoft);
        new Chart(canvas, {
            type: 'bar',
            // Two-line tick labels ("1–3 days" / "early") so narrow charts do not overlap.
            data: { labels: data.labels.map((l) => l.split(/ (?=early|late)/)), datasets: [{ label: 'Share', data: data.shares, backgroundColor: fills, borderWidth: 0, maxBarThickness: 26, borderRadius: 2 }] },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: (c) => `${c.parsed.y}% · ${data.values[c.dataIndex]} file${data.values[c.dataIndex] === 1 ? '' : 's'}` } },
                },
                scales: {
                    x: { ticks: { color: colors.text, maxRotation: 0, autoSkip: false, font: { size: 11 } }, grid: { display: false } },
                    y: { beginAtZero: true, suggestedMax: 50, ticks: { color: colors.muted, callback: (v) => `${v}%`, maxTicksLimit: 5 }, grid: { color: colors.grid } },
                },
            },
        });
    }
}

document.querySelectorAll('[data-compliance-chart]').forEach(render);
