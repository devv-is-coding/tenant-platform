/**
 * Judge the load test's agency pages (TA-35), write the table to the job
 * summary, and fail when one misses its budget.
 *
 * GitHub's runner alone swings about 2x between runs, so an agency page is
 * judged against the central homepage measured in the same run, which the
 * runner's speed moves alike: its share of the central homepage's requests a
 * second (at least min_share) and its p95 as a multiple of the central
 * homepage's (at most max_p95_ratio). k6 itself holds the central homepage to
 * its fixed budgets.
 *
 * With main's results (a pull request), it also fails when an agency page's
 * share or p95 ratio is more than budgets.load.regression_margin worse than in
 * main's run. Without them (main's own run, or none yet) it only judges the
 * budgets.
 *
 * Usage: node tests/Performance/judge-load-test.mjs <results dir> [<baseline dir>]
 * Each dir holds the summary.json load-test.js writes.
 */
import { appendFileSync, existsSync, readFileSync } from 'node:fs';

const [resultsDir, baselineDir] = process.argv.slice(2);
const budgets = JSON.parse(readFileSync(new URL('./budgets.json', import.meta.url), 'utf8')).load;
const seconds = parseInt(budgets.duration, 10);
const margin = budgets.regression_margin;

/**
 * Each scenario's p95 and requests a second in a k6 summary, plus, for one
 * judged relative to another, its share and p95 ratio; or null.
 */
function readRun(dir) {
    const file = dir && `${dir}/summary.json`;

    if (!file || !existsSync(file)) {
        return null;
    }

    const { metrics } = JSON.parse(readFileSync(file, 'utf8'));

    const run = Object.fromEntries(Object.keys(budgets.scenarios).map((name) => [name, {
        p95: metrics[`http_req_duration{scenario:${name}}`]?.values?.['p(95)'],
        rps: (metrics[`http_reqs{scenario:${name}}`]?.values?.count ?? 0) / seconds,
    }]));

    for (const [name, { relative_to: reference }] of Object.entries(budgets.scenarios)) {
        if (reference && run[reference]?.rps && run[reference]?.p95) {
            run[name].share = run[name].rps / run[reference].rps;
            run[name].p95Ratio = run[name].p95 / run[reference].p95;
        }
    }

    return run;
}

const current = readRun(resultsDir);

if (!current) {
    console.error(`No load test summary in ${resultsDir}.`);
    process.exit(1);
}

const baseline = readRun(baselineDir);
const failures = [];
const relative = Object.entries(budgets.scenarios).filter(([, budget]) => budget.relative_to);
const fixed = (value, digits = 2) => (value === undefined ? '—' : value.toFixed(digits));

const rows = relative.map(([name, budget]) => {
    const { share, p95Ratio } = current[name];
    const before = baseline?.[name];

    if (share === undefined || p95Ratio === undefined) {
        failures.push(`${name}: no numbers to judge (did ${budget.relative_to} run?)`);

        return `| ${name} | — | — | — | — |`;
    }

    if (share < budget.min_share) {
        failures.push(`${name}: ${share.toFixed(2)} of ${budget.relative_to}'s requests a second, under ${budget.min_share}`);
    }

    if (p95Ratio > budget.max_p95_ratio) {
        failures.push(`${name}: p95 ${p95Ratio.toFixed(2)}x ${budget.relative_to}'s, over ${budget.max_p95_ratio}x`);
    }

    if (before?.share && share < before.share * (1 - margin)) {
        failures.push(`${name}: share ${share.toFixed(2)}, was ${before.share.toFixed(2)} on main`);
    }

    if (before?.p95Ratio && p95Ratio > before.p95Ratio * (1 + margin)) {
        failures.push(`${name}: p95 ratio ${p95Ratio.toFixed(2)}x, was ${before.p95Ratio.toFixed(2)}x on main`);
    }

    return `| ${name} | ${share.toFixed(2)} (≥ ${budget.min_share}) | ${fixed(before?.share)} | ${p95Ratio.toFixed(2)}x (≤ ${budget.max_p95_ratio}x) | ${fixed(before?.p95Ratio)}${before?.p95Ratio ? 'x' : ''} |`;
});

const raw = Object.entries(current).map(([name, { p95, rps }]) => `| ${name} | ${fixed(p95, 0)} ms | ${fixed(rps, 0)} |`);

const report = [
    '### Load test',
    '',
    'Agency pages against the central homepage in the same run.',
    baseline ? `Compared with main's latest run too; more than ${margin * 100} % worse fails.` : 'No main run to compare with: budgets only.',
    '',
    '| Scenario | share of requests/s | main | p95 ratio | main |',
    '| --- | --- | --- | --- | --- |',
    ...rows,
    '',
    '| Scenario | p95 | req/s |',
    '| --- | --- | --- |',
    ...raw,
    '',
    ...(failures.length ? ['**Over budget:**', '', ...failures.map((line) => `- ${line}`), ''] : []),
].join('\n');

console.log(report);

if (process.env.GITHUB_STEP_SUMMARY) {
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${report}\n`);
}

process.exit(failures.length ? 1 : 0);
