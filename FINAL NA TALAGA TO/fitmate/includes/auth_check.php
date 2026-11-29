<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['user_id']) && empty($_SESSION['staff_id'])) {
    header('Location: /fitmate/auth/login.php');
    exit;
}

function getCurrentRole(): string {
    $role = trim((string)(
        $_SESSION['role']
        ?? $_SESSION['Role']
        ?? $_SESSION['access_level']
        ?? $_SESSION['AccessLevel']
        ?? $_SESSION['staff_type']
        ?? $_SESSION['StaffType']
        ?? 'Manager'
    ));
    return (strcasecmp($role, 'Admin') === 0) ? 'Admin' : 'Manager';
}

function isAdmin(): bool {
    return getCurrentRole() === 'Admin';
}

function isManager(): bool {
    return getCurrentRole() === 'Manager';
}

/**
 * Daily gym operations: Both Admin AND Manager have full access
 * (Registration, Member Records, Attendance, Subscriptions, Programs, Applications, Progress, Equipment)
 */
function canOperateGym(): bool {
    return in_array(getCurrentRole(), ['Admin', 'Manager'], true);
}

/**
 * Legacy helper alias aligned with daily gym operations (Admin & Manager = true)
 */
function hasFullAccess(): bool {
    return canOperateGym();
}

function requireAdminAction(): void {
    if (!isAdmin()) {
        http_response_code(403);
        die('Access Denied: Only an Admin can perform this action.');
    }
}

function requireAdminPage(): void {
    if (!isAdmin()) {
        header('Location: /fitmate/attendance/dashboard.php?err=unauthorized');
        exit;
    }
}

function requireFullAccessAction(): void {
    if (!canOperateGym()) {
        http_response_code(403);
        die('Access Denied: Unauthorized role.');
    }
}