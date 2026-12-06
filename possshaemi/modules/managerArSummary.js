import { arGet, esc, formatPeso, tableHtml } from "./arApi.js";
import { creditColumns, bindRowActions } from "./managerArCredit.js";
import { showToast, debounce } from "./utils.js";

/* AR Summary (2026-10-28, revised -14 proposal): the one page an instructor
 * can point at for "Summary / customer". It surfaces data that already
 * existed elsewhere — totals from getSummary, the per-customer table from
 * getCreditMonitor (the same columns and row actions as Credit & Overdue
 * and Reports > Customer Balances) — instead of adding a second source of
 * truth. Payments stays one-customer-at-a-time; Due Invoices stays the
 * period-filtered due list, linked from here rather than duplicated. */

let root, mode = "all";

function gotoSection(name) {
  const link = document.querySelector(`.sidebar-nav [data-section="${name}"]`);
  if (link) link.click();
}

export function initArSummary() {
  root = document.getElementById("arSummaryRoot");
  root.innerHTML = `<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
        <div class="d-flex flex-wrap gap-2"><input class="form-control" id="summarySearch" placeholder="Search customer..." style="max-width:260px">
            <select class="form-select" id="summaryMode" style="max-width:260px">
                <option value="all" selected>All active accounts</option>
                <option value="with_balance">With balance (utang)</option>
                <option value="overdue">Overdue accounts</option>
                <option value="overlimit">Over credit limit</option>
                <option value="hold">On Watch / Hold</option></select></div>
        <button class="btn btn-outline-primary" id="summaryDueBtn"><i class="bi bi-calendar-event"></i> View Due Invoices</button>
    </div>
    <div class="row g-3 mb-3" id="summaryKpis"></div>
    <div class="small text-muted mb-2" id="summaryTotals"></div>
    <div class="card p-2" id="summaryTable"></div>`;
  root.querySelector("#summarySearch").addEventListener("input", debounce(refreshArSummary, 300));
  root.querySelector("#summaryMode").addEventListener("change", (e) => {
    mode = e.target.value;
    refreshArSummary();
  });
  root.querySelector("#summaryDueBtn").addEventListener("click", () => gotoSection("arDue"));
  return refreshArSummary();
}

export async function refreshArSummary() {
  if (!root) return;
  const [summary, rows] = await Promise.all([
    arGet("ar-reports.php", "getSummary", {}),
    arGet("ar-reports.php", "getCreditMonitor", {
      keyword: root.querySelector("#summarySearch").value.trim(),
      mode,
    }),
  ]);
  if (rows && rows.success === false) {
    showToast(esc(rows.message), "danger");
    return;
  }
  const list = Array.isArray(rows) ? rows : [];
  if (summary && summary.success !== false) {
    const r = summary.receivables || {};
    const tile = (label, value, note, cls = "") =>
      `<div class="col-md-6 col-xl-3"><div class="card p-3 h-100">
        <div class="text-muted small text-uppercase fw-semibold" style="letter-spacing:.04em">${label}</div>
        <div class="fs-4 fw-bold ${cls}">${value}</div>
        ${note ? `<div class="small text-muted">${note}</div>` : ""}</div></div>`;
    root.querySelector("#summaryKpis").innerHTML =
      tile("Total Outstanding", formatPeso(r.total_outstanding), `${r.open_invoices || 0} open invoice(s)`, "text-primary") +
      tile("Total Overdue", formatPeso(r.total_overdue), `${r.overdue_accounts || 0} account(s)`, "text-danger") +
      tile("Open Invoices", String(r.open_invoices || 0), "All active accounts") +
      tile("Accounts with Overdue", String(r.overdue_accounts || 0), "Past their due date", "text-danger");
  }
  const totalUnpaid = list.reduce((s, r) => s + (parseFloat(r.outstanding) || parseFloat(r.current_balance) || 0), 0);
  const totalOverdue = list.reduce((s, r) => s + (parseFloat(r.overdue_amount) || 0), 0);
  const totals = root.querySelector("#summaryTotals");
  if (totals) {
    totals.innerHTML = `<span class="fw-semibold">${list.length} customer(s)</span> &middot; Total unpaid <strong>${formatPeso(totalUnpaid)}</strong> &middot; Overdue <strong class="text-danger">${formatPeso(totalOverdue)}</strong>`;
  }
  const box = root.querySelector("#summaryTable");
  const display = list.slice();
  if (display.length) {
    display.push({
      customer_name: "TOTAL",
      term_name: "—",
      credit_limit: list.reduce((s, r) => s + (parseFloat(r.credit_limit) || 0), 0),
      current_balance: list.reduce((s, r) => s + (parseFloat(r.current_balance) || 0), 0),
      open_invoices: list.reduce((s, r) => s + (parseInt(r.open_invoices, 10) || 0), 0),
      available_credit: list.reduce((s, r) => s + (parseFloat(r.available_credit) || 0), 0),
      overdue_amount: totalOverdue,
      outstanding: totalUnpaid,
      max_days_overdue: Math.max(0, ...list.map((r) => parseInt(r.max_days_overdue, 10) || 0)),
      earliest_due_date: "",
      credit_status: "—",
      _rowClass: "fw-bold table-light",
    });
  }
  box.innerHTML = tableHtml(creditColumns(), display, "No accounts found.");
  bindRowActions(box, list);
}
