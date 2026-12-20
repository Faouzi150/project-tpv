# Lot 7 — Partie 2 : écrans Finances et exports CSV

Complète la Partie 1 (couche données, déjà installée et validée) : tableau de bord financier,
transactions manuelles, catégories et exports CSV. **Aucun changement de schéma** ; les écrans
et les CSV lisent les mêmes données via `FinanceRepository`.

Prérequis : Partie 1 appliquée (`database/lot7_setup.php` déjà exécuté) et les seeds de
référence (`seed_reference.sql`, `seed_plans.sql`, `seed_super_admin.php`).

## Installation

Décompressez l’archive à la racine du projet (les chemins sont relatifs, les fichiers
existants sont en version complète et écrasent l’ancienne version) :

```sh
cd /Applications/MAMP/htdocs/project-tpv
unzip project-tpv-lot7-part2.zip
```

## Fichiers ajoutés

- `app/Controllers/FinanceController.php` — tableau de bord, transactions, catégories, exports CSV.
- `app/Views/finances/dashboard.php` — KPIs DZD, graphiques SVG (aucune dépendance externe), bilans par bus et par ligne.
- `app/Views/finances/transactions.php` — liste filtrable (type, catégorie, bus, ligne, période, recherche).
- `app/Views/finances/transaction_form.php` — création / édition d’une transaction manuelle.
- `app/Views/finances/categories.php` — liste des catégories + création rapide.
- `app/Views/finances/category_form.php` — édition d’une catégorie libre.
- `database/test_lot7_crud.php` — tests des écrans via le routeur (voir ci-dessous).

## Fichiers modifiés (versions complètes dans l’archive)

- `app/Routes/web.php` — routes `/finances…` (groupe authentifié + entreprise + CSRF + permissions).
- `app/Views/partials/fleet_nav.php` — lien « Finances » dans la navigation (selon permissions).

## Droits d’accès

| Écran | Permissions requises |
|---|---|
| `/finances` (tableau de bord) et exports CSV | `finances.view`, `stats.view_all` ou `stats.view_finance` |
| `/finances/transactions` | `finances.view` (lecture) |
| Création / modification / suppression de transaction | `finances.create` / `finances.edit` / `finances.delete` |
| Catégories (lecture / écritures) | `finances.view` / `finances.create` / `finances.edit` / `finances.delete` |

Les transactions générées automatiquement (pleins de carburant, maintenances terminées) sont
**en lecture seule** dans cet espace : on modifie le plein ou l’intervention à la source, la
transaction est resynchronisée sans doublon (Partie 1). Les catégories système sont verrouillées
(ni renommage, ni changement de type, ni suppression) ; une catégorie utilisée ne peut pas
changer de type ni être supprimée. Isolation stricte par entreprise : l’accès à une ressource
d’une autre entreprise renvoie 404.

## Exports CSV

`/finances/export-bus.csv` et `/finances/export-lignes.csv` : même période que l’écran
(`?month=AAAA-MM` ou `?date_from=&date_to=`), séparateur `;`, UTF-8 avec BOM (ouverture directe
sous Excel), `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, cellules
texte neutralisées contre l’injection de formules (`=`, `+`, `-`, `@` en tête préfixés d’une
apostrophe), valeurs indéfinies (marge, coût/km sans kilométrage…) en cellules vides.

## Tests

```sh
cd /Applications/MAMP/htdocs/project-tpv
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_crud.php
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_repos.php   # non-régression Partie 1
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_crud.php    # non-régression Lot 6 (optionnel)
```

`test_lot7_crud.php` couvre : accès au tableau de bord et KPIs (filtre par mois), matrice de
permissions et CSRF, CRUD complet d’une transaction via les écrans, absence de double comptage
après édition d’un plein ou d’une maintenance (modifiés à la source), verrous sur les catégories
système, 404 multi-entreprise, en-têtes et contenu des exports CSV (BOM, anti-injection, valeurs
identiques à `FinanceRepository`).
