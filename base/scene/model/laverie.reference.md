# Atelier de conditionnement maraîcher, fiche de référence

Source : aucune photo. L'atelier de 65 m² de la Chambre d'agriculture de l'Aude, agrandi pour la laverie d'un maraîcher.

## Proportions

| Mesure | Valeur | D'où elle vient |
|---|---|---|
| Emprise des murs | 9 × 15 m | atelier de 65 m² (Chambre d'agriculture de l'Aude), agrandi pour la laverie et la chambre froide d'un maraîcher |
| Hauteur à l'égout | 3,6 m | même source |
| Hauteur au faitage | 5,2 m | toit à deux pans |

## Traits qui le font reconnaitre, classés

1. Des panneaux blancs lavables sous un toit gris, une grande porte coulissante au pignon.
2. Le bac de lavage blanc à l'eau bleue, sous le débord du long côté.
3. Les caisses de bois pleines de carottes empilées au pied du mur.

## On le confond avec

| Objet | Ce qui l'en sépare |
|---|---|
| La chambre froide (`chambre-froide.js`) | la taille, le toit à deux pans et le bac de lavage |
| Le hangar (`hangar.js`) | le blanc et le bac de lavage |

## Couleurs

| Couleur | Valeur |
|---|---|
| `blanc` | `#f6f3ea` |
| `bois` | `#c79a62` |
| `toleSombre` | `#6f7a80` |
| `noir` | `#2c3136` |
| `vitre` | `#9fd0dc` |
| `tuile` | `#b9553a` |

## Modèle

`laverie.js`, généré par Blender depuis `laverie.blend` (skill 3d). 1090 triangles, 6 couleurs, plafond d'un bâtiment 1 500. Façade avant vers +Z, emprise de 16,02 m avec ce qui est posé autour, 5,44 m de haut. Ancres : `porte`, `porteCoin`, `enseigne`, `bac`, `faitage`.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : les joints blancs sur blanc ne se voient pas, la porte coulissante se réduit à une barre noire, les caisses font un tas gris et le bac se perd à l'ombre.
- Trait retenu : une travée ouverte de 5,2 m sous le débord du long côté droit, au fond noir, avec le bac et sa rampe à trois jets, une table de tri et un sol mouillé ; la porte à cadres et écharpes noirs ; les joints de panneaux en gris ; les caisses de carottes à claire-voie.
- Ajouts à la fiche : la travée derrière le bac, la table, trois jours hauts sur le long côté gauche.
- Couleurs : `gris` `#8d9499` sort (caisses, bac), `bois` `#c79a62` entre (toutes les caisses). Six couleurs, comme avant. Le bac et sa rampe passent en `blanc`, l'eau et les jets restent bleus, le sol mouillé reste en `toleSombre`. Les joints passent du blanc à `toleSombre`.
- Triangles 1 324 avant, 1 090 après, maximum 1 500.
- La pièce `vitre` regroupe en plus les jours de gauche, le carreau de la porte du personnel et les jets.
- Source : cette fiche, aucune photo.
