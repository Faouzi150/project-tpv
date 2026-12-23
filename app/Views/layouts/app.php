<?php
/**
 * @var string $content HTML déjà produit par la vue (de confiance)
 * @var string|null $title
 */
use App\Core\Session;
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="/assets/css/saas-tokens.css">
    <link rel="stylesheet" href="/assets/css/design-system.css">
    <script src="/assets/js/app.js" defer></script>
    <title><?= e($title ?? 'Transport SaaS') ?></title>
</head>
<body>
<?php foreach (Session::consumeFlash() as $flash): ?>
    <p role="status" data-type="<?= e($flash['type']) ?>"><?= e($flash['message']) ?></p>
<?php endforeach; ?>
<main>
<?= $content ?>
</main>
</body>
</html>
