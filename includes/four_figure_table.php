<?php
/**
 * Offline, interactive Nigerian 4-Figure Mathematical & Statistical Table widget
 * (WAEC / NECO / JAMB standard). Works with zero external dependencies.
 *
 * Optional variable before include:
 *   $fourFigShowFab (bool) - whether to render the floating bottom-right button (default: true).
 *   $fourFigHasCalc (bool) - offsets the FAB above the calculator FAB if both are present.
 */
$fourFigShowFab = isset($fourFigShowFab) ? (bool)$fourFigShowFab : true;
$fourFigHasCalc = isset($fourFigHasCalc) ? (bool)$fourFigHasCalc : false;
$fourFigFabBottom = $fourFigHasCalc ? '86px' : '22px';
?>
<style>
#fourFigFab {
    position: fixed;
    right: 22px;
    bottom: <?php echo $fourFigFabBottom; ?>;
    width: 54px;
    height: 54px;
    border: 0;
    border-radius: 50%;
    background: linear-gradient(135deg, #0b5d46, #0f766e);
    color: #fff;
    box-shadow: 0 10px 26px rgba(11, 93, 70, 0.35);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-direction: column;
    gap: 1px;
    font-weight: 800;
    font-size: 0.7rem;
    line-height: 1;
    cursor: pointer;
    z-index: 10040;
    transition: transform .18s ease, box-shadow .18s ease;
}
#fourFigFab:hover { transform: translateY(-2px); box-shadow: 0 14px 30px rgba(11, 93, 70, 0.42); }
#fourFigFab i { font-size: 1rem; }

#fourFigBackdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.42);
    z-index: 10045;
}
#fourFigBackdrop.open { display: block; }

#fourFigPanel {
    display: none;
    position: fixed;
    top: 64px;
    left: 50%;
    transform: translate3d(-50%, 0, 0);
    width: min(860px, calc(100vw - 24px));
    height: min(620px, calc(100vh - 96px));
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 16px;
    box-shadow: 0 22px 60px rgba(15, 23, 42, 0.32);
    z-index: 10050;
    flex-direction: column;
    overflow: hidden;
    color: #172b4d;
    font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
}
#fourFigPanel.open { display: flex; }

.ff-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: .5rem;
    padding: .68rem .95rem;
    background: linear-gradient(125deg, #0b5d46, #103b66);
    color: #fff;
    cursor: move;
    user-select: none;
    touch-action: none;
    flex-shrink: 0;
}
.ff-title {
    font-size: .92rem;
    font-weight: 800;
    display: flex;
    align-items: center;
    gap: .5rem;
    white-space: nowrap;
}
.ff-tabs {
    display: flex;
    flex-wrap: nowrap;
    overflow-x: auto;
    gap: .3rem;
    padding: .5rem .7rem;
    background: #f1f5f9;
    border-bottom: 1px solid #d5e0ec;
    flex-shrink: 0;
    scrollbar-width: thin;
}
.ff-tab {
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #334155;
    border-radius: 8px;
    padding: .3rem .62rem;
    font-size: .75rem;
    font-weight: 700;
    white-space: nowrap;
    cursor: pointer;
    transition: all .15s ease;
}
.ff-tab:hover { border-color: #0f766e; color: #0f766e; }
.ff-tab.active { background: #0f766e; border-color: #0f766e; color: #fff; }

.ff-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: .5rem;
    padding: .45rem .75rem;
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    flex-shrink: 0;
    font-size: .78rem;
}
.ff-search {
    width: 170px;
    max-width: 100%;
    padding: .24rem .55rem;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    font-size: .78rem;
}
.ff-readout {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-weight: 700;
    color: #0f172a;
    background: #e6f7f2;
    border: 1px solid #99e2cf;
    border-radius: 7px;
    padding: .22rem .55rem;
    font-size: .78rem;
}
.ff-note-sub {
    color: #b91c1c;
    font-weight: 700;
}
.ff-note-add {
    color: #0f766e;
    font-weight: 700;
}

.ff-body {
    flex: 1;
    overflow: auto;
    padding: 0;
    background: #fff;
}
.ff-table {
    width: 100%;
    border-collapse: collapse;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: .74rem;
    text-align: center;
    font-variant-numeric: tabular-nums;
}
.ff-table thead th {
    position: sticky;
    top: 0;
    background: #0f2c59;
    color: #fff;
    padding: .34rem .28rem;
    border: 1px solid #284b82;
    font-weight: 700;
    z-index: 2;
    white-space: nowrap;
}
.ff-table thead th.ff-md-head {
    background: #0b5d46;
    border-color: #147a5e;
}
.ff-table thead th.ff-md-sub {
    background: #991b1b;
    border-color: #b91c1c;
}
.ff-table tbody th {
    position: sticky;
    left: 0;
    background: #eef2f7;
    color: #0f2c59;
    font-weight: 800;
    padding: .26rem .38rem;
    border: 1px solid #d5e0ec;
    z-index: 1;
    white-space: nowrap;
}
.ff-table tbody td {
    padding: .25rem .28rem;
    border: 1px solid #e6edf5;
    cursor: pointer;
    white-space: nowrap;
}
.ff-table tbody td.ff-md {
    background: #f3faf7;
    color: #0b5d46;
    font-weight: 600;
}
.ff-table tbody td.ff-md-sub {
    background: #fef2f2;
    color: #991b1b;
    font-weight: 600;
}
.ff-table tbody tr:nth-child(5n) td,
.ff-table tbody tr:nth-child(5n) th {
    border-bottom: 2px solid #94a3b8;
}
.ff-table tbody tr.ff-hl-row td,
.ff-table tbody tr.ff-hl-row th {
    background: #fef9c3 !important;
}
.ff-table tbody td.ff-hl-col {
    background: #e0f2fe !important;
}
.ff-table tbody td.ff-hl-cell {
    background: #0f766e !important;
    color: #fff !important;
    font-weight: 800;
}
.ff-constants {
    padding: 1rem 1.2rem;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: .85rem;
}
.ff-const-card {
    border: 1px solid #dbe4ef;
    border-radius: 10px;
    padding: .75rem .9rem;
    background: #f8fafc;
}
.ff-const-card h6 {
    margin: 0 0 .45rem;
    font-size: .8rem;
    font-weight: 800;
    color: #0f2c59;
    text-transform: uppercase;
    letter-spacing: .04em;
}
.ff-const-row {
    display: flex;
    justify-content: space-between;
    gap: .5rem;
    font-size: .78rem;
    padding: .2rem 0;
    border-bottom: 1px dashed #e2e8f0;
}
.ff-const-row:last-child { border-bottom: 0; }
.ff-const-val { font-family: ui-monospace, Menlo, Consolas, monospace; font-weight: 700; color: #0b5d46; }

@media (max-width: 767.98px) {
    #fourFigPanel {
        top: auto;
        bottom: 0;
        left: 0;
        transform: none !important;
        width: 100vw;
        height: 82vh;
        border-radius: 18px 18px 0 0;
    }
    #fourFigFab {
        right: 14px;
        bottom: <?php echo $fourFigHasCalc ? '138px' : '78px'; ?>;
        width: 48px;
        height: 48px;
    }
}
</style>

<?php if ($fourFigShowFab): ?>
<button type="button" id="fourFigFab" title="Open Nigerian 4-Figure Table" aria-label="Open Nigerian 4-Figure Table" aria-expanded="false" aria-controls="fourFigPanel">
    <i class="fas fa-table" aria-hidden="true"></i>
    <span>4-Fig</span>
</button>
<?php endif; ?>

<div id="fourFigBackdrop" aria-hidden="true"></div>
<div id="fourFigPanel" role="dialog" aria-label="Nigerian 4-Figure Mathematical Table" tabindex="-1">
    <div class="ff-header" id="fourFigHandle">
        <div class="ff-title">
            <i class="fas fa-table"></i>
            <span>Nigerian 4-Figure Mathematical Table</span>
        </div>
        <button type="button" class="btn-close btn-close-white" id="closeFourFig" aria-label="Close 4-Figure Table"></button>
    </div>
    <div class="ff-tabs" id="fourFigTabs" role="tablist">
        <button type="button" class="ff-tab active" data-tab="log">Logarithms</button>
        <button type="button" class="ff-tab" data-tab="antilog">Antilogarithms</button>
        <button type="button" class="ff-tab" data-tab="sin">Sines</button>
        <button type="button" class="ff-tab" data-tab="cos">Cosines</button>
        <button type="button" class="ff-tab" data-tab="tan">Tangents</button>
        <button type="button" class="ff-tab" data-tab="sq">Squares</button>
        <button type="button" class="ff-tab" data-tab="sqrt1">Sq. Roots (1–9.9)</button>
        <button type="button" class="ff-tab" data-tab="sqrt10">Sq. Roots (10–99)</button>
        <button type="button" class="ff-tab" data-tab="recip">Reciprocals</button>
        <button type="button" class="ff-tab" data-tab="logsin">Log Sin</button>
        <button type="button" class="ff-tab" data-tab="logcos">Log Cos</button>
        <button type="button" class="ff-tab" data-tab="logtan">Log Tan</button>
        <button type="button" class="ff-tab" data-tab="const">Constants</button>
    </div>
    <div class="ff-toolbar">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <input type="text" id="fourFigSearch" class="ff-search" placeholder="Jump to row (e.g. 23, 45°)">
            <span id="fourFigDiffNote" class="ff-note-add">Mean Differences: ADD</span>
        </div>
        <div id="fourFigReadout" class="ff-readout">Click any cell to read value</div>
    </div>
    <div class="ff-body" id="fourFigBody"></div>
</div>

<script>
(() => {
    const panel = document.getElementById('fourFigPanel');
    const backdrop = document.getElementById('fourFigBackdrop');
    const closeBtn = document.getElementById('closeFourFig');
    const handle = document.getElementById('fourFigHandle');
    const tabsEl = document.getElementById('fourFigTabs');
    const bodyEl = document.getElementById('fourFigBody');
    const searchEl = document.getElementById('fourFigSearch');
    const diffNoteEl = document.getElementById('fourFigDiffNote');
    const readoutEl = document.getElementById('fourFigReadout');
    const fab = document.getElementById('fourFigFab');
    if (!panel || !bodyEl) return;

    let currentTab = 'log';
    const cache = {};

    function pad4(n) {
        const s = String(Math.round(n));
        return s.length >= 4 ? s : '0'.repeat(4 - s.length) + s;
    }

    function fmt4(val, mode = 'dec') {
        if (!Number.isFinite(val)) return '∞';
        if (mode === 'mant') {
            return pad4(Math.round(val * 10000));
        }
        if (mode === 'fixed4') {
            return val.toFixed(4);
        }
        if (mode === 'sig4') {
            if (Math.abs(val) >= 1000) return val.toFixed(0);
            if (Math.abs(val) >= 100) return val.toFixed(1);
            if (Math.abs(val) >= 10) return val.toFixed(2);
            return val.toFixed(3);
        }
        return val.toFixed(4);
    }

    function buildNumericTable(opts) {
        const rows = [];
        for (let r = opts.start; r <= opts.end; r++) {
            const vals = [];
            for (let c = 0; c <= 9; c++) {
                vals.push(opts.fn(r, c));
            }
            const md = [];
            for (let d = 1; d <= 9; d++) {
                const diffs = [];
                for (let c = 0; c <= 9; c++) {
                    const delta = Math.abs(opts.fn(r, c + d / 10) - opts.fn(r, c));
                    diffs.push(delta);
                }
                const avg = diffs.reduce((a, b) => a + b, 0) / diffs.length;
                md.push(Math.round(avg * opts.mdScale));
            }
            rows.push({ label: opts.label(r), key: opts.key(r), vals, md });
        }
        return rows;
    }

    function buildTrigTable(opts) {
        const rows = [];
        for (let deg = 0; deg <= 89; deg++) {
            const vals = [];
            for (let c = 0; c < 10; c++) {
                vals.push(opts.fn(deg + (c * 6) / 60));
            }
            const md = [];
            for (let m = 1; m <= 5; m++) {
                const diffs = [];
                for (let c = 0; c < 10; c++) {
                    const base = deg + (c * 6) / 60;
                    const v1 = opts.fn(base);
                    const v2 = opts.fn(base + m / 60);
                    if (Number.isFinite(v1) && Number.isFinite(v2)) {
                        diffs.push(Math.abs(v2 - v1));
                    }
                }
                const avg = diffs.length ? diffs.reduce((a, b) => a + b, 0) / diffs.length : 0;
                md.push(Number.isFinite(avg) && avg < 1 ? Math.round(avg * 10000) : '—');
            }
            rows.push({ label: deg + '°', key: String(deg), vals, md });
        }
        return rows;
    }

    function getTableHtml(tab) {
        if (cache[tab]) return cache[tab];

        if (tab === 'const') {
            cache[tab] = `
            <div class="ff-constants">
                <div class="ff-const-card">
                    <h6>Mathematical Constants</h6>
                    <div class="ff-const-row"><span>π (pi)</span><span class="ff-const-val">3.1416 (22/7)</span></div>
                    <div class="ff-const-row"><span>π²</span><span class="ff-const-val">9.8696</span></div>
                    <div class="ff-const-row"><span>√π</span><span class="ff-const-val">1.7725</span></div>
                    <div class="ff-const-row"><span>e (Euler's number)</span><span class="ff-const-val">2.7183</span></div>
                    <div class="ff-const-row"><span>log₁₀(e)</span><span class="ff-const-val">0.4343</span></div>
                    <div class="ff-const-row"><span>ln(10) = logₑ(10)</span><span class="ff-const-val">2.3026</span></div>
                    <div class="ff-const-row"><span>1 radian</span><span class="ff-const-val">57.2958°</span></div>
                    <div class="ff-const-row"><span>1° in radians</span><span class="ff-const-val">0.01745</span></div>
                    <div class="ff-const-row"><span>√2 / √3 / √5</span><span class="ff-const-val">1.4142 / 1.7321 / 2.2361</span></div>
                </div>
                <div class="ff-const-card">
                    <h6>Physics / Chemistry (WAEC)</h6>
                    <div class="ff-const-row"><span>g (gravity)</span><span class="ff-const-val">9.81 or 10 m/s²</span></div>
                    <div class="ff-const-row"><span>c (speed of light)</span><span class="ff-const-val">3.0 × 10⁸ m/s</span></div>
                    <div class="ff-const-row"><span>Avogadro Nₐ</span><span class="ff-const-val">6.02 × 10²³ /mol</span></div>
                    <div class="ff-const-row"><span>Molar gas R</span><span class="ff-const-val">8.314 J/mol·K</span></div>
                    <div class="ff-const-row"><span>Molar vol. at STP</span><span class="ff-const-val">22.4 dm³</span></div>
                    <div class="ff-const-row"><span>Faraday F</span><span class="ff-const-val">96,500 C/mol</span></div>
                    <div class="ff-const-row"><span>Planck h</span><span class="ff-const-val">6.63 × 10⁻³⁴ J·s</span></div>
                    <div class="ff-const-row"><span>Electron charge e</span><span class="ff-const-val">1.6 × 10⁻¹⁹ C</span></div>
                </div>
                <div class="ff-const-card">
                    <h6>Mensuration &amp; Trig</h6>
                    <div class="ff-const-row"><span>Circle area / circum.</span><span class="ff-const-val">πr² / 2πr</span></div>
                    <div class="ff-const-row"><span>Cylinder volume</span><span class="ff-const-val">πr²h</span></div>
                    <div class="ff-const-row"><span>Cone volume</span><span class="ff-const-val">⅓πr²h</span></div>
                    <div class="ff-const-row"><span>Sphere vol. / area</span><span class="ff-const-val">⁴⁄₃πr³ / 4πr²</span></div>
                    <div class="ff-const-row"><span>Quadratic formula</span><span class="ff-const-val">(-b±√(b²-4ac))/2a</span></div>
                    <div class="ff-const-row"><span>Sine rule</span><span class="ff-const-val">a/sinA = b/sinB</span></div>
                    <div class="ff-const-row"><span>Cosine rule</span><span class="ff-const-val">a²=b²+c²-2bc cosA</span></div>
                    <div class="ff-const-row"><span>sin²θ + cos²θ</span><span class="ff-const-val">1</span></div>
                </div>
                <div class="ff-const-card">
                    <h6>Special Angles</h6>
                    <div class="ff-const-row"><span>sin 30° / 45° / 60°</span><span class="ff-const-val">0.5 / 0.7071 / 0.8660</span></div>
                    <div class="ff-const-row"><span>cos 30° / 45° / 60°</span><span class="ff-const-val">0.8660 / 0.7071 / 0.5</span></div>
                    <div class="ff-const-row"><span>tan 30° / 45° / 60°</span><span class="ff-const-val">0.5774 / 1.0000 / 1.7321</span></div>
                    <div class="ff-const-row"><span>log₁₀(2)</span><span class="ff-const-val">0.3010</span></div>
                    <div class="ff-const-row"><span>log₁₀(3)</span><span class="ff-const-val">0.4771</span></div>
                    <div class="ff-const-row"><span>log₁₀(5)</span><span class="ff-const-val">0.6990</span></div>
                    <div class="ff-const-row"><span>log₁₀(7)</span><span class="ff-const-val">0.8451</span></div>
                </div>
            </div>`;
            return cache[tab];
        }

        const isTrig = ['sin', 'cos', 'tan', 'logsin', 'logcos', 'logtan'].includes(tab);
        const isSubtract = ['cos', 'recip', 'logcos'].includes(tab);
        const mdHeadCls = isSubtract ? 'ff-md-sub' : 'ff-md-head';
        const mdCellCls = isSubtract ? 'ff-md-sub' : 'ff-md';
        const rad = d => d * Math.PI / 180;
        let data = [];
        let cols = [];
        let mdCols = [];
        let fmtMode = 'fixed4';
        let sym = tab;
        let rowHeader = isTrig ? 'Deg' : 'x';

        if (tab === 'log') {
            sym = 'log₁₀';
            fmtMode = 'mant';
            data = buildNumericTable({ start: 10, end: 99, fn: (r, c) => Math.log10((r + c / 10) / 10), mdScale: 10000, label: r => String(r), key: r => String(r) });
        } else if (tab === 'antilog') {
            sym = 'antilog';
            fmtMode = 'sig4';
            data = buildNumericTable({ start: 0, end: 99, fn: (r, c) => Math.pow(10, (r + c / 10) / 100), mdScale: 1000, label: r => '.' + String(r).padStart(2, '0'), key: r => String(r).padStart(2, '0') });
        } else if (tab === 'sq') {
            sym = 'x²';
            fmtMode = 'sig4';
            data = buildNumericTable({ start: 10, end: 99, fn: (r, c) => Math.pow((r + c / 10) / 10, 2), mdScale: 1000, label: r => (r / 10).toFixed(1), key: r => (r / 10).toFixed(1) });
        } else if (tab === 'sqrt1') {
            sym = '√x';
            fmtMode = 'fixed4';
            data = buildNumericTable({ start: 10, end: 99, fn: (r, c) => Math.sqrt((r + c / 10) / 10), mdScale: 10000, label: r => (r / 10).toFixed(1), key: r => (r / 10).toFixed(1) });
        } else if (tab === 'sqrt10') {
            sym = '√x';
            fmtMode = 'fixed4';
            data = buildNumericTable({ start: 10, end: 99, fn: (r, c) => Math.sqrt(r + c / 10), mdScale: 10000, label: r => String(r), key: r => String(r) });
        } else if (tab === 'recip') {
            sym = '1/x';
            fmtMode = 'fixed4';
            data = buildNumericTable({ start: 10, end: 99, fn: (r, c) => 1 / ((r + c / 10) / 10), mdScale: 10000, label: r => (r / 10).toFixed(1), key: r => (r / 10).toFixed(1) });
        } else if (tab === 'sin') {
            sym = 'sin'; data = buildTrigTable({ fn: d => Math.sin(rad(d)) });
        } else if (tab === 'cos') {
            sym = 'cos'; data = buildTrigTable({ fn: d => Math.cos(rad(d)) });
        } else if (tab === 'tan') {
            sym = 'tan'; data = buildTrigTable({ fn: d => Math.tan(rad(d)) });
        } else if (tab === 'logsin') {
            sym = 'log sin'; data = buildTrigTable({ fn: d => d <= 0 ? -Infinity : Math.log10(Math.sin(rad(d))) });
        } else if (tab === 'logcos') {
            sym = 'log cos'; data = buildTrigTable({ fn: d => d >= 90 ? -Infinity : Math.log10(Math.cos(rad(d))) });
        } else if (tab === 'logtan') {
            sym = 'log tan'; data = buildTrigTable({ fn: d => d <= 0 ? -Infinity : Math.log10(Math.tan(rad(d))) });
        }

        cols = isTrig ? ["0'", "6'", "12'", "18'", "24'", "30'", "36'", "42'", "48'", "54'"] : ['0','1','2','3','4','5','6','7','8','9'];
        mdCols = isTrig ? ["1'", "2'", "3'", "4'", "5'"] : ['1','2','3','4','5','6','7','8','9'];

        let html = '<table class="ff-table"><thead><tr><th>' + rowHeader + '</th>';
        cols.forEach((c, idx) => html += `<th data-col="${idx}">${c}</th>`);
        mdCols.forEach(m => html += `<th class="${mdHeadCls}">${m}</th>`);
        html += '</tr></thead><tbody>';

        data.forEach(row => {
            html += `<tr data-row="${row.key}"><th>${row.label}</th>`;
            row.vals.forEach((v, idx) => {
                let disp = '';
                if (!Number.isFinite(v)) disp = v < 0 ? '−∞' : '∞';
                else if (tab.startsWith('log') && tab !== 'log') {
                    // Format WAEC bar notation for negative logs: e.g. -0.3010 => 1̄.6990
                    if (v < 0) {
                        const charac = Math.floor(v);
                        const mant = v - charac;
                        disp = Math.abs(charac) + '\u0304.' + pad4(Math.round(mant * 10000));
                    } else {
                        disp = v.toFixed(4);
                    }
                } else {
                    disp = fmt4(v, fmtMode);
                }
                const exprLabel = isTrig
                    ? `${sym}(${row.label}${cols[idx]})`
                    : (tab === 'log' ? `log₁₀(${(parseInt(row.label, 10) / 10).toFixed(1)}${idx})` : `${sym}(${row.label}${idx})`);
                html += `<td data-col="${idx}" data-read="${exprLabel} = ${disp}">${disp}</td>`;
            });
            row.md.forEach((mv, idx) => {
                const mdLabel = `Mean diff ${mdCols[idx]} (${isSubtract ? 'SUBTRACT' : 'ADD'}) = ${mv}`;
                html += `<td class="${mdCellCls}" data-read="${row.label}: ${mdLabel}">${mv}</td>`;
            });
            html += '</tr>';
        });
        html += '</tbody></table>';
        cache[tab] = html;
        return html;
    }

    function renderTab(tab) {
        currentTab = tab;
        tabsEl.querySelectorAll('.ff-tab').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
        bodyEl.innerHTML = getTableHtml(tab);
        bodyEl.scrollTop = 0;
        const isSub = ['cos', 'recip', 'logcos'].includes(tab);
        if (tab === 'const') {
            diffNoteEl.textContent = 'Standard WAEC / NECO / JAMB Reference';
            diffNoteEl.className = 'ff-note-add';
            readoutEl.textContent = 'Constants & Formulae';
        } else if (isSub) {
            diffNoteEl.textContent = 'Mean Differences: SUBTRACT';
            diffNoteEl.className = 'ff-note-sub';
            readoutEl.textContent = 'Click any cell to read value';
        } else {
            diffNoteEl.textContent = 'Mean Differences: ADD';
            diffNoteEl.className = 'ff-note-add';
            readoutEl.textContent = 'Click any cell to read value';
        }
        if (searchEl) {
            searchEl.style.display = tab === 'const' ? 'none' : '';
            searchEl.value = '';
        }
    }

    bodyEl.addEventListener('click', (e) => {
        const td = e.target.closest('td');
        if (!td) return;
        bodyEl.querySelectorAll('.ff-hl-row').forEach(el => el.classList.remove('ff-hl-row'));
        bodyEl.querySelectorAll('.ff-hl-col').forEach(el => el.classList.remove('ff-hl-col'));
        bodyEl.querySelectorAll('.ff-hl-cell').forEach(el => el.classList.remove('ff-hl-cell'));
        td.closest('tr')?.classList.add('ff-hl-row');
        if (td.dataset.col !== undefined) {
            bodyEl.querySelectorAll(`td[data-col="${td.dataset.col}"]`).forEach(el => el.classList.add('ff-hl-col'));
        }
        td.classList.add('ff-hl-cell');
        if (td.dataset.read) readoutEl.textContent = td.dataset.read;
    });

    tabsEl.addEventListener('click', (e) => {
        const btn = e.target.closest('.ff-tab');
        if (!btn) return;
        renderTab(btn.dataset.tab);
    });

    searchEl.addEventListener('input', () => {
        const q = searchEl.value.trim().replace(/[°'.]/g, '');
        bodyEl.querySelectorAll('.ff-hl-row').forEach(el => el.classList.remove('ff-hl-row'));
        if (!q) return;
        const rows = Array.from(bodyEl.querySelectorAll('tbody tr'));
        const match = rows.find(r => (r.dataset.row || '').replace(/[.]/g, '').startsWith(q));
        if (match) {
            match.classList.add('ff-hl-row');
            match.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    });

    function setOpen(open) {
        panel.classList.toggle('open', open);
        if (window.innerWidth < 768) backdrop.classList.toggle('open', open);
        else backdrop.classList.remove('open');
        document.querySelectorAll('[data-open-four-fig], #fourFigFab').forEach(el => {
            el.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        if (open) {
            if (!bodyEl.innerHTML) renderTab(currentTab);
            panel.focus?.();
        }
    }

    if (fab) fab.addEventListener('click', () => setOpen(!panel.classList.contains('open')));
    document.querySelectorAll('[data-open-four-fig]').forEach(btn => {
        btn.addEventListener('click', () => setOpen(!panel.classList.contains('open')));
    });
    closeBtn.addEventListener('click', () => setOpen(false));
    backdrop.addEventListener('click', () => setOpen(false));
    panel.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') setOpen(false);
    });

    // Pointer Events dragging on desktop
    let dragging = false, sx = 0, sy = 0, startLeft = 0, startTop = 0;
    handle.addEventListener('pointerdown', (e) => {
        if (window.innerWidth < 768 || e.target.closest('button')) return;
        dragging = true;
        const rect = panel.getBoundingClientRect();
        panel.style.transform = 'none';
        panel.style.left = rect.left + 'px';
        panel.style.top = rect.top + 'px';
        sx = e.clientX; sy = e.clientY;
        startLeft = rect.left; startTop = rect.top;
        handle.setPointerCapture?.(e.pointerId);
    });
    handle.addEventListener('pointermove', (e) => {
        if (!dragging) return;
        const nx = Math.max(8, Math.min(window.innerWidth - 120, startLeft + (e.clientX - sx)));
        const ny = Math.max(8, Math.min(window.innerHeight - 60, startTop + (e.clientY - sy)));
        panel.style.left = nx + 'px';
        panel.style.top = ny + 'px';
    });
    handle.addEventListener('pointerup', () => { dragging = false; });
    handle.addEventListener('pointercancel', () => { dragging = false; });
    window.addEventListener('resize', () => {
        if (window.innerWidth >= 768) backdrop.classList.remove('open');
    });

    window.FourFigureTable = { open: () => setOpen(true), close: () => setOpen(false), tab: renderTab };
})();
</script>
