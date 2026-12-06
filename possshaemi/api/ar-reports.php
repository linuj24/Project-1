<?php
require_once "session-guard.php";
requireRole(["Administrator", "Manager"]);
require_once "ar-common.php";
header("Content-Type: application/json");

/* Read-only AR reporting. AR cash flow only: no supplier, expense, inventory or whole-business figures.
 *
 * ACTUAL collections  = tblpayment_allocation rows, net of reversals, by the date they were posted.
 * EXPECTED collections = outstanding credit-invoice balances by their existing due_date (an estimate).
 */
class ArReport {

    private function dayList($from, $to) {
        $days = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) $days[] = date("Y-m-d", $t);
        return $days;
    }

    public function getDashboard($from, $to) {
        include "connection-pdo.php";
        arSyncAllOpenAccounts($conn); // late fee / auto-hold policy catch-up (idempotent)
        $open = arOpenInvoicesSql();

        $tot = $conn->query("SELECT COALESCE(SUM(outstanding), 0) AS total_outstanding,
                                    COALESCE(SUM(CASE WHEN days_overdue > 0 THEN outstanding END), 0) AS total_overdue,
                                    COUNT(DISTINCT CASE WHEN days_overdue > 0 THEN ar_account_id END) AS overdue_accounts,
                                    COUNT(DISTINCT ar_account_id) AS accounts_with_balance
                             FROM ($open) oi WHERE oi.outstanding > 0")->fetch(PDO::FETCH_ASSOC);

        $p = [":from" => $from, ":to" => $to];

        $act = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN amount > 0 THEN amount END), 0) AS gross_collected,
                                      COALESCE(-SUM(CASE WHEN amount < 0 THEN amount END), 0) AS reversed,
                                      COALESCE(SUM(amount), 0) AS net_collected
                               FROM tblpayment_allocation WHERE DATE(created_at) BETWEEN :from AND :to");
        $act->execute($p);
        $actual = $act->fetch(PDO::FETCH_ASSOC);

        $cnt = $conn->prepare("SELECT COUNT(*) FROM tblpayment WHERE ar_account_id IS NOT NULL AND invoice_id IN (SELECT invoice_id FROM tblinvoice WHERE transaction_type = 'Payment') AND DATE(payment_date) BETWEEN :from AND :to");
        $cnt->execute($p);
        $actual["payment_count"] = (int)$cnt->fetchColumn();

        $meth = $conn->prepare("SELECT pt.type_name, COALESCE(SUM(a.amount), 0) AS amount
                                FROM tblpayment_allocation a
                                INNER JOIN tblpayment pay ON pay.payment_id = a.payment_id
                                INNER JOIN tblpayment_type pt ON pt.payment_type_id = pay.payment_type_id
                                WHERE DATE(a.created_at) BETWEEN :from AND :to
                                GROUP BY pt.payment_type_id, pt.type_name ORDER BY amount DESC");
        $meth->execute($p);

        $exp = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN COALESCE(due_date, DATE(transaction_date)) BETWEEN :from AND :to THEN outstanding END), 0) AS due_in_range,
                                      COALESCE(SUM(CASE WHEN COALESCE(due_date, DATE(transaction_date)) < :from2 THEN outstanding END), 0) AS overdue_before_range
                               FROM ($open) oi WHERE oi.outstanding > 0");
        $exp->execute([":from" => $from, ":to" => $to, ":from2" => $from]);
        $expected = $exp->fetch(PDO::FETCH_ASSOC);

        $dailyAct = $conn->prepare("SELECT DATE(created_at) AS d, SUM(amount) AS v FROM tblpayment_allocation WHERE DATE(created_at) BETWEEN :from AND :to GROUP BY DATE(created_at)");
        $dailyAct->execute($p);
        $a = []; foreach ($dailyAct->fetchAll(PDO::FETCH_ASSOC) as $r) $a[$r["d"]] = (float)$r["v"];

        $dailyExp = $conn->prepare("SELECT COALESCE(due_date, DATE(transaction_date)) AS d, SUM(outstanding) AS v FROM ($open) oi
                                    WHERE oi.outstanding > 0 AND COALESCE(due_date, DATE(transaction_date)) BETWEEN :from AND :to GROUP BY d");
        $dailyExp->execute($p);
        $e = []; foreach ($dailyExp->fetchAll(PDO::FETCH_ASSOC) as $r) $e[$r["d"]] = (float)$r["v"];

        $daily = [];
        foreach ($this->dayList($from, $to) as $d) $daily[] = ["date" => $d, "actual" => round($a[$d] ?? 0, 2), "expected" => round($e[$d] ?? 0, 2)];

        // Monthly: 12 months ending with the month of $to.
        $mStart = date("Y-m-01", strtotime($to . " -11 months"));
        $mEnd = date("Y-m-t", strtotime($to));
        $mAct = $conn->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') AS m, SUM(amount) AS v FROM tblpayment_allocation WHERE DATE(created_at) BETWEEN :s AND :e GROUP BY m");
        $mAct->execute([":s" => $mStart, ":e" => $mEnd]);
        $ma = []; foreach ($mAct->fetchAll(PDO::FETCH_ASSOC) as $r) $ma[$r["m"]] = (float)$r["v"];
        $mExp = $conn->prepare("SELECT DATE_FORMAT(COALESCE(due_date, DATE(transaction_date)), '%Y-%m') AS m, SUM(outstanding) AS v FROM ($open) oi
                                WHERE oi.outstanding > 0 AND COALESCE(due_date, DATE(transaction_date)) BETWEEN :s AND :e GROUP BY m");
        $mExp->execute([":s" => $mStart, ":e" => $mEnd]);
        $me = []; foreach ($mExp->fetchAll(PDO::FETCH_ASSOC) as $r) $me[$r["m"]] = (float)$r["v"];
        $monthly = [];
        for ($i = 0; $i < 12; $i++) {
            $m = date("Y-m", strtotime($mStart . " +$i months"));
            $monthly[] = ["month" => $m, "actual" => round($ma[$m] ?? 0, 2), "expected" => round($me[$m] ?? 0, 2)];
        }

        // Collections today: net allocation movements recorded today (reversals
        // reduce today; approved memos never count — they are not collections).
        $today = $conn->query("SELECT COALESCE(SUM(amount), 0) AS net_collected,
                                      (SELECT COUNT(*) FROM tblpayment WHERE ar_account_id IS NOT NULL
                                        AND invoice_id IN (SELECT invoice_id FROM tblinvoice WHERE transaction_type = 'Payment')
                                        AND DATE(payment_date) = CURDATE()) AS payment_count
                               FROM tblpayment_allocation WHERE DATE(created_at) = CURDATE()")->fetch(PDO::FETCH_ASSOC);

        // Accounts with overdue invoices, worst first (dashboard follow-up list).
        $od = $conn->query("SELECT ar.ar_account_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                                   SUM(oi.outstanding) AS overdue_amount, MIN(oi.due_date) AS oldest_due, MAX(oi.days_overdue) AS max_days_overdue
                            FROM ($open) oi
                            INNER JOIN tblar_account ar ON ar.ar_account_id = oi.ar_account_id
                            INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                            WHERE oi.outstanding > 0 AND oi.days_overdue > 0
                            GROUP BY ar.ar_account_id, c.first_name, c.last_name
                            ORDER BY overdue_amount DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

        // Invoices falling due in the next 7 days (including today).
        $up = $conn->query("SELECT oi.invoice_id, oi.receipt_number, oi.due_date, oi.outstanding,
                                   CONCAT(c.first_name, ' ', c.last_name) AS customer_name
                            FROM ($open) oi
                            INNER JOIN tblar_account ar ON ar.ar_account_id = oi.ar_account_id
                            INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                            WHERE oi.outstanding > 0 AND COALESCE(oi.due_date, DATE(oi.transaction_date)) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                            ORDER BY oi.due_date ASC, oi.outstanding DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

        return ["success" => true, "date_from" => $from, "date_to" => $to, "totals" => $tot, "actual" => $actual,
                "collected_today" => $today, "overdue_accounts_list" => $od, "upcoming_due" => $up,
                "actual_by_method" => $meth->fetchAll(PDO::FETCH_ASSOC), "expected" => $expected,
                "daily" => $daily, "monthly" => $monthly, "mismatch_count" => $this->mismatchCount($conn)];
    }

    private function mismatchCount($conn) {
        $sql = "SELECT COUNT(*) FROM tblar_account ar
                LEFT JOIN (SELECT ar_account_id, SUM(outstanding) AS o FROM (" . arOpenInvoicesSql() . ") x WHERE outstanding > 0 GROUP BY ar_account_id) t ON t.ar_account_id = ar.ar_account_id
                WHERE ABS(ar.current_balance - COALESCE(t.o, 0)) > 0.004";
        return (int)$conn->query($sql)->fetchColumn();
    }

    /* Per-customer credit position. Used by credit monitoring, overdue list and customer balances. */
    public function getCreditMonitor($keyword, $mode) {
        include "connection-pdo.php";
        arSyncAllOpenAccounts($conn); // late fee / auto-hold policy catch-up (idempotent)
        $holdCols = arHoldColumnsExist($conn) ? ", ar.credit_hold_source, ar.credit_hold_at, ar.credit_hold_invoice_id" : "";
        $sql = "SELECT ar.ar_account_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name, c.contact_number, ct.term_name, ct.due_days,
                       ar.credit_limit, ar.current_balance, (ar.credit_limit - ar.current_balance) AS available_credit,
                       ar.credit_status, ar.account_status" . $holdCols . ",
                       COUNT(oi.invoice_id) AS open_invoices,
                       COALESCE(SUM(oi.outstanding), 0) AS outstanding,
                       COALESCE(SUM(CASE WHEN oi.days_overdue > 0 THEN oi.outstanding END), 0) AS overdue_amount,
                       MAX(CASE WHEN oi.days_overdue > 0 THEN oi.days_overdue END) AS max_days_overdue,
                       MIN(COALESCE(oi.due_date, DATE(oi.transaction_date))) AS earliest_due_date
                FROM tblar_account ar
                INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                INNER JOIN tblcredit_term ct ON ct.credit_term_id = ar.credit_term_id
                LEFT JOIN (" . arOpenInvoicesSql() . ") oi ON oi.ar_account_id = ar.ar_account_id AND oi.outstanding > 0
                WHERE ar.account_status = 'Active'";
        if ($keyword !== "") $sql .= " AND (c.first_name LIKE :k OR c.last_name LIKE :k)";
        $sql .= " GROUP BY ar.ar_account_id, c.first_name, c.last_name, c.contact_number, ct.term_name, ct.due_days, ar.credit_limit, ar.current_balance, ar.credit_status, ar.account_status" . ($holdCols !== "" ? ", ar.credit_hold_source, ar.credit_hold_at, ar.credit_hold_invoice_id" : "");
        if ($mode === "overdue") $sql .= " HAVING overdue_amount > 0 ORDER BY max_days_overdue DESC, overdue_amount DESC";
        elseif ($mode === "with_balance") $sql .= " HAVING current_balance > 0 ORDER BY current_balance DESC, customer_name ASC";
        elseif ($mode === "overlimit") $sql .= " HAVING available_credit < 0 ORDER BY available_credit ASC";
        elseif ($mode === "hold") $sql .= " HAVING credit_status IN ('Hold', 'Watch') ORDER BY credit_status DESC, customer_name";
        else $sql .= " ORDER BY overdue_amount DESC, current_balance DESC, customer_name ASC";
        $stmt = $conn->prepare($sql);
        if ($keyword !== "") $stmt->bindValue(":k", "%" . $keyword . "%", PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAging() {
        include "connection-pdo.php";
        arSyncAllOpenAccounts($conn); // late fee / auto-hold policy catch-up (idempotent)
        $sql = "SELECT ar.ar_account_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       SUM(CASE WHEN oi.days_overdue <= 0 THEN oi.outstanding ELSE 0 END) AS current_amt,
                       SUM(CASE WHEN oi.days_overdue BETWEEN 1 AND 30 THEN oi.outstanding ELSE 0 END) AS d1_30,
                       SUM(CASE WHEN oi.days_overdue BETWEEN 31 AND 60 THEN oi.outstanding ELSE 0 END) AS d31_60,
                       SUM(CASE WHEN oi.days_overdue BETWEEN 61 AND 90 THEN oi.outstanding ELSE 0 END) AS d61_90,
                       SUM(CASE WHEN oi.days_overdue > 90 THEN oi.outstanding ELSE 0 END) AS d90_plus,
                       SUM(oi.outstanding) AS total
                FROM (" . arOpenInvoicesSql() . ") oi
                INNER JOIN tblar_account ar ON ar.ar_account_id = oi.ar_account_id
                INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                WHERE oi.outstanding > 0
                GROUP BY ar.ar_account_id, c.first_name, c.last_name
                ORDER BY d90_plus DESC, d61_90 DESC, total DESC";
        $rows = $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $t = ["current_amt" => 0, "d1_30" => 0, "d31_60" => 0, "d61_90" => 0, "d90_plus" => 0, "total" => 0];
        foreach ($rows as $r) foreach ($t as $k => $_) $t[$k] += (float)$r[$k];
        foreach ($t as $k => $v) $t[$k] = round($v, 2);
        return ["success" => true, "as_of" => date("Y-m-d"), "rows" => $rows, "totals" => $t];
    }

    public function getSummary() {
        include "connection-pdo.php";
        $acc = $conn->query("SELECT SUM(account_status = 'Active') AS active_accounts, SUM(account_status = 'Pending') AS pending_accounts,
                                    SUM(account_status = 'Active' AND credit_status = 'Hold') AS hold_accounts,
                                    SUM(account_status = 'Active' AND credit_status = 'Watch') AS watch_accounts,
                                    COALESCE(SUM(CASE WHEN account_status = 'Active' THEN credit_limit END), 0) AS total_credit_limit,
                                    COALESCE(SUM(CASE WHEN account_status = 'Active' THEN current_balance END), 0) AS total_balance
                             FROM tblar_account")->fetch(PDO::FETCH_ASSOC);
        $open = $conn->query("SELECT COALESCE(SUM(outstanding), 0) AS total_outstanding,
                                     COALESCE(SUM(CASE WHEN days_overdue > 0 THEN outstanding END), 0) AS total_overdue,
                                     COUNT(*) AS open_invoices,
                                     COUNT(DISTINCT CASE WHEN days_overdue > 0 THEN ar_account_id END) AS overdue_accounts
                              FROM (" . arOpenInvoicesSql() . ") oi WHERE oi.outstanding > 0")->fetch(PDO::FETCH_ASSOC);
        $mtd = $conn->query("SELECT COALESCE(SUM(amount), 0) FROM tblpayment_allocation WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn();
        return ["success" => true, "as_of" => date("Y-m-d"), "accounts" => $acc, "receivables" => $open,
                "collected_this_month" => round((float)$mtd, 2), "mismatch_count" => $this->mismatchCount($conn)];
    }

    public function getCollectionReport($from, $to) {
        include "connection-pdo.php";
        $p = [":from" => $from, ":to" => $to];
        $list = $conn->prepare("SELECT p.payment_id, p.payment_date, CONCAT(c.first_name, ' ', c.last_name) AS customer_name, pt.type_name, p.reference_no,
                                       p.amount_paid, p.payment_status,
                                       COALESCE((SELECT SUM(a.amount) FROM tblpayment_allocation a WHERE a.payment_id = p.payment_id), 0) AS net_amount,
                                       CONCAT(e.first_name, ' ', e.last_name) AS recorded_by
                                FROM tblpayment p
                                INNER JOIN tblinvoice pi ON pi.invoice_id = p.invoice_id AND pi.transaction_type = 'Payment'
                                INNER JOIN tblar_account ar ON ar.ar_account_id = p.ar_account_id
                                INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                                INNER JOIN tblpayment_type pt ON pt.payment_type_id = p.payment_type_id
                                LEFT JOIN tblemployee e ON e.employee_id = p.created_by
                                WHERE DATE(p.payment_date) BETWEEN :from AND :to ORDER BY p.payment_date ASC, p.payment_id ASC");
        $list->execute($p);
        $payments = $list->fetchAll(PDO::FETCH_ASSOC);

        $dash = $this->getDashboard($from, $to);
        return ["success" => true, "date_from" => $from, "date_to" => $to, "payments" => $payments, "actual" => $dash["actual"],
                "by_method" => $dash["actual_by_method"], "daily" => $dash["daily"], "monthly" => $dash["monthly"]];
    }

    public function getStatement($arAccountId) {
        include "connection-pdo.php";
        arSyncAccountPolicy($conn, (int)$arAccountId); // late fee / auto-hold catch-up for this account
        $id = (int)$arAccountId;
        $acc = $conn->prepare("SELECT ar.ar_account_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name, ct.term_name, ar.credit_limit, ar.current_balance, ar.credit_status
                               FROM tblar_account ar INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id INNER JOIN tblcredit_term ct ON ct.credit_term_id = ar.credit_term_id
                               WHERE ar.ar_account_id = :id");
        $acc->bindValue(":id", $id, PDO::PARAM_INT);
        $acc->execute();
        $account = $acc->fetch(PDO::FETCH_ASSOC);
        if (!$account) return ["success" => false, "message" => "AR account not found."];

        $inv = $conn->prepare("SELECT oi.invoice_id, oi.receipt_number, oi.sale_date, oi.due_date, oi.amount, (oi.amount - oi.outstanding) AS paid, oi.outstanding, oi.days_overdue
                               FROM (" . arOpenInvoicesSql() . ") oi WHERE oi.ar_account_id = :id ORDER BY oi.sale_date DESC LIMIT 300");
        $inv->bindValue(":id", $id, PDO::PARAM_INT);
        $inv->execute();

        $pay = $conn->prepare("SELECT p.payment_id, p.payment_date, pt.type_name, p.reference_no, p.amount_paid, p.payment_status,
                                      COALESCE((SELECT SUM(a.amount) FROM tblpayment_allocation a WHERE a.payment_id = p.payment_id), 0) AS net_amount
                               FROM tblpayment p INNER JOIN tblinvoice pi ON pi.invoice_id = p.invoice_id AND pi.transaction_type = 'Payment'
                               INNER JOIN tblpayment_type pt ON pt.payment_type_id = p.payment_type_id
                               WHERE p.ar_account_id = :id ORDER BY p.payment_id DESC LIMIT 300");
        $pay->bindValue(":id", $id, PDO::PARAM_INT);
        $pay->execute();

        $ledger = $this->buildLedger($conn, $id);
        $ledgerFinal = count($ledger) ? (float)end($ledger)["balance_after"] : 0.0;
        $ledgerDiff = round($ledgerFinal - (float)$account["current_balance"], 2);
        return ["success" => true, "account" => $account, "invoices" => $inv->fetchAll(PDO::FETCH_ASSOC), "payments" => $pay->fetchAll(PDO::FETCH_ASSOC),
                "ledger" => $ledger, "ledger_final" => $ledgerFinal, "ledger_diff" => $ledgerDiff];
    }

    /* Running-balance ledger (UI/UX build, 2026-10-27; read-only, derived
     * only from existing records — no balance is written or corrected).
     * Events, in date order:
     *   Credit sale  +invoice amount
     *   Approved debit memo  +amount   (late fees ride this)
     *   Approved credit memo -amount
     *   Payment allocation -amount, grouped per payment (original) and per
     *   reversal (negative allocations, which add the amount back).
     * The running total starts at 0, so if it does not end at the stored
     * current_balance the UI shows a mismatch warning instead of hiding it.
     */
    private function buildLedger($conn, $arAccountId) {
        $id = (int)$arAccountId;
        $events = [];
        $inv = $conn->prepare("SELECT inv.transaction_date AS event_date, 'Credit sale' AS kind, s.receipt_number AS detail, inv.amount AS change_amount
                               FROM tblinvoice inv INNER JOIN tblsale s ON s.sale_id = inv.sale_id
                               WHERE inv.ar_account_id = :id AND inv.transaction_type = 'Credit'");
        $inv->bindValue(":id", $id, PDO::PARAM_INT);
        $inv->execute();
        foreach ($inv->fetchAll(PDO::FETCH_ASSOC) as $r) $events[] = $r;
        $dm = $conn->prepare("SELECT dm.memo_date AS event_date, 'Debit memo' AS kind, CONCAT(COALESCE(dm.category, 'Debit memo'), ' · ', COALESCE(dm.reference_no, '')) AS detail, dm.amount AS change_amount
                              FROM tbldebit_memo dm INNER JOIN tblinvoice inv ON inv.invoice_id = dm.invoice_id
                              WHERE inv.ar_account_id = :id AND dm.status = 'Approved'");
        $dm->bindValue(":id", $id, PDO::PARAM_INT);
        $dm->execute();
        foreach ($dm->fetchAll(PDO::FETCH_ASSOC) as $r) $events[] = $r;
        $cm = $conn->prepare("SELECT cm.memo_date AS event_date, 'Credit memo' AS kind, CONCAT(COALESCE(cm.category, 'Credit memo'), ' · ', COALESCE(cm.reference_no, '')) AS detail, -cm.amount AS change_amount
                              FROM tblcredit_memo cm INNER JOIN tblinvoice inv ON inv.invoice_id = cm.invoice_id
                              WHERE inv.ar_account_id = :id AND cm.status = 'Approved'");
        $cm->bindValue(":id", $id, PDO::PARAM_INT);
        $cm->execute();
        foreach ($cm->fetchAll(PDO::FETCH_ASSOC) as $r) $events[] = $r;
        $al = $conn->prepare("SELECT MIN(a.created_at) AS event_date,
                                     CASE WHEN a.reversal_id IS NULL THEN 'Payment' ELSE 'Payment reversal' END AS kind,
                                     CASE WHEN a.reversal_id IS NULL THEN CONCAT(pt.type_name, ' · ', COALESCE(p.reference_no, '')) ELSE CONCAT('Reversal · ', COALESCE(r.reason, '')) END AS detail,
                                     -SUM(a.amount) AS change_amount
                              FROM tblpayment_allocation a
                              INNER JOIN tblpayment p ON p.payment_id = a.payment_id
                              INNER JOIN tblpayment_type pt ON pt.payment_type_id = p.payment_type_id
                              LEFT JOIN tblpayment_reversal r ON r.reversal_id = a.reversal_id
                              WHERE p.ar_account_id = :id
                              GROUP BY a.payment_id, a.reversal_id, pt.type_name, p.reference_no, r.reason");
        $al->bindValue(":id", $id, PDO::PARAM_INT);
        $al->execute();
        foreach ($al->fetchAll(PDO::FETCH_ASSOC) as $r) $events[] = $r;
        usort($events, function ($a, $b) {
            $c = strcmp((string)$a["event_date"], (string)$b["event_date"]);
            return $c !== 0 ? $c : strcmp((string)$a["kind"], (string)$b["kind"]);
        });
        $running = 0.0;
        $out = [];
        foreach (array_slice($events, 0, 1000) as $e) {
            $running = round($running + (float)$e["change_amount"], 2);
            $out[] = ["event_date" => $e["event_date"], "kind" => $e["kind"], "detail" => trim((string)$e["detail"], " ·"), "change_amount" => round((float)$e["change_amount"], 2), "balance_after" => $running];
        }
        return $out;
    }

    /* Due Invoices (UI/UX build, 2026-10-27): invoice-level list from the
     * same arOpenInvoicesSql() definition used everywhere else. The date
     * range is the due-date window, except Overdue, which shows every
     * invoice past due up to the range end (its start is ignored, so an old
     * overdue invoice is never hidden by a narrow range).
     */
    public function getDueInvoices($from, $to, $status, $keyword) {
        include "connection-pdo.php";
        arSyncAllOpenAccounts($conn);
        $sql = "SELECT oi.invoice_id, oi.ar_account_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name,
                       s.receipt_number, oi.sale_date, oi.due_date, oi.amount, oi.outstanding, oi.days_overdue
                FROM (" . arOpenInvoicesSql() . ") oi
                INNER JOIN tblar_account ar ON ar.ar_account_id = oi.ar_account_id
                INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                INNER JOIN tblsale s ON s.sale_id = oi.sale_id
                WHERE oi.outstanding > 0";
        $params = [];
        if ($status === "overdue") {
            $sql .= " AND oi.days_overdue > 0 AND COALESCE(oi.due_date, DATE(oi.transaction_date)) <= :to";
            $params[":to"] = $to;
        } elseif ($status === "due_today") {
            $sql .= " AND COALESCE(oi.due_date, DATE(oi.transaction_date)) = CURDATE()";
        } elseif ($status === "due_soon") {
            $sql .= " AND COALESCE(oi.due_date, DATE(oi.transaction_date)) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
        } elseif ($status === "due_in_range") {
            $sql .= " AND oi.days_overdue <= 0 AND COALESCE(oi.due_date, DATE(oi.transaction_date)) BETWEEN :from AND :to";
            $params[":from"] = $from; $params[":to"] = $to;
        } else {
            $sql .= " AND COALESCE(oi.due_date, DATE(oi.transaction_date)) BETWEEN :from AND :to";
            $params[":from"] = $from; $params[":to"] = $to;
        }
        if ($keyword !== "") {
            $sql .= " AND (c.first_name LIKE :k OR c.last_name LIKE :k OR s.receipt_number LIKE :k)";
            $params[":k"] = "%" . $keyword . "%"; 
        }
        $sql .= " ORDER BY COALESCE(oi.due_date, DATE(oi.transaction_date)) ASC, oi.sale_date ASC LIMIT 500";
        $stmt = $conn->prepare($sql);
        foreach ($params as $k => $v) $stmt->bindValue($k, $v);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $total = 0.0;
        foreach ($rows as $r) $total += (float)$r["outstanding"];
        return ["success" => true, "rows" => $rows, "total_outstanding" => round($total, 2), "count" => count($rows)];
    }

    /* Read-only: accounts whose stored balance differs from their open credit invoices. Nothing is auto-corrected. */
    public function getReconciliation() {
        include "connection-pdo.php";
        $sql = "SELECT ar.ar_account_id, CONCAT(c.first_name, ' ', c.last_name) AS customer_name, ar.account_status, ar.current_balance,
                       COALESCE(t.o, 0) AS invoice_outstanding, (ar.current_balance - COALESCE(t.o, 0)) AS difference
                FROM tblar_account ar INNER JOIN tblcustomer c ON c.customer_id = ar.customer_id
                LEFT JOIN (SELECT ar_account_id, SUM(outstanding) AS o FROM (" . arOpenInvoicesSql() . ") x WHERE outstanding > 0 GROUP BY ar_account_id) t ON t.ar_account_id = ar.ar_account_id
                WHERE ABS(ar.current_balance - COALESCE(t.o, 0)) > 0.004 ORDER BY ABS(ar.current_balance - COALESCE(t.o, 0)) DESC";
        return ["success" => true, "rows" => $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC)];
    }
}

$operation = $_GET["operation"] ?? "";
$obj = new ArReport();

try {
    switch ($operation) {
        case "getDashboard":
        case "getCollectionReport":
            [$from, $to] = arDateRange($_GET["date_from"] ?? "", $_GET["date_to"] ?? "");
            echo json_encode($operation === "getDashboard" ? $obj->getDashboard($from, $to) : $obj->getCollectionReport($from, $to));
            break;
        case "getCreditMonitor":
            $mode = in_array($_GET["mode"] ?? "", ["overdue", "overlimit", "hold"], true) ? $_GET["mode"] : "all";
            echo json_encode($obj->getCreditMonitor(trim($_GET["keyword"] ?? ""), $mode));
            break;
        case "getAging": echo json_encode($obj->getAging()); break;
        case "getSummary": echo json_encode($obj->getSummary()); break;
        case "getStatement": echo json_encode($obj->getStatement($_GET["ar_account_id"] ?? 0)); break;
        case "getDueInvoices":
            [$from, $to] = arDateRange($_GET["date_from"] ?? "", $_GET["date_to"] ?? "");
            $status = in_array($_GET["status"] ?? "", ["overdue", "due_today", "due_soon", "due_in_range", "all"], true) ? $_GET["status"] : "all";
            echo json_encode($obj->getDueInvoices($from, $to, $status, trim($_GET["keyword"] ?? "")));
            break;
        case "getReconciliation": echo json_encode($obj->getReconciliation()); break;
        default: echo json_encode(["success" => false, "message" => "Invalid operation."]);
    }
} catch (ArException $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Unable to load the report."]);
}
