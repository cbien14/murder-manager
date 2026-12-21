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

Comptes de test : `joueur1` … `joueur15` (1 à 10 adhérents), `mj` et `mj2` (membres ordinaires qui organisent déjà des parties). Mot de passe = identifiant.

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

**Il n'y a pas de rôle MJ.** Tout membre peut proposer une partie et en devient le MJ, pour cette partie seulement. Il peut être simple joueur dans celle d'un autre.

| Pour qui | Où | Quoi |
|---|---|---|
| Tous | Page « Appels à joueurs » | `[mm_appels]` : parties ouvertes |
| Joueurs | Page d'une partie | Candidater avec ses disponibilités, se désister |
| Joueurs | Mon espace › Je joue | `[mm_mon_espace]` : à venir, candidatures, historique, questionnaire (une fois retenu), fiches et documents |
| MJ | Mon espace › J'organise | Proposer une partie, puis la gérer : organisation et co-MJ, candidatures et date, questionnaire, casting, documents |
| MJ | Mon espace › J'organise | Ses scénarios et personnages, partage avec d'autres MJ, ses annonces Discord à transformer en parties |
| Admin | Admin WordPress › Murders | Toutes les parties et tous les scénarios, imports Discord, parties à valider, réglages |

Qui voit quoi :

- **Partie en préparation** : ses MJ, et les joueurs qu'ils ont retenus à la main.
- **Personnages et questionnaire modèle d'un scénario** : son auteur, les personnes avec qui il le partage, les MJ des parties qui l'utilisent (lecture seule), les administrateurs.
- **Personnages d'une partie, pour les joueurs** : masqués par défaut ; le MJ choisit.

Les simples membres sont redirigés de l'admin WordPress vers « Mon espace » (sauf leur page de profil). Réglages › « Organisation des parties » : réserver la proposition aux adhérents, exiger l'accord d'un administrateur avant l'ouverture d'un appel, limiter les documents.

## HelloAsso

Le site lit HelloAsso pour savoir qui est adhérent, et gère la billetterie HelloAsso de chaque partie.
En dev, gardez le **mode test** : il utilise la sandbox HelloAsso (https://www.helloasso-sandbox.com), sans vrai paiement.

1. Créer un compte d'association sur la sandbox HelloAsso, puis une campagne d'adhésion de test.
2. HelloAsso › Mon compte › Intégrations et API : créer une clé d'API (client id et secret).
3. Dans *Murders › Réglages › HelloAsso* : identifiant, secret, nom court de l'association, nom court de la campagne d'adhésion, début de saison.
4. *Tester la connexion*, puis *Lire les adhésions maintenant*.

- **Adhérents** : rapprochement par e-mail (champ « e-mail » du formulaire, sinon celui du payeur), toutes les heures. Le rôle adhérent donné par HelloAsso est retiré après la fin de saison et le délai de grâce ; un adhérent déclaré à la main n'est jamais retiré. Le plugin `helloadherents` peut continuer à créer les comptes.
- **Billetteries** : les admins créent l'événement dans HelloAsso, avec des tarifs nommés « Non adhérent·e », « Adhérent·e » et « MJ adhérent·e » (adhérent·e ayant mené une partie jouée cette saison), puis collent son adresse publique dans *Murders › Billetteries*. Le site relit les tarifs (à la liaison, toutes les heures et par le bouton « Relire la billetterie ») : un tarif absent reprend le plus proche, un tarif unique vaut pour tous. Les prix se changent uniquement dans HelloAsso ; les MJ les voient sans pouvoir les changer. L'API HelloAsso ne permet pas de créer une billetterie sans le privilège FormAdministration, réservé aux partenaires.
- **PAF** (participation aux frais) : la joueureuse retenu·e voit son tarif et le lien de paiement HelloAsso dans Mon espace. Le site relit les paiements de la billetterie (toutes les heures, sur notification, ou bouton « Relire la billetterie ») et les relie aux joueureuses par e-mail. Au tableau de bord : PAF moins chers que le tarif de la personne (« tarifs à vérifier »), paiements sans joueureuse, PAF à rembourser (désistement, annulation, doublon). Un·e admin peut noter un PAF payé hors HelloAsso.
- **Notifications** : déclarer dans HelloAsso l'adresse affichée dans les réglages (`/wp-json/mm/v1/helloasso`). Elle doit être joignable depuis internet : en local, les billets sont relus toutes les heures ou à la demande.

## Discord

1. Créer une application de **test** sur https://discord.com/developers/applications (ne pas utiliser celle de la prod en dev), ajouter un bot, activer l'intent *Message Content*.
2. Inviter le bot sur un serveur de test (voir, lire l'historique, envoyer des messages, intégrer des liens, ajouter des réactions, créer des fils publics, envoyer des messages dans les fils). Chaque annonce publiée par le site reçoit un fil de discussion à son nom.
3. Dans *Murders › Réglages* : Client ID, secret, jeton du bot, ID du serveur, salon d'annonces ; déclarer l'URL de redirection affichée dans le portail Discord.
4. Reprendre l'historique : `./dev.ps1 wp mm discord import --depuis=2024-09-01`.

En production, préférer les constantes dans `wp-config.php` : `MM_DISCORD_BOT_TOKEN`, `MM_DISCORD_CLIENT_SECRET`, etc.
