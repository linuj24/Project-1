import { arGet, esc, formatPeso, tableHtml, periodControlsHtml, wirePeriod, badge } from "./arApi.js";
import { showToast } from "./utils.js";
import { creditColumns, bindRowActions } from "./managerArCredit.js";

let root, current = "summary", getRange, report = null;

const TABS = { summary: "AR Summary", aging: "AR Aging", collections: "Collections", balances: "Customer Balances & History", reconciliation: "Reconciliation" };

export function refreshArReports() { if (root) return load(); }

/* Deep link used by the Dashboard's reconciliation alert. If the Reports
 * section has not been opened yet, `current` stays set and initArReports
 * lands on the Reconciliation tab. */
export function openReconciliation() {
    current = "reconciliation";
    if (!root) return;
    root.querySelectorAll("[data-tab]").forEach((x) => x.classList.toggle("active", x.dataset.tab === "reconciliation"));
    return setup();
}

export function initArReports() {
    root = document.getElementById("arReportsRoot");
    root.innerHTML = `<ul class="nav nav-pills mb-3 no-print" id="repTabs">${Object.entries(TABS).map(([k, v]) => `<li class="nav-item"><a href="#" class="nav-link ${k === current ? "active" : ""}" data-tab="${k}">${v}</a></li>`).join("")}</ul>
        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2"><div id="repFilters" class="d-flex flex-wrap gap-2"></div></div>
        <div class="card p-3" id="repBody"></div>`;
    root.querySelectorAll("[data-tab]").forEach((a) => a.addEventListener("click", (e) => {
        e.preventDefault(); current = a.dataset.tab;
        root.querySelectorAll("[data-tab]").forEach((x) => x.classList.toggle("active", x === a));
        setup();
    }));
    return setup();
}

let balanceKeyword = "";

function setup() {
    const filters = root.querySelector("#repFilters");
    if (current === "collections") {
        filters.innerHTML = periodControlsHtml();
        getRange = wirePeriod(filters, load);
    } else if (current === "balances") {
        filters.innerHTML = `<input class="form-control" id="repSearch" placeholder="Search customer..." style="max-width:280px" value="${esc(balanceKeyword)}">`;
        getRange = null;
        let t;
        filters.querySelector("#repSearch").addEventListener("input", (e) => {
            clearTimeout(t);
            t = setTimeout(() => { balanceKeyword = e.target.value.trim(); load(); }, 300);
        });
    } else { filters.innerHTML = ""; getRange = null; }
    return load();
}

async function load() {
    const body = root.querySelector("#repBody");
    body.innerHTML = `<div class="text-muted">Loading...</div>`;
    try {
        report = await LOADERS[current]();
    } catch (e) { return; }
    if (!report) return;
    const head = `<h5 class="mb-1">${esc(report.title)}</h5>${report.subtitle ? `<div class="small text-muted mb-3">${esc(report.subtitle)}</div>` : `<div class="mb-3"></div>`}`;
    body.innerHTML = report.bodyHtml
        ? head + report.bodyHtml
        : head + (report.headerHtml || "") + tableHtml(report.columns, report.rows, report.empty);
    if (report.after) report.after(body);
}

const money = { type: "money" };

const kpiTile = (label, value, note, cls = "") =>
    `<div class="col-md-6 col-xl-3"><div class="card p-3 h-100">
       <div class="text-muted small text-uppercase fw-semibold" style="letter-spacing:.04em">${label}</div>
       <div class="fs-4 fw-bold ${cls}">${value}</div>
       ${note ? `<div class="small text-muted">${note}</div>` : ""}</div></div>`;

const LOADERS = {
    async summary() {
        const d = await arGet("ar-reports.php", "getSummary");
        if (!d.success) { showToast(esc(d.message), "danger"); return null; }
        const a = d.accounts, r = d.receivables;
        const def = (label, value) => `<div class="d-flex justify-content-between py-2 border-bottom"><span>${label}</span><strong>${value}</strong></div>`;
        const bodyHtml = `
        <div class="row g-3 mb-3">
            ${kpiTile("Total Outstanding", formatPeso(r.total_outstanding), `${r.open_invoices} open invoice(s)`, "text-primary")}
            ${kpiTile("Total Overdue", formatPeso(r.total_overdue), `${r.overdue_accounts} account(s)`, "text-danger")}
            ${kpiTile("Collected This Month", formatPeso(d.collected_this_month), "Net of reversals", "text-success")}
            ${kpiTile("Balance Mismatches", String(d.mismatch_count), "")}
        </div>
        <h6 class="mb-1">Accounts Overview</h6>
        <div class="row g-3"><div class="col-lg-6">
            ${def("Active AR accounts", a.active_accounts)}${def("Pending approval", a.pending_accounts)}${def("Accounts on Watch", a.watch_accounts)}${def("Accounts on Hold", a.hold_accounts)}
        </div><div class="col-lg-6">
            ${def("Total credit limits (active)", formatPeso(a.total_credit_limit))}${def("Total outstanding receivables", formatPeso(r.total_outstanding))}${def("Open credit invoices", r.open_invoices)}${def("Accounts with overdue balance", r.overdue_accounts)}
        </div></div>`;
        return { title: "AR Summary", subtitle: `As of ${d.as_of}`, bodyHtml };
    },
    async aging() {
        const d = await arGet("ar-reports.php", "getAging");
        if (!d.success) { showToast(esc(d.message), "danger"); return null; }
        const t = d.totals;
        const rows = [...d.rows, { customer_name: "TOTAL", ...t, _rowClass: "fw-bold table-light" }];
        const total = Number(t.total) || 0;
        const pct = (v) => (total > 0 ? Math.max(0, (Number(v) / total) * 100).toFixed(1) : 0);
        const seg = [["current_amt", "#198754", "Current"], ["d1_30", "#7fb069", "1–30"], ["d31_60", "#e0a458", "31–60"], ["d61_90", "#d97b4f", "61–90"], ["d90_plus", "#dc3545", "90+"]];
        const bar = total > 0
            ? `<div class="d-flex mb-1" style="height:10px;border-radius:6px;overflow:hidden">${seg.map(([k, c]) => `<div style="width:${pct(t[k])}%;background:${c}"></div>`).join("")}</div>
               <div class="small text-muted mb-3">${seg.map(([, c, n]) => `<span class="me-3"><span style="color:${c}">●</span> ${n}</span>`).join("")}</div>`
            : "";
        return { title: "AR Aging", subtitle: `As of ${d.as_of}`,
            headerHtml: bar,
            columns: [{ key: "customer_name", label: "Customer" }, { key: "current_amt", label: "Current", ...money }, { key: "d1_30", label: "1-30", ...money }, { key: "d31_60", label: "31-60", ...money }, { key: "d61_90", label: "61-90", ...money }, { key: "d90_plus", label: "Over 90", ...money }, { key: "total", label: "Total", ...money }],
            rows, empty: "No outstanding receivables." };
    },
    async collections() {
        const [from, to] = getRange();
        const d = await arGet("ar-reports.php", "getCollectionReport", { date_from: from, date_to: to });
        if (!d.success) { showToast(esc(d.message), "danger"); return null; }
        const a = d.actual;
        const methods = d.by_method.map((m) => `${esc(m.type_name)} ${formatPeso(m.amount)}`).join(" &middot; ") || "none";
        return { title: "Collection Report", subtitle: `${from} to ${to}`,
            headerHtml: `<div class="alert alert-success py-2">Net collected <strong>${formatPeso(a.net_collected)}</strong> &middot; Received ${formatPeso(a.gross_collected)} &middot; Reversed/adjusted ${formatPeso(a.reversed)} &middot; ${a.payment_count} payment(s)<br><span class="small">By method: ${methods}</span></div>`,
            columns: [{ key: "payment_date", label: "Date", type: "datetime" }, { key: "customer_name", label: "Customer" }, { key: "type_name", label: "Method" }, { key: "reference_no", label: "Reference" }, { key: "amount_paid", label: "Original", ...money }, { key: "net_amount", label: "Net", ...money }, { key: "payment_status", label: "Status", render: (r) => badge(r.payment_status) }, { key: "recorded_by", label: "Recorded by" }],
            rows: d.payments, empty: "No payments in this period." };
    },
    async balances() {
        const rows = await arGet("ar-reports.php", "getCreditMonitor", { keyword: balanceKeyword, mode: "all" });
        if (rows && rows.success === false) { showToast(esc(rows.message), "danger"); return null; }
        return { title: "Customer Balances & Payment History", subtitle: "",
            columns: creditColumns(true), rows, after: (body) => bindRowActions(body, rows) };
    },
    async reconciliation() {
        const d = await arGet("ar-reports.php", "getReconciliation");
        if (!d.success) { showToast(esc(d.message), "danger"); return null; }
        if (!d.rows.length) {
            return { title: "Balance Reconciliation", subtitle: "",
                bodyHtml: `<div class="alert alert-success d-flex align-items-center gap-2 mb-0"><i class="bi bi-check-circle-fill fs-5"></i><strong>All AR balances agree with their open credit invoices.</strong></div>` };
        }
        return { title: "Balance Reconciliation", subtitle: "",
            headerHtml: `<div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle"></i> <strong>${d.rows.length} account(s)</strong> with a balance mismatch. Nothing was changed automatically.</div>`,
            columns: [{ key: "customer_name", label: "Customer" }, { key: "account_status", label: "Account" }, { key: "current_balance", label: "Stored Balance", ...money }, { key: "invoice_outstanding", label: "Open Invoices", ...money }, { key: "difference", label: "Difference", ...money }],
            rows: d.rows, empty: "" };
    },
};
