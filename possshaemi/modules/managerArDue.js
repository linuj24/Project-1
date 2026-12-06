import {
  arGet,
  esc,
  formatPeso,
  tableHtml,
  overdueBadge,
  periodControlsHtml,
  wirePeriod,
} from "./arApi.js";
import { showToast, debounce } from "./utils.js";
import { openPaymentForAccount } from "./managerArPayments.js";

/* Due Invoices (UI/UX build, 2026-10-27): invoice-level list, not
 * account-level. Filters: week / month / custom due-date range (the
 * shared period controls) plus a status filter. Overdue ignores the range
 * start on the server, so an old overdue invoice is never hidden by a
 * narrow range — see api/ar-reports.php getDueInvoices. */

let root, getRange, status = "all";

export function initArDue() {
  root = document.getElementById("arDueRoot");
  root.innerHTML = `<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
      ${periodControlsHtml()}
      <select class="form-select" id="dueStatus" style="max-width:220px">
        <option value="all" selected>All open (due in range)</option>
        <option value="overdue">Overdue</option>
        <option value="due_today">Due today</option>
        <option value="due_soon">Due in next 7 days</option>
        <option value="due_in_range">Due in range (not overdue)</option>
      </select>
      <input class="form-control" id="dueSearch" placeholder="Search customer or receipt..." style="max-width:260px">
    </div>
    <div class="small text-muted mb-2" id="dueHint">Overdue shows every invoice past due up to the end of the selected period.</div>
    <div class="small text-muted mb-2" id="dueSummary"></div>
    <div class="card p-2" id="dueTable"></div>`;
  getRange = wirePeriod(root, () => refreshArDue());
  root.querySelector("#dueStatus").addEventListener("change", (e) => {
    status = e.target.value;
    refreshArDue();
  });
  root.querySelector("#dueSearch").addEventListener("input", debounce(refreshArDue, 300));
  return refreshArDue();
}

export async function refreshArDue() {
  if (!root) return;
  const [from, to] = getRange();
  const keyword = root.querySelector("#dueSearch").value.trim();
  const data = await arGet("ar-reports.php", "getDueInvoices", {
    date_from: from,
    date_to: to,
    status,
    keyword,
  });
  if (!data || data.success === false) {
    showToast(esc((data && data.message) || "Unable to load due invoices."), "danger");
    return;
  }
  const summary = root.querySelector("#dueSummary");
  if (summary) {
    summary.innerHTML = `<span class="fw-semibold">${data.count} invoice(s)</span> &middot; Total outstanding <strong>${formatPeso(data.total_outstanding)}</strong>`;
  }
  const cols = [
    { key: "receipt_number", label: "Receipt" },
    { key: "customer_name", label: "Customer" },
    { key: "sale_date", label: "Sale Date", type: "date" },
    { key: "due_date", label: "Due Date", type: "date" },
    { key: "days_overdue", label: "Status", type: "html", render: (r) => overdueBadge(r.days_overdue) },
    { key: "amount", label: "Invoice", type: "money" },
    { key: "outstanding", label: "Outstanding", type: "money" },
    {
      key: "act",
      label: "",
      type: "html",
      noExport: true,
      render: (r) =>
        `<div class="text-end text-nowrap"><button class="btn btn-sm btn-outline-success" data-pay="${r.ar_account_id}" title="Record a payment for this customer">Pay</button></div>`,
    },
  ];
  const box = root.querySelector("#dueTable");
  box.innerHTML = tableHtml(cols, data.rows, "No due invoices match these filters.");
  box.querySelectorAll("[data-pay]").forEach((b) =>
    b.addEventListener("click", () => openPaymentForAccount(Number(b.dataset.pay))),
  );
}
