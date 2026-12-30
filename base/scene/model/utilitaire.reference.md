# Utilitaire

La fourgonnette de la ferme, garée dans le décor (lot 47, demandé le 2026-10-12). Cotes réelles.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Hors tout | 4,52 × 1,75 × 1,84 m | fourgonnette courante, dimensions courantes citées de mémoire, non relues sur une photo |
| Capot | 0,7 m, plongeant | court devant un pare-brise incliné |
| Caisse | 2,5 m de long derrière la cabine, sans vitre latérale |  |
| Roues | 0,66 m de diamètre, empattement 2,85 m | dans des passages de roue entaillés |

## Ce qui le fait reconnaitre

1. Un seul volume, capot court et plongeant, toit haut jusqu'à l'arrière.
2. Une caisse blanche fermée, vitrée seulement à la cabine.
3. Quatre roues égales.

## Avec quoi on le confond

| Objet | Ce qui l'en sépare |
|---|---|
| Le pick-up | sa benne est ouverte, le toit s'arrête à la cabine |
| Une voiture | plus basse, vitrée sur toute sa longueur |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#ecebe4`, `#d9d5c7` | la carrosserie ; les jantes et les phares |
| Moyen | `#8fc1d0` | le pare-brise, les vitres de cabine, la lunette |
| Sombre | `#2a2c2e` | les pneus, les pare-chocs, le bandeau de bas de caisse, la calandre, le rail et les poignées des flancs |

## Modèle

`utilitaire.js`, 460 triangles, 4 couleurs, plafond d'un objet 900. Emprise de 4,52 m, 1,84 m de haut. Généré par Blender depuis `utilitaire.blend` (skill 3d), l'avant vers +X. Sept pièces : `corps`, rigide, les quatre roues `roueAVG`, `roueAVD`, `roueARG` et `roueARD`, chacune sur son pivot au centre de la roue, et `porteG` et `porteD`, les deux portes arrière, chacune sur sa charnière verticale au bord de la caisse. Elles s'ouvrent vers l'arrière, de 100° sur la planche, et portent chacune une moitié de la lunette. Fermées, elles enferment l'aplat sombre de l'ouverture. Une ancre `chargement` au seuil arrière, en [-2,206, 0,604, 0]. Les roues et les dessous sont fermés, pour la caméra basse du bourg, à 0,69 m du sol : les flancs intérieurs des quatre roues le sont depuis le 2026-11-13.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : un pain de savon, au nez sans dessin et aux portes arrière à peine tracées.
- Trait retenu : un fourgon tôlé à pavillon chanfreiné, nez court et plongeant à bandeau et phares cernés, grand parebrise ; le jour et le rail de la porte latérale ; deux portes arrière séparées par un jour lisible, entre deux feux.
- Portes arrière : chacune de z 0,008 à 0,745 m au lieu de 0,01 à 0,82 m, pour laisser les feux sur les montants. Charnières et sens d'ouverture inchangés.
- Couleurs inchangées. `#d9d5c7` colore aussi les feux arrière ; `#2a2c2e` les passages de roue, les rétroviseurs et le dessous.
- Triangles 308 avant, 460 après.
- Source : cette fiche, aucune photo mesurée.
