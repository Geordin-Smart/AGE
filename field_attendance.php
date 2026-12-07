<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/config/database.php';

$db = getDB();
$userId = (int)$_SESSION['user_id'];
$teamRole = $_SESSION['team_role'] ?? 'owner';
$canEnter = !isset($_SESSION['team_member_id']) || $teamRole === 'site_manager';
$canValidate = !isset($_SESSION['team_member_id']) || $teamRole === 'hr';
$pageTitle = 'Pointage Terrain';
$success = '';
$error = '';

$actor = isset($_SESSION['team_member_id'])
    ? [
        'type' => 'team',
        'id' => (int)$_SESSION['team_member_id'],
        'name' => (string)$_SESSION['team_member_name'],
        'role' => (string)$teamRole,
    ]
    : [
        'type' => 'owner',
        'id' => $userId,
        'name' => 'Compte entreprise',
        'role' => 'owner',
    ];

$requestedDate = $_POST['attendance_date'] ?? $_GET['date'] ?? date('Y-m-d');
$dateObject = is_string($requestedDate) ? DateTime::createFromFormat('!Y-m-d', $requestedDate) : false;
$dateValid = $dateObject && $dateObject->format('Y-m-d') === $requestedDate && $requestedDate <= date('Y-m-d');
$attendanceDate = $dateValid ? $requestedDate : date('Y-m-d');
$periodYear = (int)substr($attendanceDate, 0, 4);
$periodMonth = (int)substr($attendanceDate, 5, 2);

$stmtEmployees = $db->prepare("SELECT id, matricule, nom, prenom, date_embauche
    FROM employees
    WHERE user_id = ? AND statut = 'actif' AND type_remuneration = 'journalier' AND date_embauche <= ?
    ORDER BY nom, prenom, id");
$stmtEmployees->execute([$userId, $attendanceDate]);
$employees = $stmtEmployees->fetchAll();

$recordAudit = function (int $recordId, string $action, ?array $oldValues, array $newValues) use ($db, $userId, $actor): void {
    $stmt = $db->prepare("INSERT INTO attendance_audit
        (attendance_record_id, user_id, actor_type, actor_id, actor_name, actor_role, action, old_values, new_values)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $recordId,
        $userId,
        $actor['type'],
        $actor['id'],
        $actor['name'],
        $actor['role'],
        $action,
        $oldValues === null ? null : json_encode($oldValues, JSON_UNESCAPED_UNICODE),
        json_encode($newValues, JSON_UNESCAPED_UNICODE),
    ]);
};

if (!$dateValid) {
    $error = 'Choisissez une date valide qui n’est pas dans le futur.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === '') {
    requireValidCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_day' && $canEnter) {
        $statuses = $_POST['attendance_status'] ?? null;
        if (!is_array($statuses)) {
            $error = 'Sélectionnez la présence ou l’absence de chaque salarié.';
        } else {
            $changedCount = 0;
            try {
                $db->beginTransaction();
                $lockEmployees = $db->prepare("SELECT id FROM employees
                    WHERE user_id = ? AND statut = 'actif' AND type_remuneration = 'journalier' AND date_embauche <= ?
                    ORDER BY id FOR UPDATE");
                $lockEmployees->execute([$userId, $attendanceDate]);
                $lockEmployees->fetchAll(PDO::FETCH_COLUMN);

                foreach ($employees as $employee) {
                    $employeeId = (int)$employee['id'];
                    $payrollCheck = $db->prepare("SELECT p.id FROM payslips p
                        JOIN employees e ON e.id = p.employee_id
                        WHERE p.employee_id = ? AND e.user_id = ? AND p.type_remuneration = 'journalier'
                            AND p.period_year = ? AND p.period_month = ? LIMIT 1");
                    $payrollCheck->execute([$employeeId, $userId, $periodYear, $periodMonth]);
                    if ($payrollCheck->fetchColumn()) {
                        continue;
                    }

                    $status = $statuses[$employeeId] ?? null;
                    if (!in_array($status, ['present', 'absent'], true)) {
                        $error = 'Un statut de présence ou d’absence manque pour un salarié.';
                        break;
                    }

                    $stmtExisting = $db->prepare("SELECT * FROM attendance_records
                        WHERE user_id = ? AND employee_id = ? AND attendance_date = ? FOR UPDATE");
                    $stmtExisting->execute([$userId, $employeeId, $attendanceDate]);
                    $existing = $stmtExisting->fetch();

                    if ($existing && $existing['used_in_payslip_id'] !== null) {
                        continue;
                    }
                    if ($existing && $existing['attendance_status'] === $status) {
                        continue;
                    }

                    if ($existing) {
                        $stmtUpdate = $db->prepare("UPDATE attendance_records
                            SET attendance_status = ?, validation_status = 'pending',
                                updated_by_type = ?, updated_by_id = ?, updated_by_name = ?,
                                validated_by_type = NULL, validated_by_id = NULL,
                                validated_by_name = NULL, validated_at = NULL
                            WHERE id = ? AND used_in_payslip_id IS NULL");
                        $stmtUpdate->execute([
                            $status, $actor['type'], $actor['id'], $actor['name'], $existing['id']
                        ]);
                        if ($stmtUpdate->rowCount() > 0) {
                            $recordAudit((int)$existing['id'], 'updated', [
                                'attendance_status' => $existing['attendance_status'],
                                'validation_status' => $existing['validation_status'],
                            ], [
                                'attendance_status' => $status,
                                'validation_status' => 'pending',
                            ]);
                            $changedCount++;
                        }
                    } else {
                        $stmtInsert = $db->prepare("INSERT INTO attendance_records
                            (user_id, employee_id, attendance_date, attendance_status,
                             created_by_type, created_by_id, created_by_name,
                             updated_by_type, updated_by_id, updated_by_name)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmtInsert->execute([
                            $userId, $employeeId, $attendanceDate, $status,
                            $actor['type'], $actor['id'], $actor['name'],
                            $actor['type'], $actor['id'], $actor['name'],
                        ]);
                        $recordId = (int)$db->lastInsertId();
                        $recordAudit($recordId, 'created', null, [
                            'attendance_status' => $status,
                            'validation_status' => 'pending',
                        ]);
                        $changedCount++;
                    }
                }

                if ($error !== '') {
                    $db->rollBack();
                } else {
                    $db->commit();
                    $success = $changedCount > 0
                        ? $changedCount . ' pointage(s) enregistré(s). Les modifications d’un pointage validé le remettent en attente de validation RH.'
                        : 'Aucune modification à enregistrer.';
                }
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'validate_day' && $canValidate) {
        $validatedCount = 0;
        try {
            $db->beginTransaction();
            $lockEmployees = $db->prepare("SELECT id FROM employees
                WHERE user_id = ? AND statut = 'actif' AND type_remuneration = 'journalier' AND date_embauche <= ?
                    AND NOT EXISTS (
                        SELECT 1 FROM payslips p
                        WHERE p.employee_id = employees.id AND p.type_remuneration = 'journalier'
                            AND p.period_year = ? AND p.period_month = ?
                    )
                ORDER BY id FOR UPDATE");
            $lockEmployees->execute([$userId, $attendanceDate, $periodYear, $periodMonth]);
            $eligibleIds = array_map('intval', $lockEmployees->fetchAll(PDO::FETCH_COLUMN));

            $stmtDay = $db->prepare("SELECT ar.* FROM attendance_records ar
                JOIN employees e ON e.id = ar.employee_id
                WHERE ar.user_id = ? AND e.user_id = ? AND e.type_remuneration = 'journalier'
                    AND ar.attendance_date = ?
                ORDER BY ar.employee_id FOR UPDATE");
            $stmtDay->execute([$userId, $userId, $attendanceDate]);
            $dayRecords = $stmtDay->fetchAll();
            $recordEmployeeIds = array_map('intval', array_column($dayRecords, 'employee_id'));

            if (array_diff($eligibleIds, $recordEmployeeIds)) {
                $error = 'La validation est impossible : saisissez un pointage pour chaque salarié journalier actif embauché à cette date.';
            } else {
                foreach ($dayRecords as $record) {
                    if ($record['validation_status'] === 'validated') {
                        continue;
                    }
                    if ($record['used_in_payslip_id'] !== null) {
                        $error = 'Un pointage déjà utilisé dans un bulletin ne peut pas être modifié.';
                        break;
                    }

                    $stmtUpdate = $db->prepare("UPDATE attendance_records
                        SET validation_status = 'validated', validated_by_type = ?,
                            validated_by_id = ?, validated_by_name = ?, validated_at = NOW(),
                            updated_by_type = ?, updated_by_id = ?, updated_by_name = ?
                        WHERE id = ? AND used_in_payslip_id IS NULL");
                    $stmtUpdate->execute([
                        $actor['type'], $actor['id'], $actor['name'],
                        $actor['type'], $actor['id'], $actor['name'], $record['id'],
                    ]);
                    if ($stmtUpdate->rowCount() > 0) {
                        $recordAudit((int)$record['id'], 'validated', [
                            'attendance_status' => $record['attendance_status'],
                            'validation_status' => $record['validation_status'],
                        ], [
                            'attendance_status' => $record['attendance_status'],
                            'validation_status' => 'validated',
                        ]);
                        $validatedCount++;
                    }
                }
            }

            if ($error !== '') {
                $db->rollBack();
            } else {
                $db->commit();
                $success = $validatedCount . ' pointage(s) validé(s) pour le ' . date('d/m/Y', strtotime($attendanceDate)) . '.';
            }
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    } else {
        http_response_code(403);
        exit('Action non autorisée.');
    }
}

$stmtRecords = $db->prepare("SELECT ar.*, e.matricule, e.nom, e.prenom, p.slip_number
    FROM attendance_records ar
    JOIN employees e ON e.id = ar.employee_id
    LEFT JOIN payslips p ON p.id = ar.used_in_payslip_id
    WHERE ar.user_id = ? AND e.user_id = ? AND e.type_remuneration = 'journalier'
        AND ar.attendance_date = ?
    ORDER BY e.nom, e.prenom");
$stmtRecords->execute([$userId, $userId, $attendanceDate]);
$records = $stmtRecords->fetchAll();
$recordsByEmployee = [];
$recordIds = [];
$presentCount = 0;
$pendingCount = 0;
foreach ($records as $record) {
    $recordsByEmployee[(int)$record['employee_id']] = $record;
    $recordIds[] = (int)$record['id'];
    if ($record['attendance_status'] === 'present') {
        $presentCount++;
    }
    if ($record['validation_status'] === 'pending') {
        $pendingCount++;
    }
}

$auditByRecord = [];
if ($recordIds) {
    $placeholders = implode(',', array_fill(0, count($recordIds), '?'));
    $stmtAudit = $db->prepare("SELECT attendance_record_id, actor_name, actor_role, action, old_values, new_values, created_at
        FROM attendance_audit
        WHERE user_id = ? AND attendance_record_id IN ($placeholders)
        ORDER BY id DESC");
    $stmtAudit->execute(array_merge([$userId], $recordIds));
    foreach ($stmtAudit->fetchAll() as $audit) {
        $auditByRecord[(int)$audit['attendance_record_id']][] = $audit;
    }
}

$paidEmployeeIds = [];
$stmtPaid = $db->prepare("SELECT p.employee_id, p.id, p.slip_number FROM payslips p
    JOIN employees e ON e.id = p.employee_id
    WHERE e.user_id = ? AND p.type_remuneration = 'journalier'
        AND p.period_year = ? AND p.period_month = ?");
$stmtPaid->execute([$userId, $periodYear, $periodMonth]);
foreach ($stmtPaid->fetchAll() as $paidSlip) {
    $paidEmployeeIds[(int)$paidSlip['employee_id']] = [
        'id' => (int)$paidSlip['id'],
        'slip_number' => $paidSlip['slip_number'],
    ];
}
$writableEmployeeCount = 0;
foreach ($employees as $employee) {
    $employeeId = (int)$employee['id'];
    $record = $recordsByEmployee[$employeeId] ?? null;
    if (!isset($paidEmployeeIds[$employeeId]) && (!$record || $record['used_in_payslip_id'] === null)) {
        $writableEmployeeCount++;
    }
}
$showEntryForm = $canEnter && $writableEmployeeCount > 0;

include __DIR__ . '/includes/header.php';
?>

<div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:20px;">
    <div>
        <h2 style="font-size:1.25rem; font-weight:700; color:#fff;">Pointage Terrain</h2>
        <p style="font-size:0.82rem; color:var(--text-muted);">Saisissez la présence journalière; les pointages validés alimentent la paie des journaliers.</p>
    </div>
    <form method="GET" action="field_attendance.php" style="display:flex; gap:8px; align-items:end;">
        <div class="form-group" style="margin:0;">
            <label class="form-label" for="attendance_date">Date du chantier</label>
            <input class="form-control" type="date" id="attendance_date" name="date" value="<?= htmlspecialchars($attendanceDate) ?>" max="<?= date('Y-m-d') ?>" required>
        </div>
        <button class="btn btn-secondary" type="submit">Afficher</button>
    </form>
</div>

<?php if ($success !== ''): ?>
    <div style="background:rgba(16,185,129,.15); border:1px solid #10b981; color:#6ee7b7; padding:12px 16px; border-radius:var(--radius); margin-bottom:20px;">
        <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div style="background:rgba(239,68,68,.15); border:1px solid #ef4444; color:#fca5a5; padding:12px 16px; border-radius:var(--radius); margin-bottom:20px;">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<div class="metrics-grid">
    <div class="metric-card"><div class="metric-label">Présences saisies</div><div class="metric-value"><?= $presentCount ?></div></div>
    <div class="metric-card"><div class="metric-label">Pointages en attente RH</div><div class="metric-value"><?= $pendingCount ?></div></div>
    <div class="metric-card"><div class="metric-label">Journaliers attendus</div><div class="metric-value"><?= count($employees) ?></div></div>
</div>

<div class="card-glass">
    <div class="card-header-flex">
        <h3 class="card-title">Présences du <?= date('d/m/Y', strtotime($attendanceDate)) ?></h3>
        <?php if ($canValidate && $pendingCount > 0): ?>
            <form method="POST" action="field_attendance.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                <input type="hidden" name="attendance_date" value="<?= htmlspecialchars($attendanceDate) ?>">
                <input type="hidden" name="action" value="validate_day">
                <button type="submit" class="btn btn-primary btn-sm">Valider la journée</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($showEntryForm): ?>
        <form method="POST" action="field_attendance.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
            <input type="hidden" name="attendance_date" value="<?= htmlspecialchars($attendanceDate) ?>">
            <input type="hidden" name="action" value="save_day">
    <?php endif; ?>

    <div class="table-responsive">
        <table class="table-custom">
            <thead>
                <tr><th>Salarié</th><th>Présence</th><th>Validation RH</th><th>Bulletin</th><th>Historique</th></tr>
            </thead>
            <tbody>
                <?php if (!$employees): ?>
                    <tr><td colspan="5" style="text-align:center; color:var(--text-muted);">Aucun salarié journalier actif à pointer pour cette date.</td></tr>
                <?php else: ?>
                    <?php foreach ($employees as $employee):
                        $employeeId = (int)$employee['id'];
                        $record = $recordsByEmployee[$employeeId] ?? null;
                        $periodPaid = isset($paidEmployeeIds[$employeeId]);
                        $locked = $periodPaid || ($record && $record['used_in_payslip_id'] !== null);
                        $status = $record['attendance_status'] ?? '';
                    ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($employee['nom'] . ' ' . $employee['prenom']) ?></strong><br><small><?= htmlspecialchars($employee['matricule']) ?></small></td>
                            <td>
                                <?php if ($showEntryForm): ?>
                                    <select class="form-select" name="attendance_status[<?= $employeeId ?>]" required <?= $locked ? 'disabled' : '' ?>>
                                        <option value="" <?= $status === '' ? 'selected' : '' ?>>À pointer</option>
                                        <option value="present" <?= $status === 'present' ? 'selected' : '' ?>>Présent — 1 jour</option>
                                        <option value="absent" <?= $status === 'absent' ? 'selected' : '' ?>>Absent — 0 jour</option>
                                    </select>
                                    <?php if ($locked): ?><small>Bulletin émis, période verrouillée.</small><?php endif; ?>
                                <?php else: ?>
                                    <?= $status === 'present' ? 'Présent — 1 jour' : ($status === 'absent' ? 'Absent — 0 jour' : 'Non pointé') ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$record): ?>
                                    Non saisi
                                <?php elseif ($record['validation_status'] === 'validated'): ?>
                                    Validé par <?= htmlspecialchars($record['validated_by_name'] ?? '') ?>
                                <?php else: ?>
                                    En attente
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($locked): ?>
                                    Verrouillé
                                    <?php if ($record && !empty($record['slip_number'])): ?>
                                        <br><small><?= htmlspecialchars($record['slip_number']) ?></small>
                                    <?php elseif ($periodPaid): ?>
                                        <br><small><?= htmlspecialchars($paidEmployeeIds[$employeeId]['slip_number']) ?></small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    Ouvert
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($record && !empty($auditByRecord[(int)$record['id']])): ?>
                                    <details>
                                        <summary><?= count($auditByRecord[(int)$record['id']]) ?> événement(s)</summary>
                                        <?php foreach ($auditByRecord[(int)$record['id']] as $audit): ?>
                                            <?php
                                            $actionLabels = [
                                                'created' => 'Saisi',
                                                'updated' => 'Modifié',
                                                'validated' => 'Validé',
                                                'linked_to_payslip' => 'Lié au bulletin',
                                            ];
                                            $roleLabels = [
                                                'owner' => 'Compte entreprise',
                                                'site_manager' => 'Responsable terrain',
                                                'hr' => 'RH',
                                            ];
                                            $oldValues = $audit['old_values'] ? json_decode($audit['old_values'], true) : [];
                                            $newValues = json_decode($audit['new_values'], true) ?: [];
                                            $oldStatus = $oldValues['attendance_status'] ?? '';
                                            $newStatus = $newValues['attendance_status'] ?? '';
                                            ?>
                                            <div style="font-size:.72rem; color:var(--text-muted); margin-top:5px;">
                                                <?= htmlspecialchars($actionLabels[$audit['action']] ?? $audit['action']) ?>
                                                par <?= htmlspecialchars($audit['actor_name']) ?>
                                                (<?= htmlspecialchars($roleLabels[$audit['actor_role']] ?? $audit['actor_role']) ?>),
                                                <?= date('d/m/Y H:i', strtotime($audit['created_at'])) ?>
                                                <?php if ($oldStatus !== '' && $newStatus !== '' && $oldStatus !== $newStatus): ?>
                                                    — <?= $oldStatus === 'present' ? 'Présent' : 'Absent' ?> → <?= $newStatus === 'present' ? 'Présent' : 'Absent' ?>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </details>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($canEnter): ?>
        <div style="text-align:right; margin-top:16px;">
            <button type="submit" class="btn btn-primary">Enregistrer les pointages</button>
        </div>
        </form>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
