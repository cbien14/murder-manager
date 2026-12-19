# Murders — environnement de dev

Développement du plugin WordPress **Murder Manager** (organisation des parties de murder de l'association) dans un environnement Docker local, isolé de la prod.

## Démarrage (Windows / PowerShell)

```powershell
./dev.ps1 up      # démarre les conteneurs
./dev.ps1 init    # installe WordPress + plugin + données de test
```

| Service | URL |
|---|---|
| Site WordPress | http://localhost:8090 (admin / admin) |
| phpMyAdmin | http://localhost:8091 |
| Mailpit (tous les e-mails envoyés) | http://localhost:8025 |

Comptes de test : `mj` / `mj` (MJ), `mj2` / `mj2`, `joueur1` … `joueur15` (mot de passe = identifiant ; 1 à 10 adhérents).

## Commandes

| Commande | Effet |
|---|---|
| `./dev.ps1 wp <args>` | WP-CLI (ex. `./dev.ps1 wp mm seed --reset`) |
| `./dev.ps1 test` | tests PHPUnit du plugin |
| `./dev.ps1 composer <args>` | composer dans le dossier du plugin |
| `./dev.ps1 logs [service]` / `debuglog` | logs Docker / debug.log de WordPress |
| `./dev.ps1 reset` | détruit tout (volumes compris) et réinstalle |
| `./dev.ps1 down` | arrête les conteneurs |

Le code du plugin est dans `plugins/murder-manager` (monté dans le conteneur : les modifications sont visibles immédiatement).

## Mise en production

Copier `plugins/murder-manager` sans les fichiers listés dans `.distignore` (tests, vendor, composer) et l'installer via l'admin WordPress de la prod.

## Fonctionnalités du plugin

| Pour qui | Où | Quoi |
|---|---|---|
| MJ | Admin › Murders › Parties | Organiser une partie : scénario, co-MJ, lieu, places, réservée aux adhérents, dates proposées, formulaire de casting |
| MJ | Partie › Candidatures | Grille joueurs × dates, meilleure date, fixer la date, retenir / attente / refuser |
| MJ | Partie › Casting | Réponses au questionnaire, vœux, attribution des personnages (proposition auto), publication |
| MJ | Partie › Documents | Fiches personnage, fiches de jeu, univers ; distribution aux joueurs |
| Joueurs | Page « Appels à joueurs » | `[mm_appels]` : parties ouvertes |
| Joueurs | Page d'une partie | Candidater avec dispos + questionnaire, se désister |
| Joueurs | Page « Mon espace » | `[mm_mon_espace]` : à venir, candidatures, historique, fiches et documents |
| Admin | Murders › Réglages | Adhérents, pages, Discord |
| MJ | Murders › Imports Discord | Annonces trouvées sur Discord à relire puis transformer en parties |

## Discord

1. Créer une application de **test** sur https://discord.com/developers/applications (ne pas utiliser celle de la prod en dev), ajouter un bot, activer l'intent *Message Content*.
2. Inviter le bot sur un serveur de test (voir, lire l'historique, envoyer des messages, intégrer des liens, ajouter des réactions).
3. Dans *Murders › Réglages* : Client ID, secret, jeton du bot, ID du serveur, salon d'annonces ; déclarer l'URL de redirection affichée dans le portail Discord.
4. Reprendre l'historique : `./dev.ps1 wp mm discord import --depuis=2024-09-01`.

En production, préférer les constantes dans `wp-config.php` : `MM_DISCORD_BOT_TOKEN`, `MM_DISCORD_CLIENT_SECRET`, etc.
