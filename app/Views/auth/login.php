<?php
/**
 * @var array<string, string> $errors
 * @var array<string, string> $old
 */
?>
<h1>Connexion</h1>

<?php if (isset($errors['login'])): ?>
    <div role="alert" style="color: red; margin-bottom: 1em;">
        <strong>Erreur :</strong> <?= e($errors['login']) ?>
    </div>
<?php endif; ?>

<form method="post" action="/login">
    <?= csrf_field() ?>
    <p>
        <label>Adresse email
            <input type="email" name="email" required autofocus value="<?= e($old['email'] ?? '') ?>">
        </label>
        <?php if (isset($errors['email'])): ?>
            <span role="alert" style="color: red;"><?= e($errors['email']) ?></span>
        <?php endif; ?>
    </p>
    <p>
        <label>Mot de passe
            <input type="password" name="password" required>
        </label>
        <?php if (isset($errors['password'])): ?>
            <span role="alert" style="color: red;"><?= e($errors['password']) ?></span>
        <?php endif; ?>
    </p>
    <button type="submit">Se connecter</button>
</form>
