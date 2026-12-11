<?php
/**
 * @var array<string, string> $errors
 * @var array<string, string> $old
 */
?>
<h1>Inscription Entreprise</h1>
<p>Inscrivez votre entreprise de transport. Votre compte sera activé après validation par l'équipe plateforme.</p>

<form method="post" action="/inscription">
    <?= csrf_field() ?>

    <fieldset style="margin-bottom: 1.5em; padding: 1em;">
        <legend><strong>Informations de l'entreprise</strong></legend>
        <p>
            <label>Nom commercial de l'entreprise *
                <input type="text" name="company_name" required value="<?= e($old['company_name'] ?? '') ?>">
            </label>
            <?php if (isset($errors['company_name'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['company_name']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Registre du Commerce (RC)
                <input type="text" name="registration_no" value="<?= e($old['registration_no'] ?? '') ?>">
            </label>
            <?php if (isset($errors['registration_no'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['registration_no']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Email de l'entreprise *
                <input type="email" name="company_email" required value="<?= e($old['company_email'] ?? '') ?>">
            </label>
            <?php if (isset($errors['company_email'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['company_email']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Téléphone
                <input type="tel" name="phone" value="<?= e($old['phone'] ?? '') ?>">
            </label>
            <?php if (isset($errors['phone'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['phone']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Ville *
                <input type="text" name="city" required value="<?= e($old['city'] ?? '') ?>">
            </label>
            <?php if (isset($errors['city'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['city']) ?></span>
            <?php endif; ?>
        </p>
    </fieldset>

    <fieldset style="margin-bottom: 1.5em; padding: 1em;">
        <legend><strong>Administrateur principal du compte</strong></legend>
        <p>
            <label>Prénom *
                <input type="text" name="first_name" required value="<?= e($old['first_name'] ?? '') ?>">
            </label>
            <?php if (isset($errors['first_name'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['first_name']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Nom *
                <input type="text" name="last_name" required value="<?= e($old['last_name'] ?? '') ?>">
            </label>
            <?php if (isset($errors['last_name'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['last_name']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Adresse email de connexion *
                <input type="email" name="email" required value="<?= e($old['email'] ?? '') ?>">
            </label>
            <?php if (isset($errors['email'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['email']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Mot de passe (12 caractères minimum) *
                <input type="password" name="password" required minlength="12">
            </label>
            <?php if (isset($errors['password'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['password']) ?></span>
            <?php endif; ?>
        </p>
        <p>
            <label>Confirmer le mot de passe *
                <input type="password" name="password_confirm" required minlength="12">
            </label>
            <?php if (isset($errors['password_confirm'])): ?>
                <br><span role="alert" style="color: red;"><?= e($errors['password_confirm']) ?></span>
            <?php endif; ?>
        </p>
    </fieldset>

    <button type="submit">Créer mon entreprise</button>
    <a href="/login" style="margin-left: 1em;">Déjà inscrit ? Se connecter</a>
</form>
