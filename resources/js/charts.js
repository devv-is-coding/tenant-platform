/*
 * Bar charts for the agency's analytics (CP-15), on Chart.js. Loaded only by
 * the pages that draw one (the `barChart` Alpine component in app.js imports
 * it on demand), so no other page carries the library.
 *
 * Only the pieces a bar chart needs are registered. Colours come from the
 * theme's CSS variables, read when the chart is drawn, so a chart matches the
 * page in light and dark mode.
 */
import { BarController, BarElement, CategoryScale, Chart, Legend, LinearScale, Tooltip } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Legend, Tooltip);

/**
 * Read a colour from the theme.
 *
 * @param {string} name a CSS custom property, such as --color-accent
 * @returns {string}
 */
function themeColor(name) {
    return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
}

/**
 * Format a value for an axis tick or a tooltip.
 *
 * @param {number} value
 * @param {{ format: 'money'|'percent'|'count', currency?: string }} config
 * @returns {string}
 */
function formatValue(value, config) {
    const locale = document.documentElement.lang || undefined;

    if (config.format === 'money') {
        return new Intl.NumberFormat(locale, { style: 'currency', currency: config.currency, maximumFractionDigits: 0 }).format(value);
    }

    if (config.format === 'percent') {
        return `${new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(value)}%`;
    }

    return new Intl.NumberFormat(locale).format(value);
}

/**
 * Draw a bar chart on the canvas.
 *
 * Datasets name their colour by theme variable, such as --color-accent.
 *
 * @param {HTMLCanvasElement} canvas
 * @param {{
 *     labels: string[],
 *     datasets: { label: string, data: number[], color: string }[],
 *     format: 'money'|'percent'|'count',
 *     currency?: string,
 *     horizontal?: boolean,
 *     max?: number,
 * }} config
 * @returns {Chart}
 */
export function drawBarChart(canvas, config) {
    const grid = themeColor('--color-zinc-200');
    const text = themeColor('--color-zinc-500');
    const valueAxis = config.horizontal ? 'x' : 'y';

    return new Chart(canvas, {
        type: 'bar',
        data: {
            labels: config.labels,
            datasets: config.datasets.map((dataset) => ({
                label: dataset.label,
                data: dataset.data,
                backgroundColor: themeColor(dataset.color),
                borderRadius: 4,
                maxBarThickness: 40,
            })),
        },
        options: {
            indexAxis: config.horizontal ? 'y' : 'x',
            maintainAspectRatio: false,
            animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : undefined,
            scales: {
                [valueAxis]: {
                    beginAtZero: true,
                    max: config.max,
                    grid: { color: grid },
                    ticks: { color: text, callback: (value) => formatValue(Number(value), config) },
                },
                [config.horizontal ? 'y' : 'x']: {
                    grid: { display: false },
                    ticks: { color: text },
                },
            },
            plugins: {
                legend: { display: config.datasets.length > 1, labels: { color: text } },
                tooltip: {
                    callbacks: {
                        label: (context) => `${context.dataset.label}: ${formatValue(Number(context.raw), config)}`,
                    },
                },
            },
        },
    });
}
