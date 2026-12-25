# Health Bridge

Health Bridge est une application Nextcloud. Elle rapatrie chez vous les mesures de vos appareils de santé connectés, puis vous laisse les brancher sur les outils de votre choix.

Health Bridge est une application jeune. Elle gère Withings (mesures ponctuelles, activité quotidienne, sommeil) et, de façon facultative et non officielle, Garmin (activité quotidienne, sommeil, stress, réserve d'énergie, variabilité cardiaque, forme, séances de sport, pesées). Elle sait aussi importer un fichier : l'export de l'app Santé d'Apple, le fichier CSV de l'app Renpho et la base de données de l'app Gadgetbridge, qu'elle peut suivre automatiquement. Elle est vérifiée par des tests automatiques et tourne sur une instance Nextcloud 35 réelle, celle de son auteur. Faites vos propres essais avant de lui confier des données auxquelles vous tenez.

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

Si vous vous étiez connecté avec une version antérieure à la 0.2.0, la page vous propose un bouton « Autoriser ». Il vous renvoie une fois chez Withings pour accorder la lecture de l'activité et du sommeil. Tout l'historique est alors importé, ce qui peut prendre une à deux minutes.

Point à vérifier lors de votre premier essai : Withings peut exiger que l'adresse de retour soit en HTTPS et joignable depuis Internet. La documentation publique ne le précise pas.

## Configuration de Garmin (facultatif)

Garmin ne propose pas d'accès officiel aux particuliers. Health Bridge passe par une petite passerelle à part, à installer à côté de Nextcloud. Son installation, ses limites et ses risques sont décrits dans `garmin-gateway/README.md`. Lisez-les avant de l'activer : l'accès n'est pas officiel, il demande votre mot de passe Garmin à la connexion, et il peut cesser de fonctionner sans préavis.

Une fois la passerelle lancée et déclarée dans l'administration, chaque utilisateur se connecte depuis ses Paramètres personnels avec l'e-mail et le mot de passe de son compte Garmin, puis un code de vérification si Garmin en envoie un.

L'historique Garmin est importé progressivement : les jours récents d'abord, puis 14 jours de plus à chaque synchronisation.

## Connexion de Renpho (mètre ruban connecté)

Health Bridge lit les mensurations prises avec le mètre ruban Renpho : tours de cou, d'épaules, de poitrine, de taille, de ventre, de hanches, de bras, de cuisses et de mollets, et le rapport taille-hanches. Il n'y a rien à installer ni à configurer dans l'administration : chaque utilisateur se connecte depuis ses Paramètres personnels, avec l'e-mail et le mot de passe de son compte Renpho. Un compte créé avec « Se connecter avec Apple » ou « avec Google » n'a pas de mot de passe et ne peut pas être lu.

Trois choses à savoir avant de l'activer :

- **L'accès n'est pas officiel.** Renpho ne propose pas d'accès ouvert. Health Bridge parle aux serveurs de Renpho comme le fait l'app Renpho Health, d'après le travail de bénévoles (projet `renpho-api`). Renpho peut le rendre inopérant sans préavis.
- **Renpho n'accepte qu'un appareil à la fois.** Quand Health Bridge se connecte, l'app est déconnectée sur votre tablette ou votre téléphone. Quand vous vous reconnectez à l'app, c'est la session de Health Bridge qui prend fin. La source passe alors « en attente », et Health Bridge ne se reconnecte que la nuit suivante, entre 2 h et 5 h (fuseau horaire de votre compte Nextcloud), ou tout de suite si vous cliquez sur « Synchroniser maintenant ». En pratique : vous vous reconnectez à l'app avant chaque séance de mesures, et vos mensurations arrivent dans Nextcloud la nuit suivante.
- **Votre mot de passe Renpho est gardé sur le serveur**, chiffré comme les jetons d'accès, pour permettre cette reconnexion. Utilisez un mot de passe qui ne sert à rien d'autre.

La balance Renpho n'est pas lue par cette voie : son historique s'importe en fichier CSV (voir ci-dessous).

## Importer un fichier

Certaines données ne peuvent pas être lues chez un fabricant. Apple Santé garde tout dans le téléphone, et les pesées d'une balance Renpho ne sont pas lues par la connexion décrite plus haut. Pour elles, Health Bridge lit un fichier que vous lui envoyez, depuis vos Paramètres personnels, section « Données de santé », rubrique « Importer un fichier ».

- **Apple Santé** : dans l'app Santé, touchez votre photo, puis « Exporter toutes les données de santé ». Envoyez le fichier `export.zip` tel quel.
- **Renpho** : dans l'app Renpho, exportez vos pesées au format CSV.

Le fichier est envoyé par morceaux, lu sur votre serveur, puis effacé. Un gros fichier est lu par une tâche de fond de Nextcloud : comptez quelques minutes. Renvoyer le même fichier, ou un export plus récent, n'ajoute rien en double.

Ce qu'il faut savoir sur Apple Santé :

- Le fichier contient des millions de lignes. Health Bridge les ramène à ce que donnent les autres sources : un total par jour, un sommeil par nuit, les fréquences cardiaques la plus basse, la plus haute et moyenne du jour. Les relevés (poids, tension, température) sont gardés tels quels.
- Quand le téléphone et la montre ont compté la même journée, la source qui a compté le plus est gardée. C'est une approximation : Apple, lui, mélange les deux heure par heure.
- Par défaut, ce que Withings et Garmin ont écrit dans Apple Santé est ignoré, puisque Health Bridge le lit déjà à la source. Une case permet de le garder.
- Le tracé GPS des séances, les électrocardiogrammes et les documents médicaux ne sont pas repris.

Les mesures importées portent la source `apple_health`, `renpho` ou `gadgetbridge`. Elles se suppriment source par source, au même endroit.

## Gadgetbridge (montres lues sans le service du fabricant)

[Gadgetbridge](https://gadgetbridge.org) est une app libre pour Android. Elle lit de nombreuses montres et bracelets (Garmin, Amazfit, Xiaomi, etc.) directement par Bluetooth, sans passer par le service du fabricant. Elle tourne aussi sur SailfishOS quand la prise en charge des apps Android y est installée.

Gadgetbridge n'accepte pas de greffon et n'envoie rien par Internet. En revanche, elle sait exporter sa base de données dans un fichier, à intervalle régulier. Health Bridge lit ce fichier. Il n'y a donc rien à installer de plus sur le téléphone, et aucun intermédiaire.

Mise en place :

1. Sur le téléphone, dans les paramètres de Gadgetbridge, cherchez la rubrique d'export automatique de la base de données (« Auto export » en anglais). Activez-la, choisissez un intervalle (par exemple 6 heures) et un emplacement pour le fichier `Gadgetbridge.db`.
2. Faites arriver ce fichier dans vos fichiers Nextcloud. Deux façons : choisir directement un dossier Nextcloud comme emplacement (l'app Nextcloud du téléphone le propose dans le sélecteur de fichiers), ou exporter dans un dossier du téléphone que l'app Nextcloud envoie automatiquement. Ces deux façons dépendent du téléphone et n'ont pas été essayées par l'auteur : vérifiez que la date du fichier change bien dans Nextcloud après un export.
3. Dans Nextcloud, Paramètres personnels, « Données de santé », rubrique « Suivre un fichier Gadgetbridge » : indiquez l'emplacement du fichier (par exemple `Gadgetbridge/Gadgetbridge.db`) ou de son dossier. Dans un dossier, le fichier `.db` le plus récent est pris.

Ensuite, tous les quarts d'heure, Health Bridge regarde si le fichier a changé. Si oui, il le relit en entier : la première lecture apporte tout l'historique, les suivantes ce qui est nouveau. Rien n'est enregistré deux fois. Pour un import unique, le fichier peut aussi être envoyé par « Importer un fichier ».

Ce qui est lu :

- Pour toutes les marques : fréquence cardiaque de la journée (moyenne, minimum, maximum), fréquence cardiaque au repos, stress, oxygène du sang, réserve d'énergie, fréquence respiratoire, variabilité cardiaque de la nuit, score de sommeil, poids, tension, séances de sport (durée, distance, calories, dénivelé, fréquence cardiaque, charge).
- Pour les montres Garmin seulement : pas, distance et calories actives de la journée, nuits de sommeil découpées en phases, siestes. Chaque marque compte ces données à sa façon, et seule celle de Garmin est écrite ici.

Ce qu'il faut savoir :

- **Le serveur doit avoir le module SQLite de PHP** (`pdo_sqlite`). Sans lui, la page le dit.
- Les journées suivent le fuseau horaire de votre compte Nextcloud. Une montre Garmin compte les pas depuis minuit à son heure : en voyage, le total d'une journée peut être faux.
- Si vous reliez aussi Garmin par la passerelle, les mêmes journées existent deux fois, sous deux sources (`garmin` et `gadgetbridge`). Le choix des sources, en haut de la page des graphiques, permet de n'en montrer qu'une.
- Le fichier contient aussi ce que Gadgetbridge garde d'autre (noms et adresses de vos appareils, par exemple). Il reste dans vos fichiers. Health Bridge n'y écrit rien et ne copie que les mesures et les séances.
- Le journal du serveur cite les noms des tables laissées de côté, avec leur nombre de lignes, jamais une valeur ni un nom d'appareil.
- Cette lecture a été écrite d'après le code source de Gadgetbridge et vérifiée par des tests sur des bases fabriquées. Elle n'a pas encore été confrontée à beaucoup de bases réelles : comparez quelques journées avec ce qu'affiche Gadgetbridge.

## Voir ses données

L'entrée « Santé » du menu principal ouvre une page de graphiques : un graphique par sorte de mesure, rangés par thème (corps, cœur, activité, sommeil). Une rangée de boutons choisit la période : 30 jours, 90 jours, 1 an ou tout.

- Les mesures ponctuelles (poids, tension…) sont des courbes.
- Les totaux par jour (pas, sommeil…) sont des colonnes. Sur une longue période, ils deviennent des moyennes par semaine, puis par mois ; le sous-titre du graphique le précise.
- Si deux fabricants fournissent la même mesure, chacun a sa courbe et garde toujours la même couleur.
- Sous chaque graphique, l'axe des dates donne le premier et le dernier jour de la période, et entre les deux autant de repères que la largeur le permet (des jours sur la vue 30 jours ; au-delà, seulement des mois avec leur année, comme « juin 15 » ou « déc. 26 »). Un petit trait marque chaque repère, nommé ou non.
- Chaque graphique affiche sa dernière valeur. Le survol, ou les flèches du clavier, donne la valeur à une date. « Afficher en tableau » donne les mêmes chiffres en clair.
- Chaque thème montre d'abord ses mesures principales (par exemple le poids, le taux de masse grasse et la masse musculaire pour le corps). Les autres attendent sous « Autres mesures », à déplier. La page se souvient de ce que vous avez déplié.
- Quand plusieurs sources ont des données, un bouton par source apparaît en haut de la page. Cliquez pour masquer ou réafficher une source ; le choix est gardé sur l'appareil.
- Deux sources peuvent être affichées comme une seule : c'est utile quand une application prend le relais d'une autre pour la même montre (par exemple Gadgetbridge après Garmin). Dans les paramètres personnels, rubrique « Afficher deux sources comme une seule », choisissez la première source et celle qui prend le relais. Elles partagent alors une seule courbe, un seul nom (« Garmin + Gadgetbridge ») et un seul bouton. Un jour où les deux ont mesuré, la première est gardée, pour ne rien compter deux fois ; une séance de sport vue par les deux n'apparaît qu'une fois. Seul l'affichage change : ce qui est enregistré, les exports, l'API et l'accès des assistants (MCP) distinguent toujours les sources. « Séparer » annule le lien.
- La rangée « Tendance » efface les hauts et les bas d'un jour à l'autre, avec trois forces. Tous les graphiques deviennent des courbes, et chacun dit de combien la mesure a bougé sur la période. Un jour sans mesure n'est jamais compté comme zéro.
  - « Légère » et « Moyenne » : chaque point devient la moyenne des jours mesurés qui l'entourent. En force moyenne, pour le corps et les mensurations : 7 jours pour la vue 30 jours, 14 pour 90 jours, 30 pour 1 an, 90 au-delà ; le double pour le cœur, l'activité, le sommeil, le stress et l'entraînement, qui varient beaucoup d'un jour à l'autre. En force légère, deux fois moins de jours.
  - « Forte » : seule la courbe de fond reste, sans aucune aspérité. Elle ne montre que les mouvements lents (deux à quatre inflexions sur la période choisie) et ne dessine rien au milieu d'une longue période sans mesure.

La page ne lit que vos propres mesures et ne fait appel à aucun service extérieur.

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
| `/api/v1/workouts` | Séances de sport, avec leur sport, leur nom et leurs chiffres, filtrables par `from`, `to`, avec `limit` et `offset` |

L'export complet en CSV ou en JSON se fait depuis la page des paramètres personnels.

Le détail (authentification, liste des types et des unités, format des réponses, pièges des dates, exemple en Python, serveur MCP) est dans le [guide technique pour les applications tierces](docs/guide-applications-tierces.md).

## Faire lire ses données par un assistant (MCP)

MCP (Model Context Protocol) est le langage que parlent les assistants comme Claude pour utiliser un outil extérieur. Health Bridge contient un serveur MCP : rien à installer à côté.

- Adresse : `https://cloud.exemple.fr/apps/healthbridge/mcp` (elle est affichée dans les paramètres personnels).
- Connexion : un mot de passe d'application Nextcloud (Paramètres personnels, Sécurité), créé exprès pour l'assistant. Le supprimer coupe l'accès.
- Droits : lecture seule, sur les mesures du compte du mot de passe. Aucun outil ne modifie ni ne supprime.

Ce que l'assistant lit part chez l'entreprise qui le fait tourner, le temps de l'analyse. C'est vous qui décidez de le brancher ; sans cela, rien ne sort du serveur.

| Outil | Rôle |
| --- | --- |
| `health_overview` | Types de mesures présents, unités, dates, dernière valeur, sources |
| `health_summary` | Nombre, minimum, moyenne, maximum et somme par jour, semaine, mois ou année, source par source |
| `health_measures` | Valeurs d'un type, une à une |
| `health_workouts` | Séances de sport avec leurs chiffres |

Avec Claude Code :

```
claude mcp add --transport http sante https://cloud.exemple.fr/apps/healthbridge/mcp \
       --header "Authorization: Bearer MOT-DE-PASSE-D-APPLICATION"
```

Avec un autre logiciel : choisissez le transport « HTTP » (ou « streamable HTTP ») et donnez le même en-tête `Authorization`. L'authentification « Basic » (`utilisateur:mot-de-passe-d-application`) marche aussi.

Pour un programme à vous, c'est du JSON-RPC 2.0 envoyé en POST :

```
curl -H "Authorization: Bearer MOT-DE-PASSE-D-APPLICATION" -H "Content-Type: application/json" \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"health_overview","arguments":{}}}' \
     https://cloud.exemple.fr/apps/healthbridge/mcp
```

Avec claude.ai (web, iPad, ordinateur) : ajoutez un connecteur personnalisé, sans connexion (« No sign in »), avec l'en-tête `Authorization: Bearer MOT-DE-PASSE-D-APPLICATION`. Le serveur doit être joignable depuis Internet, sur le port 443.

Un exemple de « skill » (une fiche de méthode pour Claude) se trouve dans `examples/skills/analyse-sante`. Copiez ce dossier dans `~/.claude/skills/` pour Claude Code.

### Comment lire les mesures

- Une mesure ponctuelle (poids, tension…) porte l'heure à laquelle elle a été prise.
- L'activité est un total par jour (`steps`, `distance`, `active_calories`…). Il porte la date du jour, à midi heure locale. Le total du jour en cours grossit au fil des synchronisations.
- Le sommeil est une valeur par nuit ou par sieste (`sleep_duration`, `sleep_deep_duration`, `sleep_score`…). Elle porte l'heure du réveil. L'heure du coucher se retrouve en retirant `sleep_time_in_bed`.
- Les durées sont en secondes (`s`). Les unités suivent UCUM ; les grandeurs sans unité physique sont notées entre accolades : `{steps}`, `{floors}`, `{count}`, `{score}`.
- `floors_climbed` est un nombre d'étages, pas un dénivelé en mètres : c'est ce que fournissent Withings et Garmin.
- Chaque mesure porte son fabricant (`provider`). Si vous portez une montre Withings et une montre Garmin, les pas du jour existent deux fois : à vous de choisir la source dans vos analyses.

## Ce qui est protégé, et ce qui ne l'est pas

Ce qui est en place :

- Les échanges avec Withings passent uniquement en HTTPS.
- L'application ne demande à Withings que deux droits de lecture : les mesures (`user.metrics`), l'activité et le sommeil (`user.activity`).
- Les jetons d'accès sont chiffrés en base avec le secret de l'instance. Le secret client l'est aussi, ainsi que la session Garmin.
- Le mot de passe Garmin n'est jamais enregistré : il traverse le serveur une fois, à la connexion.
- Le mot de passe Renpho, lui, est enregistré, chiffré avec le secret de l'instance : Renpho ferme la session à chaque connexion depuis l'app, et il faut pouvoir la rouvrir. C'est la seule exception.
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
- Séances de sport Withings et détail du sommeil minute par minute.
- Garmin : tracé GPS des séances ; courbes détaillées dans la journée. Emballage de la passerelle en application externe Nextcloud (ExApp).
- Export FHIR.
- Envoi facultatif des mesures vers l'application Nextcloud Health (version 3), qui offre déjà journal, statistiques et tableau de bord.

## Ajouter un fabricant

Écrivez une classe qui implémente `lib/Provider/IOAuthProvider.php` (le fabricant offre une API ouverte, comme Withings) ou `lib/Provider/ICredentialProvider.php` (connexion par e-mail et mot de passe : directement, comme Renpho, ou à travers une passerelle avec `IGatewayProvider`, comme Garmin), puis déclarez-la dans `lib/Provider/ProviderRegistry.php`. Le reste (stockage, synchronisation, API, export) est commun.

## Développement

```
composer install
composer test      # tests unitaires
composer lint      # syntaxe PHP
composer analyse   # analyse statique
node tests/js/chartmath.test.js   # calculs des graphiques
node tests/js/charts.smoke.js     # page des graphiques dans un faux navigateur
node tests/js/personal.import.js  # envoi d'un fichier dans un faux navigateur
```

Le code et ses commentaires sont en anglais, comme le veut l'usage des applications Nextcloud. L'interface existe en anglais, français, allemand (familier `de` et formel `de_DE`), espagnol, italien, néerlandais et portugais (`pt_PT` et `pt_BR`). Les fichiers sont dans `l10n/`.

Seul le français a été relu par une personne dont c'est la langue. Les autres traductions ont été écrites avec l'aide d'une machine : les corrections sont les bienvenues. Pour ajouter ou corriger une langue, écrivez un fichier JSON simple `{"texte anglais": "traduction"}` puis lancez `python3 tests/tools/l10n.py <langue> <fichier>` ; il fabrique les deux fichiers attendus par Nextcloud, et un test vérifie qu'aucun texte ne manque.

## Auteur

Boris Solodki est l'auteur de Health Bridge : il en décide les objectifs, les choix et les versions publiées, et il en répond.

## Outils d'intelligence artificielle utilisés

Le code, les tests, les traductions et la documentation ont été écrits avec l'aide d'un outil LLM (grand modèle de langage), sous la direction de l'auteur :

| Outil | Modèle | Version du modèle | Utilisé pour |
| --- | --- | --- | --- |
| Claude Code (Anthropic) | Claude Fable 5.2 | `claude-fable-5-2` | Toutes les versions publiées jusqu'ici (jusqu'à la 0.14.1) |

Chaque commit écrit avec cet outil le dit dans son message, par une ligne `Co-Authored-By`. Ce tableau est tenu à jour quand un autre modèle ou une autre version est utilisé.

## Licence

AGPL-3.0-or-later. Voir le fichier `LICENSE`.
