<?php
/**
 * @var array<string, string> $errors
 * @var array<string, string> $old
 */
?>
<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Connexion 🔐',
    'icon' => '🔐',
    'subtitle' => 'Accédez à votre espace de gestion de flotte.',
    'content' => '
    ' . (isset($errors['login']) ? \App\Core\View::render('partials/ds-flash', [
        'type' => 'error',
        'icon' => '❌',
        'message' => $errors['login'],
    ]) : '') . '
    <form method="post" action="/login" class="ds-form">
        ' . csrf_field() . '
        ' . \App\Core\View::render('partials/ds-input', [
            'name' => 'email',
            'type' => 'email',
            'label' => 'Adresse email',
            'icon' => '📧',
            'placeholder' => 'votre@email.com',
            'value' => $old['email'] ?? '',
            'required' => true,
            'errors' => $errors,
        ]) . '
        ' . \App\Core\View::render('partials/ds-input', [
            'name' => 'password',
            'type' => 'password',
            'label' => 'Mot de passe',
            'icon' => '🔒',
            'placeholder' => '••••••••',
            'required' => true,
            'errors' => $errors,
        ]) . '
        ' . \App\Core\View::render('partials/ds-button', [
            'label' => 'Se connecter 🚪',
            'variant' => 'primary',
            'block' => true,
        ]) . '
        <p class="ds-mt-1 ds-text-center">
            Pas encore de compte ? <a href="/inscription">Créer mon entreprise 🏢</a>
        </p>
    </form>
'], null) ?>
