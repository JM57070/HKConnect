# HKconnect

Application de commande Click & Collect HK DONER avec espace client, gestion du restaurant et validation superadministrateur.

## Prérequis

- Apache avec PHP 8.1 ou ultérieur et PDO MySQL
- MySQL ou MariaDB
- XAMPP convient pour le développement local

## Installation locale

1. Créez/importez le schéma applicatif dans la base `hkconnect` et configurez Apache pour servir le projet. Aucun dump de données client/commande n’est inclus dans le dépôt.
2. Démarrez Apache et MySQL.
3. Depuis la racine du projet, appliquez la migration :

   ```powershell
   php scripts/migrate_auth.php
   php scripts/migrate_management.php
   ```

4. Ouvrez `http://localhost/hkconnect/public/index.html`.

La connexion à la base utilise par défaut `127.0.0.1`, la base `hkconnect` et l’utilisateur local `root` sans mot de passe, pour XAMPP. En dehors de ce cas, définissez `HKCONNECT_DB_HOST`, `HKCONNECT_DB_NAME`, `HKCONNECT_DB_USER` et `HKCONNECT_DB_PASSWORD` dans l’environnement du serveur. Ne stockez pas les secrets de production dans le dépôt.

## Accès et approbations

- L’écran général `public/login.html` propose Connexion et Inscription. Les inscriptions publiques créent des comptes client.
- Les comptes équipe peuvent demander un nouvel accès depuis les espaces de gestion. Un superadministrateur doit approuver la demande avant que le compte soit activé.
- Le superadministrateur peut aussi créer directement des comptes Employé ou Restaurateur et accéder à la gestion de chaque restaurant.
- Les changements de prix/disponibilité et les ajouts de produits attendent également une approbation superadministrateur.
- Les superadministrateurs se provisionnent avec `scripts/create_super_admins.php`. Les adresses sont fournies en arguments et les mots de passe via des variables d’environnement temporaires; voir `docs/authentication.md`.

## Sécurité du dépôt

Les fichiers `.env`, les configurations locales, les clés privées, les journaux et les sauvegardes sont ignorés par Git. Les mots de passe de compte ne doivent jamais être ajoutés au code ou à des scripts de test.
