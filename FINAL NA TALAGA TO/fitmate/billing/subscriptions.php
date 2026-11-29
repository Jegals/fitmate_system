<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_check.php';

if (session_status() === PHP_SESSION_NONE) session_start();
date_default_timezone_set('Asia/Manila');

$page_title = "Member Subscriptions";
$feedback = '';
$feedbackType = 'ok';
$canManage = hasFullAccess(); // Admin = true, Manager = true

if (!empty($_SESSION['sub_flash'])) {
    [$feedbackType, $feedback] = $_SESSION['sub_flash'];
    unset($_SESSION['sub_flash']);
}

// Automatically mark overdue Active subscriptions as Expired
$pdo->query("
    UPDATE subscription
    SET Status = 'Expired'
    WHERE Status = 'Active' AND EndDate < CURDATE()
");

// Handle Renewal Submission (Admin & Manager — calls sp_ProcessMemberPayment)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'renew_subscription') {
    requireFullAccessAction();

    $memberId      = trim($_POST['MemberID'] ?? '');
    $planId        = trim($_POST['PlanID'] ?? '');
    $startDate     = trim($_POST['StartDate'] ?? date('Y-m-d'));
    $paymentMethod = trim($_POST['PaymentMethod'] ?? 'Cash');
    $customRef     = trim($_POST['ReferenceNumber'] ?? '');

    if ($startDate === '') {
        $startDate = date('Y-m-d');
    }

    // Verify logged-in StaffID exists in gym_staff (e.g., AD-001, MGR-001)
    $sessionStaffId = trim((string)($_SESSION['staff_id'] ?? ''));
    $stmtStaff = $pdo->prepare("SELECT StaffID FROM gym_staff WHERE StaffID = ? LIMIT 1");
    $stmtStaff->execute([$sessionStaffId]);
    $staffId = $stmtStaff->fetchColumn();

    if (!$staffId) {
        $staffId = $pdo->query("
            SELECT StaffID FROM gym_staff
            WHERE StaffType IN ('Admin', 'Manager')
            ORDER BY StaffID ASC LIMIT 1
        ")->fetchColumn();
    }

    $allowedMethods = ['Cash', 'GCash', 'Maya', 'Credit Card', 'Debit Card'];
    if (!in_array($paymentMethod, $allowedMethods, true)) {
        $paymentMethod = 'Cash';
    }

    try {
        if (!$staffId) {
            throw new Exception("No valid Admin/Manager StaffID found in gym_staff.");
        }

        // Fetch plan price & duration
        $stmtPlan = $pdo->prepare("SELECT PlanName, DurationDays, Price FROM membership_plan WHERE PlanID = ?");
        $stmtPlan->execute([$planId]);
        $plan = $stmtPlan->fetch(PDO::FETCH_ASSOC);

        if (!$plan) {
            throw new Exception("Selected membership plan does not exist.");
        }

        // Generate next SubscriptionID (e.g., SUB1023)
        $maxSub = $pdo->query("
            SELECT MAX(CAST(SUBSTRING(SubscriptionID, 4) AS UNSIGNED))
            FROM subscription
            WHERE SubscriptionID REGEXP '^SUB[0-9]+$'
        ")->fetchColumn();
        $newSubId = 'SUB' . (((int)$maxSub ?: 1000) + 1);

        $endDate = date('Y-m-d', strtotime($startDate . ' +' . (int)$plan['DurationDays'] . ' days'));

        // Insert new subscription record first (Status starts Inactive, then sp_ProcessMemberPayment sets it to Active)
        $stmtSub = $pdo->prepare("
            INSERT INTO subscription (SubscriptionID, MemberID, PlanID, StartDate, EndDate, Status)
            VALUES (?, ?, ?, ?, ?, 'Inactive')
        ");
        $stmtSub->execute([$newSubId, $memberId, $planId, $startDate, $endDate]);

        // Use typed ReferenceNumber or auto-generate if left blank
        $refNum = ($customRef !== '') ? $customRef : ('REF-' . date('YmdHis') . '-' . rand(100, 999));

        // Call stored procedure sp_ProcessMemberPayment(p_MemberID, p_StaffID, p_SubscriptionID, p_Amount, p_PaymentMethod, p_ReferenceNumber)
        $stmtCall = $pdo->prepare("CALL sp_ProcessMemberPayment(?, ?, ?, ?, ?, ?)");
        $stmtCall->execute([
            $memberId,
            $staffId,
            $newSubId,
            $plan['Price'],
            $paymentMethod,
            $refNum
        ]);
        $stmtCall->closeCursor();

        $_SESSION['sub_flash'] = ['ok', "Subscription renewed under {$plan['PlanName']} (₱" . number_format((float)$plan['Price'], 2) . ") via {$paymentMethod}. Ref #: {$refNum}"];
        header("Location: subscriptions.php");
        exit;
    } catch (Exception $e) {
        $feedback = "Renewal failed: " . $e->getMessage();
        $feedbackType = 'err';
    }
}

// Fetch latest subscription per active (non-archived) member
$subscriptions = $pdo->query("
    SELECT
        m.MemberID,
        CONCAT(m.FirstName, ' ', m.LastName) AS MemberName,
        s.SubscriptionID,
        s.PlanID,
        s.StartDate,
        s.EndDate,
        s.Status,
        mp.PlanName,
        mp.Price
    FROM gym_member m
    LEFT JOIN subscription s ON s.SubscriptionID = (
        SELECT s2.SubscriptionID
        FROM subscription s2
        WHERE s2.MemberID = m.MemberID
        ORDER BY s2.EndDate DESC, s2.SubscriptionID DESC
        LIMIT 1
    )
    LEFT JOIN membership_plan mp ON s.PlanID = mp.PlanID
    WHERE m.is_archived = 0
    ORDER BY
        CASE
            WHEN s.Status = 'Expired' OR s.EndDate < CURDATE() THEN 1
            WHEN s.Status = 'Inactive' OR s.SubscriptionID IS NULL THEN 2
            ELSE 3
        END ASC,
        s.EndDate DESC,
        m.FirstName ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Fetch membership plans for renewal modal
$plans = $pdo->query("SELECT PlanID, PlanName, DurationDays, Price FROM membership_plan ORDER BY Price ASC")->fetchAll(PDO::FETCH_ASSOC);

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
    .sub-card {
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
    .fixed-table tbody tr:hover {
        background: rgba(37, 99, 235, 0.08);
    }

    /* Renewal Modal (Original Layout Restored) */
    .renew-modal-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(2, 6, 23, 0.82);
        z-index: 9999;
        align-items: center;
        justify-content: center;
        padding: 16px;
    }
    .renew-modal-backdrop.open {
        display: flex;
    }
    .renew-box {
        background: #0c1324;
        border: 1px solid #1e293b;
        border-radius: 12px;
        width: 100%;
        max-width: 440px;
        padding: 24px;
        color: #f1f5f9;
        box-shadow: 0 20px 45px rgba(0, 0, 0, 0.75);
    }
    .renew-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 16px;
    }
    .renew-header h3 {
        margin: 0;
        font-size: 17px;
        font-weight: 700;
        color: #ffffff;
    }
    .renew-close {
        background: transparent;
        border: none;
        color: #94a3b8;
        font-size: 18px;
        cursor: pointer;
        line-height: 1;
        padding: 2px 6px;
    }
    .renew-close:hover {
        color: #ffffff;
    }
    .renew-summary-box {
        background: #060913;
        border: 1px solid #1e293b;
        border-radius: 8px;
        padding: 12px 14px;
        margin-top: 14px;
        font-size: 13px;
    }
    .renew-summary-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 6px;
        color: #94a3b8;
    }
    .renew-summary-row span:last-child {
        color: #f1f5f9;
        font-weight: 500;
    }
    .renew-summary-total {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-top: 8px;
        padding-top: 8px;
        border-top: 1px solid #1e293b;
        font-weight: 700;
        font-size: 14px;
        color: #60a5fa;
    }
</style>

<?php if ($feedback !== ''): ?>
    <div style="background:<?= $feedbackType === 'ok' ? 'rgba(22, 163, 74, 0.2)' : 'rgba(220, 38, 38, 0.2)' ?>;
                border:1px solid <?= $feedbackType === 'ok' ? '#22c55e' : '#ef4444' ?>;
                color:<?= $feedbackType === 'ok' ? '#86efac' : '#fca5a5' ?>;
                padding:10px 14px; border-radius:6px; font-size:13px; flex-shrink:0;">
        <?= htmlspecialchars($feedback) ?>
    </div>
<?php endif; ?>

<div class="card sub-card">
    <h3 style="margin-bottom: 12px; flex-shrink: 0;">Subscription Status & Renewals</h3>

    <div class="search-bar">
        <input
            type="text"
            id="liveSubSearch"
            onkeyup="filterSubscriptionTable()"
            oninput="filterSubscriptionTable()"
            placeholder="Search subscription by Member ID, Member Name, Plan, or Status..."
        >
        <button type="button" class="btn btn-primary" onclick="filterSubscriptionTable()">Search</button>
    </div>

    <div class="fixed-table-wrap">
        <table class="fixed-table">
            <thead>
                <tr>
                    <th style="width: 24%;">Member</th>
                    <th style="width: 20%;">Plan</th>
                    <th style="width: 14%;">Start Date</th>
                    <th style="width: 14%;">End Date</th>
                    <th style="width: 13%;">Status</th>
                    <th style="width: 15%;">Action</th>
                </tr>
            </thead>
            <tbody id="subTableBody">
                <?php if (empty($subscriptions)): ?>
                    <tr>
                        <td colspan="6" style="text-align:center; color:#94a3b8; padding:18px;">
                            No subscription records found.
                        </td>
                    </tr>
                <?php else: foreach ($subscriptions as $sub):
                    $today = date('Y-m-d');
                    $statusText = 'No Plan';
                    $badgeClass = 'badge';
                    $canRenew = false;

                    if (!empty($sub['SubscriptionID'])) {
                        if (!empty($sub['EndDate']) && $sub['EndDate'] < $today) {
                            $statusText = 'Expired';
                            $badgeClass = 'badge badge-red';
                            $canRenew = true;
                        } elseif (($sub['Status'] ?? '') === 'Inactive') {
                            $statusText = 'Inactive';
                            $badgeClass = 'badge badge-amber';
                            $canRenew = true;
                        } else {
                            $statusText = $sub['Status'] ?: 'Active';
                            $badgeClass = ($statusText === 'Active') ? 'badge badge-green' : 'badge badge-amber';
                            $canRenew = ($statusText !== 'Active');
                        }
                    } else {
                        $canRenew = true;
                    }
                ?>
                    <tr class="sub-row" data-member-id="<?= htmlspecialchars(strtolower($sub['MemberID'])) ?>">
                        <td style="width: 24%;"><strong><?= htmlspecialchars($sub['MemberName']) ?></strong></td>
                        <td style="width: 20%;"><?= htmlspecialchars($sub['PlanName'] ?? '-') ?></td>
                        <td style="width: 14%;"><?= htmlspecialchars($sub['StartDate'] ?? '-') ?></td>
                        <td style="width: 14%;"><?= htmlspecialchars($sub['EndDate'] ?? '-') ?></td>
                        <td style="width: 13%;"><span class="<?= $badgeClass ?>"><?= htmlspecialchars($statusText) ?></span></td>
                        <td style="width: 15%;">
                            <?php if ($canManage && $canRenew): ?>
                                <button
                                    type="button"
                                    class="btn btn-primary btn-sm"
                                    onclick='openRenewModal(<?= json_encode([
                                        "memberId"   => $sub["MemberID"],
                                        "memberName" => $sub["MemberName"],
                                        "subId"      => $sub["SubscriptionID"] ?? "",
                                        "planId"     => $sub["PlanID"] ?? ""
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                                >
                                    Renew Plan
                                </button>
                            <?php else: ?>
                                <span style="color:#64748b;">-</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                <tr id="noSubMatchRow" style="display: none;">
                    <td colspan="6" style="text-align:center; color:#94a3b8; padding:18px;">
                        No matching subscription records found.
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<?php if ($canManage): ?>
<!-- RENEW SUBSCRIPTION & PAY MODAL -->
<div id="renewModal" class="renew-modal-backdrop" onclick="if(event.target === this) closeRenewModal();">
    <div class="renew-box">
        <div class="renew-header">
            <h3>Renew Subscription &amp; Pay</h3>
            <button type="button" class="renew-close" onclick="closeRenewModal()">&times;</button>
        </div>

        <form method="POST" action="subscriptions.php">
            <input type="hidden" name="action" value="renew_subscription">
            <input type="hidden" name="MemberID" id="renew_member_id">

            <div class="form-group">
                <label>Member</label>
                <input type="text" id="renew_member_name" readonly style="opacity:0.85; cursor:not-allowed;">
            </div>

            <div class="form-group">
                <label>Select Membership Plan</label>
                <select name="PlanID" id="renew_plan_id" onchange="updateRenewSummary()" required>
                    <?php foreach ($plans as $p): ?>
                        <option
                            value="<?= htmlspecialchars($p['PlanID']) ?>"
                            data-days="<?= (int)$p['DurationDays'] ?>"
                            data-price="<?= (float)$p['Price'] ?>"
                        >
                            <?= htmlspecialchars($p['PlanName']) ?> — <?= (int)$p['DurationDays'] ?> Days (₱<?= number_format((float)$p['Price'], 2) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>New Start Date</label>
                <input type="date" name="StartDate" id="renew_start_date" value="<?= date('Y-m-d') ?>" onchange="updateRenewSummary()" required>
            </div>

            <div class="form-group">
                <label>Payment Method</label>
                <select name="PaymentMethod" required>
                    <option value="Cash">Cash</option>
                    <option value="GCash">GCash</option>
                    <option value="Maya">Maya</option>
                    <option value="Credit Card">Credit Card</option>
                    <option value="Debit Card">Debit Card</option>
                </select>
            </div>

            <div class="form-group">
                <label>Reference Number <small style="color:#64748b; font-weight:400;">(auto-generated if left blank)</small></label>
                <input type="text" name="ReferenceNumber" id="renew_ref_num" placeholder="e.g. GCASH-984312">
            </div>

            <div class="renew-summary-box">
                <div class="renew-summary-row">
                    <span>Duration:</span>
                    <span id="summary_duration">1 Days</span>
                </div>
                <div class="renew-summary-row">
                    <span>New End Date:</span>
                    <span id="summary_end_date"><?= date('Y-m-d', strtotime('+1 day')) ?></span>
                </div>
                <div class="renew-summary-total">
                    <span>Total Amount Due:</span>
                    <span id="summary_total">₱150.00</span>
                </div>
            </div>

            <div style="display:flex; gap:10px; margin-top:16px;">
                <button type="button" class="btn btn-warning" style="flex:1;" onclick="closeRenewModal()">Cancel</button>
                <button type="submit" class="btn btn-primary" style="flex:1;">Confirm Renewal &amp; Pay</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function filterSubscriptionTable() {
    const query = document.getElementById('liveSubSearch').value.toLowerCase().trim();
    const rows = document.querySelectorAll('#subTableBody .sub-row');
    const noMatchRow = document.getElementById('noSubMatchRow');
    let visibleCount = 0;

    rows.forEach(row => {
        const memberId   = (row.getAttribute('data-member-id') || '').toLowerCase();
        const memberName = row.cells[0].textContent.toLowerCase();
        const planName   = row.cells[1].textContent.toLowerCase();
        const startDate  = row.cells[2].textContent.toLowerCase();
        const endDate    = row.cells[3].textContent.toLowerCase();
        const status     = row.cells[4].textContent.toLowerCase();

        if (
            memberId.includes(query) ||
            memberName.includes(query) ||
            planName.includes(query) ||
            startDate.includes(query) ||
            endDate.includes(query) ||
            status.includes(query)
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

function updateRenewSummary() {
    const planSelect = document.getElementById('renew_plan_id');
    const startInput = document.getElementById('renew_start_date');
    if (!planSelect || !startInput) return;

    const selectedOpt = planSelect.options[planSelect.selectedIndex];
    const days  = parseInt(selectedOpt.getAttribute('data-days') || '1', 10);
    const price = parseFloat(selectedOpt.getAttribute('data-price') || '0');

    document.getElementById('summary_duration').textContent = days + ' Days';
    document.getElementById('summary_total').textContent = '₱' + price.toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });

    if (startInput.value) {
        const parts = startInput.value.split('-');
        const dt = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        dt.setDate(dt.getDate() + days);
        const yyyy = dt.getFullYear();
        const mm   = String(dt.getMonth() + 1).padStart(2, '0');
        const dd   = String(dt.getDate()).padStart(2, '0');
        document.getElementById('summary_end_date').textContent = `${yyyy}-${mm}-${dd}`;
    }
}

function openRenewModal(data) {
    const modal = document.getElementById('renewModal');
    if (!modal) return;
    document.getElementById('renew_member_id').value = data.memberId;
    document.getElementById('renew_member_name').value = data.memberName + ' (' + (data.subId || data.memberId) + ')';
    document.getElementById('renew_ref_num').value = '';
    if (data.planId) {
        document.getElementById('renew_plan_id').value = data.planId;
    }
    updateRenewSummary();
    modal.classList.add('open');
}

function closeRenewModal() {
    const modal = document.getElementById('renewModal');
    if (modal) modal.classList.remove('open');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
