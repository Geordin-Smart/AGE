<?php
// generate_payslip.php - Générateur Épuré de Bulletins de Paie (Gabon)
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/config/database.php';

$db = getDB();
$company = getCompanyConfig();

$stmtEmployees = $db->prepare("SELECT * FROM employees WHERE statut = 'actif' AND user_id = ? ORDER BY nom ASC, prenom ASC");
$stmtEmployees->execute([(int)$_SESSION['user_id']]);
$employees = $stmtEmployees->fetchAll();

$stmtPayrollRules = $db->prepare("SELECT cnss_employee_rate, cnss_employee_ceiling, cnamgs_employee_rate, cnamgs_employee_ceiling
    FROM payroll_settings WHERE user_id = ?");
$stmtPayrollRules->execute([(int)$_SESSION['user_id']]);
$payrollRules = $stmtPayrollRules->fetch() ?: [
    'cnss_employee_rate' => null,
    'cnss_employee_ceiling' => null,
    'cnamgs_employee_rate' => null,
    'cnamgs_employee_ceiling' => null,
];
$socialRulesConfigured = hasConfiguredEmployeeSocialContributions($payrollRules);

$selectedEmpId = (int)($_GET['employee_id'] ?? $_POST['employee_id'] ?? 0);
$periodMonth = (int)($_GET['period_month'] ?? $_POST['period_month'] ?? date('m'));
$periodYear = (int)($_GET['period_year'] ?? $_POST['period_year'] ?? date('Y'));
if ($periodMonth < 1 || $periodMonth > 12) {
    $periodMonth = (int)date('m');
}
if ($periodYear < 2000 || $periodYear > 2100) {
    $periodYear = (int)date('Y');
}
if ($selectedEmpId === 0 && !empty($employees)) {
    $selectedEmpId = $employees[0]['id'];
}

$currentEmp = null;
foreach ($employees as $e) {
    if ($e['id'] == $selectedEmpId) {
        $currentEmp = $e;
        break;
    }
}

$error = '';
$formIndemnites = '0';
$formRetenuesFiscales = '0';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['indemnites']) && is_scalar($_POST['indemnites'])) {
        $formIndemnites = (string)$_POST['indemnites'];
    }
    if (isset($_POST['retenues_fiscales']) && is_scalar($_POST['retenues_fiscales'])) {
        $formRetenuesFiscales = (string)$_POST['retenues_fiscales'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_payslip') {
    requireValidCsrfToken();
    $empId = intval($_POST['employee_id'] ?? 0);
    $submittedPeriodMonth = intval($_POST['period_month'] ?? date('m'));
    $submittedPeriodYear = intval($_POST['period_year'] ?? date('Y'));
    $periodIsValid = $submittedPeriodMonth >= 1 && $submittedPeriodMonth <= 12
        && $submittedPeriodYear >= 2000 && $submittedPeriodYear <= 2100;
    if ($periodIsValid) {
        $periodMonth = $submittedPeriodMonth;
        $periodYear = $submittedPeriodYear;
    } else {
        $error = "La période du bulletin est invalide.";
        $periodMonth = (int)date('m');
        $periodYear = (int)date('Y');
    }

    $monthNames = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
    $periodLabel = ($monthNames[$periodMonth] ?? 'Mois') . ' ' . $periodYear;

    $tauxBase = floatval($_POST['taux_journalier_ou_base'] ?? 0);
    $nbJours = floatval($_POST['nb_jours_travailles'] ?? 30);
    $primes = floatval($_POST['primes'] ?? 0);
    $indemnites = floatval($formIndemnites);
    $retenuesFiscales = floatval($formRetenuesFiscales);
    $autresRetenues = floatval($_POST['autres_retenues'] ?? 0);
    $modePaiement = trim($_POST['mode_paiement'] ?? 'Virement bancaire (BGFI Bank)');
    $commentaires = trim($_POST['commentaires'] ?? '');

    $ownerCheck = $db->prepare("SELECT type_remuneration FROM employees WHERE id = ? AND user_id = ?");
    $ownerCheck->execute([$empId, (int)$_SESSION['user_id']]);
    $employeeType = $ownerCheck->fetchColumn();
    $manualCotisations = $_POST['cotisations_sociales'] ?? '0';
    $manualCotisationsValid = is_scalar($manualCotisations)
        && is_numeric($manualCotisations)
        && (float)$manualCotisations >= 0;

    if ($error === '' && ($empId <= 0 || !$employeeType || $tauxBase <= 0)) {
        $error = "Veuillez sélectionner un salarié avec un salaire valide.";
    } elseif ($error === '' && !$periodIsValid) {
        $error = "La période du bulletin est invalide.";
    } elseif ($error === '' && !$socialRulesConfigured && $employeeType !== 'journalier' && !$manualCotisationsValid) {
        $error = "Le montant manuel des cotisations doit être un nombre positif ou nul.";
    }

    if ($error === '') {
        $typeRemun = $employeeType;
        $cotisations = $typeRemun === 'journalier'
            ? 0
            : ($socialRulesConfigured
                ? calculateEmployeeSocialContributions($tauxBase, $payrollRules)
                : (float)$manualCotisations);

        try {
            $db->beginTransaction();
            $employeeLock = $db->prepare("SELECT type_remuneration FROM employees
                WHERE id = ? AND user_id = ? FOR UPDATE");
            $employeeLock->execute([$empId, (int)$_SESSION['user_id']]);
            $lockedEmployeeType = $employeeLock->fetchColumn();

            if (!$lockedEmployeeType || $lockedEmployeeType !== $typeRemun) {
                $error = "Le salarié sélectionné n’est plus disponible.";
            }

            $attendanceRecordIds = [];
            if ($error === '' && $typeRemun === 'journalier') {
                $existingPayslip = $db->prepare("SELECT p.id FROM payslips p
                    JOIN employees e ON e.id = p.employee_id
                    WHERE p.employee_id = ? AND e.user_id = ? AND p.period_year = ? AND p.period_month = ?
                    LIMIT 1 FOR UPDATE");
                $existingPayslip->execute([$empId, (int)$_SESSION['user_id'], $periodYear, $periodMonth]);
                if ($existingPayslip->fetchColumn()) {
                    $error = "Un bulletin existe déjà pour ce salarié et cette période.";
                } else {
                    $periodStart = sprintf('%04d-%02d-01', $periodYear, $periodMonth);
                    $periodEnd = date('Y-m-t', strtotime($periodStart));
                    $attendanceStmt = $db->prepare("SELECT id, attendance_status, validation_status, used_in_payslip_id
                        FROM attendance_records
                        WHERE user_id = ? AND employee_id = ? AND attendance_date BETWEEN ? AND ?
                        ORDER BY attendance_date FOR UPDATE");
                    $attendanceStmt->execute([(int)$_SESSION['user_id'], $empId, $periodStart, $periodEnd]);
                    $attendanceRows = $attendanceStmt->fetchAll();
                    $nbJours = 0;

                    foreach ($attendanceRows as $attendanceRow) {
                        if ($attendanceRow['validation_status'] !== 'validated') {
                            $error = "Des pointages de cette période sont encore en attente de validation RH.";
                            break;
                        }
                        if ($attendanceRow['used_in_payslip_id'] !== null) {
                            $error = "Un pointage de cette période a déjà été utilisé dans un bulletin.";
                            break;
                        }
                        $attendanceRecordIds[] = (int)$attendanceRow['id'];
                        if ($attendanceRow['attendance_status'] === 'present') {
                            $nbJours++;
                        }
                    }

                    if ($error === '' && $nbJours === 0) {
                        $error = "Aucun jour de présence validé n’est disponible pour cette période.";
                    }
                }
            }

            if ($error !== '') {
                $db->rollBack();
            } else {
                $salaireBaseCalcule = ($typeRemun === 'journalier') ? ($tauxBase * $nbJours) : $tauxBase;
                $salaireBrut = $salaireBaseCalcule + $primes + $indemnites;
                $totalDeductions = $cotisations + $retenuesFiscales + $autresRetenues;
                $salaireNet = max(0, $salaireBrut - $totalDeductions);
                $slipNumber = sprintf("FP-%04d%02d-%04d", $periodYear, $periodMonth, $empId);

                $check = $db->prepare("SELECT id FROM payslips WHERE slip_number = ?");
                $check->execute([$slipNumber]);
                if ($check->fetch()) {
                    $slipNumber .= '-' . substr(time(), -3);
                }

                $stmtInsert = $db->prepare("INSERT INTO payslips
                    (employee_id, slip_number, period_month, period_year, period_label, type_remuneration, taux_journalier_ou_base, nb_jours_travailles, salaire_brut, primes, indemnites, cotisations_sociales, retenues_fiscales, autres_retenues, salaire_net, mode_paiement, commentaires)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtInsert->execute([
                    $empId, $slipNumber, $periodMonth, $periodYear, $periodLabel, $typeRemun,
                    $tauxBase, $nbJours, $salaireBrut, $primes, $indemnites, $cotisations,
                    $retenuesFiscales, $autresRetenues, $salaireNet, $modePaiement, $commentaires
                ]);
                $newId = (int)$db->lastInsertId();

                if ($typeRemun === 'journalier') {
                    $placeholders = implode(',', array_fill(0, count($attendanceRecordIds), '?'));
                    $stmtLockAttendance = $db->prepare("UPDATE attendance_records
                        SET used_in_payslip_id = ?
                        WHERE user_id = ? AND employee_id = ? AND used_in_payslip_id IS NULL
                            AND id IN ($placeholders)");
                    $stmtLockAttendance->execute(array_merge(
                        [$newId, (int)$_SESSION['user_id'], $empId],
                        $attendanceRecordIds
                    ));
                    if ($stmtLockAttendance->rowCount() !== count($attendanceRecordIds)) {
                        throw new RuntimeException('Les pointages ont changé pendant la création du bulletin.');
                    }

                    $actorType = isset($_SESSION['team_member_id']) ? 'team' : 'owner';
                    $actorId = isset($_SESSION['team_member_id'])
                        ? (int)$_SESSION['team_member_id']
                        : (int)$_SESSION['user_id'];
                    $actorName = (string)($_SESSION['team_member_name'] ?? 'Compte entreprise');
                    $actorRole = (string)($_SESSION['team_role'] ?? 'owner');
                    $auditStmt = $db->prepare("INSERT INTO attendance_audit
                        (attendance_record_id, user_id, actor_type, actor_id, actor_name, actor_role, action, old_values, new_values)
                        VALUES (?, ?, ?, ?, ?, ?, 'linked_to_payslip', ?, ?)");
                    foreach ($attendanceRecordIds as $attendanceRecordId) {
                        $auditStmt->execute([
                            $attendanceRecordId,
                            (int)$_SESSION['user_id'],
                            $actorType,
                            $actorId,
                            $actorName,
                            $actorRole,
                            json_encode(['used_in_payslip_id' => null]),
                            json_encode(['used_in_payslip_id' => $newId]),
                        ]);
                    }
                }

                $db->commit();
                header("Location: view_payslip.php?id=" . $newId);
                exit;
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $error = "Erreur : " . $e->getMessage();
        }
    }
}

// Calcul automatique des cotisations gabonaises pour pré-remplissage
$baseEmp = $currentEmp ? floatval($currentEmp['salaire_base']) : 0;
$isJournalier = ($currentEmp && $currentEmp['type_remuneration'] === 'journalier');

$dailyAttendanceCount = 0;
$dailyPendingCount = 0;
$dailyPeriodLocked = false;
if ($isJournalier) {
    $periodStart = sprintf('%04d-%02d-01', $periodYear, $periodMonth);
    $periodEnd = date('Y-m-t', strtotime($periodStart));
    $stmtDailyAttendance = $db->prepare("SELECT id, attendance_status, validation_status, used_in_payslip_id
        FROM attendance_records
        WHERE user_id = ? AND employee_id = ? AND attendance_date BETWEEN ? AND ?");
    $stmtDailyAttendance->execute([(int)$_SESSION['user_id'], (int)$currentEmp['id'], $periodStart, $periodEnd]);
    foreach ($stmtDailyAttendance->fetchAll() as $dailyRecord) {
        if ($dailyRecord['validation_status'] === 'pending') {
            $dailyPendingCount++;
        } elseif ($dailyRecord['used_in_payslip_id'] === null && $dailyRecord['attendance_status'] === 'present') {
            $dailyAttendanceCount++;
        }
    }

    $stmtDailySlip = $db->prepare("SELECT p.id FROM payslips p
        JOIN employees e ON e.id = p.employee_id
        WHERE p.employee_id = ? AND e.user_id = ? AND p.period_year = ? AND p.period_month = ?
        LIMIT 1");
    $stmtDailySlip->execute([(int)$currentEmp['id'], (int)$_SESSION['user_id'], $periodYear, $periodMonth]);
    $dailyPeriodLocked = (bool)$stmtDailySlip->fetchColumn();
}

$cotisTotalEst = (!$isJournalier && $socialRulesConfigured)
    ? calculateEmployeeSocialContributions($baseEmp, $payrollRules)
    : 0;
$canIssuePayslip = !$isJournalier
    || (!$dailyPeriodLocked && $dailyPendingCount === 0 && $dailyAttendanceCount > 0);

$pageTitle = "Générer Bulletin";
include __DIR__ . '/includes/header.php';
?>

<div style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
    <div>
        <h2 style="font-size: 1.25rem; font-weight: 700; color: #ffffff;">Émission d'un Bulletin de Paie</h2>
        <p style="font-size: 0.82rem; color: var(--text-muted);">Cotisations sociales CNSS & CNAMGS calculées selon la législation gabonaise</p>
    </div>
    <a href="payslips.php" class="btn btn-secondary btn-sm">
        <i class="fa-solid fa-arrow-left"></i> Registre
    </a>
</div>

<?php if (!empty($error)): ?>
    <div style="background: rgba(239, 68, 68, 0.15); border: 1px solid #ef4444; color: #fca5a5; padding: 12px 16px; border-radius: var(--radius); margin-bottom: 20px;">
        <i class="fa-solid fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<div class="card-glass">
    <form method="POST" action="generate_payslip.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="action" value="save_payslip">
        <input type="hidden" id="pay_is_journalier" value="<?= $isJournalier ? '1' : '0' ?>">

        <div class="form-grid-3">
            <div class="form-group">
                <label class="form-label" for="employee_select">Salarié <span class="required">*</span></label>
                <select id="employee_select" name="employee_id" class="form-select" onchange="window.location.href='generate_payslip.php?employee_id=' + this.value + '&amp;period_month=' + document.getElementById('period_month').value + '&amp;period_year=' + document.getElementById('period_year').value;">
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= $emp['id'] ?>" <?= ($currentEmp && $currentEmp['id'] == $emp['id']) ? 'selected' : '' ?>>
                            [<?= htmlspecialchars($emp['matricule']) ?>] <?= htmlspecialchars($emp['nom'] . ' ' . $emp['prenom']) ?> (<?= htmlspecialchars($emp['poste']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label" for="period_month">Mois de Paie</label>
                <select id="period_month" name="period_month" class="form-select" onchange="window.location.href='generate_payslip.php?employee_id=' + document.getElementById('employee_select').value + '&amp;period_month=' + this.value + '&amp;period_year=' + document.getElementById('period_year').value;">
                    <?php
                    $months = [1=>'Janvier', 2=>'Février', 3=>'Mars', 4=>'Avril', 5=>'Mai', 6=>'Juin', 7=>'Juillet', 8=>'Août', 9=>'Septembre', 10=>'Octobre', 11=>'Novembre', 12=>'Décembre'];
                    foreach ($months as $k => $v):
                    ?>
                        <option value="<?= $k ?>" <?= ($periodMonth === $k) ? 'selected' : '' ?>><?= $v ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label" for="period_year">Année</label>
                <input type="number" id="period_year" name="period_year" class="form-control" min="2000" max="2100" value="<?= $periodYear ?>" onchange="window.location.href='generate_payslip.php?employee_id=' + document.getElementById('employee_select').value + '&amp;period_month=' + document.getElementById('period_month').value + '&amp;period_year=' + this.value;">
            </div>
        </div>

        <div class="form-grid-3">
            <div class="form-group">
                <label class="form-label" for="type_remuneration">Mode de Paie</label>
                <input type="text" id="type_remuneration" name="type_remuneration" class="form-control" value="<?= htmlspecialchars($currentEmp['type_remuneration'] ?? 'mensuel') ?>" readonly style="background: rgba(255,255,255,0.03);">
            </div>

            <div class="form-group">
                <label class="form-label" for="pay_base">Base (FCFA) <span class="required">*</span></label>
                <input type="number" step="1" id="pay_base" name="taux_journalier_ou_base" class="form-control" value="<?= intval($baseEmp) ?>" required>
            </div>

            <div class="form-group">
                <label class="form-label" for="pay_days">Jours Travaillés</label>
                <input type="number" step="<?= $isJournalier ? '1' : '0.5' ?>" id="pay_days" name="nb_jours_travailles" class="form-control" value="<?= $isJournalier ? $dailyAttendanceCount : '30' ?>" <?= $isJournalier ? 'readonly' : '' ?>>
                <?php if ($isJournalier): ?>
                    <small style="color:var(--text-muted);">
                        <?= $dailyAttendanceCount ?> jour(s) de présence validé(s) et non encore payé(s) pour cette période.
                        <?php if ($dailyPendingCount > 0): ?> <?= $dailyPendingCount ?> pointage(s) attendent la validation RH.<?php endif; ?>
                        <?php if ($dailyPeriodLocked): ?> Un bulletin existe déjà; cette période est verrouillée.<?php endif; ?>
                    </small>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-grid-2">
            <div class="form-group">
                <label class="form-label" for="pay_primes">Primes / Sursalaire (FCFA)</label>
                <input type="number" step="1" id="pay_primes" name="primes" class="form-control" value="0">
            </div>

            <div class="form-group">
                <label class="form-label" for="pay_indemnites">Indemnité de Transport (FCFA)</label>
                <input type="number" step="1" id="pay_indemnites" name="indemnites" class="form-control" value="<?= htmlspecialchars($formIndemnites) ?>">
            </div>
        </div>

        <div class="form-grid-2">
            <div class="form-group">
                <label class="form-label" for="pay_cotis">Cotisations sociales salariales (CNSS + CNAMGS)</label>
                <input type="number" step="1" id="pay_cotis" name="cotisations_sociales" class="form-control" value="<?= $cotisTotalEst ?>" <?= ($isJournalier || $socialRulesConfigured) ? 'readonly' : '' ?>
                    data-social-rules-configured="<?= $socialRulesConfigured ? '1' : '0' ?>"
                    data-cnss-rate="<?= htmlspecialchars((string)($payrollRules['cnss_employee_rate'] ?? '0')) ?>"
                    data-cnss-ceiling="<?= htmlspecialchars((string)($payrollRules['cnss_employee_ceiling'] ?? '')) ?>"
                    data-cnamgs-rate="<?= htmlspecialchars((string)($payrollRules['cnamgs_employee_rate'] ?? '0')) ?>"
                    data-cnamgs-ceiling="<?= htmlspecialchars((string)($payrollRules['cnamgs_employee_ceiling'] ?? '')) ?>">
                <?php if ($isJournalier): ?>
                    <small style="color: var(--text-muted);">Aucune cotisation sociale ne sera déduite pour une rémunération journalière.</small>
                <?php elseif ($socialRulesConfigured): ?>
                    <small style="color: var(--text-muted);">Montant calculé selon les paramètres enregistrés dans Configuration.</small>
                <?php else: ?>
                    <small style="color: var(--text-muted);">Taux non configurés : montant saisi manuellement. Configurez les taux vérifiés dans Configuration pour activer le calcul automatique.</small>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="pay_retenues">Retenues Fiscales Gabon (IRPP / TCS)</label>
                <input type="number" step="1" id="pay_retenues" name="retenues_fiscales" class="form-control" value="<?= htmlspecialchars($formRetenuesFiscales) ?>">
            </div>
        </div>

        <div class="form-group">
            <label class="form-label" for="mode_paiement">Mode de Règlement</label>
            <select id="mode_paiement" name="mode_paiement" class="form-select">
                <option value="Virement bancaire (BGFI Bank)" selected>Virement bancaire (BGFI Bank)</option>
                <option value="Virement bancaire (UBA Gabon)">Virement bancaire (UBA Gabon)</option>
                <option value="Virement bancaire (Bicig)">Virement bancaire (Bicig)</option>
                <option value="Chèque bancaire">Chèque bancaire</option>
                <option value="Espèces">Espèces (Reçu de caisse)</option>
            </select>
        </div>

        <!-- Calcul Net en Direct Simplifié -->
        <div style="background: rgba(136, 19, 55, 0.3); border: 1px solid rgba(225, 29, 72, 0.3); border-radius: var(--radius); padding: 14px 20px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <span style="font-size: 0.78rem; color: #fecdd3; text-transform: uppercase; font-weight: 700;">NET ESTIMÉ À PAYER :</span>
                <div style="font-size: 1.4rem; font-weight: 800; color: #ffffff;">
                    <span id="pay_net_preview">0</span> FCFA
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg" <?= $canIssuePayslip ? '' : 'disabled' ?>>
                <i class="fa-solid fa-print"></i> Émettre le Bulletin
            </button>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
