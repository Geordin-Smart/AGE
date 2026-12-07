<?php
// includes/header.php - Topbar & Head Simplifié (AGE Gabon)
require_once __DIR__ . '/../config/database.php';
$company = getCompanyConfig();
$expiringContracts = isset($_SESSION['team_member_id']) ? [] : getExpiringContracts(30);
$countExpiring = count($expiringContracts);
$pendingAttendanceCount = 0;
$firstPendingAttendanceDate = null;
$canViewAttendanceAlerts = !isset($_SESSION['team_member_id'])
    || ($_SESSION['team_role'] ?? '') === 'hr';

if ($canViewAttendanceAlerts) {
    $stmtPendingAttendance = getDB()->prepare("SELECT COUNT(*) AS pending_count, MIN(ar.attendance_date) AS first_pending_date
        FROM attendance_records ar
        JOIN employees e ON e.id = ar.employee_id
        WHERE ar.user_id = ? AND e.user_id = ? AND e.type_remuneration = 'journalier'
            AND ar.validation_status = 'pending' AND ar.used_in_payslip_id IS NULL");
    $stmtPendingAttendance->execute([(int)$_SESSION['user_id'], (int)$_SESSION['user_id']]);
    $pendingAttendance = $stmtPendingAttendance->fetch();
    $pendingAttendanceCount = (int)($pendingAttendance['pending_count'] ?? 0);
    $firstPendingAttendanceDate = $pendingAttendance['first_pending_date'] ?? null;
}
$currentScript = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($pageTitle) ? htmlspecialchars($pageTitle) . ' &mdash; AGE Gabon' : 'AGE - Application de Gestion des Employés' ?></title>
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body>

<div class="app-layout">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <div class="main-wrapper">
        <header class="topbar">
            <div class="topbar-left">
                <button class="menu-toggle" id="menuToggle" aria-label="Toggle Navigation">
                    <i class="fa-solid fa-bars"></i>
                </button>
                <div class="page-title-box">
                    <h1><?= isset($pageTitle) ? htmlspecialchars($pageTitle) : 'Tableau de bord' ?></h1>
                </div>
            </div>

            <div class="topbar-right">
                <div class="topbar-badge-company">
                    <i class="fa-solid fa-building" style="margin-right: 4px;"></i>
                    <span><?= htmlspecialchars($company['company_name'] ?? '') ?></span>
                </div>

                <?php if (!isset($_SESSION['team_member_id'])): ?>
                    <a href="contracts.php?filter=expiring" class="notification-bell" title="Alertes échéances (30j)">
                        <i class="fa-solid fa-bell"></i>
                        <?php if ($countExpiring > 0): ?>
                            <span class="bell-badge"><?= $countExpiring ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>
            </div>
        </header>

        <?php if ($currentScript !== 'dashboard.php' && $pendingAttendanceCount > 0 && $firstPendingAttendanceDate): ?>
            <div class="attendance-validation-alert" role="status" aria-live="polite">
                <div>
                    <strong><?= $pendingAttendanceCount ?> pointage<?= $pendingAttendanceCount > 1 ? 's' : '' ?></strong>
                    en attente de votre validation RH.
                </div>
                <a href="field_attendance.php?date=<?= urlencode($firstPendingAttendanceDate) ?>" class="btn btn-primary btn-sm">
                    <i class="fa-solid fa-clipboard-check"></i> Valider les pointages
                </a>
            </div>
        <?php endif; ?>

        <main class="content-body">
