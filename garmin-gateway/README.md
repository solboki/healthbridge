# Passerelle Garmin de Health Bridge

Garmin ne propose pas d'accès officiel aux particuliers. Cette passerelle est un petit service à part, qui se connecte à Garmin Connect comme le font les applications de Garmin, grâce à la bibliothèque libre `python-garminconnect`. Health Bridge lui parle ; elle parle à Garmin.

Elle est facultative. Sans elle, Health Bridge fonctionne normalement avec les autres fabricants.

## À savoir avant de l'installer

- **Accès non officiel.** Garmin peut le bloquer ou le casser à tout moment, sans préavis. Dans ce cas, seule la passerelle est touchée, et il faut attendre une mise à jour de la bibliothèque.
- **Mot de passe.** Chaque utilisateur saisit l'e-mail et le mot de passe de son compte Garmin dans Health Bridge. Ils traversent le serveur une fois et ne sont enregistrés nulle part. Seule la session obtenue est conservée, chiffrée, dans la base de Nextcloud.
- **Code de vérification.** Si le compte Garmin en demande un, il est demandé à la connexion, puis de nouveau quand Garmin met fin à la session.
- **Usage personnel.** Cet accès n'est pas prévu par les conditions d'utilisation de Garmin. Ne l'utilisez que pour vos propres données.

## Ce que fait la passerelle, et ce qu'elle ne fait pas

- Elle ne garde rien : ni mot de passe, ni session, ni mesure. Elle n'écrit pas sur le disque.
- Elle n'accepte que les requêtes qui portent le secret partagé avec Health Bridge.
- Elle ne doit pas être joignable depuis Internet. Ne publiez jamais son port (pas d'option `-p`).
- Ses journaux ne contiennent que la méthode, l'adresse et le résultat de chaque requête.

## Installation avec Docker

Les commandes supposent Nextcloud AIO, dont le réseau Docker s'appelle `nextcloud-aio`. Vérifiez-le avec `sudo docker network ls`.

1. Construire l'image, depuis ce dossier :

   ```
   sudo docker build -t healthbridge-garmin:0.1.1 .
   ```

2. Créer le secret partagé, dans un fichier lisible par vous seul :

   ```
   (umask 077; echo "HB_GATEWAY_SECRET=$(openssl rand -hex 32)" > ~/healthbridge-garmin.env)
   ```

3. Lancer la passerelle :

   ```
   sudo docker run -d --name healthbridge-garmin --restart unless-stopped \
     --network nextcloud-aio --env-file ~/healthbridge-garmin.env \
     --read-only --tmpfs /tmp --cap-drop ALL --security-opt no-new-privileges \
     healthbridge-garmin:0.1.1
   ```

4. Vérifier qu'elle a démarré :

   ```
   sudo docker logs healthbridge-garmin
   ```

   La première ligne doit annoncer « Health Bridge Garmin gateway 0.1.1 ».

5. Dans Nextcloud, Paramètres d'administration, section « Données de santé », bloc Garmin :
   - Adresse de la passerelle : `http://healthbridge-garmin:8765`
   - Secret de la passerelle : la valeur après `HB_GATEWAY_SECRET=` dans `~/healthbridge-garmin.env`

   À l'enregistrement, la page indique si la passerelle répond.

6. Chaque utilisateur se connecte ensuite depuis ses Paramètres personnels, section « Données de santé ».

Les échanges entre Nextcloud et la passerelle sont en HTTP simple, à l'intérieur du réseau Docker privé de la machine. Ne placez pas la passerelle sur une autre machine sans ajouter du chiffrement entre les deux.

## Données récupérées

| Donnée Garmin | Type Health Bridge |
| --- | --- |
| Résumé du jour | `steps`, `distance`, `floors_climbed`, `active_calories`, `total_calories`, `activity_moderate_duration`, `activity_intense_duration`, `heart_rate_day_min`, `heart_rate_day_max`, `resting_heart_rate` |
| Nuit | `sleep_duration`, `sleep_time_in_bed`, `sleep_deep_duration`, `sleep_light_duration`, `sleep_rem_duration`, `sleep_awake_duration`, `sleep_wakeups`, `sleep_score`, `respiratory_rate_sleep_avg`, `heart_rate_sleep_avg` |
| Pesée | `weight`, `fat_ratio`, `bone_mass`, `muscle_mass` |

À chaque synchronisation, Health Bridge relit les trois derniers jours, puis remonte l'historique de 14 jours supplémentaires. Un an d'historique demande donc environ un jour. Ce rythme lent est volontaire : il évite de se faire bloquer par Garmin.

Le stress, la « Body Battery », la variabilité cardiaque et les séances de sport ne sont pas encore repris.

## Mise à jour et arrêt

Pour mettre à jour : reconstruire l'image, puis `sudo docker rm -f healthbridge-garmin` et relancer la commande de l'étape 3. Aucune donnée n'est perdue, la passerelle ne garde rien.

Pour tout retirer : `sudo docker rm -f healthbridge-garmin`, puis videz les deux champs Garmin dans l'administration de Health Bridge.

## Développement

```
python3 -m venv .venv && .venv/bin/pip install -r requirements.txt
.venv/bin/python -m unittest discover -s tests -t .
```

Les tests ne contactent jamais Garmin. Pour un essai local : `HB_GATEWAY_SECRET=... HB_GATEWAY_BIND=127.0.0.1 .venv/bin/python -m healthbridge_garmin.server`.

Interface de la passerelle (JSON, en-tête `Authorization: Bearer <secret>`) :

| Adresse | Rôle |
| --- | --- |
| `GET /v1/health` | Version de la passerelle et de la bibliothèque |
| `POST /v1/login` | `{email, password}` → `{status: "ok", tokens}` ou `{status: "needs_code", state}` (`state` est un texte à renvoyer tel quel) |
| `POST /v1/login/code` | `{state, code}` → `{status: "ok", tokens}` |
| `POST /v1/fetch` | `{tokens, ranges: [{from, to}]}` → `{status: "ok", tokens, points, failed_days}` |

Une erreur attendue est renvoyée avec `status: "error"`, un `code` (`auth_failed`, `auth_revoked`, `rate_limited`, `bad_request`, `unexpected`) et un message sans donnée personnelle.

## Licence

AGPL-3.0-or-later, comme Health Bridge.
