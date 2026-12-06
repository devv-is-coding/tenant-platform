/*
 * `barChart`: an Alpine component that draws a Chart.js bar chart into its
 * `canvas` ref from the config it is given (resources/js/charts.js). The
 * library is imported on first use, so only a page with a chart loads it.
 *
 *     <div x-data="barChart(@js($config))"><canvas x-ref="canvas"></canvas></div>
 *
 * Give the element a wire:key that changes with its data: Livewire then
 * replaces it, and the old chart is destroyed with it.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('barChart', (config) => ({
        chart: null,

        async init() {
            const { drawBarChart } = await import('./charts.js');

            this.chart = drawBarChart(this.$refs.canvas, config);
        },

        destroy() {
            this.chart?.destroy();
        },
    }));
});
