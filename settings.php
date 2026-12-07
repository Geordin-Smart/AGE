<?php
// settings.php - Configuration Entreprise Gabonaise & Sécurité
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/config/database.php';

$pageTitle = "Configuration";
$db = getDB();
$userId = $_SESSION['user_id'];

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    if ($_POST['action'] === 'update_company') {
        $company_name = trim($_POST['company_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email_contact = trim($_POST['email_contact'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $localisation = trim($_POST['localisation'] ?? '');
        $nif = trim($_POST['nif'] ?? '');
        $rccm = trim($_POST['rccm'] ?? '');
        $cnss_employer = trim($_POST['cnss_employer'] ?? '');
        $siret = "NIF $nif - RCCM $rccm";
        $currency = 'FCFA';

        if (empty($company_name)) {
            $error = "Le nom de l'entreprise est obligatoire.";
        } else {
            $stmt = $db->prepare("UPDATE users SET company_name = ?, phone = ?, email = ?, address = ?, localisation = ?, siret = ?, nif = ?, rccm = ?, cnss_employer = ?, currency = ? WHERE id = ?");
            if ($stmt->execute([$company_name, $phone, $email_contact, $address, $localisation, $siret, $nif, $rccm, $cnss_employer, $currency, $userId])) {
                $_SESSION['company_name'] = $company_name;
                $_SESSION['user_email'] = $email_contact;
                $success = "Informations de l'entreprise mises à jour avec succès.";
            } else {
                $error = "Erreur lors de la mise à jour.";
            }
        }
    }

    if ($_POST['action'] === 'update_payroll_rules') {
        requireValidCsrfToken();

        $rateFields = ['cnss_employee_rate', 'cnamgs_employee_rate'];
        $ceilingFields = ['cnss_employee_ceiling', 'cnamgs_employee_ceiling'];
        $payrollRules = [
            'cnss_employee_rate' => null,
            'cnss_employee_ceiling' => null,
            'cnamgs_employee_rate' => null,
            'cnamgs_employee_ceiling' => null,
        ];

        foreach (array_merge($rateFields, $ceilingFields) as $field) {
            $submittedValue = $_POST[$field] ?? '';
            if (!is_scalar($submittedValue)) {
                $error = "Vérifiez les taux et plafonds saisis.";
                break;
            }
            $value = trim((string)$submittedValue);
            if ($value === '') {
                $payrollRules[$field] = null;
                continue;
            }

            if (!is_numeric($value) || (float)$value < 0
                || (in_array($field, $rateFields, true) && (float)$value > 100)
                || (in_array($field, $ceilingFields, true) && (float)$value <= 0)) {
                $error = "Vérifiez les taux (de 0 à 100 %) et les plafonds (supérieurs à 0).";
                break;
            }

            $payrollRules[$field] = (float)$value;
        }

        $cnssRateSet = $payrollRules['cnss_employee_rate'] !== null;
        $cnamgsRateSet = $payrollRules['cnamgs_employee_rate'] !== null;
        if ($error === '' && $cnssRateSet !== $cnamgsRateSet) {
            $error = "Renseignez les deux taux ou laissez-les tous les deux vides.";
        }

        if ($error === '') {
            $stmt = $db->prepare("INSERT INTO payroll_settings
                (user_id, cnss_employee_rate, cnss_employee_ceiling, cnamgs_employee_rate, cnamgs_employee_ceiling)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    cnss_employee_rate = VALUES(cnss_employee_rate),
                    cnss_employee_ceiling = VALUES(cnss_employee_ceiling),
                    cnamgs_employee_rate = VALUES(cnamgs_employee_rate),
                    cnamgs_employee_ceiling = VALUES(cnamgs_employee_ceiling)");
            $stmt->execute([
                $userId,
                $payrollRules['cnss_employee_rate'],
                $payrollRules['cnss_employee_ceiling'],
                $payrollRules['cnamgs_employee_rate'],
                $payrollRules['cnamgs_employee_ceiling'],
            ]);
            $success = "Paramètres de cotisations enregistrés. Ils s'appliqueront aux nouveaux bulletins.";
        }
    }

    if ($_POST['action'] === 'update_security') {
        $login_email = trim($_POST['login_email'] ?? '');
        $new_password = trim($_POST['new_password'] ?? '');
        $confirm_password = trim($_POST['confirm_password'] ?? '');

        if (empty($login_email)) {
            $error = "L'adresse email ne peut être vide.";
        } else {
            $teamEmailCheck = $db->prepare("SELECT id FROM team_members WHERE email = ? LIMIT 1");
            $teamEmailCheck->execute([$login_email]);
            if ($teamEmailCheck->fetch()) {
                $error = "Cette adresse email est utilisée par un compte d’équipe.";
            }
        }

        if ($error === '' && !empty($new_password)) {
            if ($new_password !== $confirm_password) {
                $error = "Les mots de passe ne correspondent pas.";
            } elseif (strlen($new_password) < 6) {
                $error = "Le mot de passe doit comporter au moins 6 caractères.";
            } else {
                $hashed = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE users SET email = ?, password = ? WHERE id = ?");
                $stmt->execute([$login_email, $hashed, $userId]);
                $_SESSION['user_email'] = $login_email;
                $success = "Identifiants mis à jour avec succès.";
            }
        } elseif ($error === '') {
            $stmt = $db->prepare("UPDATE users SET email = ? WHERE id = ?");
            $stmt->execute([$login_email, $userId]);
            $_SESSION['user_email'] = $login_email;
            $success = "Email de connexion mis à jour.";
        }
    }
}

$stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);
$company = $stmt->fetch();
if (!$company) {
    $company = getCompanyConfig();
}

$stmt = $db->prepare("SELECT cnss_employee_rate, cnss_employee_ceiling, cnamgs_employee_rate, cnamgs_employee_ceiling
    FROM payroll_settings WHERE user_id = ?");
$stmt->execute([$userId]);
$payrollRules = $stmt->fetch() ?: [
    'cnss_employee_rate' => null,
    'cnss_employee_ceiling' => null,
    'cnamgs_employee_rate' => null,
    'cnamgs_employee_ceiling' => null,
];

include __DIR__ . '/includes/header.php';
?>

<div style="margin-bottom: 20px;">
    <h2 style="font-size: 1.25rem; font-weight: 700; color: #ffffff;">Configuration Entreprise & Identifiants</h2>
    <p style="font-size: 0.82rem; color: var(--text-muted);">Paramètres de l'entreprise gabonaise et accès sécurisé</p>
</div>

<?php if (!empty($success)): ?>
    <div style="background: rgba(16, 185, 129, 0.15); border: 1px solid #10b981; color: #6ee7b7; padding: 12px 16px; border-radius: var(--radius); margin-bottom: 20px;">
        <i class="fa-solid fa-check"></i> <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>

<?php if (!empty($error)): ?>
    <div style="background: rgba(239, 68, 68, 0.15); border: 1px solid #ef4444; color: #fca5a5; padding: 12px 16px; border-radius: var(--radius); margin-bottom: 20px;">
        <i class="fa-solid fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<div class="form-grid-2">

    <!-- Formulaire Entreprise Gabon -->
    <div class="card-glass">
        <div class="card-header-flex">
            <h3 class="card-title">
                <i class="fa-solid fa-building"></i> Informations Entreprise (Gabon)
            </h3>
        </div>

        <form method="POST" action="settings.php">
            <input type="hidden" name="action" value="update_company">

            <div class="form-group">
                <label class="form-label" for="company_name">Raison Sociale <span class="required">*</span></label>
                <input type="text" id="company_name" name="company_name" class="form-control" value="<?= htmlspecialchars($company['company_name'] ?? '') ?>" required>
            </div>

            <div class="form-grid-2">
                <div class="form-group">
                    <label class="form-label" for="phone">Téléphone</label>
                    <input type="text" id="phone" name="phone" class="form-control" value="<?= htmlspecialchars($company['phone'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="email_contact">Email Contact</label>
                    <input type="email" id="email_contact" name="email_contact" class="form-control" value="<?= htmlspecialchars($company['email'] ?? '') ?>" required>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="address">Adresse du Siège (Gabon)</label>
                <input type="text" id="address" name="address" class="form-control" value="<?= htmlspecialchars($company['address'] ?? '') ?>">
            </div>

            <div class="form-group">
                <label class="form-label" for="localisation">Localisation de l'entreprise</label>
                <input type="text" id="localisation" name="localisation" class="form-control" value="<?= htmlspecialchars($company['localisation'] ?? '') ?>" placeholder="Ex: Moanda, Libreville, Oyem..."><!-- Localisation affichée sur les documents -->
            </div>

            <div class="form-grid-3">
                <div class="form-group">
                    <label class="form-label" for="nif">NIF</label>
                    <input type="text" id="nif" name="nif" class="form-control" value="<?= htmlspecialchars($company['nif'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="rccm">RCCM</label>
                    <input type="text" id="rccm" name="rccm" class="form-control" value="<?= htmlspecialchars($company['rccm'] ?? '') ?>">
                </div>

                <div class="form-group">
                    <label class="form-label" for="cnss_employer">N° Employeur CNSS</label>
                    <input type="text" id="cnss_employer" name="cnss_employer" class="form-control" value="<?= htmlspecialchars($company['cnss_employer'] ?? '') ?>">
                </div>
            </div>

            <div style="text-align: right; margin-top: 10px;">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i> Enregistrer
                </button>
            </div>
        </form>
    </div>

    <!-- Formulaire Sécurité -->
    <div class="card-glass">
        <div class="card-header-flex">
            <h3 class="card-title">
                <i class="fa-solid fa-lock"></i> Identifiants de Connexion
            </h3>
        </div>

        <form method="POST" action="settings.php">
            <input type="hidden" name="action" value="update_security">

            <div class="form-group">
                <label class="form-label" for="login_email">Email de Connexion <span class="required">*</span></label>
                <input type="email" id="login_email" name="login_email" class="form-control" value="<?= htmlspecialchars($company['email'] ?? '') ?>" required>
            </div>

            <div class="form-group">
                <label class="form-label" for="new_password">Nouveau Mot de Passe</label>
                <input type="password" id="new_password" name="new_password" class="form-control" placeholder="Laisser vide si inchangé">
            </div>

            <div class="form-group">
                <label class="form-label" for="confirm_password">Confirmation</label>
                <input type="password" id="confirm_password" name="confirm_password" class="form-control" placeholder="Confirmer le mot de passe">
            </div>

            <div style="text-align: right; margin-top: 10px;">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-key"></i> Mettre à jour
                </button>
            </div>
        </form>
    </div>

</div>

<div class="card-glass" style="margin-top: 20px;">
    <div class="card-header-flex">
        <h3 class="card-title">
            <i class="fa-solid fa-calculator"></i> Paramètres des cotisations salariales
        </h3>
    </div>
    <p style="font-size: 0.82rem; color: var(--text-muted); margin-bottom: 16px;">
        Saisissez les taux et plafonds vérifiés applicables à votre entreprise. Les champs laissés vides ne sont pas configurés; aucune valeur réglementaire n'est présupposée. Le calcul porte sur la base de rémunération saisie, hors primes et indemnités. Les changements concernent les nouveaux bulletins, pas ceux déjà émis.
    </p>
    <form method="POST" action="settings.php">
        <input type="hidden" name="action" value="update_payroll_rules">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">

        <div class="form-grid-2">
            <div class="form-group">
                <label class="form-label" for="cnss_employee_rate">Taux salarial CNSS (%)</label>
                <input type="number" step="0.001" min="0" max="100" id="cnss_employee_rate" name="cnss_employee_rate" class="form-control" value="<?= htmlspecialchars((string)($payrollRules['cnss_employee_rate'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="cnss_employee_ceiling">Plafond de l'assiette CNSS (FCFA)</label>
                <input type="number" step="0.01" min="0.01" id="cnss_employee_ceiling" name="cnss_employee_ceiling" class="form-control" value="<?= htmlspecialchars((string)($payrollRules['cnss_employee_ceiling'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="cnamgs_employee_rate">Taux salarial CNAMGS (%)</label>
                <input type="number" step="0.001" min="0" max="100" id="cnamgs_employee_rate" name="cnamgs_employee_rate" class="form-control" value="<?= htmlspecialchars((string)($payrollRules['cnamgs_employee_rate'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="cnamgs_employee_ceiling">Plafond de l'assiette CNAMGS (FCFA)</label>
                <input type="number" step="0.01" min="0.01" id="cnamgs_employee_ceiling" name="cnamgs_employee_ceiling" class="form-control" value="<?= htmlspecialchars((string)($payrollRules['cnamgs_employee_ceiling'] ?? '')) ?>">
            </div>
        </div>

        <div style="text-align: right; margin-top: 10px;">
            <button type="submit" class="btn btn-primary">
                <i class="fa-solid fa-floppy-disk"></i> Enregistrer les cotisations
            </button>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
