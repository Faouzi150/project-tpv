<?php
/**
 * @var App\Core\AuthUser $user
 * @var int $companiesCount
 * @var int $plansCount
 * @var list<array<string, mixed>> $pendingCompanies
 * @var list<array<string, mixed>> $activeCompanies
 * @var list<array<string, mixed>> $plans
 */
?>
<?= \App\Core\View::render('partials/glass-card', [
    'title' => 'Espace Administration Plateforme 🛡️',
    'icon' => '🛡️',
    'subtitle' => 'Gestion des entreprises, des abonnements et des validations.',
    'content' =>
    '<div class="ds-nav-user ds-mb-1">' .
    'Connecté en tant que <strong>' . e($user->fullName()) . '</strong> (' . e($user->roleName()) . ' - ' . e($user->email()) . ')' .
    ' <form method="post" action="/logout" class="ds-nav-logout ds-ml-1">' .
    csrf_field() .
    \App\Core\View::render('partials/ds-button', [
        'label' => 'Déconnexion 🚪',
        'variant' => 'danger',
        'size' => 'sm',
    ]) .
    '</form>' .
    '</d<?php
/**
 * @var App\Core\AuthUser $user
 * @var int $companiesCount
 * @var int $pla'En/**
ri *s  *scrites',
    'value' => (stri * @var int $plansCount
 *ic * @var list<array<strpp * @var lis:render('partials/key-metric', [
    'labe * @var list<array<string, mixed>> $  'value' => (st */
?>
<?= \App\Core\View::render('partin'?>> '?   'title' => 'Espace Administration Plateforme ?c    'icon' => '🛡️',
    'subtitle' => 'Gestion des e => (string) $plansCount,
     'content' =>
    '<div class="ds-nav-user ds-mb-1">' .
    'Connecté en tanid    '<div classt(    'Connecté en tant que <strong>' . ef     ' <form method="post" action="/logout" class="ds-nav-logout ds-ml-1">' .
    csrf_field() .
    \App\Core\View::render('partials/e-    csrf_field() .
    \App\Core\View::render('partials/ds-button', [
     th>Entreprise</th><th>RC / Ville</th><th>Responsable / Contact</th><th>D        'variant' => 'danger',
                 'size' => 'sm',
    ]
     ]) .
    '</form>'$p    '</om    '</d<?php
 ?/**
 * @var    *ph * @var int $companiesCount
 *'< * @var int $pla'En/**
ri "/ri *s  *scrites',
   ate" class="ds-form- *ic * @var list<array<strpp * @_field() .
     'labe * @var list<array<string, mixed>> $  'value' => (st value="' .?>
<?= \App\Core\View::render('partin'?>> '?   'title' => 'Es:<<la    'subtitle' => 'Gestion des e => (string) $plansCount,
     'content' =>
    '<div class="ds-nav-user ds-mb-1">' .ap     'content' =>
    '<div class="ds-nav-user ds-mb-1">ed    '<div class= =    'Connecté en tanid    '<div classt(      csrf_field() .
    \App\Core\View::render('partials/e-    csrf_field() .
    \App\Core\View::render('partials/ds-button', [
     th>Ent (' . e((string) $pl    \App\Core\Vie']    \App\Core\View::render('partials/ds-button', [
            th>Entreprise</th><th>RC / Ville</th><th>Res,                  'size' => 'sm',
    ]
     ]) .
    '</form>'$p    '</om    '</d<?php
 ?/**
 * @var    *p                  'label' => '✅ V    er & Activer ?/**
 * @var    *ph * @var int $com'p * @ry *'< * @var int $pla'En/**
ri "/ri *s  *  ri "/ri *s  *scrites',
       ate" class="ds-for       'labe * @var list<array<string, mixed>> $  'value' => (st vie<?= \App\Core\View::render('partin'?>> '?   'title' => 'Es:<<la    'subt       'content' =>
    '<div class="ds-nav-user ds-mb-1">' .ap     'content' =>
    '<div class="ds-nav-user ds-mb-1">ed  \View::render('parti    '<div class="ds-nav-user ds-mb-1">ed    '<div class= = er    \App\Core\View::render('partials/e-    csrf_field() .
    \App\Core\View::render('partials/ds-button', [
     th>      \App\Core\View::render('partials/ds-button', [
            th>Ent (' . e((string) $pl    \App\Core\Vie'</            th>Entreprise</th><th>RC / Ville</th><th>Res,                  'size' => 'sm',
   >
         ]
     ]) .
    '</form>'$p    '</om    '</d<?php
 ?/**
 * @var    *p                            '</f   ?/**
 * @var    *p                  ( * @re * @var    *ph * @var int $com'p * @ry *'< * @var int $pla'En/**
ri leri "/ri *s  *  ri "/ri *s  *scrites',
       ate" class="ds-for         ate" class="ds-for       'lab((    '<div class="ds-nav-user ds-mb-1">' .ap     'content' =>
    '<div class="ds-nav-user ds-mb-1">ed  \View::render('parti    '<div class="ds-nav-user ds-mb-1">ed    '<div class= = er _p    '<div class="ds-nav-user ds-mb-1">ed  \View::render('pa      \App\Core\View::render('partials/ds-button', [
     th>      \App\Core\View::render('partials/ds-button', [
            th>Ent (' . e((string) $pl    \Ap ?>
        </tbody>
        th>      \App\Core\View::render('partials/ds-2            th>Ent (' . e((string) $pl    \App\Core\Vie'</ ==   >
         ]
     ]) .
    '</form>'$p    '</om    '</d<?php
 ?/**
 * @var    *p                            '</f   ?/**
 * @var    *p           ><tr>
      ]) .      '</fth ?/**
 * @var    *p                 </ * @th * @var    *p                  ( * @re * @var    headri leri "/ri *s  *  ri "/ri *s  *oreach ($activeCompanies as $c): ?>
            <tr>
                <       ate" class="ds-for         ate" cl      '<div class="ds-nav-user ds-mb-1">ed  \View::render('parti    '<div class="ds-nav-user ds-mb-1">ed    '<div class= = er        th>      \App\Core\View::render('partials/ds-button', [
            th>Ent (' . e((string) $pl    \Ap ?>
        </tbody>
        th>      \App\Core\View::render('partials/ds-2            th>Ent (' . e((string) $pl    \App\Core\Vie              th>Ent (' . e((string)</tbody>
    </table></div>
<?php endif; ?>
