# Lot 8 — Design SaaS, badges d’alertes et responsive mobile

Harmonisation visuelle de bout en bout (390 px → 1440 px) de l’espace entreprise, **sans
aucun changement de comportement métier, de routes, de droits ni de messages** : les suites
`test_lot5_crud.php`, `test_lot6_crud.php` et `test_lot7_crud.php` doivent continuer à passer
à l’identique (textes, `name` de champs et codes HTTP inchangés).

## Installation

```sh
cd /Applications/MAMP/htdocs/project-tpv
unzip project-tpv-lot8-ui.zip
```

Aucun `schema.sql`, `.env`, `vendor/`, `storage/documents/` ni `public/index.php` modifié :
la CSS est servie directement par Apache grâce à la règle `!-f` déjà présente dans
`public/.htaccess`.

## Fichiers ajoutés

- `public/assets/css/saas-tokens.css` — tokens centralisés (surfaces, bordures, textes,
  accent, états sémantiques) et composants : badges, tableaux denses encapsulés
  (`.table-wrap`), montants tabulaires (`.num` : `font-variant-numeric: tabular-nums`,
  alignés à droite), formulaires, confirmations de suppression (`.confirm`), états vides
  (`.empty`), messages flash, navigation et tiroir mobile **en CSS pur** (case à cocher +
  label, zéro JavaScript).
- `database/test_lot8_ui.php` — vérifications statiques (fichiers uniquement, sans BDD) :
  tokens présents, zéro `<script>` / `<style>` / `style=` / `on*=` dans les vues de
  l’espace entreprise, badges et encapsulages en place, `inputmode`, CSP inchangée.
- `LOT8_README.md` — ce fichier.

## Fichiers modifiés (versions complètes dans l’archive)

- `app/Views/layouts/app.php` — chargement de la feuille de tokens (`<link rel="stylesheet">`,
  conforme à `style-src 'self'`).
- `app/Views/partials/fleet_nav.php` — barre d’en-tête compacte + tiroir mobile (bouton « ☰ Menu »).
- `app/Views/dashboard/index.php` — compteurs d’alertes en badges, montants Finances tabulaires.
- `app/Views/alerts/index.php` — gravité et compteurs en badges, tableaux encapsulés, états vides.
- `app/Views/departures/index.php` — statut en badge (Planifié/Affecté/En cours/Terminé/Annulé), tableau encapsulé.
- `app/Views/maintenances/index.php` — statut en badge, kilométrage et coût tabulaires, tableau encapsulé.
- `app/Views/incidents/index.php` — gravité et statut en badges, tableau encapsulé.
- `app/Views/documents/index.php` + `show.php` — type en badge neutre, taille tabulaire, confirmation espacée.
- `app/Views/fuel/index.php` — litres/prix/total/km tabulaires, tableau encapsulé ; `form.php` —
  `inputmode="decimal"` (litres, prix, total) et `"numeric"` (km), confirmation espacée.
- `app/Views/maintenances/form.php` — `inputmode` sur coût (decimal) et kilométrage (numeric).
- `app/Views/auth/login.php` + `register.php` — suppression des `style=` inline (déjà bloqués
  par la CSP) remplacés par `.field-error` / `.form-error` / style `fieldset` : les erreurs
  s’affichent enfin en rouge.
- `app/Views/finances/dashboard.php` — tableaux encapsulés, montants tabulaires, type Recette/Dépense en badges.
- `app/Views/finances/transactions.php` — badges type + origine (« Auto — plein/maintenance »,
  `FUEL-*`/`MAINT-*` en lecture seule), montant tabulaire, confirmation espacée.
- `app/Views/finances/categories.php` — badges type et « Système », compteur tabulaire.
- `app/Views/finances/transaction_form.php` — `inputmode="decimal"` sur le montant, confirmation espacée.
- `app/Views/finances/category_form.php` — confirmation espacée.

Hors périmètre : les vues **plateforme** (`app/Views/admin/…`, espace super-admin) n’ont pas
été touchées ; leurs rares styles inline préexistants restent bloqués par la CSP comme avant.

## Points de contrôle Safari

**Desktop (1440 px)** : en-tête fixe en haut avec navigation complète ; tableaux bordés
zébrés ; montants alignés à droite en chiffres tabulaires ; badges colorés lisibles
(Critique rouge, À surveiller orange, Info bleu, Système violet, Auto sarcelle) ;
graphiques SVG Finances inchangés.

**Mobile (390 px, iPhone Safari)** :
- bouton « ☰ Menu » → tiroir déroulant (CSS pur) ; aucun débordement horizontal ;
- tableaux denses défilables horizontalement dans leur cadre (ne pas confondre avec un
  débordement de page : le cadre défile, la page non) ;
- formulaires pleine largeur, champs ≥ 44 px, clavier décimal sur les montants ;
- cases de confirmation de suppression grandes et espacées ;
- libellés et messages inchangés (les tests CRUD restent verts).

## Tests

```sh
cd /Applications/MAMP/htdocs/project-tpv
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot8_ui.php     # nouveau : contrôles statiques UI/CSP
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_crud.php   # non-régression Finances (117 tests)
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_crud.php   # non-régression parc (écrans clés en 200)
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot5_crud.php   # non-régression exploitation
```
