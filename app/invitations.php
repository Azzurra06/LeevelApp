<?php
declare(strict_types=1);
// Invitations : lien à usage unique (7 jours), jeton aléatoire dont seul le hachage SHA-256 est stocké.

const INVITE_DAYS = 7;

function absolute_url(string $route, array $params = []): string
{
    $scheme = is_https() || config('env') === 'prod' ? 'https' : 'http';
    $host = preg_replace('/[^a-z0-9.:-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return $scheme . '://' . $host . url($route, $params);
}

/** Crée une invitation et renvoie le jeton en clair (affiché/envoyé une seule fois). */
function create_invitation(int $familyId, int $studentId, string $role, string $email, string $name, int $by): array
{
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO invitations (family_id, student_id, role, email, display_name, token_hash, expires_at, created_by) VALUES (?,?,?,?,?,?, NOW() + INTERVAL ' . INVITE_DAYS . ' DAY, ?)',
        [$familyId, $studentId, $role, $email, $name, hash('sha256', $token), $by]);
    $id = (int)db()->lastInsertId();
    $link = absolute_url('invite', ['token' => $token]);
    $sent = send_invite_mail($email, $name, $role, $link);
    q('UPDATE invitations SET mail_sent=? WHERE id=?', [(int)$sent, $id]);
    return ['id' => $id, 'link' => $link, 'sent' => $sent, 'email' => $email, 'role' => $role];
}

/** Invitation valide (non utilisée, non expirée) pour un jeton, ou null. */
function find_invitation(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    return one('SELECT i.*, s.first_name, f.guardian_consent_at FROM invitations i JOIN students s ON s.id=i.student_id JOIN families f ON f.id=i.family_id
                WHERE i.token_hash=? AND i.used_at IS NULL AND i.expires_at > NOW()', [hash('sha256', $token)]);
}

function send_invite_mail(string $to, string $name, string $role, string $link): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('mail')) return false;
    if (config('env') !== 'prod') return false; // en local : pas d'envoi réel, le lien est affiché
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $from = config('mail_from') ?: 'no-reply@' . $host;
    $tutor = current_user()['display_name'] ?? 'Votre tutrice';
    require_once APP_ROOT . '/app/mail_template.php';
    $tpl = $role === 'parent'
        ? ['title' => 'Bienvenue sur leevel.app', 'greeting' => 'Bonjour' . ($name !== '' ? " $name" : '') . ',',
           'paragraphs' => ["$tutor vous invite à rejoindre leevel.app, l'espace de suivi scolaire de votre enfant : séances, bilans, objectifs et échanges avec la tutrice, au même endroit.", 'Créez votre compte en choisissant votre identifiant et votre mot de passe.'],
           'cta_label' => 'Créer mon compte', 'cta_url' => $link, 'note' => 'Ce lien est personnel et valable ' . INVITE_DAYS . " jours.\nÀ bientôt, $tutor"]
        : ['title' => 'Bienvenue sur leevel.app 🚀', 'greeting' => "Salut $name,",
           'paragraphs' => ["$tutor t'invite à rejoindre leevel.app pour suivre tes objectifs, tes séances et tes réussites.", 'Crée ton compte en choisissant ton identifiant et ton mot de passe.'],
           'cta_label' => 'Créer mon compte', 'cta_url' => $link, 'note' => 'Le lien est valable ' . INVITE_DAYS . " jours.\nÀ bientôt ! $tutor"];
    return send_branded_mail($to, 'Votre invitation sur leevel.app', $tpl, $from);
}

/** Accepte une invitation : crée le compte, l'associe au dossier, ouvre la session. */
function accept_invitation(array $inv, string $username, string $password, string $displayName, bool $consent): void
{
    $pdo = db();
    $pdo->beginTransaction();
    q('INSERT INTO users (username, display_name, role, password_hash) VALUES (?,?,?,?)', [$username, $displayName, $inv['role'], password_hash($password, PASSWORD_DEFAULT)]);
    $uid = (int)$pdo->lastInsertId();
    q('INSERT INTO family_members (family_id, user_id, member_role) VALUES (?,?,?)', [$inv['family_id'], $uid, $inv['role']]);
    if ($inv['role'] === 'student') q('UPDATE students SET user_id=? WHERE id=? AND user_id IS NULL', [$uid, $inv['student_id']]);
    if ($inv['role'] === 'parent' && $consent && !$inv['guardian_consent_at']) {
        q('UPDATE families SET guardian_consent_at=NOW(), guardian_consent_user_id=? WHERE id=?', [$uid, $inv['family_id']]);
    }
    q('UPDATE invitations SET used_at=NOW(), user_id=? WHERE id=? AND used_at IS NULL', [$uid, $inv['id']]);
    // Les autres invitations du même rôle pour ce dossier deviennent caduques
    q('UPDATE invitations SET expires_at=NOW() WHERE family_id=? AND role=? AND used_at IS NULL', [$inv['family_id'], $inv['role']]);
    $pdo->commit();
    session_regenerate_id(true);
    $_SESSION = ['uid' => $uid, 'last' => time()];
    q('INSERT INTO audit_log (user_id, family_id, action, detail, ip) VALUES (?,?,?,?,?)', [$uid, $inv['family_id'], 'invitation_accepted', $inv['role'], client_ip()]);
}

// ---------------- Liens de connexion (comptes existants) ----------------
// La tutrice renvoie un lien à usage unique : la personne choisit un nouveau mot de passe et se retrouve connectée.

const LOGIN_LINK_DAYS = 7;

/** E-mail le plus probable d'un compte : celui du compte, sinon celui de la fiche élève. */
function login_link_email(array $target): string
{
    if (!empty($target['email'])) return (string)$target['email'];
    $col = $target['role'] === 'student' ? 'student_email' : 'parent_email';
    $row = $target['role'] === 'student'
        ? one('SELECT student_email AS m FROM students WHERE user_id=? LIMIT 1', [$target['id']])
        : one("SELECT s.$col AS m FROM students s JOIN family_members fm ON fm.family_id=s.family_id AND fm.user_id=? ORDER BY s.id LIMIT 1", [$target['id']]);
    return (string)($row['m'] ?? '');
}

/** Crée un lien de connexion (les anciens liens du compte ne fonctionnent plus) et l'envoie par e-mail si demandé. */
function create_login_link(array $target, string $email, int $by): array
{
    q('UPDATE login_links SET expires_at=NOW() WHERE user_id=? AND used_at IS NULL AND expires_at > NOW()', [$target['id']]);
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO login_links (user_id, token_hash, expires_at, created_by) VALUES (?,?, NOW() + INTERVAL ' . LOGIN_LINK_DAYS . ' DAY, ?)', [$target['id'], hash('sha256', $token), $by]);
    $link = absolute_url('access', ['token' => $token]);
    $sent = $email !== '' && send_login_mail($email, $target, $link);
    return ['kind' => 'login', 'link' => $link, 'sent' => $sent, 'email' => $email, 'role' => $target['role'], 'name' => $target['display_name'], 'username' => $target['username']];
}

/** Lien de connexion valide pour un jeton, avec le compte (actif) concerné, ou null. */
function find_login_link(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    return one('SELECT l.id AS link_id, u.id, u.username, u.display_name, u.role FROM login_links l JOIN users u ON u.id=l.user_id AND u.is_active=1
                WHERE l.token_hash=? AND l.used_at IS NULL AND l.expires_at > NOW()', [hash('sha256', $token)]);
}

function send_login_mail(string $to, array $target, string $link): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || config('env') !== 'prod') return false;
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $from = config('mail_from') ?: 'no-reply@' . $host;
    $tutor = current_user()['display_name'] ?? 'Votre tutrice';
    $kid = $target['role'] === 'student';
    require_once APP_ROOT . '/app/mail_template.php';
    $tpl = [
        'title' => 'Votre lien de connexion',
        'greeting' => ($kid ? 'Salut ' : 'Bonjour ') . $target['display_name'] . ',',
        'paragraphs' => $kid
            ? ["$tutor t'envoie un lien pour te reconnecter à leevel.app.", 'Ton identifiant : ' . $target['username'] . '. Clique sur le bouton, choisis un nouveau mot de passe et tu seras connecté·e.']
            : ["$tutor vous envoie un lien pour vous reconnecter à leevel.app.", 'Votre identifiant : ' . $target['username'] . '. Cliquez sur le bouton, choisissez un nouveau mot de passe et vous serez connecté·e.'],
        'cta_label' => 'Me connecter', 'cta_url' => $link,
        'note' => 'Ce lien est personnel, à usage unique et valable ' . LOGIN_LINK_DAYS . " jours.\nSi vous n'avez rien demandé, ignorez simplement cet e-mail.",
    ];
    return send_branded_mail($to, 'Votre lien de connexion à leevel.app', $tpl, $from);
}

/** Utilise le lien : nouveau mot de passe, autres appareils déconnectés, session ouverte. */
function use_login_link(array $acc, string $password): void
{
    q('UPDATE users SET password_hash=?, last_login_at=NOW() WHERE id=?', [password_hash($password, PASSWORD_DEFAULT), $acc['id']]);
    q('UPDATE login_links SET used_at=NOW() WHERE id=?', [$acc['link_id']]);
    q('UPDATE login_links SET expires_at=NOW() WHERE user_id=? AND used_at IS NULL', [$acc['id']]);
    if (function_exists('remember_forget_user')) remember_forget_user((int)$acc['id']);
    q('DELETE FROM login_attempts WHERE username=?', [$acc['username']]);
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$acc['id'], 'last' => time()];
    q('INSERT INTO audit_log (user_id, action, detail, ip) VALUES (?,?,?,?)', [$acc['id'], 'login_link_used', $acc['role'], client_ip()]);
}
