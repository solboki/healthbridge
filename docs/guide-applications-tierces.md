# Guide technique : utiliser les données de Health Bridge dans une autre application

Ce guide s'adresse à qui écrit un programme, un tableau de bord ou une intégration qui lit les mesures gardées par Health Bridge. Il décrit la version 0.14 de l'application.

## En bref

Trois portes existent. Toutes sont en **lecture seule** et ne donnent que les mesures du compte qui s'authentifie.

| Porte | Pour quel usage | Adresse |
| --- | --- | --- |
| API REST | Un programme qui lit régulièrement les mesures | `/ocs/v2.php/apps/healthbridge/api/v1/…` |
| Serveur MCP | Un assistant (MCP : Model Context Protocol), ou un programme qui veut des résumés déjà calculés | `/apps/healthbridge/mcp` |
| Export de fichier | Une copie complète, à la main | Paramètres personnels, boutons CSV et JSON |

Aucune porte ne permet d'écrire, de corriger ou de supprimer une mesure. Il n'existe pas de notification : un programme tiers doit interroger l'API à son rythme.

Dans les exemples, remplacez `cloud.exemple.fr` par l'adresse de votre Nextcloud.

## Authentification

Health Bridge s'appuie sur les comptes de Nextcloud. Il n'a pas encore de jetons à lui.

1. Dans Nextcloud, ouvrez Paramètres personnels, puis Sécurité.
2. Créez un **mot de passe d'application**, un par programme tiers. Donnez-lui un nom parlant.
3. Le programme l'envoie à chaque requête, en HTTPS.

| Porte | En-tête accepté |
| --- | --- |
| API REST | `Authorization: Basic` (utilisateur et mot de passe d'application) |
| Serveur MCP | `Authorization: Bearer MOT-DE-PASSE-D-APPLICATION`, ou `Basic` |

Points de sécurité à connaître :

- Un mot de passe d'application donne accès à **tout le compte Nextcloud** (fichiers, agenda…), pas seulement aux mesures. Confiez-le seulement à un programme en qui vous avez confiance. Des jetons limités aux mesures sont prévus, pas encore écrits.
- Supprimer le mot de passe d'application dans Nextcloud coupe l'accès aussitôt.
- Après plusieurs mots de passe faux, Nextcloud ralentit les réponses pour l'adresse d'où ils viennent.
- N'écrivez jamais ce mot de passe dans un dépôt de code ni dans un journal.

## Le modèle de données

### Une mesure

Une mesure est une valeur, d'un type, à un moment, venue d'une source.

| Champ | Contenu | Exemple |
| --- | --- | --- |
| `type` | Nom du type, indépendant des marques | `weight` |
| `value` | Nombre décimal | `72.4` |
| `unit` | Unité, en code UCUM (la norme d'unités utilisée par FHIR) | `kg` |
| `measured_at` | Moment de la mesure, en temps universel (UTC), au format ISO 8601 | `2026-11-26T06:30:00Z` |
| `provider` | Source de la mesure | `withings` |

Le compte Nextcloud n'apparaît jamais dans les réponses.

### Deux natures de mesures

Chaque type est soit une mesure ponctuelle, soit un total.

- **Mesure ponctuelle** (poids, tension…) : elle porte l'heure où elle a été prise. Il peut y en avoir plusieurs par jour.
- **Total d'un jour** (pas, distance, calories…) : une valeur par jour et par source, datée de **midi, heure locale de l'utilisateur**. Le total du jour en cours grossit au fil des synchronisations : relisez les derniers jours à chaque passage.
- **Total d'une nuit ou d'une sieste** (durée de sommeil, phases…) : une valeur par sommeil, datée de l'**heure du réveil**. L'heure du coucher se retrouve en retirant `sleep_time_in_bed`. Deux sommeils le même jour s'additionnent.

### Les sources

| Code | Source |
| --- | --- |
| `withings` | Connexion à Withings |
| `garmin` | Connexion à Garmin, par la passerelle |
| `renpho` | Connexion à Renpho, ou fichier CSV de l'app Renpho |
| `apple_health` | Export de l'app Santé d'Apple |
| `gadgetbridge` | Base de données de l'app Gadgetbridge |

**Attention aux doublons.** Deux sources peuvent compter la même journée (une montre Withings et une montre Garmin, ou Garmin puis Gadgetbridge pour la même montre). L'API donne les deux valeurs, sans choisir. N'additionnez jamais deux sources : choisissez-en une par jour.

La page « Santé » permet d'afficher deux sources comme une seule. Ce réglage ne concerne que cette page : l'API, le serveur MCP et les exports distinguent toujours les sources.

### Les unités

- Durées en secondes (`s`), distances en mètres (`m`), masses en kilogrammes (`kg`), tours de taille et autres mensurations en centimètres (`cm`), températures en degrés Celsius (`Cel`).
- Tension en millimètres de mercure (`mm[Hg]`), fréquences par minute (`/min`), glycémie en `mmol/L`.
- Les grandeurs sans unité physique sont notées entre accolades : `{steps}`, `{floors}`, `{count}`, `{score}`, `{ratio}`.
- `floors_climbed` est un nombre d'étages, pas un dénivelé en mètres.
- `hydration` est une masse d'eau du corps, en kilogrammes. L'eau bue est `water_intake`, en millilitres.

### Les types de mesures

La liste qui fait foi est dans le code : `lib/Model/MeasureType.php`. Un compte ne contient en général qu'une partie de ces types : demandez `/api/v1/types` pour savoir lesquels.

**Corps**

| Type | Unité | Sens | Nature |
| --- | --- | --- | --- |
| `weight` | `kg` | Poids | mesure |
| `fat_ratio` | `%` | Taux de masse grasse | mesure |
| `fat_mass` | `kg` | Masse grasse | mesure |
| `fat_free_mass` | `kg` | Masse maigre | mesure |
| `muscle_mass` | `kg` | Masse musculaire | mesure |
| `bone_mass` | `kg` | Masse osseuse | mesure |
| `hydration` | `kg` | Masse hydrique | mesure |
| `height` | `m` | Taille | mesure |
| `temperature` | `Cel` | Température | mesure |
| `body_temperature` | `Cel` | Température corporelle | mesure |
| `skin_temperature` | `Cel` | Température cutanée | mesure |
| `bmi` | `kg/m2` | Indice de masse corporelle | mesure |
| `blood_glucose` | `mmol/L` | Glycémie | mesure |

**Mensurations**

| Type | Unité | Sens | Nature |
| --- | --- | --- | --- |
| `girth_neck` | `cm` | Tour de cou | mesure |
| `girth_shoulder` | `cm` | Tour d'épaules | mesure |
| `girth_chest` | `cm` | Tour de poitrine | mesure |
| `girth_waist` | `cm` | Tour de taille | mesure |
| `girth_abdomen` | `cm` | Tour de ventre | mesure |
| `girth_hip` | `cm` | Tour de hanches | mesure |
| `girth_arm`, `girth_arm_left`, `girth_arm_right` | `cm` | Tour de bras | mesure |
| `girth_thigh`, `girth_thigh_left`, `girth_thigh_right` | `cm` | Tour de cuisse | mesure |
| `girth_calf`, `girth_calf_left`, `girth_calf_right` | `cm` | Tour de mollet | mesure |
| `waist_hip_ratio` | `{ratio}` | Rapport taille-hanches | mesure |

**Cœur et respiration**

| Type | Unité | Sens | Nature |
| --- | --- | --- | --- |
| `bp_systolic` | `mm[Hg]` | Tension systolique | mesure |
| `bp_diastolic` | `mm[Hg]` | Tension diastolique | mesure |
| `resting_heart_rate` | `/min` | Fréquence cardiaque au repos | mesure |
| `heart_rate` | `/min` | Fréquence cardiaque, relevée à un moment | mesure |
| `heart_rate_day_avg`, `heart_rate_day_min`, `heart_rate_day_max` | `/min` | Fréquence cardiaque moyenne, la plus basse, la plus haute de la journée | mesure |
| `spo2` | `%` | Saturation en oxygène | mesure |
| `spo2_day_avg`, `spo2_day_min` | `%` | Oxygène sanguin moyen, le plus bas du jour | mesure |
| `respiratory_rate_day_avg` | `/min` | Fréquence respiratoire du jour | mesure |
| `heart_rate_variability` | `ms` | Variabilité cardiaque du jour | mesure |
| `heart_rate_variability_sleep` | `ms` | Variabilité cardiaque de la nuit | mesure |
| `pulse_wave_velocity` | `m/s` | Vitesse de l'onde de pouls | mesure |
| `vascular_age` | `a` | Âge vasculaire, en années | mesure |
| `vo2_max` | `mL/min/kg` | VO2 max | mesure |

**Activité** (totaux par jour)

| Type | Unité | Sens |
| --- | --- | --- |
| `steps` | `{steps}` | Pas |
| `distance` | `m` | Distance |
| `floors_climbed`, `floors_descended` | `{floors}` | Étages montés, descendus |
| `active_calories`, `resting_calories`, `total_calories` | `kcal` | Calories actives, au repos, totales |
| `activity_light_duration`, `activity_moderate_duration`, `activity_intense_duration` | `s` | Temps d'activité légère, modérée, intense |
| `sedentary_duration`, `active_duration`, `highly_active_duration` | `s` | Temps sédentaire, actif, très actif |
| `water_intake` | `mL` | Eau bue |

**Sommeil**

| Type | Unité | Sens | Nature |
| --- | --- | --- | --- |
| `sleep_duration` | `s` | Durée de sommeil | total |
| `sleep_time_in_bed` | `s` | Temps passé au lit | total |
| `sleep_deep_duration`, `sleep_light_duration`, `sleep_rem_duration` | `s` | Sommeil profond, léger, paradoxal | total |
| `sleep_awake_duration` | `s` | Temps d'éveil pendant la nuit | total |
| `sleep_wakeups` | `{count}` | Réveils | total |
| `snoring_duration` | `s` | Ronflements | total |
| `nap_duration` | `s` | Siestes | total |
| `sleep_score` | `{score}` | Score de sommeil | mesure |
| `sleep_latency` | `s` | Temps d'endormissement | mesure |
| `heart_rate_sleep_avg`, `heart_rate_sleep_min`, `heart_rate_sleep_max` | `/min` | Fréquence cardiaque pendant le sommeil | mesure |
| `respiratory_rate_sleep_avg`, `respiratory_rate_sleep_min`, `respiratory_rate_sleep_max` | `/min` | Fréquence respiratoire pendant le sommeil | mesure |
| `spo2_sleep_avg`, `spo2_sleep_min` | `%` | Oxygène sanguin pendant le sommeil | mesure |
| `stress_sleep_avg` | `{score}` | Stress moyen pendant le sommeil | mesure |
| `body_battery_sleep_gain` | `{score}` | Énergie regagnée pendant le sommeil | mesure |

**Stress et énergie**

| Type | Unité | Sens | Nature |
| --- | --- | --- | --- |
| `stress_avg`, `stress_max` | `{score}` | Stress moyen, le plus élevé du jour | mesure |
| `stress_rest_duration`, `stress_low_duration`, `stress_medium_duration`, `stress_high_duration` | `s` | Temps au repos, en stress faible, moyen, élevé | total |
| `body_battery_high`, `body_battery_low` | `{score}` | Réserve d'énergie la plus haute, la plus basse du jour | mesure |
| `body_battery_charged`, `body_battery_drained` | `{score}` | Énergie regagnée, dépensée dans le jour | total |

**Entraînement**

| Type | Unité | Sens | Nature |
| --- | --- | --- | --- |
| `fitness_age` | `a` | Âge physique, en années | mesure |
| `training_readiness` | `{score}` | Aptitude à l'entraînement | mesure |
| `workout_duration` | `s` | Durée d'une séance | total |
| `workout_distance` | `m` | Distance d'une séance | total |
| `workout_calories` | `kcal` | Calories d'une séance | total |
| `workout_elevation_gain` | `m` | Dénivelé positif d'une séance | total |
| `workout_training_load` | `{score}` | Charge d'entraînement d'une séance | total |
| `workout_heart_rate_avg`, `workout_heart_rate_max` | `/min` | Fréquence cardiaque moyenne, la plus haute d'une séance | mesure |

Les types `workout_…` sont les chiffres des séances de sport : une valeur par séance, datée du début de la séance. Ils sortent aussi par `/api/v1/measures`. Pour les avoir regroupés par séance, avec le sport et le nom, utilisez `/api/v1/workouts`.

### Une séance de sport

| Champ | Contenu |
| --- | --- |
| `id` | Identifiant donné par la source ; unique pour une source |
| `provider` | Source |
| `sport` | Code du sport |
| `name` | Nom donné à la séance, ou `null` |
| `started_at` | Début, en UTC |
| `measures` | Chiffres de la séance : `{type: {value, unit}}` ; objet vide s'il n'y en a pas |

Codes de sport connus : `running`, `trail_running`, `treadmill_running`, `track_running`, `indoor_running`, `walking`, `casual_walking`, `speed_walking`, `indoor_walking`, `hiking`, `mountaineering`, `cycling`, `road_biking`, `mountain_biking`, `gravel_cycling`, `indoor_cycling`, `virtual_ride`, `e_bike_fitness`, `e_bike_mountain`, `swimming`, `lap_swimming`, `open_water_swimming`, `strength_training`, `indoor_cardio`, `cardio`, `hiit`, `fitness_equipment`, `elliptical`, `stair_climbing`, `indoor_rowing`, `rowing`, `yoga`, `pilates`, `breathwork`, `meditation`, `stretching`, `dance`, `boxing`, `resort_skiing_snowboarding_ws`, `cross_country_skiing_ws`, `backcountry_skiing`, `snow_shoe_ws`, `tennis`, `padel`, `badminton`, `golf`, `soccer`, `basketball`, `rock_climbing`, `bouldering`, `indoor_climbing`, `paddling`, `kayaking`, `stand_up_paddleboarding`, `sailing`, `multi_sport`, `other`.

Une source peut envoyer un code qui n'est pas dans cette liste : il est gardé tel quel. Prévoyez ce cas.

## L'API REST

L'API suit les conventions OCS de Nextcloud.

- Base : `https://cloud.exemple.fr/ocs/v2.php/apps/healthbridge/api/v1`
- Méthode : `GET` seulement.
- En-têtes à envoyer : `OCS-APIRequest: true` et `Accept: application/json`.
- La réponse est emballée : les données sont dans `ocs.data`, l'état dans `ocs.meta`.

### `GET /types`

Les types présents dans le compte.

```
curl -u "utilisateur:mot-de-passe-d-application" \
     -H "OCS-APIRequest: true" -H "Accept: application/json" \
     "https://cloud.exemple.fr/ocs/v2.php/apps/healthbridge/api/v1/types"
```

```json
{
  "ocs": {
    "meta": { "status": "ok", "statuscode": 200, "message": "OK" },
    "data": {
      "types": [
        { "type": "steps", "unit": "{steps}", "count": 412 },
        { "type": "weight", "unit": "kg", "count": 96 }
      ]
    }
  }
}
```

### `GET /measures`

| Paramètre | Rôle | Défaut |
| --- | --- | --- |
| `type` | Un type de la liste ; sans lui, tous les types | tous |
| `from` | Début, inclus | le plus ancien |
| `to` | Fin, incluse | le plus récent |
| `limit` | Nombre de mesures par page, de 1 à 5000 | 500 |
| `offset` | Nombre de mesures à passer | 0 |

Les mesures sortent de la plus ancienne à la plus récente.

```json
{
  "measures": [
    { "type": "weight", "value": 72.4, "unit": "kg", "measured_at": "2026-11-26T06:30:00Z", "provider": "withings" }
  ],
  "limit": 500,
  "offset": 0,
  "more": false
}
```

(Contenu de `ocs.data`.) Quand `more` vaut `true`, redemandez avec `offset` augmenté de `limit`.

**Les dates.** `from` et `to` acceptent un nombre de secondes depuis 1970 (temps Unix) ou une date ISO 8601. Deux pièges :

- Une date sans heure, comme `2026-01-31`, vaut le **début** de ce jour. Avec `to=2026-01-31`, les mesures du 31 janvier ne sortent donc pas. Écrivez `to=2026-01-31T23:59:59Z`, ou le début du jour suivant.
- Une date sans fuseau est lue dans le fuseau du serveur. Pour un résultat sûr, donnez le fuseau (`Z` ou `+01:00`) ou un temps Unix.

### `GET /workouts`

Mêmes paramètres `from`, `to`, `limit`, `offset`, mêmes règles de dates. Les séances sortent de la plus ancienne à la plus récente.

```json
{
  "workouts": [
    {
      "id": "21345678901",
      "provider": "garmin",
      "sport": "running",
      "name": "Footing du matin",
      "started_at": "2026-11-22T08:02:11Z",
      "measures": {
        "workout_duration": { "value": 2710, "unit": "s" },
        "workout_distance": { "value": 8042.5, "unit": "m" },
        "workout_heart_rate_avg": { "value": 148, "unit": "/min" }
      }
    }
  ],
  "limit": 500,
  "offset": 0,
  "more": false
}
```

### Erreurs

| Code HTTP | Sens |
| --- | --- |
| 400 | `Unknown type` (type inconnu) ou `Invalid date` (date illisible), dans `ocs.data.message` |
| 401 | Authentification absente ou refusée |

### Exemple complet, en Python

Ce programme lit tous les poids d'une année, page après page. Il n'utilise que la bibliothèque standard.

```python
import base64
import json
import os
import urllib.parse
import urllib.request

BASE = "https://cloud.exemple.fr/ocs/v2.php/apps/healthbridge/api/v1"
USER = os.environ["NC_USER"]
PASSWORD = os.environ["NC_APP_PASSWORD"]  # jamais écrit dans le code


def get(path, **params):
    url = BASE + path + "?" + urllib.parse.urlencode(params)
    token = base64.b64encode(f"{USER}:{PASSWORD}".encode()).decode()
    request = urllib.request.Request(url, headers={
        "Authorization": "Basic " + token,
        "OCS-APIRequest": "true",
        "Accept": "application/json",
    })
    with urllib.request.urlopen(request, timeout=30) as answer:
        return json.load(answer)["ocs"]["data"]


def measures(**params):
    offset = 0
    while True:
        page = get("/measures", limit=1000, offset=offset, **params)
        yield from page["measures"]
        if not page["more"]:
            return
        offset += page["limit"]


for one in measures(type="weight", **{"from": "2026-01-01T00:00:00Z", "to": "2026-12-31T23:59:59Z"}):
    print(one["measured_at"], one["value"], one["unit"], one["provider"])
```

### Lire régulièrement sans tout relire

L'API ne dit pas ce qui a changé depuis le dernier passage. Une méthode simple et sûre :

1. Gardez dans votre programme la date de votre dernier passage.
2. À chaque passage, relisez depuis cette date **moins sept jours**. Les totaux des derniers jours peuvent avoir grossi, et une montre peut livrer des jours en retard.
3. Rangez chaque mesure sous la clé `(type, provider, measured_at)` et remplacez l'ancienne valeur par la nouvelle.

Un import de fichier (Apple Santé, Gadgetbridge) peut ajouter d'un coup des années de mesures anciennes. Après un tel import, relisez tout.

## Le serveur MCP

Le serveur MCP sert d'abord aux assistants. Un programme peut aussi l'appeler : il donne des résumés déjà calculés, dans le fuseau de l'utilisateur, ce que l'API REST ne fait pas.

- Adresse : `https://cloud.exemple.fr/apps/healthbridge/mcp`
- Transport : HTTP, une requête `POST` par message (« streamable HTTP », sans flux ni session). `GET` et `DELETE` répondent 405.
- Messages : JSON-RPC 2.0. Versions du protocole acceptées : `2025-11-25`, `2025-06-18`, `2025-03-26`, `2024-11-05`.
- Limites : 1200 requêtes par heure et par compte ; 256 Ko par requête ; 20 messages au plus dans un envoi groupé.
- Une requête faite par un navigateur depuis un autre site est refusée (403).

Méthodes utiles : `initialize`, `tools/list` (la description complète des outils et de leurs arguments), `tools/call`.

```
curl -H "Authorization: Bearer MOT-DE-PASSE-D-APPLICATION" -H "Content-Type: application/json" \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"health_summary","arguments":{"types":["steps"],"period":"month","from":"2026-01-01"}}}' \
     https://cloud.exemple.fr/apps/healthbridge/mcp
```

La réponse d'un outil est un texte qui contient du JSON : il est dans `result.content[0].text`. Quand `result.isError` vaut `true`, ce texte est un message d'erreur en anglais qui dit quoi corriger.

| Outil | Arguments | Réponse |
| --- | --- | --- |
| `health_overview` | aucun | Fuseau, sources avec leur nombre de mesures, et un tableau des types : `type`, `label`, `unit`, `kind` (`total` ou `reading`), `count`, `first`, `last`, `latest_value` |
| `health_summary` | `types` (1 à 12), `period` (`day`, `week`, `month`, `year`), `from`, `to` | Un tableau : `type`, `period_start`, `source`, `count`, `min`, `avg`, `max`, `sum`. 3000 lignes au plus |
| `health_measures` | `type`, `from`, `to`, `source`, `limit` (1000 par défaut, 5000 au plus), `offset` | Un tableau : `time`, `value`, `source`, puis `next_offset` et `more` |
| `health_workouts` | `from`, `to`, `sport`, `limit` (100 par défaut, 500 au plus), `offset` | Les séances, de la plus récente à la plus ancienne, avec `figures` |

Différences avec l'API REST :

- Les dates sont rendues dans le **fuseau de l'utilisateur**, pas en UTC.
- Une date seule (`2026-01-31`) couvre **tout le jour**, pour `from` comme pour `to`.
- Les tableaux sont donnés en colonnes (`columns`) et en lignes (`rows`), pour être courts.
- Dans `health_summary`, les semaines commencent le lundi, et les sources restent séparées.

## Les exports de fichier

Les deux exports se lancent depuis les paramètres personnels, dans une session du navigateur. Ils ne sont pas faits pour être appelés par un programme : utilisez l'API.

**CSV** : une ligne par mesure, séparateur virgule, première ligne de titres.

```
measured_at,type,value,unit,provider
2026-11-26T06:30:00Z,weight,72.4,kg,withings
```

**JSON** : les mesures et les séances, dans les mêmes formes que l'API.

```json
{
  "format": "healthbridge-export",
  "version": 1,
  "exported_at": "2026-12-25T09:00:00Z",
  "measures": [],
  "workouts": []
}
```

## Ce qui est stable, ce qui peut changer

- Les adresses en `/api/v1` et le format d'export `version: 1` gardent leurs champs. Un changement qui casserait un programme passerait par un `/api/v2` ou une `version: 2`.
- Des **types**, des **sources** et des **codes de sport** peuvent s'ajouter à chaque version. Un programme doit ignorer ce qu'il ne connaît pas, sans s'arrêter.
- Les outils MCP peuvent gagner des arguments. Lisez `tools/list` plutôt que de recopier leur description.
- Le fichier `CHANGELOG.md` dit ce qui change à chaque version.

## Limites à connaître

- Pas d'écriture : un programme tiers ne peut pas ajouter une mesure.
- Pas de détail dans la journée : l'activité est un total par jour, le sommeil un total par nuit. Les courbes minute par minute ne sont pas gardées.
- Pas de tracé GPS des séances.
- Pas de notification de changement, pas de jeton limité aux seules mesures.
- Les exemples de ce guide ont été écrits d'après le code. Ils n'ont pas été rejoués un par un sur un serveur réel : signalez toute différence.

## Respect des données

Les mesures de santé sont des données sensibles. Un programme tiers devrait ne lire que ce dont il a besoin, ne rien envoyer ailleurs sans que la personne le sache, et ne jamais écrire de valeur dans ses journaux.
