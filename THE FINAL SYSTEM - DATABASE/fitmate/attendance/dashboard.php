<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_check.php';

date_default_timezone_set('Asia/Manila');
$page_title = "Dashboard & Management Summary";

// Automatically expire overdue active subscriptions
$pdo->query("
    UPDATE subscription
    SET Status = 'Expired'
    WHERE Status = 'Active' AND EndDate < CURDATE()
");

// 1. TOP KPI METRICS
$insideGym = (int)$pdo->query("
    SELECT COUNT(*)
    FROM attendance
    WHERE TimeOut IS NULL OR TimeOut = '00:00:00'
")->fetchColumn();

$todayCheckins = (int)$pdo->query("
    SELECT COUNT(*)
    FROM attendance
    WHERE Date = CURDATE()
")->fetchColumn();

$activeMembers = (int)$pdo->query("
    SELECT COUNT(DISTINCT s.MemberID)
    FROM subscription s
    JOIN gym_member m ON s.MemberID = m.MemberID
    WHERE m.is_archived = 0
      AND s.Status = 'Active'
      AND s.EndDate >= CURDATE()
")->fetchColumn();

$expiredMembers = (int)$pdo->query("
    SELECT COUNT(*)
    FROM gym_member m
    WHERE m.is_archived = 0
      AND EXISTS (SELECT 1 FROM subscription s0 WHERE s0.MemberID = m.MemberID)
      AND NOT EXISTS (
          SELECT 1 FROM subscription s1
          WHERE s1.MemberID = m.MemberID
            AND s1.Status = 'Active'
            AND s1.EndDate >= CURDATE()
      )
")->fetchColumn();

$expiringSoonCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM subscription s
    JOIN gym_member m ON s.MemberID = m.MemberID
    WHERE m.is_archived = 0
      AND s.Status = 'Active'
      AND s.EndDate BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
")->fetchColumn();

// All-Time Total Revenue
$totalRevenue = (float)$pdo->query("
    SELECT COALESCE(SUM(Amount), 0)
    FROM payment
")->fetchColumn();

// Today's Total Payment Collected & Today's Number of Payments (Per Day)
$todayPayStats = $pdo->query("
    SELECT
        COALESCE(SUM(Amount), 0) AS today_collected,
        COUNT(*) AS today_payments
    FROM payment
    WHERE PaymentDate = CURDATE()
")->fetch(PDO::FETCH_ASSOC);

$todayPaymentCollected = (float)($todayPayStats['today_collected'] ?? 0);
$todayNumberOfPayments = (int)($todayPayStats['today_payments'] ?? 0);

// 2. DATE-RANGE REVENUE & ATTENDANCE SUMMARY (PRESERVED WITH ATTENDANCE & PAYMENT REPORTS)
$startDate = trim($_GET['start_date'] ?? '');
$endDate   = trim($_GET['end_date'] ?? '');
$hasDateFilter = ($startDate !== '' || $endDate !== '');

$rangeAttRecords = 0;
$rangeUniqueMems = 0;
$rangeRevenue    = 0.0;
$rangePayCount   = 0;
$rangeAttList    = [];
$rangePayList    = [];

if ($hasDateFilter) {
    $attWhere = " WHERE 1=1";
    $payWhere = " WHERE 1=1";
    $attParams = [];
    $payParams = [];

    if ($startDate !== '') {
        $attWhere .= " AND a.Date >= :start";
        $payWhere .= " AND p.PaymentDate >= :start";
        $attParams[':start'] = $startDate;
        $payParams[':start'] = $startDate;
    }
    if ($endDate !== '') {
        $attWhere .= " AND a.Date <= :end";
        $payWhere .= " AND p.PaymentDate <= :end";
        $attParams[':end'] = $endDate;
        $payParams[':end'] = $endDate;
    }

    // Attendance KPI stats
    $stAttStats = $pdo->prepare("
        SELECT COUNT(*) AS total_att, COUNT(DISTINCT a.MemberID) AS unique_mems
        FROM attendance a
        {$attWhere}
    ");
    $stAttStats->execute($attParams);
    $attStats = $stAttStats->fetch(PDO::FETCH_ASSOC);
    $rangeAttRecords = (int)($attStats['total_att'] ?? 0);
    $rangeUniqueMems = (int)($attStats['unique_mems'] ?? 0);

    // Payment KPI stats
    $stPayStats = $pdo->prepare("
        SELECT COALESCE(SUM(p.Amount), 0) AS total_rev, COUNT(*) AS total_pay
        FROM payment p
        {$payWhere}
    ");
    $stPayStats->execute($payParams);
    $payStats = $stPayStats->fetch(PDO::FETCH_ASSOC);
    $rangeRevenue  = (float)($payStats['total_rev'] ?? 0);
    $rangePayCount = (int)($payStats['total_pay'] ?? 0);

    // Attendance Report rows
    $stAttList = $pdo->prepare("
        SELECT a.Date, a.TimeIn, a.TimeOut, CONCAT(m.FirstName, ' ', m.LastName) AS MemberName
        FROM attendance a
        JOIN gym_member m ON a.MemberID = m.MemberID
        {$attWhere}
        ORDER BY a.Date DESC, a.TimeIn DESC
    ");
    $stAttList->execute($attParams);
    $rangeAttList = $stAttList->fetchAll(PDO::FETCH_ASSOC);

    // Payment Report rows
    $stPayList = $pdo->prepare("
        SELECT p.PaymentID, p.ReferenceNumber, p.Amount, p.PaymentDate, CONCAT(m.FirstName, ' ', m.LastName) AS MemberName
        FROM payment p
        JOIN gym_member m ON p.MemberID = m.MemberID
        {$payWhere}
        ORDER BY p.PaymentDate DESC, p.PaymentTime DESC, p.PaymentID DESC
    ");
    $stPayList->execute($payParams);
    $rangePayList = $stPayList->fetchAll(PDO::FETCH_ASSOC);
}

// 3. SUBSCRIPTIONS EXPIRING SOON (<= 7 DAYS)
$expiringList = $pdo->query("
    SELECT
        CONCAT(m.FirstName, ' ', m.LastName) AS MemberName,
        mp.PlanName,
        s.EndDate
    FROM subscription s
    JOIN gym_member m ON s.MemberID = m.MemberID
    LEFT JOIN membership_plan mp ON s.PlanID = mp.PlanID
    WHERE m.is_archived = 0
      AND s.Status = 'Active'
      AND s.EndDate BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    ORDER BY s.EndDate ASC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

// 4. RECENT PAYMENTS
$recentPayments = $pdo->query("
    SELECT
        p.PaymentID,
        p.ReferenceNumber,
        p.Amount,
        p.PaymentDate,
        CONCAT(m.FirstName, ' ', m.LastName) AS MemberName
    FROM payment p
    JOIN gym_member m ON p.MemberID = m.MemberID
    ORDER BY p.PaymentDate DESC, p.PaymentTime DESC, p.PaymentID DESC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../includes/header.php';
?>

<style>
    /* Top KPI Cards Grid (4 columns x 2 rows) */
    .kpi-grid {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 14px;
        margin-bottom: 16px;
    }
    .kpi-card {
        background: #0c1324;
        border: 1px solid #1e293b;
        border-radius: 10px;
        padding: 16px 18px;
        position: relative;
        overflow: hidden;
    }
    .kpi-card::before {
        content: "";
        position: absolute;
        left: 0;
        top: 0;
        bottom: 0;
        width: 4px;
        background: var(--accent, #2563eb);
    }
    .kpi-label {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.5px;
        color: #60a5fa;
        text-transform: uppercase;
        margin-bottom: 8px;
    }
    .kpi-value {
        font-size: 25px;
        font-weight: 800;
        color: #ffffff;
        line-height: 1.15;
    }

    /* Date-Range Card Layout */
    .range-form {
        display: flex;
        align-items: flex-end;
        gap: 12px;
        flex-wrap: wrap;
    }
    .range-field {
        display: flex;
        flex-direction: column;
        gap: 5px;
    }
    .range-field label {
        font-size: 12px;
        font-weight: 600;
        color: #cbd5e1;
    }
    .range-field input[type="date"] {
        background: #060913 !important;
        border: 1px solid #1e293b !important;
        color: #f1f5f9 !important;
        padding: 9px 12px !important;
        border-radius: 6px !important;
        font-size: 13.5px !important;
        outline: none !important;
    }
    .range-field input[type="date"]:focus {
        border-color: #2563eb !important;
    }
    .range-reset-link {
        color: #93c5fd;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
        padding: 10px 6px;
    }
    .range-reset-link:hover {
        text-decoration: underline;
        color: #ffffff;
    }

    /* Date-Range 4 Sub-KPI Cards */
    .range-kpi-grid {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: 14px;
        margin-top: 16px;
    }
    .range-kpi-card {
        background: #060913;
        border: 1px solid #1e293b;
        border-radius: 10px;
        padding: 16px 18px;
        position: relative;
        overflow: hidden;
    }
    .range-kpi-card::before {
        content: "";
        position: absolute;
        left: 0;
        top: 0;
        bottom: 0;
        width: 4px;
        background: var(--accent, #2563eb);
    }

    /* Date-Range 2 Reports Grid */
    .range-reports-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 16px;
        margin-top: 18px;
    }

    /* Bottom 2-Column Tables */
    .bottom-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 16px;
        margin-top: 16px;
    }
    .dash-table {
        width: 100%;
        border-collapse: collapse;
    }
    .dash-table th {
        text-align: left;
        padding: 10px 12px;
        font-size: 12px;
        font-weight: 700;
        color: #60a5fa;
        background: #111c35;
        border-bottom: 1px solid #2563eb;
    }
    .dash-table td {
        padding: 10px 12px;
        font-size: 13px;
        color: #f1f5f9;
        border-bottom: 1px solid #1e293b;
    }
    .dash-table tbody tr:hover {
        background: rgba(37, 99, 235, 0.08);
    }

    @media (max-width: 1200px) {
        .kpi-grid { grid-template-columns: repeat(2, 1fr); }
        .range-kpi-grid { grid-template-columns: repeat(2, 1fr); }
        .range-reports-grid, .bottom-grid { grid-template-columns: 1fr; }
    }
</style>

<!-- TOP KPI CARDS -->
<div class="kpi-grid">
    <div class="kpi-card" style="--accent: #22c55e;">
        <div class="kpi-label">Currently Inside Gym</div>
        <div class="kpi-value"><?= $insideGym ?></div>
    </div>
    <div class="kpi-card" style="--accent: #3b82f6;">
        <div class="kpi-label">Today's Check-Ins</div>
        <div class="kpi-value"><?= $todayCheckins ?></div>
    </div>
    <div class="kpi-card" style="--accent: #10b981;">
        <div class="kpi-label">Active Members</div>
        <div class="kpi-value"><?= $activeMembers ?></div>
    </div>
    <div class="kpi-card" style="--accent: #ef4444;">
        <div class="kpi-label">Expired Members</div>
        <div class="kpi-value"><?= $expiredMembers ?></div>
    </div>
    <div class="kpi-card" style="--accent: #f59e0b;">
        <div class="kpi-label">Expiring Soon (≤7 Days)</div>
        <div class="kpi-value"><?= $expiringSoonCount ?></div>
    </div>
    <div class="kpi-card" style="--accent: #22c55e;">
        <div class="kpi-label">Total Revenue</div>
        <div class="kpi-value">₱<?= number_format($totalRevenue, 2) ?></div>
    </div>
    <div class="kpi-card" style="--accent: #16a34a;">
        <div class="kpi-label">Today's Total Payment Collected</div>
        <div class="kpi-value">₱<?= number_format($todayPaymentCollected, 2) ?></div>
    </div>
    <div class="kpi-card" style="--accent: #2563eb;">
        <div class="kpi-label">Today's Number of Payments</div>
        <div class="kpi-value"><?= number_format($todayNumberOfPayments) ?></div>
    </div>
</div>

<!-- DATE-RANGE REVENUE & ATTENDANCE SUMMARY (WITH ATTENDANCE REPORT & PAYMENT REPORT) -->
<div class="card">
    <h3 style="margin: 0 0 12px 0;">Date-Range Revenue & Attendance Summary</h3>
    <form method="GET" action="dashboard.php" class="range-form">
        <div class="range-field">
            <label for="start_date">Start Date</label>
            <input type="date" id="start_date" name="start_date" value="<?= htmlspecialchars($startDate) ?>">
        </div>
        <div class="range-field">
            <label for="end_date">End Date</label>
            <input type="date" id="end_date" name="end_date" value="<?= htmlspecialchars($endDate) ?>">
        </div>
        <button type="submit" class="btn btn-primary" style="padding: 9px 18px;">Search</button>
        <a href="dashboard.php" class="range-reset-link">Reset</a>
    </form>

    <?php if ($hasDateFilter):
        $rangeLabel = ($startDate !== '' ? $startDate : 'START') . ' TO ' . ($endDate !== '' ? $endDate : 'PRESENT');
    ?>
        <!-- 4 SUMMARY CARDS -->
        <div class="range-kpi-grid">
            <div class="range-kpi-card" style="--accent: #3b82f6;">
                <div class="kpi-label">Attendance Records</div>
                <div class="kpi-value"><?= $rangeAttRecords ?></div>
            </div>
            <div class="range-kpi-card" style="--accent: #3b82f6;">
                <div class="kpi-label">Unique Members</div>
                <div class="kpi-value"><?= $rangeUniqueMems ?></div>
            </div>
            <div class="range-kpi-card" style="--accent: #22c55e;">
                <div class="kpi-label">Revenue (<?= htmlspecialchars($rangeLabel) ?>)</div>
                <div class="kpi-value">₱<?= number_format($rangeRevenue, 2) ?></div>
            </div>
            <div class="range-kpi-card" style="--accent: #3b82f6;">
                <div class="kpi-label">Payments</div>
                <div class="kpi-value"><?= $rangePayCount ?></div>
            </div>
        </div>

        <!-- ATTENDANCE REPORT & PAYMENT REPORT TABLES -->
        <div class="range-reports-grid">
            <div>
                <h4 style="margin: 0 0 10px 0; color:#ffffff;">Attendance Report</h4>
                <div style="border: 1px solid #1e293b; border-radius: 8px; overflow: hidden;">
                    <table class="dash-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Member</th>
                                <th>Time In</th>
                                <th>Time Out</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rangeAttList)): ?>
                                <tr>
                                    <td colspan="4" style="color:#94a3b8; padding:14px;">No attendance in this range.</td>
                                </tr>
                            <?php else: foreach ($rangeAttList as $att):
                                $isInside = empty($att['TimeOut']) || $att['TimeOut'] === '00:00:00';
                            ?>
                                <tr>
                                    <td><?= htmlspecialchars($att['Date']) ?></td>
                                    <td><?= htmlspecialchars($att['MemberName']) ?></td>
                                    <td><?= htmlspecialchars($att['TimeIn']) ?></td>
                                    <td><?= !$isInside ? htmlspecialchars($att['TimeOut']) : '<span class="badge badge-green">Inside Gym</span>' ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <h4 style="margin: 0 0 10px 0; color:#ffffff;">Payment Report</h4>
                <div style="border: 1px solid #1e293b; border-radius: 8px; overflow: hidden;">
                    <table class="dash-table">
                        <thead>
                            <tr>
                                <th>Ref #</th>
                                <th>Member</th>
                                <th>Amount</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rangePayList)): ?>
                                <tr>
                                    <td colspan="4" style="color:#94a3b8; padding:14px;">No payments in this range.</td>
                                </tr>
                            <?php else: foreach ($rangePayList as $pay):
                                $refDisplay = !empty($pay['ReferenceNumber']) ? $pay['ReferenceNumber'] : ('PAY-' . $pay['PaymentID']);
                            ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($refDisplay) ?></strong></td>
                                    <td><?= htmlspecialchars($pay['MemberName']) ?></td>
                                    <td>₱<?= number_format((float)$pay['Amount'], 2) ?></td>
                                    <td><?= htmlspecialchars($pay['PaymentDate']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- BOTTOM 2 TABLES -->
<div class="bottom-grid">
    <!-- LEFT: SUBSCRIPTIONS EXPIRING SOON -->
    <div class="card" style="margin-bottom: 0;">
        <h3 style="margin-bottom: 12px;">Subscriptions Expiring Soon</h3>
        <div style="border: 1px solid #1e293b; border-radius: 8px; overflow: hidden;">
            <table class="dash-table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Plan</th>
                        <th>End Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($expiringList)): ?>
                        <tr>
                            <td colspan="3" style="text-align:center; color:#94a3b8; padding:16px;">
                                No subscriptions expiring within 7 days.
                            </td>
                        </tr>
                    <?php else: foreach ($expiringList as $exp): ?>
                        <tr>
                            <td><?= htmlspecialchars($exp['MemberName']) ?></td>
                            <td><?= htmlspecialchars($exp['PlanName'] ?? '-') ?></td>
                            <td><?= htmlspecialchars($exp['EndDate']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- RIGHT: RECENT PAYMENTS -->
    <div class="card" style="margin-bottom: 0;">
        <h3 style="margin-bottom: 12px;">Recent Payments</h3>
        <div style="border: 1px solid #1e293b; border-radius: 8px; overflow: hidden;">
            <table class="dash-table">
                <thead>
                    <tr>
                        <th>Ref #</th>
                        <th>Member</th>
                        <th>Amount</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentPayments)): ?>
                        <tr>
                            <td colspan="4" style="text-align:center; color:#94a3b8; padding:16px;">
                                No recent payment records found.
                            </td>
                        </tr>
                    <?php else: foreach ($recentPayments as $rp):
                        $refText = !empty($rp['ReferenceNumber']) ? $rp['ReferenceNumber'] : ('PAY-' . $rp['PaymentID']);
                    ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($refText) ?></strong></td>
                            <td><?= htmlspecialchars($rp['MemberName']) ?></td>
                            <td>₱<?= number_format((float)$rp['Amount'], 2) ?></td>
                            <td><?= htmlspecialchars($rp['PaymentDate']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>