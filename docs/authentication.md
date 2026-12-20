# Comptes HKconnect

## Installer l’authentification

Depuis la racine du projet, appliquez la migration PHP en ligne de commande :

```powershell
php scripts/migrate_auth.php
php scripts/migrate_management.php
```

La première migration étend les rôles disponibles et crée les files de demandes d’accès équipe et de changements produits. La seconde ajoute les paramètres de gestion et de fidélité. Elles peuvent être relancées sans recréer leurs tables.

Les clients peuvent créer un compte depuis `public/login.html`. L’inscription exige l’acceptation des CGU du programme de fidélité et enregistre la date du consentement. Les commandes invitées restent disponibles.

L’écran général présente uniquement les modes « Connexion » et « Inscription ». La connexion utilise l’adresse e-mail et redirige chaque utilisateur vers son espace selon le rôle du compte.

## Provisionner les superadministrateurs

Les adresses des deux comptes superadministrateur sont fournies au script en arguments; elles ne sont donc pas exposées dans le dépôt. Aucun mot de passe n’est enregistré dans le code. Saisissez les mots de passe via une invite masquée PowerShell, puis exécutez le script :

```powershell
$secret1 = Read-Host "Mot de passe du superadministrateur 1" -AsSecureString
$secret2 = Read-Host "Mot de passe du superadministrateur 2" -AsSecureString
$pointer1 = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret1)
$pointer2 = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret2)
try {
  $env:HKCONNECT_SUPERADMIN_1_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer1)
  $env:HKCONNECT_SUPERADMIN_2_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer2)
  php scripts/create_super_admins.php "<email-superadmin-1>" "<email-superadmin-2>"
} finally {
  Remove-Item Env:HKCONNECT_SUPERADMIN_1_PASSWORD -ErrorAction SilentlyContinue
  Remove-Item Env:HKCONNECT_SUPERADMIN_2_PASSWORD -ErrorAction SilentlyContinue
  [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer1)
  [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer2)
}
```

Connectez-vous depuis `public/login.html`. Le script est idempotent et réinitialise les mots de passe des deux adresses à chaque exécution ; ne le relancez que pour une réinitialisation volontaire.

## Gestion des comptes équipe

Un superadministrateur peut ouvrir l’espace de gestion depuis l’administration et choisir le restaurant à gérer. Depuis l’administration, il peut aussi créer directement un compte Employé ou Restaurateur associé à un restaurant existant; ces comptes sont activés immédiatement. Aucun courriel automatique n’est envoyé : transmettez le mot de passe initial par un canal sûr. La création de comptes superadministrateur reste réservée au script CLI.

L’espace de gestion comprend les commandes en direct, le catalogue, les clients, les statistiques des sept derniers jours, les règles de fidélité et les réglages de la boutique. Une récompense fidélité doit être définie avant l’activation. Les unités sont créditées à la fin d’une commande, uniquement aux clients ayant accepté les CGU; une récompense atteinte est enregistrée par le personnel dans la liste des clients.

Depuis l’espace de gestion restaurateur ou employé, `public/employee-request.html` permet de demander un compte Responsable restaurant, Serveur/serveuse ou Livreur/livreuse. La demande est associée au compte qui l’a créée; elle stocke uniquement un hash du mot de passe. L’API refuse les demandes sans session autorisée. Aucun compte utilisable n’existe avant l’approbation d’un superadministrateur dans `public/admin.html`.

Après approbation, l’employé peut se connecter, mais les droits métier de ces fonctions restent désactivés tant qu’ils ne sont pas définis. Les API de gestion sont accessibles aux restaurateurs pour leur restaurant et aux superadministrateurs après sélection d’un restaurant. L’espace cuisine reste réservé au rôle restaurateur.

## Changements de produits soumis à validation

Les comptes restaurateur peuvent soumettre une demande d’ajout de produit ou de modification du prix/de la disponibilité. La carte et les commandes ne changent qu’après approbation par un superadministrateur. Chaque décision est enregistrée avec l’administrateur et l’heure de traitement.

Le projet ne gère pas de quantités numériques de stock et le module d’offres est reporté. Les offres ne peuvent donc pas encore être créées ou modifiées depuis l’application.

## Sécurité et déploiement

Les mots de passe sont stockés avec `password_hash`. Les sessions utilisent un cookie `HttpOnly`, `SameSite=Lax`; les mutations authentifiées exigent un jeton CSRF. Les comptes client utilisent une adresse e-mail et un mot de passe d’au moins 10 caractères. Utilisez HTTPS en production et protégez l’accès CLI ainsi que les identifiants de base de données.
