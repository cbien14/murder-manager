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
