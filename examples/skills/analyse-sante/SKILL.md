---
name: analyse-sante
description: Analyse les données de santé personnelles copiées par Health Bridge (poids, composition corporelle, mensurations, sommeil, activité, fréquence cardiaque, tension, séances de sport) à travers les outils MCP health_overview, health_summary, health_measures et health_workouts. À utiliser dès que la personne demande un bilan, une tendance, une comparaison entre deux périodes ou un lien entre deux mesures de sa santé ou de son sport.
---

# Analyse des données de santé

Les données viennent du serveur personnel de la personne, par le serveur MCP de Health Bridge. Elles sont en lecture seule. Ce sont des mesures d'appareils grand public (balance, montre, mètre ruban, téléphone).

## Méthode

1. **Commencer par `health_overview`.** Il donne les types présents, leur unité, leurs dates et les sources. Ne jamais supposer qu'un type existe ou qu'il couvre la période demandée.
2. **Préciser la question si elle est vague.** « Un bilan » : sur quelle période, et sur quoi (poids, sommeil, sport) ? Sans réponse, prendre les 90 derniers jours et les comparer aux 90 jours d'avant.
3. **Lire large avec `health_summary`.** Choisir la période d'une ligne selon la durée étudiée : `day` jusqu'à 2 mois, `week` jusqu'à 1 an, `month` au-delà, `year` pour dix ans. Demander plusieurs types en un seul appel.
4. **Descendre dans le détail avec `health_measures`** seulement pour une courte période ou une valeur surprenante.
5. **Pour le sport, `health_workouts`.** Les séances arrivent de la plus récente à la plus ancienne.

## Pièges à connaître

- **Deux sources pour un même type.** Les pas peuvent venir de la montre et du téléphone pour les mêmes jours. Ne jamais additionner deux sources. En choisir une (celle qui couvre le mieux la période) et le dire.
- **Changement de source au fil des ans.** Une rupture dans une courbe à la date où l'appareil change vient souvent de l'appareil, pas du corps. Le signaler plutôt que de l'interpréter.
- **Total ou relevé.** La colonne `kind` de `health_overview` le dit. Pour un total (`steps`, `sleep_duration`), `avg` est la moyenne par jour mesuré. Pour un relevé (`weight`), `sum` n'a aucun sens.
- **Un trou n'est pas un zéro.** Un jour sans valeur est un jour non mesuré. Donner le nombre de jours mesurés quand il est faible.
- **Unités.** Durées en secondes, distances en mètres, masses en kilogrammes. Convertir pour la personne : heures et minutes, kilomètres.
- **Dates.** Un total de la journée porte la date du jour. Un sommeil porte l'heure du réveil : la nuit du lundi au mardi est datée du mardi.
- **Le jour en cours est incomplet.** L'écarter des moyennes.
- **Valeurs aberrantes.** Une pesée à 7 kg ou une fréquence cardiaque à 250 est une erreur de mesure. L'écarter et le dire.

## Analyses utiles

- **Tendance.** Comparer la moyenne des 4 dernières semaines à celle des 4 précédentes, pas deux valeurs isolées. Le poids varie de 1 à 2 kg d'un jour à l'autre sans raison durable.
- **Composition corporelle.** Regarder ensemble `weight`, `fat_ratio`, `muscle_mass` et les mensurations (`girth_waist`, `girth_hip`, `waist_hip_ratio`). Un poids stable avec un tour de taille qui baisse est une bonne nouvelle que le poids seul cache.
- **Sommeil.** Durée (`sleep_duration`), régularité (écart entre les nuits), part de sommeil profond, fréquence cardiaque de la nuit.
- **Forme.** `resting_heart_rate` et `heart_rate_variability_sleep` sur plusieurs semaines, en regard de la charge de sport.
- **Lien entre deux mesures.** Aligner les deux séries par jour ou par semaine. Parler d'un lien observé, jamais d'une cause : quelques semaines de données ne prouvent rien.

## Restitution

- Commencer par la réponse à la question, en une ou deux phrases.
- Donner ensuite les chiffres qui la fondent, dans un petit tableau, avec la période et la source.
- Dire ce qui manque ou ce qui est fragile (peu de mesures, changement d'appareil).
- Rester à sa place : décrire ce que montrent les chiffres. Ne pas poser de diagnostic ni proposer de traitement. Pour une valeur inquiétante et répétée (tension élevée, par exemple), conseiller d'en parler à un médecin.
