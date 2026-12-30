# Remorque

La remorque agricole à ridelles, dételée dans le décor (lot 47, demandé le 2026-10-12). Cotes réelles.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Hors tout | 5,67 × 2,33 × 1,72 m, timon compris | plateau de 4 m, dimensions courantes citées de mémoire, non relues sur une photo |
| Caisse | 4 × 2,2 m, ridelles de 0,67 m, plancher à 1,05 m | creuse vue de haut |
| Essieu | un seul, roues de 0,92 m de diamètre, en arrière du milieu de la caisse |  |
| Timon | 1,7 m, en V, anneau d'attelage à 0,67 m du sol |  |
| Béquille | un pied au sol sous le timon | dételée, elle tient posée seule |

## Ce qui le fait reconnaitre

1. Une caisse verte ouverte, à ridelles.
2. Un seul essieu et un timon en V qui dépasse devant.
3. Les jantes jaunes.

## Avec quoi on le confond

| Objet | Ce qui l'en sépare |
|---|---|
| Une benne posée au sol | ni roues ni timon |
| Le pick-up | une cabine et un capot |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#e0b23a` | les jantes |
| Bois | `#c79a62` | le plancher |
| Moyen | `#3f7d4a` | les ridelles et le timon |
| Sombre | `#2a2c2e` | les pneus, le châssis, les huit montants des ridelles, la béquille |

## Modèle

`remorque.js`, 296 triangles, 4 couleurs. Emprise de 5,67 m, 1,72 m de haut. Généré par Blender depuis `remorque.blend` (skill 3d). Rigide, sans ancre, le timon vers +X. Trois pièces : `corps`, et `roueG` et `roueD`, chacune sur son pivot au centre de la roue, en [-0,55, 0,437, ±0,98]. L'origine du module est à 0,585 m en arrière du milieu de l'emprise, timon compris, et le milieu de la caisse à 0,25 m en arrière de l'origine. Les roues et les dessous sont fermés, pour la caméra basse du bourg, à 0,69 m du sol : les flancs intérieurs des deux roues, l'anneau du timon et le dessus du châssis (décidé le 2026-11-13). Les huit montants des ridelles se referment à y 1,72 et la planche basse des ridelles est un volume fermé en biseau : le plan ne peint que la face avant d'un triangle, et l'herbe se voyait au travers.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : une benne aux parois pleines, un plancher noir.
- Trait retenu : deux planches à jour par ridelle devant des montants noirs, un plancher de quatre planches, un timon en V vert, un moyeu aux roues.
- Triangles 260 avant, 296 après, maximum 390.
- Couleurs : `#c79a62` en plus, le plancher. Les huit montants passent du vert au noir, le timon du noir au vert.
- Le dedans mesure toujours `TownVehicles.BED`, au centimètre. Les pièces, les deux pivots, les dessous et les flancs intérieurs fermés sont gardés.
- Source : cette fiche, aucune photo mesurée.
