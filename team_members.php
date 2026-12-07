<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/config/database.php';

$db = getDB();
$userId = (int)$_SESSION['user_id'];
$pageTitle = 'Comptes d’équipe';
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrfToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_member') {
        $nameInput = $_POST['name'] ?? '';
        $emailInput = $_POST['email'] ?? '';
        $passwordInput = $_POST['password'] ?? '';
        $name = is_string($nameInput) ? trim($nameInput) : '';
        $email = is_string($emailInput) ? trim($emailInput) : '';
        $password = is_string($passwordInput) ? trim($passwordInput) : '';
        $role = $_POST['role'] ?? '';

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8
            || !in_array($role, ['site_manager', 'hr'], true)) {
            $error = 'Renseignez un nom, un email valide, un mot de passe d’au moins 8 caractères et un rôle.';
        } else {
            $ownerEmail = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $ownerEmail->execute([$email]);
            $memberEmail = $db->prepare("SELECT id FROM team_members WHERE email = ? LIMIT 1");
            $memberEmail->execute([$email]);

            if ($ownerEmail->fetch() || $memberEmail->fetch()) {
                $error = 'Cette adresse email est déjà utilisée.';
            } else {
                $insert = $db->prepare("INSERT INTO team_members (user_id, name, email, password, role)
                    VALUES (?, ?, ?, ?, ?)");
                $insert->execute([$userId, $name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
                $success = 'Le compte d’équipe a été créé.';
            }
        }
    } elseif ($action === 'toggle_member') {
        $memberId = (int)($_POST['member_id'] ?? 0);
        $stmt = $db->prepare("UPDATE team_members SET is_active = IF(is_active = 1, 0, 1)
            WHERE id = ? AND user_id = ?");
        $stmt->execute([$memberId, $userId]);
        $success = $stmt->rowCount() > 0
            ? 'Le statut du compte a été modifié.'
            : 'Compte d’équipe introuvable.';
    } else {
        http_response_code(400);
        exit('Action invalide.');
    }
}

$stmt = $db->prepare("SELECT id, name, email, role, is_active, created_at
    FROM team_members WHERE user_id = ? ORDER BY name, id");
$stmt->execute([$userId]);
$teamMembers = $stmt->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div style="margin-bottom: 20px;">
    <h2 style="font-size: 1.25rem; font-weight: 700; color: #ffffff;">Comptes Responsable terrain et RH</h2>
    <p style="font-size: 0.82rem; color: var(--text-muted);">Créez des accès séparés. Le responsable saisit les pointages; le rôle RH les valide et peut émettre les bulletins.</p>
</div>

<?php if ($success !== ''): ?>
    <div style="background: rgba(16, 185, 129, 0.15); border: 1px solid #10b981; color: #6ee7b7; padding: 12px 16px; border-radius: var(--radius); margin-bottom: 20px;">
        <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div style="background: rgba(239, 68, 68, 0.15); border: 1px solid #ef4444; color: #fca5a5; padding: 12px 16px; border-radius: var(--radius); margin-bottom: 20px;">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<div class="card-glass" style="margin-bottom: 20px;">
    <div class="card-header-flex">
        <h3 class="card-title"><i class="fa-solid fa-user-plus"></i> Créer un compte</h3>
    </div>
    <form method="POST" action="team_members.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
        <input type="hidden" name="action" value="create_member">
        <div class="form-grid-2">
            <div class="form-group">
                <label class="form-label" for="member_name">Nom complet</label>
                <input class="form-control" id="member_name" name="name" maxlength="150" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="member_email">Email de connexion</label>
                <input class="form-control" type="email" id="member_email" name="email" maxlength="191" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="member_password">Mot de passe temporaire (8 caractères minimum)</label>
                <input class="form-control" type="password" id="member_password" name="password" minlength="8" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="member_role">Rôle</label>
                <select class="form-select" id="member_role" name="role" required>
                    <option value="site_manager">Responsable terrain — saisie des pointages</option>
                    <option value="hr">RH — validation et paie</option>
                </select>
            </div>
        </div>
        <div style="text-align: right;">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Créer le compte</button>
        </div>
    </form>
</div>

<div class="card-glass">
    <div class="card-header-flex">
        <h3 class="card-title"><i class="fa-solid fa-users"></i> Comptes existants</h3>
    </div>
    <div class="table-responsive">
        <table class="table-custom">
            <thead>
                <tr><th>Nom</th><th>Email</th><th>Rôle</th><th>État</th><th>Créé le</th><th></th></tr>
            </thead>
            <tbody>
                <?php if (!$teamMembers): ?>
                    <tr><td colspan="6" style="text-align:center; color:var(--text-muted);">Aucun compte d’équipe pour le moment.</td></tr>
                <?php else: ?>
                    <?php foreach ($teamMembers as $member): ?>
                        <tr>
                            <td><?= htmlspecialchars($member['name']) ?></td>
                            <td><?= htmlspecialchars($member['email']) ?></td>
                            <td><?= $member['role'] === 'hr' ? 'RH' : 'Responsable terrain' ?></td>
                            <td><?= (int)$member['is_active'] === 1 ? 'Actif' : 'Désactivé' ?></td>
                            <td><?= date('d/m/Y', strtotime($member['created_at'])) ?></td>
                            <td>
                                <form method="POST" action="team_members.php">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="toggle_member">
                                    <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm">
                                        <?= (int)$member['is_active'] === 1 ? 'Désactiver' : 'Réactiver' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
