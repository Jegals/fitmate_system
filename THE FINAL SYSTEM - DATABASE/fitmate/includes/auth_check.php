<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['staff_id'])) {
    header("Location: /fitmate/auth/login.php");
    exit();
}

function currentRole(): string {
    return strtolower(trim((string)($_SESSION['role'] ?? '')));
}

function isManager(): bool {
    return currentRole() === 'manager';
}

function isAdmin(): bool {
    return currentRole() === 'admin';
}

// Manager has overall access; Admin is View-Only
function hasFullAccess(): bool {
    return isManager();
}

// Gamitin sa pages na Manager-only (tulad ng User Account Registration)
function requireFullAccessPage(): void {
    if (!hasFullAccess()) {
        header("Location: /fitmate/attendance/dashboard.php?err=access_denied");
        exit();
    }
}

// Gamitin sa lahat ng POST/action handlers kung saan View-Only ang Admin
function requireFullAccessAction(): void {
    if (!hasFullAccess()) {
        http_response_code(403);
        die("Access Denied: Admin role is View-Only. Manager access required.");
    }
}
?>