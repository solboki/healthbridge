# Health Bridge

Health Bridge est une application Nextcloud. Elle rapatrie chez vous les mesures de vos appareils de santé connectés, puis vous laisse les brancher sur les outils de votre choix.

Cette version 0.1.0 est un squelette. Elle gère un seul fabricant, Withings. Elle a été vérifiée par des tests automatiques, mais pas encore installée sur une instance Nextcloud réelle. Ne lui confiez pas de données auxquelles vous tenez avant vos propres essais.

## Le principe

Votre serveur parle directement au fabricant. Aucun service intermédiaire ne voit passer vos données. Chaque instance déclare pour cela sa propre « application développeur » chez le fabricant.

Les mesures sont rangées dans un vocabulaire commun, indépendant des marques. Un poids reste un poids, qu'il vienne de Withings ou d'un autre. Les unités suivent la norme UCUM, utilisée par FHIR (la norme d'échange des données médicales).

## Installation

Nextcloud 33 à 35 et PHP 8.2 au minimum.

Copiez le dossier `healthbridge` dans le dossier `custom_apps` de votre Nextcloud, puis activez l'application :

```
docker exec -u www-data <conteneur-nextcloud> php occ app:enable healthbridge
```

Les tâches de fond de Nextcloud doivent être actives (mode « Cron » recommandé). La synchronisation tourne une fois par heure.

## Configuration de Withings

1. Ouvrez Paramètres d'administration, section « Données de santé ». Copiez l'adresse de retour affichée.
2. Créez une application sur https://developer.withings.com/dashboard/ (offre « Public API », gratuite). Collez l'adresse de retour.
3. Reportez l'identifiant client et le secret client dans Nextcloud.
4. Chaque utilisateur ouvre ensuite ses Paramètres personnels, section « Données de santé », et clique sur « Connecter ».

Point à vérifier lors de votre premier essai : Withings peut exiger que l'adresse de retour soit en HTTPS et joignable depuis Internet. La documentation publique ne le précise pas.

## Lire ses données depuis un autre outil

L'API est en lecture seule. Elle ne renvoie que les mesures du compte qui s'authentifie.

Créez d'abord un mot de passe d'application (Paramètres personnels, Sécurité). Puis :

```
curl -u "utilisateur:mot-de-passe-d-application" \
     -H "OCS-APIRequest: true" -H "Accept: application/json" \
     "https://cloud.exemple.fr/ocs/v2.php/apps/healthbridge/api/v1/measures?type=weight&from=2026-01-01"
```

| Adresse | Rôle |
| --- | --- |
| `/api/v1/types` | Types de mesures présents, avec leur unité et leur nombre |
| `/api/v1/measures` | Mesures, filtrables par `type`, `from`, `to`, avec `limit` et `offset` |

L'export complet en CSV ou en JSON se fait depuis la page des paramètres personnels.

## Ce qui est protégé, et ce qui ne l'est pas

Ce qui est en place :

- Les échanges avec Withings passent uniquement en HTTPS.
- L'application ne demande à Withings que le droit de lire les mesures (`user.metrics`).
- Les jetons d'accès sont chiffrés en base avec le secret de l'instance. Le secret client l'est aussi.
- Aucun jeton, aucun secret et aucune mesure n'est écrit dans les journaux.
- Chaque requête sur les mesures est limitée à un seul utilisateur. Il n'existe aucune lecture transversale.
- La suppression d'un compte Nextcloud supprime ses jetons et ses mesures.

Les limites à connaître :

- Les mesures elles-mêmes sont stockées en clair dans la base de données. Leur protection repose sur le chiffrement du disque de la machine et sur le chiffrement des sauvegardes. Ces deux réglages sont de votre responsabilité.
- L'administrateur de l'instance peut techniquement lire les données. C'est inévitable : c'est le serveur qui les collecte.
- Les données restent aussi chez le fabricant. Health Bridge en crée une copie maîtrisée, il ne retire rien.
- Un mot de passe d'application donne accès à tout le compte Nextcloud, pas seulement aux données de santé. Des jetons limités aux seules mesures sont prévus (voir plus bas).
- « Déconnecter » efface les jetons ici, mais ne révoque pas l'autorisation chez Withings. Retirez-la aussi depuis votre compte Withings.

## Suite prévue

- Jetons d'accès propres à l'application, limités à certains types de mesures et révocables un par un.
- Journal des accès consultable par l'utilisateur.
- Révocation de l'autorisation côté Withings à la déconnexion (demande une requête signée).
- Sommeil et activité Withings (droits `user.activity` et `user.sleepevents`).
- Connecteur Garmin, isolé dans un module séparé, car Garmin n'offre pas d'API ouverte aux particuliers.
- Export FHIR.
- Envoi facultatif des mesures vers l'application Nextcloud Health (version 3), qui offre déjà journal, statistiques et tableau de bord.

## Ajouter un fabricant

Écrivez une classe qui implémente `lib/Provider/IProvider.php`, puis déclarez-la dans `lib/Provider/ProviderRegistry.php`. Le reste (stockage, synchronisation, API, export) est commun.

## Développement

```
composer install
composer test      # tests unitaires
composer lint      # syntaxe PHP
composer analyse   # analyse statique
```

Le code et ses commentaires sont en anglais, comme le veut l'usage des applications Nextcloud. L'interface est traduite en français (`l10n/`).

## Licence

AGPL-3.0-or-later. Voir le fichier `LICENSE`.
