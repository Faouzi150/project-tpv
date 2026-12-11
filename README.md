# Transport SaaS (project-tpv)

SaaS multi-entreprises de gestion de transport par autobus : PHP MVC, MySQL (PDO), MAMP.

## Installation locale (MAMP)
1. Importer dans phpMyAdmin, dans cet ordre : `database/schema.sql`, `database/triggers.sql`,
   `database/seed_reference.sql`, `database/seed_plans.sql`.
2. Copier `.env.example` en `.env` et vérifier les paramètres MySQL (MAMP : port 8889, root / root).
3. MAMP > Préférences > Serveur : Document Root = `.../project-tpv/public`, puis redémarrer les serveurs.
4. Ouvrir http://localhost:8888/ puis /health et /health/db.

## Règles
- Seul le dossier `public/` est exposé au web.
- `.env` n'est jamais versionné ni partagé.
- Journaux : `storage/logs/`.
