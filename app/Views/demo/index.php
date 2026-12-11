<?php
/**
 * @var int $visits
 * @var string $sample
 * @var array<string, string> $errors
 * @var array<string, string> $old
 */
?>
<h1>Démonstration du lot 2A</h1>
<p>Page visible uniquement en mode debug. À supprimer au lot 2B.</p>

<h2>Session</h2>
<p>Nombre de visites dans cette session : <strong><?= e($visits) ?></strong></p>

<h2>Échappement automatique</h2>
<p>Ce texte contient du HTML, il doit s'afficher tel quel et ne rien exécuter : <?= e($sample) ?></p>

<h2>Formulaire protégé par CSRF et validé</h2>
<form method="post" action="/demo">
    <?= csrf_field() ?>
    <p>
        <label>Nom (3 caractères minimum)
            <input type="text" name="name" value="<?= e($old['name'] ?? '') ?>">
        </label>
        <?php if (isset($errors['name'])): ?><span role="alert"><?= e($errors['name']) ?></span><?php endif; ?>
    </p>
    <p>
        <label>Email
            <input type="text" name="email" value="<?= e($old['email'] ?? '') ?>">
        </label>
        <?php if (isset($errors['email'])): ?><span role="alert"><?= e($errors['email']) ?></span><?php endif; ?>
    </p>
    <button type="submit">Envoyer</button>
</form>

<h2>Même formulaire sans jeton (doit être refusé : erreur 403)</h2>
<form method="post" action="/demo">
    <input type="hidden" name="name" value="Test">
    <button type="submit">Envoyer sans jeton</button>
</form>
