# War Creator — Warhammer Battle V6 (2000–2006)

Créateur de listes d'armée en **PHP 8 + JavaScript** basé sur les règles officielles et les Livres d'Armée complets de **Warhammer Fantasy Battles 6e édition (V6 — 2000 à 2006)**, incluant la période **2003** ainsi que les sorties de fin d'édition (Bretonnie 2004, Royaumes Ogres et Elfes Sylvains 2005, Nains révisé 2006).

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
  - **🔎 Bestiaire & Comparateur Global V6** : recherche et comparaison côte à côte jusqu'à 4 unités parmi les 470 unités des 17 armées.
  - **⚖️ Aide-Mémoire Officiel V6** : toutes les tables du Livre de Règles (Schéma d'armée, CC, F/E, Sauvegardes, Résultat de Combat, Fiascos).
  - **↩️ Historique Annuler/Rétablir (`Ctrl+Z`/`Ctrl+Y`)**, **⬆️⬇️ réorganisation des unités** et **📝 Notes tactiques** imprimées sur la Fiche PDF.
- **Sauvegarde / chargement JSON** (serveur PHP + import/export local) et **Exportation** en Texte clair, BBCode (forum) et **Fiche d'Armée imprimable / PDF** (`public/print.php`).

## Lancement rapide

### Option 1 : Script Windows (`start.bat`)
Double-cliquez sur `start.bat` (utilise `php` ou automatiquement `C:\xampp\php\php.exe`).

### Option 2 : Ligne de commande PHP
```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8080 -t public
```
Puis ouvrez `http://127.0.0.1:8080` dans votre navigateur.

## Tests automatisés

```powershell
C:\xampp\php\php.exe tests/run_tests.php
```
