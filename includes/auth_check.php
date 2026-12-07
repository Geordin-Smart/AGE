<?php
// includes/auth_check.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php?error=auth_required");
    exit;
}

if (isset($_SESSION['team_member_id'])) {
    require_once __DIR__ . '/../config/database.php';
    $stmtTeamMember = getDB()->prepare("SELECT name, email, role FROM team_members
        WHERE id = ? AND user_id = ? AND is_active = 1");
    $stmtTeamMember->execute([(int)$_SESSION['team_member_id'], (int)$_SESSION['user_id']]);
    $teamMember = $stmtTeamMember->fetch();

    if (!$teamMember) {
        $_SESSION = [];
        session_destroy();
        header("Location: index.php?error=auth_required");
        exit;
    }

    $_SESSION['team_member_name'] = $teamMember['name'];
    $_SESSION['team_role'] = $teamMember['role'];
    $_SESSION['user_email'] = $teamMember['email'];

    $allowedPages = ['field_attendance.php'];
    if ($teamMember['role'] === 'hr') {
        $allowedPages = array_merge($allowedPages, [
            'dashboard.php',
            'payslips.php',
            'generate_payslip.php',
            'view_payslip.php',
            'download_pdf.php',
        ]);
    }

    $currentScript = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
    if (!in_array($currentScript, $allowedPages, true)) {
        header("Location: field_attendance.php");
        exit;
    }
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function requireValidCsrfToken(): void
{
    $submittedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !is_string($sessionToken)
        || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        http_response_code(403);
        exit('Jeton de sécurité invalide. Rechargez la page puis réessayez.');
    }
}
