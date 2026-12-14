<?php $title = 'Me reconnecter'; $kid = $acc['role'] === 'student'; ?>
<div class="card auth-card">
  <div class="auth-brand"><span class="logo">leevel<span>.app</span></span><small>Suivi et accompagnement scolaire personnalisé</small></div>
  <h1><?= $kid ? 'Salut ' . e($acc['display_name']) . ' 👋' : 'Bonjour ' . e($acc['display_name']) ?></h1>
  <p class="muted"><?= $kid ? 'Choisis un nouveau mot de passe pour te reconnecter.' : 'Choisissez un nouveau mot de passe pour vous reconnecter.' ?></p>
  <?php if ($err): ?><p class="alert err"><?= e($err) ?></p><?php endif ?>
  <form method="post" action="<?= e(url('access', ['token' => $token])) ?>" class="stack">
    <?= csrf_field() ?>
    <label>Identifiant de connexion<input value="<?= e($acc['username']) ?>" readonly autocomplete="username" name="username"></label>
    <p class="muted"><small><?= $kid ? 'Note-le bien : c\'est lui que tu utiliseras pour te connecter.' : 'C\'est cet identifiant que vous utiliserez pour vous connecter.' ?></small></p>
    <label>Nouveau mot de passe<input name="password" type="password" required minlength="10" autocomplete="new-password"></label>
    <label>Confirmer le mot de passe<input name="password2" type="password" required minlength="10" autocomplete="new-password"></label>
    <p class="muted"><small>10 caractères minimum, avec des lettres et des chiffres.</small></p>
    <button class="btn"><?= icon('check') ?> Me connecter</button>
  </form>
</div>
