# Lot 7 — Partie 1 : Finances (recettes / dépenses, liaison automatique, KPIs DZD)

Archive de mise à jour pour `/Applications/MAMP/htdocs/project-tpv` : extraire le zip à la racine du projet (écrase les fichiers modifiés, ajoute les nouveaux). **Aucun changement à `database/schema.sql`** — aucun import SQL n’est requis. Pensez à sauvegarder vos fichiers actuels avant extraction.

## Fichiers ajoutés

- `app/Repositories/TransactionCategoryRepository.php` — catégories de recettes/dépenses (les catégories système ne se renomment/suppriment pas).
- `app/Repositories/TransactionRepository.php` — CRUD des transactions manuelles ; les transactions générées automatiquement sont verrouillées.
- `app/Repositories/FinanceRepository.php` — KPIs lecture seule : `overview()`, `byBus()`, `byRoute()`, `byCategory()`, `monthlySeries()` (DZD, `null`/`—` sans division par zéro).
- `app/Services/FinanceSyncService.php` — liaison automatique anti-doublon pleins/maintenances terminées ↔ transactions de dépense + `backfill()`.
- `database/lot7_setup.php` — mise en place idempotente (catégories système + rattachement de l’existant ; `--dry-run` possible).
- `database/test_lot7_repos.php` — tests Partie 1 (CRUD + isolation, synchro carburant/maintenance, KPIs, cas zéros, non-régression rapide Lot 6).
- `LOT7_PART1_README.md` — ce fichier.

## Fichiers modifiés (versions complètes dans le zip)

- `app/Repositories/FuelLogRepository.php` — génère/met à jour/supprime la dépense « Carburant » dans la même transaction SQL ; paramètre optionnel `$actorId`.
- `app/Repositories/MaintenanceRepository.php` — dépense « Entretien & Réparations » à la clôture (`done`), annulation/suppression sans dépense ; paramètre optionnel `$actorId`.
- `app/Controllers/FuelController.php` — passe `Auth::id()` à la couche carburant (auteur de la dépense générée).
- `app/Controllers/MaintenanceController.php` — passe `Auth::id()` (création, modification, clôture, annulation).
- `MEMORY.md` — entrée Lot 7 Partie 1.

Non inclus (volontairement) : `.env`, `vendor/`, `storage/documents/`, `database/schema.sql` (inchangé).

## Exécution (MAMP)

Depuis la racine du projet, après extraction :

```bash
/Applications/MAMP/bin/php/php8.5.2/bin/php database/lot7_setup.php --dry-run
/Applications/MAMP/bin/php/php8.5.2/bin/php database/lot7_setup.php
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot7_repos.php
/Applications/MAMP/bin/php/php8.5.2/bin/php database/test_lot6_repos.php
```

`lot7_setup.php` rattache les pleins et maintenances déjà enregistrés à leur transaction (auteur : plus ancien utilisateur actif de chaque entreprise). Les écritures suivantes sont synchronisées automatiquement.

Remarque acteur : sans utilisateur identifié (scripts CLI/imports), la liaison est différée (`transaction_id` NULL) et rattrapable par `backfill()` ; dans l’application web, l’auteur est toujours l’utilisateur connecté.

Hors périmètre (Partie 2) : écrans Finances et export CSV.
