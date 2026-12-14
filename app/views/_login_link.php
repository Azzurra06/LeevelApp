<?php // Renvoyer un lien de connexion à un compte existant. $llUser (id, role, username, display_name, email), $llBack, $llSid
require_once APP_ROOT . '/app/invitations.php';
$llMail = login_link_email($llUser + ['email' => $llUser['email'] ?? '']); ?>
<details class="ll">
  <summary><?= icon('send') ?> Lien de connexion</summary>
  <form method="post" action="<?= e(url('t_login_link')) ?>" class="ll-form"><?= csrf_field() ?>
    <input type="hidden" name="user_id" value="<?= (int)$llUser['id'] ?>"><input type="hidden" name="back" value="<?= e($llBack) ?>"><input type="hidden" name="sid" value="<?= (int)($llSid ?? 0) ?>">
    <p class="muted"><small><?= e($llUser['display_name']) ?> recevra un lien pour choisir un nouveau mot de passe et se reconnecter (identifiant : <code><?= e($llUser['username']) ?></code>). Valable 7 jours, à usage unique.</small></p>
    <div class="copy-row"><input type="email" name="email" maxlength="120" value="<?= e($llMail) ?>" placeholder="adresse@exemple.fr" aria-label="E-mail"><button class="btn sm" name="do" value="email"><?= icon('send') ?> Envoyer</button></div>
    <button class="btn ghost sm" name="do" value="link" formnovalidate><?= icon('external-link') ?> Juste créer le lien à copier</button>
  </form>
</details>
