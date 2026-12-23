# War Creator — Warhammer Battle (V1 à V8, The Old World) & Warhammer 40,000 (V1 à V11)

Créateur de listes d'armée multi-éditions en **PHP 8 + JavaScript + SQL (MySQL / SQLite)** pour **Warhammer Fantasy Battles** (V1 à V8, The Old World) et **Warhammer 40,000** (V1 à V11), avec **version téléphone dédiée**, **moteur de règles personnalisable par version**, **comptes utilisateurs** et **catalogue complet stocké en tables SQL**.

## Nouveautés majeures

- **Application installable, utilisable sans réseau** (`public/manifest.webmanifest`, `public/sw.js`, `assets/js/offline.js`) : le réseau passe toujours en premier, la copie ne sert que s'il manque ou tarde. Sans réseau, les listes et gangs se consultent et le mode partie fonctionne ; les changements demandent le serveur, qui seul calcule les règles.
- **Couleurs du site selon l'armée ouverte** (`assets/js/theme.js`) : palette tirée du champ `accent` des données, éclaircie jusqu'à rester lisible.
- **Base de données SQL complète** (`database/schema.sql`, `src/Database.php`, `scripts/migrate.php`) :
  - `users` : comptes utilisateurs (inscription, connexion, profil, préférences).
  - `rosters` : listes d'armée sauvegardées liées au compte (`user_id`, système de jeu, édition, règles personnalisées, partage public/privé).
  - `game_editions` : les 20 éditions officielles et leurs règles par défaut.
  - `armies`, `army_units`, `army_magic_items` : les **33 armées** (25 Battle + 8 Warhammer 40K), **694 unités** et **1 160 objets / reliques** synchronisés en SQL.
- **Warhammer 40,000 intégré (8 factions)** : Space Marines, Astra Militarum, Space Marines du Chaos, Orks, Aeldari, Tyranides, Nécrons et Empire T'au — avec profils classiques V4/V5 (`CC/CT/F/E/PV/I/A/Cd/Svg`) et fiches techniques V10 (`M/E/Svg/PV/Cd/CO`), générateur automatique 40K, export et fiche PDF.
- **Multi-versions & Règles modulables** (`src/RulesEngine.php`, bouton **⚙️ Règles**) :
  - **Warhammer Battle V6** (choix/slots BRB p. 240 + Patrouille 500 pts), **V7** (rangs de 5), **V8** (pourcentages 25/25/25+/50/25 % + doublons max 3 Spé / 2 Rare), **The Old World** (Personnages ≤ 50 %, Base ≥ 25 %, Mercenaires ≤ 20 %), **40K V3 à V9** (FOC 1–2 QG / 2–6 Troupes / 0–3 Élite-AR-Soutien) et **40K V10** (Seigneur de Guerre, Règle des 3 / Ligne 6, max 3 Améliorations).
  - **Éditions sans catalogue propre** : le champ `catalog` de `data/editions.json` indique l'édition dont elles empruntent les points et profils, et `catalog_notice` le signale sur la liste et sur la fiche imprimée. Le schéma d'armée, lui, est celui de l'édition (`bands` : catégories en pourcentages, `mode_rules` : minimums et maximums par format ou détachement).
  - **Points par édition** : `data/unit_editions/<édition>.json` donne, unité par unité, les points et le profil propres à l'édition ; ils remplacent ceux du catalogue emprunté. `sources` vaut 2 (au moins deux sources concordantes) ou 1 (une seule), et `option_costs` liste les options au prix connu, les autres étant retirées. Dans `editions.json`, `native_armies` liste les armées dont le livre du catalogue était encore en vigueur. Le reste est marqué « Emprunté » dans l'interface.
  - **Sources des points** : The Old World d'après [Old World Builder](https://github.com/nthiebes/old-world-builder) de Nico Thiebes (CC BY 4.0, données adaptées), recoupé avec tow.whfb.app ; Battle V8 d'après sjrowlinson/warhammer_army_creator, Old World Builder et des listes de tournois 2014 ; 40K V8 à V11 d'après les exports Wahapedia, la V11 étant recoupée avec spritehammer.ca ; 40K V2 d'après 2ed1993.com. Seuls les noms, points et profils sont repris.
  - Personnalisation libre des règles par version (pourcentages, slots, Commandement strict, Seigneurs sous 2 000 pts, mode Jeu Libre/Narratif) sauvegardée avec la liste.
- **Interface stabilisée & Version Téléphone complète** :
  - Correction des problèmes d'interface (anti-race-condition sur la validation live, préservation du focus et du scroll dans l'éditeur, menus déroulants protégés contre les débordements).
  - Sur smartphone (`<= 860px`) : barre de navigation fixe en bas (`Catalogue`, `Ma Liste`, `Éditeur`, `Outils`), résumé pliable en haut, tiroir d'outils mobile et modales adaptées au tactile.

## Données personnelles

- **Pages** : `public/mentions-legales.php` et `public/confidentialite.php`, textes communs dans `src/LegalInfo.php` (éditeur, contact, âge minimum, date de mise à jour). Toute nouvelle donnée collectée, tout cookie ou service externe doit y être ajouté.
- **Compte** (`src/AccountData.php`) : export JSON, suppression avec transmission des campagnes arbitrées, et suppression après 2 ans sans connexion, 30 jours après un e-mail d'avertissement. Ce ménage se lance au plus une fois par jour, à la première visite.

## Sauvegardes et gestion du site

- **Sauvegardes** (`src/Backup.php`) : toutes les données des joueurs, dans `storage/backups/` sur le serveur, à la première visite du jour et avant chaque déploiement. Chaque fichier est relu après écriture. Une par jour pendant 7 jours, puis une par semaine, 30 jours au plus. Le dossier n'est ni servi par le site, ni versionné : il contient des données personnelles.
- **Restaurer** : sur GitHub, **Actions > Entretien du site > Run workflow**, action `lister` pour voir les fichiers, puis `restaurer` avec le nom du fichier. L'état actuel est sauvegardé juste avant, et un compte supprimé entre-temps ne revient pas. Une copie téléchargée se remet d'abord dans `storage/backups/` par SFTP, sous son nom d'origine.
- **Page de gestion** (`public/gestion.php`, `src/SiteAdmin.php`) : totaux du site, erreurs signalées, sauvegardes. Réservée au rôle `admin`, donné par l'action `donner-gestion` du même workflow avec le pseudo du compte ; le site lui-même ne peut pas donner ce rôle.
- **Signaler une erreur** (`public/signaler.php`, table `error_reports`) : ouvert à tous, limité à 5 envois par heure et par adresse IP, effacé après 6 mois.

## Necromunda : gangs et suivi de campagne

La page `public/necromunda.php` gère les gangs de **Necromunda Skirmish (édition 2026, FAQ et errata de septembre 2026)**.

- **Création** : 19 gangs, contrôle du budget, de la composition, des emplacements d'armes et des listes d'équipement.
- **Campagne** : rapport de bataille (XP, séquelles D66, captures, territoires), après-cycle (actions, revenus, Doc, rançons, Comptoir), avancées, succession du chef, phases Occupation, Trêve et Conquête. Les dés sont saisis par le joueur ou lancés par le serveur.
- **Suivi** : historique, mémorial, totaux des Triomphes, annulation de la dernière étape, sauvegarde sur le compte (table `necro_gangs`), lien public en lecture seule, impression.
- **Campagnes entre joueurs** (`src/NecromundaLeague.php`, tables `necro_campaigns`, `necro_campaign_gangs`, `necro_campaign_matches`) : l'arbitre crée la campagne et transmet un code, chaque joueur engage son gang. Classement par Triomphes, tirage des rencontres, résultat reporté depuis le rapport de bataille, fil des dernières batailles. Les participants lisent les gangs engagés, sans les notes privées. Avec l'accord du joueur, l'arbitre saisit une rencontre une seule fois pour les deux gangs (crédits, réputation, totaux, territoire libre ou pris au perdant) et peut l'annuler ; le joueur note ensuite l'XP et les blessures.
- **Campagne suivante** : une fois la campagne terminée, le gang en commence une autre avec son historique, son mémorial et le bilan des campagnes passées. Deux façons : la règle officielle (gang Enduring : un vétéran devient chef, les anciens se reprennent à leur valeur dans le budget de départ) ou la règle maison (tout le gang continue). Un Triomphe remporté donne son bonus ; le Suiveur gratuit de Powerbroker se saisit comme combattant personnalisé à 0 crédit. Un gang engagé dans une campagne partagée peut y rester pour le classement final et continuer avec une copie.
- **Code** : `src/NecromundaGang.php` (composition et coûts), `src/NecromundaCampaign.php` (actions), `src/NecromundaStore.php` (SQL), `src/NecromundaApi.php` (actions `necro_*`), données dans `data/necromunda/`.
- **Limites** : les Suiveurs et mercenaires se saisissent comme combattants personnalisés ; les rituels du Chaos et les paliers de combinaison Spyrer ne sont pas automatisés. Profils et coûts viennent de [necromunda-digital](https://github.com/dmitrriykriv/necromunda-digital) ; les textes de règles ne sont pas reproduits.

### Édition 2017 (Gang War)

La page `public/necromunda2017.php` est la même que celle de 2026, avec les règles de l'édition 2017 : Cawdor, Delaque, Escher, Goliath et Van Saar, plus un gang libre où le joueur saisit profils et coûts (Orlock, par exemple).

- **Une page, un moteur** : `src/NecromundaPage.php` affiche les deux éditions, et les actions `necro_*` reçoivent `edition=2017`. Chaque édition a son dossier de données au même format (`data/necromunda/`, `data/necromunda2017/`). Une fonction ajoutée à l'une existe donc dans l'autre.
- **Ce qui diffère** : `"manual": true` dans `data/necromunda2017/rules.json` signale une édition sans barème fiable. Le joueur saisit alors l'XP, les récompenses, la réputation, le prix du Doc et le coût des avancées ; le site ne les invente pas.
- **Séparation** : colonne `edition` de `necro_gangs` et `necro_campaigns`. Un gang ou un code de campagne d'une édition est inconnu de l'autre.
- **Anciennes données** : `src/Necromunda2017Import.php` recopie une seule fois les tables `necro17_*` d'avant la fusion, au déploiement (`scripts/migrate.php`). Ces tables restent en place comme copie de secours.
- **Sources** : Cawdor, Delaque et Van Saar viennent du PDF officiel *Gangs of Legend* ; Escher et Goliath d'une transcription de Gang War, sans second recoupement.
- **Limites** : le coût en XP des progressions, l'effet des territoires et les profils d'armes ne sont pas fournis, faute de source fiable ; le joueur les saisit.

## Armées officielles incluses (25 armées : 17 Livres d'Armée + 8 Armées Spéciales & Campagnes V6)

- **Livres d'Armée 2000–2003** : L'Empire (2000), Orques & Gobelins (2000), Nains LA 2001 (2001), Comtes Vampires (2001), Elfes Noirs (2001), Hauts Elfes (2002), Skavens (2002), Hordes & Bêtes du Chaos (2002–2003), Rois des Tombes (2003), Hommes-Lézards (2003).
- **Listes officielles Hordes Sauvages / Recueil / Chroniques / White Dwarf 2000–2004** : Nains du Chaos (2000), Mercenaires / Chiens de Guerre & Régiments de Renom (2002–2004, incluant Géants d'Albion, Amazones d'Anakonda, Faucheuse de Malakai Makaisson, Asarnil, Gotrek & Félix), Kislev (2003).
- **Livres d'Armée V6 2004–2006** : Bretonnie (2004), Royaumes Ogres (2005), Elfes Sylvains (2005), Nains LA révisé (2006).
- **Armées Spéciales & Campagnes V6** : Hommes-Lézards des Terres du Sud (LA p. 74–75), Culte de Sotek (Lustrie 2005), Clan Pestilens (Lustrie 2005), Armée Tueuse de Karak Kadrin, Culte de Slaanesh, Armée du Middenland, Armée de Sylvanie et Patrouille Maritime des Hauts Elfes (Tempête du Chaos 2004).

## Fonctionnalités

- **Validation stricte des règles V6** (côté serveur PHP dans `src/V6Validator.php`) :
  - Schéma officiel par tranche de points (`< 2 000 pts`, `2 000–2 999 pts`, `3 000–3 999 pts`, `4 000+ pts`).
  - Mode **Patrouille Frontalière (500 pts — Recueil 2003/2004)**.
  - Règles universelles : Général, Porteur de la Grande Bannière, limites `0–1`, unités ne comptant pas pour le minimum de Base, choix multiples (`2 pour 1` balistes/chars, Démons Majeurs / Slann / Dragons occupant des choix supplémentaires), budgets d'objets magiques (`100 / 50 / 25 pts`), unicité des objets magiques (hors Parchemins de Dissipation, Pierres de Pouvoir et Runes simples).
  - Règles propres aux armées : +1 Spécial / +1 Rare Hauts Elfes, Hiérophante + Roi/Prince obligatoires Rois des Tombes, Grande Bannière gratuite obligatoire & Chevaliers du Royaume Bretonnie, Général Chaos Mortel/Bête/Démon, Général Vampire/Nécromancien, Trésorier-Payeur Mercenaires, ratios Esclaves/Guerriers des Clans, Gnoblars/Buffles, Longues-Barbes/Guerriers Nains, Hobgobelins/Nains du Chaos.
- **Profils officiels complets** (`M CC CT F E PV I A Cd Svg`) incluant montures et champions.
- **Grimoire complet** : les **8 Domaines du Livre de Règles** + **13 Domaines d'Armée V6** (21 domaines au total) et calcul automatique des **Dés de Pouvoir & de Dissipation**.
- **Catalogue complet d'Objets Magiques** : 10 Objets Magiques Communs + 731 objets/runes (en 5 sous-catégories naines dont les Runes d'Ingénierie sur machines de guerre), vertus, honneurs, 30 pouvoirs de lignées vampiriques, farfadets et grands noms — 100 % en français officiel V6.
- **Nouveaux outils tactiques intégrés** :
  - **🎲 Générateur Automatique d'Armée V6** (4 styles : Équilibrée, Assaut, Tir & Artillerie, Magie) + **📋 6 Modèles Prédéfinis Iconiques V6** (2 000 pts et Patrouille 500 pts).
  - **📊 Tableau de Bord & Analyse Tactique** : répartition des points par catégorie et par rôle, **Puissance d'Unité (PU)** totale, poses de déploiement, coût moyen par figurine et diagnostic tactique V6.
  - **⚔️ Simulateur de Corps à Corps & Tir V6** : tables officielles CC vs CC, F vs E, modificateurs de sauvegarde d'armure, Coup Fatal, Haine, Poison, Arme lourde et Lance de cavalerie.
  - **🔎 Bestiaire & Comparateur Global V6** : recherche et comparaison côte à côte jusqu'à 4 unités, aux points et profils de l'édition affichée.
  - **⚖️ Aide-Mémoire Officiel V6** : toutes les tables du Livre de Règles (Schéma d'armée, CC, F/E, Sauvegardes, Résultat de Combat, Fiascos).
  - **↩️ Historique Annuler/Rétablir (`Ctrl+Z`/`Ctrl+Y`)**, **⬆️⬇️ réorganisation des unités** et **📝 Notes tactiques** imprimées sur la Fiche PDF.
- **Comptes utilisateurs & Base de données en ligne** :
  - Inscription, connexion (pseudo ou e-mail), gestion du profil, changement de mot de passe, protection CSRF, limitation anti-brute-force et sessions sécurisées (`HttpOnly`, `SameSite=Lax`, `Secure` automatique derrière HTTPS/alwaysdata).
  - Sauvegarde des listes d'armée en **base de données MySQL/MariaDB** (production **alwaysdata**) ou **SQLite** (automatique en local sans configuration).
  - **Partage de listes en ligne** : bascule Privée / Publique avec lien direct (`?roster=<id>`) et impression PDF (`print.php?id=<id>`).
- **📓 Journal de parties** (`src/GameJournal.php`, table `game_logs`) : date, adversaire, score, scénario et notes de chaque partie Battle ou 40K, bilan par armée jouée et affrontée. Le calculateur de Points de Victoire (Battle) et la feuille de score (40K) y reportent directement le résultat.
- **🏰 Campagnes Battle et 40K** (`src/WarCampaign.php` et `src/WarProgress.php`, tables `war_campaigns`, `war_campaign_armies`, `war_campaign_matches`, écrans `public/assets/js/war_campaign.js` et `war_army.js`) : une armée engagée suit une liste enregistrée et ses unités gagnent expérience, honneurs et cicatrices. Règles par édition dans `data/campaign_rules.json` : croisade (40K V9, V10 et V11), Sentier de la gloire (The Old World), troupes d'élite et vétérans (Battle V5) ; les autres éditions empruntent les plus proches et le signalent. Une partie notée en mode partie passe par le journal, puis dans la campagne avec ses pertes. Code d'invitation, phases, tirage des rencontres et classement comme à Necromunda ; l'arbitre n'écrit jamais dans l'armée d'un joueur.
- **🎨 Ma collection et peinture** (`src/Collection.php`, table `collection_items`, `public/assets/js/collection.js`) : figurines de chaque unité à monter, à peindre ou peintes. « Pour ma liste » dit ce qui manque pour jouer la liste affichée. Les livres d'une même gamme (Nains 2001 et 2006, Empire et Middenland…) partagent leurs figurines : voir `Collection::modelKey()`.
- **🆚 Comparer deux listes** (`public/assets/js/compare.js`) : points, composition et unités côte à côte, depuis ses listes ou un lien de partage, et laquelle est jouable avec sa collection.
- **🏆 Score de la partie 40K** (`public/assets/js/score40k.js`) : primaire et secondaire tour par tour, armée peinte, points de commandement. Plafonds appliqués en V9, V10 et V11 ; saisie libre avant. La feuille reste dans le navigateur.
- **Exportation** en Texte clair, BBCode (forum), JSON, Code Partage (`WCV6:...`) et **Fiche d'Armée imprimable / PDF** (`public/print.php`).

## Lancement rapide (Local)

En local, si aucun fichier `.env` MySQL n'est présent, l'application crée et utilise automatiquement une base SQLite locale (`storage/war_creator.sqlite`).

### Option 1 : Script Windows (`start.bat`)
Double-cliquez sur `start.bat` (utilise `php` ou automatiquement `C:\xampp\php\php.exe`).

### Option 2 : Ligne de commande PHP
```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8080 -t public
```
Puis ouvrez `http://127.0.0.1:8080` dans votre navigateur.

## Déploiement en ligne sur alwaysdata

### 1. Créer la base de données MySQL sur alwaysdata
Dans l'interface d'administration alwaysdata (**Bases de données > MySQL**) :
1. Créez une base de données (ex. `moncompte_war_creator`).
2. Créez (ou réutilisez) un utilisateur MySQL avec tous les droits sur cette base.
3. Notez les 4 informations :
   - **Hôte (`DB_HOST`)** : `mysql-moncompte.alwaysdata.net`
   - **Base (`DB_NAME`)** : `moncompte_war_creator`
   - **Utilisateur (`DB_USER`)** : `moncompte` (ou votre utilisateur dédié)
   - **Mot de passe (`DB_PASS`)** : mot de passe MySQL

### 2. Configurer le site Web sur alwaysdata
Dans **Web > Sites > Modifier votre site** :
- **Type** : PHP (Apache) — version **PHP 8.2** ou supérieure.
- **Répertoire racine** : `/www/war_creator/public` (recommandé — un `.htaccess` racine protège aussi les dossiers internes par sécurité).
- Activez **Forcer HTTPS** dans l'onglet SSL / Sécurité.

### 3. Configurer les secrets GitHub Actions (déploiement automatique)
Dans votre dépôt GitHub (**Settings > Secrets and variables > Actions > Secrets**), ajoutez :
- **SSH (obligatoires)** :
  - `SSH_HOST` : `ssh-moncompte.alwaysdata.net`
  - `SSH_USER` : `moncompte`
  - `SSH_PRIVATE_KEY` : votre clé privée SSH
- **Base de données alwaysdata (recommandés pour générer `.env` automatiquement)** :
  - `DB_HOST` : `mysql-moncompte.alwaysdata.net`
  - `DB_NAME` : `moncompte_war_creator`
  - `DB_USER` : `moncompte`
  - `DB_PASS` : votre mot de passe MySQL
  - `APP_URL` : `https://moncompte.alwaysdata.net` (permet aussi le contrôle de santé automatique après déploiement)

*(Alternative : créez directement le fichier `~/www/war_creator/.env` en SSH sur alwaysdata à partir de `.env.example`.)*

À chaque `git push` sur `main`, le workflow GitHub Actions exécute les tests PHP, déploie les fichiers sur alwaysdata, met à jour `.env` (permissions `600`), applique automatiquement les tables SQL (`scripts/migrate.php`) et vérifie `/api.php?action=health`.

> **Passage de SQLite à MySQL** : si le site tournait déjà sans `.env`, ses comptes et ses listes sont dans `storage/war_creator.sqlite`. Au premier déploiement avec MySQL, `scripts/migrate.php` les copie automatiquement dans la base MySQL si elle ne contient encore aucun compte. Une fois tout son contenu retrouvé dans MySQL, le fichier SQLite est effacé.

### 4. Vérifier que le site est bien connecté à alwaysdata
Ouvrez dans votre navigateur :
```
https://moncompte.alwaysdata.net/api.php?action=health
```
Vous devez obtenir :
```json
{"ok":true,"db_connected":true,"db_driver":"mysql"}
```

## Tests automatisés

```powershell
C:\xampp\php\php.exe tests/run_tests.php
C:\xampp\php\php.exe tests/necromunda_tests.php
C:\xampp\php\php.exe tests/necromunda2017_tests.php
```

## Référencement

- `src/Seo.php` écrit le titre, la description, l'adresse canonique et les aperçus de partage de chaque page. Les listes, gangs et campagnes partagés par lien portent `noindex`.
- `public/armees.php` et `public/armee.php?nom=<identifiant>` présentent les armées aux moteurs de recherche.
- `public/robots.txt` et `public/sitemap.xml` sont des fichiers fixes. Après l'ajout ou le retrait d'une armée : `php scripts/build_sitemap.php` (un test le vérifie).
