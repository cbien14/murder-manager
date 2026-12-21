# Étude de sécurité — plugin Murder Manager

*Décembre 2026. Audit du code du plugin (`plugins/murder-manager`, ~11 500 lignes) et tests d'attaque sur l'environnement Docker local uniquement. La prod n'a pas été touchée.*

Gravités : **Moyenne** = à corriger avant la mise en prod ; **Faible** = à corriger quand possible ; **Prod** = réglage d'hébergement à faire en prod, pas dans le plugin.

## Synthèse

Le plugin est globalement solide : pas d'injection SQL, pas de XSS trouvée, chaque action vérifie un jeton (nonce) **et** les droits, et les fiches protégées ne fuient pas. Les points faibles sont concentrés sur **la connexion Discord** et sur **la gestion RGPD** (pas d'export ni d'effacement des données du plugin, pas de durée de conservation).

| # | Gravité | Sujet |
|---|---|---|
| S1 | Moyenne | Connexion Discord : le `state` OAuth n'est pas lié au navigateur (CSRF de connexion) — **corrigé** |
| S2 | Moyenne | N'importe quel compte Discord peut créer un compte sur le site — **corrigé** |
| S3 | Moyenne | Connexion Discord rattachée par e-mail à n'importe quel compte, administrateurs compris — **corrigé** |
| S4 | Faible | Identifiants de connexion visibles publiquement (API REST, pages auteur) — **corrigé** |
| S5 | Faible | Le champ « membre » permet de tester si une adresse e-mail a un compte — **corrigé** |
| D1 | Moyenne | Pas d'export ni d'effacement RGPD des données du plugin — **corrigé** |
| D2 | Moyenne | La suppression d'un compte laisse ses données dans les tables du plugin — **corrigé** |
| D3 | Moyenne | Aucune durée de conservation (imports Discord, réponses, journaux, adhésions) — **corrigé** |
| D4 | Moyenne | Le lieu de la partie est public (site et Discord), souvent une adresse personnelle — **corrigé** |
| D5 | Faible | Toute la liste des adhérent·es HelloAsso est copiée, même sans compte sur le site — **atténué** |
| D6 | Faible | Les réponses au questionnaire peuvent contenir des données sensibles — **corrigé** |
| D7 | Prod | Politique de confidentialité à rédiger (page en brouillon) — texte type fourni |
| P1–P5 | Prod | Durcissement de l'hébergement (force brute, XML-RPC, debug.log, nginx, secrets) |

## 1. Anti-intrusion

### Ce qui a été vérifié et tient

- **Droits sur chaque action** : les 23 actions `admin-post` et les 27 actions de l'espace « J'organise » vérifient le jeton puis les droits (`Roles::can_manage_partie`, `is_admin`, `can_edit_scenario`…). Les objets secondaires (candidature, document, paiement, date, personnage du casting) sont contrôlés comme appartenant **à la partie** : un·e MJ ne peut pas agir sur la partie d'un·e autre en changeant un identifiant (pas d'IDOR).
- **Tests d'attaque en local** (compte joueur3, ni MJ ni retenu·e) : téléchargement des 3 documents de la partie 362 → 403 ; onglets Organisation / Candidatures / Documents d'autres parties → 403 ; réglages admin → inaccessibles.
- **Fiches protégées** : stockées sous des noms aléatoires de 32 caractères dans `uploads/murder-manager/`, accès direct → 403, dossier → 403, téléchargement anonyme → redirection vers la connexion. Une fiche personnage n'est servie qu'au joueur·euse retenu·e qui a ce personnage, après publication du casting. Types de fichiers en liste blanche, contrôle du contenu réel (`wp_check_filetype_and_ext`), `nosniff`.
- **SQL** : toutes les requêtes passent par `$wpdb->prepare`, ou par des entiers forcés (`intval`) / constantes échappées.
- **XSS** : les textes libres (annonces, descriptions, personnages) passent par `wp_kses_post` ; les genres, trigger warnings, réponses et messages Discord importés sont échappés à l'affichage.
- **Webhook HelloAsso** (`/wp-json/mm/v1/helloasso`, public par nécessité) : il ne croit rien de ce qu'il reçoit, il programme seulement une relecture chez HelloAsso, limitée à une par minute et par partie (une par 5 min pour les adhésions). Au pire, un attaquant déclenche des relectures.
- **Redirections** : `wp_safe_redirect` / `wp_validate_redirect` partout, pas de redirection ouverte.
- **Secrets** : jamais réaffichés dans les réglages (champ mot de passe vide), surchargeables par des constantes dans `wp-config.php`.
- **API REST** : les parties et les personnages n'y sont pas exposés ; seuls les scénarios du catalogue (déjà publics) le sont, sans leurs métadonnées.

### S1 — Moyenne — CSRF de connexion Discord

`OAuth::callback` retrouve la session par `state` stocké en transient, sans le lier au navigateur qui a démarré la connexion. Un attaquant peut démarrer une connexion avec **son** compte Discord, arrêter juste avant le retour sur le site, et envoyer le lien de retour (`?mm_discord=callback&state=…&code=…`) à une victime : la victime est alors connectée **au compte de l'attaquant** sans s'en rendre compte, et ce qu'elle saisit (candidatures, réponses au questionnaire) arrive chez l'attaquant.

**Corrigé** : un cookie aléatoire `mm_oauth` (HttpOnly, SameSite=Lax) est posé au départ ; le retour est refusé si son empreinte ne correspond pas à celle enregistrée avec le `state`.

### S2 — Moyenne — Inscription ouverte à tout Discord

Les inscriptions WordPress sont fermées (`users_can_register = 0`), mais la connexion Discord crée un compte pour **toute personne ayant un compte Discord**, membre du serveur de l'association ou non (le filtre `mm_discord_allow_signup` vaut `true` par défaut, la condition ne bloque donc jamais). Ces comptes peuvent candidater aux parties ouvertes à tous.

**Corrigé** : nouveau réglage « Création de compte par Discord » (Réglages › Discord) : *membres du serveur* (par défaut, vérifié via `guilds.members.read`), *tout compte Discord* ou *jamais*. Une personne déjà inscrite peut toujours relier Discord ; le filtre `mm_discord_allow_signup` peut encore trancher.

### S3 — Moyenne — Rattachement automatique par e-mail

Si l'e-mail vérifié du compte Discord est celui d'un compte existant, la connexion Discord ouvre ce compte, **y compris un compte administrateur**. Discord devient ainsi une porte d'entrée vers l'admin, qui contourne les protections qu'on mettra sur la connexion WordPress (double authentification, limitation des essais). Un compte Discord compromis = un admin compromis.

**Corrigé** : le rattachement automatique par e-mail est refusé pour tout compte ayant des droits d'édition ou d'administration (`edit_posts`) ; ces personnes relient Discord elles-mêmes depuis leur profil, en connaissance de cause.

### S4 — Faible — Identifiants de connexion publics

`/wp-json/wp/v2/users` et `/?author=1` → `/author/admin/` donnent les **identifiants de connexion** des MJ et de l'admin (`admin`, `mj`, `joueur2`…). Cela facilite les attaques par force brute.

**Corrigé** : `/wp/v2/users` n'existe plus que pour qui peut lister les comptes (admins), les archives d'auteur (`/author/…`, `?author=N`) redirigent vers l'accueil, le sitemap des auteur·ices est retiré.

### S5 — Faible — Test d'existence d'un e-mail

`Util::find_member` (ajout d'un co-MJ, d'un·e joueureuse, partage d'un scénario) répond « Aucun membre trouvé » ou agit : un membre qui a proposé une partie peut ainsi vérifier si une adresse e-mail a un compte. Impact limité (il faut être membre), mais c'est une donnée personnelle.

**Corrigé** : au plus 30 recherches de membres par heure et par personne (admins non limité·es).

## 2. Données personnelles (RGPD)

### Inventaire

| Donnée | Où | Qui la voit |
|---|---|---|
| Compte : identifiant, e-mail, nom affiché | `wp_users` | admins |
| Identifiant et pseudo Discord | user meta `mm_discord_*`, `candidatures.discord_*` | admins, MJ de la partie |
| Candidatures, statut, disponibilités | `wp_mm_candidatures`, `wp_mm_disponibilites` | MJ de la partie, la personne |
| Réponses au questionnaire (vœux, « à éviter », texte libre) | `wp_mm_reponses` | MJ de la partie, la personne |
| Paiements du PAF (montant, tarif, n° de commande) | `wp_mm_paiements` | admins, MJ (payé ou non) |
| Adhésions HelloAsso (e-mail, nom, tarif, dates) | `wp_mm_adhesions` | admins |
| Téléchargements des fiches (qui, quand) | `wp_mm_telechargements` | MJ de la partie |
| Messages Discord importés (texte brut, auteur·ice) | `wp_mm_discord_imports` | MJ, admins |

Données envoyées à l'extérieur : **Discord** (annonces : titre, MJ mentionné·es, dates, lieu, places) et les e-mails de notification. **HelloAsso** : le site ne fait que lire.

### D1 — Moyenne — Ni export ni effacement

WordPress propose des outils « Exporter / Effacer les données personnelles » (Outils › …), mais le plugin ne s'y branche pas : une demande d'accès ou d'effacement ne couvre pas les candidatures, réponses, paiements, adhésions, téléchargements ni l'identité Discord.

**Corrigé** (`src/Privacy.php`) : exporteur et effaceur « Murders » branchés sur Outils › Exporter / Effacer les données personnelles. L'export couvre compte Discord, candidatures (dispos, réponses lisibles, commentaire), PAF, téléchargements, adhésions et messages Discord importés. L'effacement supprime tout cela et anonymise les paiements (montant et date gardés, lien à la personne et e-mail retirés).

### D2 — Moyenne — Suppression d'un compte

Supprimer un utilisateur laisse ses candidatures, disponibilités, réponses, téléchargements et paiements avec son `user_id`, et ses adhésions avec son e-mail.

**Corrigé** : la suppression d'un compte déclenche le même effacement que D1.

### D3 — Moyenne — Durées de conservation

Rien n'est jamais purgé. Proposition (à valider par le bureau) :

- messages Discord importés : texte brut effacé une fois l'import converti ou ignoré, ligne supprimée après 6 mois ;
- réponses au questionnaire et disponibilités : effacées 6 mois après la partie jouée (le casting et l'historique restent) ;
- journal des téléchargements : 1 an ;
- adhésions HelloAsso : supprimées 1 an après la fin de l'adhésion ;
- paiements : gardés le temps légal comptable, puis anonymisés.

**Corrigé** : tâche quotidienne `mm_purge_donnees` (4 h 30) avec ces durées, sauf les paiements (laissés à la comptabilité). Pour les messages Discord, la ligne reste (texte, auteur·ice et données effacés) pour que le message ne soit pas réimporté ; un import encore « à valider » passe en « ignoré ». Les durées sont des constantes de `Privacy`.

### D4 — Moyenne — Lieu public

Le lieu de la partie est affiché à tout le monde, même non connecté, sur la page de la partie et dans l'annonce Discord. Pour une murder chez quelqu'un, c'est une adresse personnelle publiée.

**Corrigé** : deux champs, « Ville ou quartier » (public, seul envoyé à Discord) et « Adresse précise » (MJ, admins et joueureuses retenu·es : page de la partie, Mon espace, mail de sélection). Les autres voient « Adresse communiquée aux joueureuses retenu·es ». Le lieu des parties existantes est devenu leur adresse précise.

### D5 — Faible — Copie de toute la liste des adhérent·es

La synchronisation HelloAsso enregistre e-mail, nom et tarif de **toutes** les adhésions, même des personnes sans compte sur le site.

**Atténué** (choix du bureau : garder la liste « adhésions sans compte » qui sert à inviter les adhérent·es) : le tarif n'est plus conservé (effacé des données existantes), nom et e-mail restent, et la purge D3 supprime l'adhésion 1 an après sa fin.

### D6 — Faible — Données sensibles dans le questionnaire

Les questions libres et le champ « à éviter » peuvent recueillir des informations de santé (phobies, traumatismes, handicap). Elles sont visibles par tous les MJ de la partie, y compris les co-MJ ajouté·es après coup.

**Corrigé** : une phrase en tête du questionnaire (lu seulement par les MJ, ne partager que ce qu'on veut, effacement 6 mois après la partie) et la purge de D3.

### D7 — Prod — Politique de confidentialité

La page « Privacy Policy » est en brouillon et en anglais. À rédiger en reprenant l'inventaire ci-dessus : responsable (l'association), finalités (organisation des parties, PAF, adhésions), destinataires (MJ de la partie, admins, Discord, HelloAsso), durées (D3), droits et contact. Le plugin propose désormais un texte type (Réglages › Confidentialité › guide de la politique), à reprendre dans la page.

## 3. Durcissement de la prod (hors plugin)

- **P1 — Force brute** : WordPress ne limite pas les essais de connexion. Activer la limitation chez l'hébergeur ou via une extension reconnue, et la double authentification pour les admins.
- **P2 — XML-RPC** (`/xmlrpc.php` répond) : le désactiver, il sert surtout aux attaques par force brute.
- **P3 — debug.log** : en local `wp-content/debug.log` est lisible depuis le web. En prod : `WP_DEBUG` et `WP_DEBUG_LOG` à `false`, ou journal hors du dossier public.
- **P4 — Serveur nginx** : la protection des fiches repose sur un `.htaccess`, ignoré par nginx. Si la prod est sous nginx, ajouter `location ^~ /wp-content/uploads/murder-manager/ { deny all; }`.
- **P5 — Secrets** : définir `MM_DISCORD_BOT_TOKEN` et `MM_HELLOASSO_CLIENT_SECRET` dans `wp-config.php` plutôt qu'en base. Garder WordPress, le thème et les extensions à jour ; HTTPS obligatoire ; masquer l'en-tête `X-Powered-By`.

## 4. Ordre de correction proposé

1. S1, S2, S3 (connexion Discord) — une seule branche, tests à l'appui.
2. D1, D2, D3 (export, effacement, purge) — avec D6 (phrase sous le questionnaire).
3. D4 (lieu public / adresse privée).
4. S4, S5, D5.
5. Checklist prod P1–P5 et D7 au moment de la mise en ligne.
