<?php
/**
 * @var array<string, string> $errors
 * @var array<string, string> $old
 */
?>
<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Créer mon entreprise 🏢',
    'icon' => '🏢',
    'subtitle' => 'Inscrivez votre entreprise de transport. Votre compte sera activé après validation par l\'équipe plateforme.',
    'content' =>
    \App\Core\View::render('partials/ds-flash', [
        'type' => 'error',
        'icon' => '❌',
        'message' => 'Veuillez corriger les erreurs ci-dessous.',
    ]) . '
    <form method="post" action="/inscription" class="ds-form">
        ' . csrf_field() . '
        <fieldset class="ds-fieldset">
            <legend class="ds-legend">Informations de l\'entreprise 🏭</legend>
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'company_name',
                'type' => 'text',
                'label' => 'Nom commercial de l\'entreprise *',
                'icon' => '🏭',
                'placeholder' => 'Nom de votre entreprise',
                'value' => $old['company_name'] ?? '',
                'required' => true,
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'registration_no',
                'type' => 'text',
                'label' => 'Registre du Commerce (RC)',
                'icon' => '🆔',
                'placeholder' => 'Numéro RC (optionnel)',
                'value' => $old['registration_no'] ?? '',
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'company_email',
                'type' => 'email',
                'label' => 'Email de l\'entreprise *',
                'icon' => '📧',
                'placeholder' => 'entreprise@example.com',
                'value' => $old['company_email'] ?? '',
                'required' => true,
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'phone',
                'type' => 'tel',
                'label' => 'Téléphone',
                'icon' => '📞',
                'placeholder' => '+213 00 00 00 00',
                'value' => $old['phone'] ?? '',
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'city',
                'type' => 'text',
                'label' => 'Ville *',
                'icon' => '🏙️',
                'placeholder' => 'Votre ville',
                'value' => $old['city'] ?? '',
                'required' => true,
                'errors' => $errors,
            ]) . '
        </fieldset>
        <fieldset class="ds-fieldset">
            <legend class="ds-legend">Administrateur principal du compte 👤</legend>
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'first_name',
                'type' => 'text',
                'label' => 'Prénom *',
                'icon' => '👤',
                'placeholder' => 'Prénom',
                'value' => $old['first_name'] ?? '',
                'required' => true,
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'last_name',
                'type' => 'text',
                'label' => 'Nom *',
                'icon' => '👤',
                'placeholder' => 'Nom',
                'value' => $old['last_name'] ?? '',
                'required' => true,
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'email',
                'type' => 'email',
                'label' => 'Adresse email de connexion *',
                'icon' => '📧',
                'placeholder' => 'votre@email.com',
                'value' => $old['email'] ?? '',
                'required' => true,
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'password',
                'type' => 'password',
                'label' => 'Mot de passe (15 caractères minimum, 72 octets maximum) *',
                'icon' => '🔒',
                'placeholder' => '••••••••••••',
                'required' => true,
                'errors' => $errors,
            ]) . '
            ' . \App\Core\View::render('partials/ds-input', [
                'name' => 'password_confirm',
                'type' => 'password',
                'label' => 'Confirmer le mot de passe *',
                'icon' => '🔒',
                'placeholder' => '••••••••••••',
                'required' => true,
                'errors' => $errors,
            ]) . '
        </fieldset>
        ' . \App\Core\View::render('partials/ds-button', [
            'label' => 'Créer mon entreprise 🏢',
            'variant' => 'primary',
            'block' => true,
        ]) . '
        <p class="ds-mt-1 ds-text-center">
            Déjà inscrit ? <a href="/login">Se connecter 🔐</a>
        </p>
    </form>
'], null) ?>
