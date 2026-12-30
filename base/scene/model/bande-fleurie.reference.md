# Bande fleurie, fiche de référence

Source : aucune photo. Une bande de fleurs des champs semée en bordure de parcelle pour les auxiliaires.

## Proportions

| Mesure | Valeur | D'où elle vient |
|---|---|---|
| Tronçon | 4,2 m sur 1,4 | la travée que la scène répète tous les 4 m le long d'une ligne dessinée |
| Hauteur | 0,3 m | une prairie basse et souple |
| Fleurs | par plaques d'une même fleur | quelques pieds d'une autre mêlés au bord, comme dans un semis |

## Traits qui le font reconnaitre, classés

1. Les étoiles de couleur posées à plat sur l'herbe basse.
2. Les plaques rouges, bleues et blanches.
3. La bande longue et étroite, tracée comme une haie.

## On le confond avec

| Objet | Ce qui l'en sépare |
|---|---|
| La haie tracée | un cordon haut et taillé, sans fleurs |
| Un engrais vert | une planche d'un seul vert, dans les cultures |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Herbe | `#86b65c` | la prairie |
| Coquelicot | `#d6452f` | les fleurs rouges |
| Bleuet | `#3b6fb5` | les fleurs bleues |
| Marguerite | `#f6f3ea` | les fleurs blanches |

Elle se dessine au pointeur comme une haie : `aligned` est vrai, la travée suit l'axe de sa ligne.

## Modèle

`bande-fleurie.js`, 283 triangles par tronçon de 4,2 m, 4 couleurs, plafond d'un objet 900. Généré par Blender depuis `bande-fleurie.blend` (skill 3d). Sans ancre.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : un coussin lisse aux bouts pincés, un étranglement à chaque jonction, des étoiles collées à plat.
- Trait retenu : une herbe à bord de brins, treize coquelicots en coupe ronde, vingt bleuets et vingt et une marguerites en étoile, à des hauteurs inégales et par taches.
- Le plan ne peint que la face avant d'un triangle : vingt-huit touffes de brins et les vingt tiges les plus hautes ont leurs deux faces, le tapis d'herbe regarde le ciel.
- Jonction : les coins sont rabattus dans le recouvrement des travées, la bande a la même largeur d'un bout à l'autre, dans les deux sens de pose.
- Triangles 287 avant, 283 après, maximum 430.
- Source : cette fiche, aucune photo mesurée.
