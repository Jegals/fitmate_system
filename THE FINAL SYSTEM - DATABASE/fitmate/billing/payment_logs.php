<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_check.php';

$page_title = "Payment Logs";

// Fetch all payment transactions joined with member, subscription, plan, and staff info
$sql = "
    SELECT 
        p.PaymentID,
        p.MemberID,
        p.SubscriptionID,
        p.Amount,
        p.PaymentMethod,
        p.PaymentDate,
        p.PaymentTime,
        p.ReferenceNumber,
        CONCAT(m.FirstName, ' ', m.LastName) AS MemberName,
        m.PhoneNumber AS MemberPhone,
        mp.PlanName,
        mp.DurationDays,
        s.StartDate,
        s.EndDate,
        CONCAT(gs.FirstName, ' ', gs.LastName) AS StaffName
    FROM payment p
    JOIN gym_member m ON p.MemberID = m.MemberID
    LEFT JOIN subscription s ON p.SubscriptionID = s.SubscriptionID
    LEFT JOIN membership_plan mp ON s.PlanID = mp.PlanID
    LEFT JOIN gym_staff gs ON p.StaffID = gs.StaffID
    ORDER BY p.PaymentDate DESC, p.PaymentTime DESC, p.PaymentID DESC
";
$payments = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../includes/header.php';
?>

<style>
    .main-wrapper, .main-content {
        height: 100vh !important;
        overflow: hidden !important;
        display: flex !important;
        flex-direction: column !important;
    }
    .content-area, .container {
        flex: 1 !important;
        height: calc(100vh - 60px) !important;
        max-height: calc(100vh - 60px) !important;
        display: flex !important;
        flex-direction: column !important;
        overflow: hidden !important;
        padding: 16px 22px !important;
        gap: 14px !important;
    }
    .pay-card {
        flex: 1 !important;
        display: flex !important;
        flex-direction: column !important;
        min-height: 0 !important;
        margin-bottom: 0 !important;
        overflow: hidden !important;
    }

    /* Consistent Black & Blue Search Bar */
    .search-bar {
        display: flex;
        gap: 10px;
        margin-bottom: 14px;
        align-items: center;
        flex-shrink: 0;
    }
    .search-bar input {
        flex: 1;
        background: #060913 !important;
        border: 1px solid #1e293b !important;
        color: #f1f5f9 !important;
        padding: 10px 14px !important;
        border-radius: 6px !important;
        font-size: 13.5px !important;
        outline: none !important;
        transition: border-color 0.2s ease;
    }
    .search-bar input::placeholder {
        color: #64748b !important;
    }
    .search-bar input:focus {
        border-color: #2563eb !important;
    }
    .search-bar button {
        padding: 10px 18px !important;
        border-radius: 6px !important;
        font-weight: 600 !important;
        flex-shrink: 0;
    }

    /* FIXED TABLE HEADER + SCROLLABLE TBODY */
    .fixed-table-wrap {
        border: 1px solid #1e293b;
        border-radius: 8px;
        background: #0c1324;
        overflow: hidden;
        display: flex;
        flex-direction: column;
        flex: 1;
        min-height: 0;
    }
    .fixed-table {
        width: 100%;
        border-collapse: collapse;
        display: flex;
        flex-direction: column;
        flex: 1;
        min-height: 0;
    }
    .fixed-table thead {
        flex-shrink: 0;
        background: #111c35;
        border-bottom: 2px solid #2563eb;
    }
    .fixed-table thead tr,
    .fixed-table tbody tr {
        display: table;
        width: 100%;
        table-layout: fixed;
    }
    .fixed-table tbody {
        display: block;
        overflow-y: auto;
        width: 100%;
        flex: 1;
        min-height: 0;
    }
    .fixed-table th {
        padding: 11px 12px;
        text-align: left;
        font-size: 12.5px;
        font-weight: 700;
        color: #60a5fa;
        background: #111c35;
    }
    .fixed-table td {
        padding: 10px 12px;
        font-size: 13px;
        color: #f1f5f9;
        border-bottom: 1px solid #1e293b;
        vertical-align: middle;
    }
    .fixed-table tbody tr:hover td {
        background: #131d36;
    }

    /* Receipt Modal Styling */
    .receipt-modal-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(2, 6, 23, 0.82);
        z-index: 9999;
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .receipt-modal-backdrop.open {
        display: flex;
    }
    .receipt-box {
        background: #0c1324;
        border: 1px solid #2563eb;
        border-radius: 10px;
        width: 100%;
        max-width: 440px;
        padding: 22px;
        color: #f1f5f9;
        box-shadow: 0 20px 45px rgba(0, 0, 0, 0.65);
    }
    .receipt-header {
        text-align: center;
        border-bottom: 1px dashed #334155;
        padding-bottom: 14px;
        margin-bottom: 14px;
    }
    .receipt-row {
        display: flex;
        justify-content: space-between;
        padding: 6px 0;
        font-size: 13.5px;
        border-bottom: 1px solid rgba(30, 41, 59, 0.6);
    }
    .receipt-row span:first-child {
        color: #94a3b8;
    }
    .receipt-row span:last-child {
        font-weight: 600;
        color: #ffffff;
        text-align: right;
    }
    .receipt-total {
        display: flex;
        justify-content: space-between;
        margin-top: 14px;
        padding-top: 12px;
        border-top: 2px solid #2563eb;
        font-size: 16px;
        font-weight: 700;
        color: #60a5fa;
    }
</style>

<div class="card pay-card">
    <h3 style="margin-bottom: 12px; flex-shrink: 0;">Payment Transaction History</h3>

    <div class="search-bar">
        <input
            type="text"
            id="livePaymentSearch"
            onkeyup="filterPaymentTable()"
            oninput="filterPaymentTable()"
            placeholder="Search by Reference Number, Member ID, Member Name, Method, or Date..."
        >
        <button type="button" class="btn btn-primary" onclick="filterPaymentTable()">Search</button>
    </div>

    <div class="fixed-table-wrap">
        <table class="fixed-table">
            <thead>
                <tr>
                    <th style="width: 24%;">Ref #</th>
                    <th style="width: 22%;">Member</th>
                    <th style="width: 12%;">Amount</th>
                    <th style="width: 13%;">Method</th>
                    <th style="width: 11%;">Date</th>
                    <th style="width: 9%;">Time</th>
                    <th style="width: 9%;">Receipt</th>
                </tr>
            </thead>
            <tbody id="paymentTableBody">
                <?php if (empty($payments)): ?>
                    <tr>
                        <td colspan="7" style="text-align:center; color:#94a3b8; padding:18px;">
                            No payment transactions found.
                        </td>
                    </tr>
                <?php else: foreach ($payments as $p):
                    $refDisplay = !empty($p['ReferenceNumber']) ? $p['ReferenceNumber'] : ('PAY-' . $p['PaymentID']);
                    $timeDisplay = !empty($p['PaymentTime']) ? $p['PaymentTime'] : '-';
                ?>
                    <tr class="payment-row" data-member-id="<?= htmlspecialchars(strtolower($p['MemberID'])) ?>">
                        <td style="width: 24%;"><strong><?= htmlspecialchars($refDisplay) ?></strong></td>
                        <td style="width: 22%;"><?= htmlspecialchars($p['MemberName']) ?></td>
                        <td style="width: 12%;">₱<?= number_format((float)$p['Amount'], 2) ?></td>
                        <td style="width: 13%;"><?= htmlspecialchars($p['PaymentMethod']) ?></td>
                        <td style="width: 11%;"><?= htmlspecialchars($p['PaymentDate']) ?></td>
                        <td style="width: 9%;"><?= htmlspecialchars($timeDisplay) ?></td>
                        <td style="width: 9%;">
                            <button
                                type="button"
                                class="btn btn-primary btn-sm"
                                onclick='openReceiptModal(<?= json_encode([
                                    "ref"        => $refDisplay,
                                    "paymentId"  => $p["PaymentID"],
                                    "memberId"   => $p["MemberID"],
                                    "memberName" => $p["MemberName"],
                                    "planName"   => $p["PlanName"] ?? "Membership Plan",
                                    "startDate"  => $p["StartDate"] ?? "-",
                                    "endDate"    => $p["EndDate"] ?? "-",
                                    "amount"     => number_format((float)$p["Amount"], 2),
                                    "method"     => $p["PaymentMethod"],
                                    "date"       => $p["PaymentDate"],
                                    "time"       => $timeDisplay,
                                    "staff"      => $p["StaffName"] ?? "Staff"
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                            >
                                View Receipt
                            </button>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                <tr id="noPaymentMatchRow" style="display: none;">
                    <td colspan="7" style="text-align:center; color:#94a3b8; padding:18px;">
                        No matching payment records found.
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<!-- OFFICIAL RECEIPT POP-UP MODAL -->
<div id="receiptModal" class="receipt-modal-backdrop" onclick="if(event.target === this) closeReceiptModal();">
    <div class="receipt-box">
        <div class="receipt-header">
            <h3 style="margin:0; color:#60a5fa; letter-spacing:1px;">FITMATE GYM</h3>
            <p style="margin:4px 0 0 0; font-size:12px; color:#94a3b8;">Official Payment Receipt</p>
        </div>

        <div class="receipt-row"><span>Reference No.:</span><span id="rec_ref">-</span></div>
        <div class="receipt-row"><span>Payment ID:</span><span id="rec_payid">-</span></div>
        <div class="receipt-row"><span>Member ID:</span><span id="rec_memid">-</span></div>
        <div class="receipt-row"><span>Member Name:</span><span id="rec_memname">-</span></div>
        <div class="receipt-row"><span>Membership Plan:</span><span id="rec_plan">-</span></div>
        <div class="receipt-row"><span>Validity Period:</span><span id="rec_validity">-</span></div>
        <div class="receipt-row"><span>Payment Method:</span><span id="rec_method">-</span></div>
        <div class="receipt-row"><span>Date & Time:</span><span id="rec_datetime">-</span></div>
        <div class="receipt-row"><span>Processed By:</span><span id="rec_staff">-</span></div>

        <div class="receipt-total">
            <span>TOTAL PAID</span>
            <span id="rec_amount">₱0.00</span>
        </div>

        <div style="display:flex; gap:10px; margin-top:18px;">
            <button type="button" class="btn btn-warning" style="flex:1;" onclick="closeReceiptModal()">Close</button>
            <button type="button" class="btn btn-primary" style="flex:1;" onclick="window.print()">Print Receipt</button>
        </div>
    </div>
</div>

<script>
function filterPaymentTable() {
    const query = document.getElementById('livePaymentSearch').value.toLowerCase().trim();
    const rows = document.querySelectorAll('#paymentTableBody .payment-row');
    const noMatchRow = document.getElementById('noPaymentMatchRow');
    let visibleCount = 0;

    rows.forEach(row => {
        const memberId   = (row.getAttribute('data-member-id') || '').toLowerCase();
        const refNo      = row.cells[0].textContent.toLowerCase();
        const memberName = row.cells[1].textContent.toLowerCase();
        const amount     = row.cells[2].textContent.toLowerCase();
        const method     = row.cells[3].textContent.toLowerCase();
        const date       = row.cells[4].textContent.toLowerCase();

        if (
            memberId.includes(query) ||
            refNo.includes(query) ||
            memberName.includes(query) ||
            amount.includes(query) ||
            method.includes(query) ||
            date.includes(query)
        ) {
            row.style.display = 'table';
            visibleCount++;
        } else {
            row.style.display = 'none';
        }
    });

    if (noMatchRow) {
        noMatchRow.style.display = (rows.length > 0 && visibleCount === 0) ? 'table' : 'none';
    }
}

function openReceiptModal(data) {
    document.getElementById('rec_ref').textContent      = data.ref;
    document.getElementById('rec_payid').textContent    = '#' + data.paymentId;
    document.getElementById('rec_memid').textContent    = data.memberId;
    document.getElementById('rec_memname').textContent  = data.memberName;
    document.getElementById('rec_plan').textContent     = data.planName;
    document.getElementById('rec_validity').textContent = data.startDate + ' to ' + data.endDate;
    document.getElementById('rec_method').textContent   = data.method;
    document.getElementById('rec_datetime').textContent = data.date + ' ' + data.time;
    document.getElementById('rec_staff').textContent    = data.staff;
    document.getElementById('rec_amount').textContent   = '₱' + data.amount;

    document.getElementById('receiptModal').classList.add('open');
}

function closeReceiptModal() {
    document.getElementById('receiptModal').classList.remove('open');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>