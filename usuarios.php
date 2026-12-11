<?php
declare(strict_types=1);

/** Usuários do CRM (somente admin): criar, trocar senha, ativar e desativar. */
require_once __DIR__ . '/_layout.php';

$user = nc_boot();
if (!nc_is_admin($user)) {
    http_response_code(403);
    exit('Acesso restrito ao administrador.');
}
$pdo = db();
$roles = ['comercial' => 'Comercial', 'suporte' => 'Suporte', 'gestor' => 'Gestor', 'leitura' => 'Leitura', 'admin' => 'Administrador'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    nc_require_post();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $name = trim((string)($_POST['name'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = (string)($_POST['password'] ?? '');
            $role = (string)($_POST['role'] ?? 'comercial');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                throw new RuntimeException('Informe nome, e-mail válido e senha com pelo menos 10 caracteres.');
            }
            if (!isset($roles[$role])) {
                throw new RuntimeException('Perfil inválido.');
            }
            $q = $pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
            $q->execute([$email]);
            if ($q->fetchColumn()) {
                throw new RuntimeException('Já existe um usuário com este e-mail.');
            }
            $pdo->prepare('INSERT INTO users(name,email,password_hash,role,active) VALUES(?,?,?,?,1)')
                ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
            audit($pdo, (int)$user['id'], 'create', 'user', (int)$pdo->lastInsertId(), ['role' => $role]);
            flash('success', 'Usuário criado.');
        } elseif ($action === 'toggle') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === (int)$user['id']) {
                throw new RuntimeException('Sua própria conta não pode ser desativada nesta tela.');
            }
            $pdo->prepare('UPDATE users SET active=IF(active=1,0,1) WHERE id=?')->execute([$id]);
            audit($pdo, (int)$user['id'], 'toggle_active', 'user', $id);
            flash('success', 'Status do usuário atualizado.');
        } elseif ($action === 'password') {
            $id = (int)($_POST['id'] ?? 0);
            $password = (string)($_POST['new_password'] ?? '');
            if (strlen($password) < 10) {
                throw new RuntimeException('A nova senha deve ter pelo menos 10 caracteres.');
            }
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            audit($pdo, (int)$user['id'], 'reset_password', 'user', $id);
            flash('success', 'Senha alterada pelo administrador.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect(nc_url('usuarios.php'));
}

$rows = $pdo->query('SELECT id,name,email,role,active,last_login_at FROM users ORDER BY name')->fetchAll();

nc_header('Usuários', 'usuarios');
nc_page_header(count($rows) . ' contas cadastradas', 'Usuários');
?>
<section class="nc-card nc-section">
    <h2 class="nc-card-title">Cadastrar acesso</h2>
    <form class="nc-form" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="nc-field-grid">
            <div class="nc-field"><label for="u-name">Nome</label><input class="nc-input" id="u-name" name="name" required maxlength="150" autocomplete="off"></div>
            <div class="nc-field"><label for="u-email">E-mail</label><input class="nc-input" id="u-email" type="email" name="email" required maxlength="190" autocomplete="off"></div>
            <div class="nc-field"><label for="u-role">Perfil</label>
                <select class="nc-input" id="u-role" name="role"><?php foreach ($roles as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
            </div>
            <div class="nc-field"><label for="u-pass">Senha inicial</label><input class="nc-input" id="u-pass" type="password" name="password" minlength="10" required autocomplete="new-password"></div>
        </div>
        <p class="nc-help">Comercial vê só o que é dele; gestor e administrador veem tudo; leitura só consulta.</p>
        <div class="nc-form-actions"><button class="nc-btn nc-btn-primary" type="submit">Criar usuário</button></div>
    </form>
</section>

<div class="nc-table-wrap">
    <table class="nc-table">
        <thead><tr><th>Nome</th><th>E-mail</th><th>Perfil</th><th>Status</th><th>Último acesso</th><th>Administração</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><strong><?= e((string)$r['name']) ?></strong></td>
                <td><?= e((string)$r['email']) ?></td>
                <td><?= e($roles[$r['role']] ?? (string)$r['role']) ?></td>
                <td><?= nc_badge((int)$r['active'] ? 'Ativo' : 'Inativo', (int)$r['active'] ? 'success' : 'danger') ?></td>
                <td><?= $r['last_login_at'] ? e(date('d/m/Y H:i', (int)strtotime((string)$r['last_login_at']))) : '—' ?></td>
                <td>
                    <form class="nc-inline-fields nc-row-form" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="password">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <label class="nc-sr-only" for="np-<?= (int)$r['id'] ?>">Nova senha de <?= e((string)$r['name']) ?></label>
                        <input class="nc-input" id="np-<?= (int)$r['id'] ?>" type="password" name="new_password" minlength="10" placeholder="Nova senha" required autocomplete="new-password">
                        <button class="nc-btn nc-btn-secondary" type="submit">Trocar senha</button>
                    </form>
                    <?php if ((int)$r['id'] !== (int)$user['id']): ?>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="nc-btn <?= (int)$r['active'] ? 'nc-btn-danger-outline' : 'nc-btn-secondary' ?>" type="submit"><?= (int)$r['active'] ? 'Desativar' : 'Ativar' ?></button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php nc_footer();
