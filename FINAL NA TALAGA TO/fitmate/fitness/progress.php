<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_check.php';

if (session_status() === PHP_SESSION_NONE) session_start();
date_default_timezone_set('Asia/Manila');

$page_title = "Member Progress";
$feedback = '';
$feedbackType = 'ok';
$canManage = hasFullAccess(); // Admin = true, Manager = true

if (!empty($_SESSION['prog_flash'])) {
    [$feedbackType, $feedback] = $_SESSION['prog_flash'];
    unset($_SESSION['prog_flash']);
}

// Helper: Resolve MemberID from MemberID, Full Name, or "MEM101 - Full Name"
function resolveActiveMember(PDO $pdo, string $rawInput): ?array {
    $clean = trim(preg_replace('/\s+/', ' ', $rawInput));
    if ($clean === '') return null;

    if (preg_match('/^(MEM\d+)\s*-\s*.+$/i', $clean, $mParts)) {
        $clean = strtoupper($mParts[1]);
    }

    $stmt = $pdo->prepare("
        SELECT MemberID, CONCAT(FirstName, ' ', LastName) AS FullName
        FROM gym_member
        WHERE is_archived = 0
          AND (
              LOWER(MemberID) = LOWER(?)
              OR LOWER(TRIM(CONCAT(FirstName, ' ', LastName))) = LOWER(?)
          )
        LIMIT 1
    ");
    $stmt->execute([$clean, $clean]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

// 1. LOG NEW MEMBER PROGRESS (Admin & Manager)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_progress') {
    requireFullAccessAction();

    $memberInput = trim($_POST['member_name'] ?? '');
    $heightCm    = (float)($_POST['Height'] ?? 0);
    $weightKg    = (float)($_POST['Weight'] ?? 0);
    $dateVal     = trim($_POST['Date'] ?? date('Y-m-d'));

    $member = resolveActiveMember($pdo, $memberInput);

    if (!$member) {
        $feedback = "Member \"{$memberInput}\" not found or is archived. Enter a valid Member ID or Name.";
        $feedbackType = 'err';
    } elseif ($heightCm <= 0 || $weightKg <= 0) {
        $feedback = "Height and Weight must be greater than 0.";
        $feedbackType = 'err';
    } else {
        $heightM = $heightCm / 100;
        $bmi = round($weightKg / ($heightM * $heightM), 1);

        // Generate next RecordID (e.g., REC911)
        $lastRec = $pdo->query("
            SELECT RecordID FROM progress
            WHERE RecordID REGEXP '^REC[0-9]+$'
            ORDER BY CAST(SUBSTRING(RecordID, 4) AS UNSIGNED) DESC
            LIMIT 1
        ")->fetchColumn();
        $nextNum = $lastRec ? ((int)substr($lastRec, 3) + 1) : 901;
        $newRecId = 'REC' . $nextNum;

        $stmt = $pdo->prepare("
            INSERT INTO progress (RecordID, MemberID, Date, Height, Weight)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([$newRecId, $member['MemberID'], $dateVal, $heightCm, $weightKg]);

        $_SESSION['prog_flash'] = ['ok', "Logged progress for {$member['FullName']} (BMI: {$bmi})."];
        header("Location: progress.php");
        exit;
    }
}

// 2. UPDATE EXISTING PROGRESS ENTRY (Admin & Manager)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_progress') {
    requireFullAccessAction();

    $recordId = trim($_POST['RecordID'] ?? '');
    $heightCm = (float)($_POST['Height'] ?? 0);
    $weightKg = (float)($_POST['Weight'] ?? 0);
    $dateVal  = trim($_POST['Date'] ?? date('Y-m-d'));

    if ($recordId !== '' && $heightCm > 0 && $weightKg > 0) {
        $heightM = $heightCm / 100;
        $bmi = round($weightKg / ($heightM * $heightM), 1);

        $stmt = $pdo->prepare("
            UPDATE progress
            SET Date = ?, Height = ?, Weight = ?
            WHERE RecordID = ?
        ");
        $stmt->execute([$dateVal, $heightCm, $weightKg, $recordId]);

        $_SESSION['prog_flash'] = ['ok', "Progress record updated (New BMI: {$bmi})."];
        header("Location: progress.php");
        exit;
    } else {
        $feedback = "Please enter valid Height and Weight values.";
        $feedbackType = 'err';
    }
}

// Fetch active members for datalist (MemberID + FullName)
$activeMembers = $pdo->query("
    SELECT MemberID, CONCAT(FirstName, ' ', LastName) AS FullName
    FROM gym_member
    WHERE is_archived = 0
    ORDER BY FirstName ASC, LastName ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Fetch progress history
$progressLogs = $pdo->query("
    SELECT
        p.RecordID,
        p.MemberID,
        p.Date,
        p.Height,
        p.Weight,
        CONCAT(m.FirstName, ' ', m.LastName) AS MemberName
    FROM progress p
    JOIN gym_member m ON p.MemberID = m.MemberID
    WHERE m.is_archived = 0
    ORDER BY p.Date DESC, CAST(SUBSTRING(p.RecordID, 4) AS UNSIGNED) DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load progress entry if editing (Admin & Manager)
$editProgress = null;
if ($canManage && isset($_GET['edit']) && $_GET['edit'] !== '') {
    $stmtEdit = $pdo->prepare("
        SELECT p.*, CONCAT(m.FirstName, ' ', m.LastName) AS MemberName
        FROM progress p
        JOIN gym_member m ON p.MemberID = m.MemberID
        WHERE p.RecordID = ?
    ");
    $stmtEdit->execute([trim($_GET['edit'])]);
    $editProgress = $stmtEdit->fetch(PDO::FETCH_ASSOC);
}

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

    .progress-grid {
        flex: 1 !important;
        display: grid !important;
        grid-template-columns: 350px 1fr !important;
        gap: 18px !important;
        min-height: 0 !important;
        align-items: stretch !important;
    }
    .progress-grid-view {
        flex: 1 !important;
        display: grid !important;
        grid-template-columns: 1fr !important;
        min-height: 0 !important;
        align-items: stretch !important;
    }
    .progress-grid > .card,
    .progress-grid-view > .card {
        margin-bottom: 0 !important;
        display: flex !important;
        flex-direction: column !important;
        min-height: 0 !important;
        overflow: hidden !important;
    }

    /* Consistent Black & Blue Search Bar */
    .search-bar {
        display: flex;
        gap: 10px;
        margin-bottom: 12px;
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
</style>

<?php if ($feedback !== ''): ?>
    <div style="background:<?= $feedbackType === 'ok' ? 'rgba(22, 163, 74, 0.2)' : 'rgba(220, 38, 38, 0.2)' ?>;
                border:1px solid <?= $feedbackType === 'ok' ? '#22c55e' : '#ef4444' ?>;
                color:<?= $feedbackType === 'ok' ? '#86efac' : '#fca5a5' ?>;
                padding:10px 14px; border-radius:6px; font-size:13px; flex-shrink:0;">
        <?= htmlspecialchars($feedback) ?>
    </div>
<?php endif; ?>

<div class="<?= $canManage ? 'progress-grid' : 'progress-grid-view' ?>">
    <?php if ($canManage): ?>
    <!-- LEFT CARD: LOG OR EDIT MEMBER PROGRESS (ADMIN & MANAGER) -->
    <div class="card" style="height: fit-content;">
        <?php if ($editProgress):
            $editHm = ((float)$editProgress['Height']) / 100;
            $editBmi = ($editHm > 0) ? round(((float)$editProgress['Weight']) / ($editHm * $editHm), 1) : 0;
        ?>
            <h3 style="margin-bottom: 14px; color:#60a5fa;">Edit Member Progress</h3>
            <form method="POST" action="progress.php">
                <input type="hidden" name="action" value="update_progress">
                <input type="hidden" name="RecordID" value="<?= htmlspecialchars($editProgress['RecordID']) ?>">

                <div class="form-group">
                    <label>Member</label>
                    <input type="text" value="<?= htmlspecialchars($editProgress['MemberName'] . ' (' . $editProgress['MemberID'] . ')') ?>" readonly style="opacity:0.8; cursor:not-allowed;">
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Height (cm)</label>
                        <input type="number" step="0.01" id="progHeight" name="Height" value="<?= htmlspecialchars($editProgress['Height']) ?>" oninput="calculateLiveBMI()" required>
                    </div>
                    <div class="form-group">
                        <label>Weight (kg)</label>
                        <input type="number" step="0.01" id="progWeight" name="Weight" value="<?= htmlspecialchars($editProgress['Weight']) ?>" oninput="calculateLiveBMI()" required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Date</label>
                    <input type="date" name="Date" value="<?= htmlspecialchars($editProgress['Date']) ?>" required>
                </div>

                <div class="form-group">
                    <label>Calculated BMI</label>
                    <input type="text" id="progBmiPreview" value="<?= htmlspecialchars((string)$editBmi) ?>" readonly style="opacity:0.85; font-weight:700; color:#60a5fa;">
                    <small style="color:#60a5fa; font-size:11.5px;">BMI = Weight (kg) / Height (m)²</small>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%; margin-top:4px;">Update Progress</button>
                <a href="progress.php" class="btn btn-warning" style="display:block; text-align:center; margin-top:8px;">Cancel Edit</a>
            </form>
        <?php else: ?>
            <h3 style="margin-bottom: 14px;">Log Member Progress</h3>
            <form method="POST" action="progress.php">
                <input type="hidden" name="action" value="add_progress">

                <div class="form-group">
                    <label>Member ID or Name</label>
                    <input
                        type="text"
                        name="member_name"
                        list="progressMemberList"
                        value="<?= htmlspecialchars($_POST['member_name'] ?? '') ?>"
                        placeholder="e.g. MEM111 or Jihyo Park"
                        autocomplete="off"
                        required
                    >
                    <datalist id="progressMemberList">
                        <?php foreach ($activeMembers as $mem): ?>
                            <option value="<?= htmlspecialchars($mem['MemberID'] . ' - ' . $mem['FullName']) ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Height (cm)</label>
                        <input type="number" step="0.01" id="progHeight" name="Height" placeholder="170" oninput="calculateLiveBMI()" required>
                    </div>
                    <div class="form-group">
                        <label>Weight (kg)</label>
                        <input type="number" step="0.01" id="progWeight" name="Weight" placeholder="68.5" oninput="calculateLiveBMI()" required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Date</label>
                    <input type="date" name="Date" value="<?= date('Y-m-d') ?>" required>
                </div>

                <div class="form-group">
                    <label>Calculated BMI</label>
                    <input type="text" id="progBmiPreview" placeholder="BMI will be calculated automatically" readonly style="opacity:0.85; font-weight:700; color:#60a5fa;">
                    <small style="color:#60a5fa; font-size:11.5px;">BMI = Weight (kg) / Height (m)²</small>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%; margin-top:4px; padding:10px;">
                    Save Progress
                </button>
            </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- RIGHT CARD: PROGRESS TRACKING HISTORY (MEMBER ID HIDDEN IN TABLE, SEARCHABLE VIA DATA-ATTRIBUTE) -->
    <div class="card">
        <h3 style="margin-bottom: 12px; flex-shrink: 0;">Progress Tracking History</h3>

        <div class="search-bar">
            <input
                type="text"
                id="liveProgressSearch"
                onkeyup="filterProgressTable()"
                oninput="filterProgressTable()"
                placeholder="Search by Member ID, Member Name, or Date..."
            >
            <button type="button" class="btn btn-primary" onclick="filterProgressTable()">Search</button>
        </div>

        <div class="fixed-table-wrap">
            <table class="fixed-table">
                <thead>
                    <tr>
                        <?php if ($canManage): ?>
                            <th style="width: 24%;">Member</th>
                            <th style="width: 16%;">Date</th>
                            <th style="width: 16%;">Height</th>
                            <th style="width: 16%;">Weight</th>
                            <th style="width: 14%;">BMI</th>
                            <th style="width: 14%;">Action</th>
                        <?php else: ?>
                            <th style="width: 30%;">Member</th>
                            <th style="width: 18%;">Date</th>
                            <th style="width: 18%;">Height</th>
                            <th style="width: 18%;">Weight</th>
                            <th style="width: 16%;">BMI</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody id="progressTableBody">
                    <?php if (empty($progressLogs)): ?>
                        <tr>
                            <td colspan="<?= $canManage ? '6' : '5' ?>" style="text-align:center; color:#94a3b8; padding:18px;">
                                No progress records found.
                            </td>
                        </tr>
                    <?php else: foreach ($progressLogs as $row):
                        $hMeters = ((float)$row['Height']) / 100;
                        $bmiVal  = ($hMeters > 0) ? round(((float)$row['Weight']) / ($hMeters * $hMeters), 1) : 0;
                        $bmiBadge = ($bmiVal >= 18.5 && $bmiVal <= 24.9) ? 'badge-green' : 'badge-amber';
                    ?>
                        <tr class="progress-row" data-member-id="<?= htmlspecialchars(strtolower($row['MemberID'])) ?>">
                            <?php if ($canManage): ?>
                                <td style="width: 24%;"><strong><?= htmlspecialchars($row['MemberName']) ?></strong></td>
                                <td style="width: 16%;"><?= htmlspecialchars($row['Date']) ?></td>
                                <td style="width: 16%;"><?= number_format((float)$row['Height'], 2) ?> cm</td>
                                <td style="width: 16%;"><?= number_format((float)$row['Weight'], 2) ?> kg</td>
                                <td style="width: 14%;"><span class="badge <?= $bmiBadge ?>"><?= number_format($bmiVal, 1) ?></span></td>
                                <td style="width: 14%;">
                                    <a href="progress.php?edit=<?= urlencode($row['RecordID']) ?>" class="btn btn-warning btn-sm">Edit</a>
                                </td>
                            <?php else: ?>
                                <td style="width: 30%;"><strong><?= htmlspecialchars($row['MemberName']) ?></strong></td>
                                <td style="width: 18%;"><?= htmlspecialchars($row['Date']) ?></td>
                                <td style="width: 18%;"><?= number_format((float)$row['Height'], 2) ?> cm</td>
                                <td style="width: 18%;"><?= number_format((float)$row['Weight'], 2) ?> kg</td>
                                <td style="width: 16%;"><span class="badge <?= $bmiBadge ?>"><?= number_format($bmiVal, 1) ?></span></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; endif; ?>
                    <tr id="noProgressMatchRow" style="display: none;">
                        <td colspan="<?= $canManage ? '6' : '5' ?>" style="text-align:center; color:#94a3b8; padding:18px;">
                            No matching progress records found.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function calculateLiveBMI() {
    const hInput = document.getElementById('progHeight');
    const wInput = document.getElementById('progWeight');
    const preview = document.getElementById('progBmiPreview');
    if (!hInput || !wInput || !preview) return;

    const h = parseFloat(hInput.value);
    const w = parseFloat(wInput.value);
    if (h > 0 && w > 0) {
        const hm = h / 100;
        const bmi = (w / (hm * hm)).toFixed(1);
        preview.value = bmi;
    } else {
        preview.value = '';
    }
}

function filterProgressTable() {
    const query = document.getElementById('liveProgressSearch').value.toLowerCase().trim();
    const rows = document.querySelectorAll('#progressTableBody .progress-row');
    const noMatchRow = document.getElementById('noProgressMatchRow');
    let visibleCount = 0;

    rows.forEach(row => {
        const memberId   = (row.getAttribute('data-member-id') || '').toLowerCase();
        const memberName = row.cells[0].textContent.toLowerCase();
        const dateRec    = row.cells[1].textContent.toLowerCase();
        const height     = row.cells[2].textContent.toLowerCase();
        const weight     = row.cells[3].textContent.toLowerCase();
        const bmi        = row.cells[4].textContent.toLowerCase();

        if (
            memberId.includes(query) ||
            memberName.includes(query) ||
            dateRec.includes(query) ||
            height.includes(query) ||
            weight.includes(query) ||
            bmi.includes(query)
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

document.addEventListener('DOMContentLoaded', calculateLiveBMI);
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>