# Mélilot (Melilotus officinalis) · fiche de référence

## Proportions
- Hauteur 30 cm à 1,80 m selon les sources. On retient 1 m et d = 0,45 m.
- Grappes de 4 à 10 cm, 35 à 75 fleurs de 5 à 9 mm qui pendent.
- Trois folioles de 1,5 à 4 cm.

## Traits qui font reconnaitre, dans l'ordre
1. Les longues grappes jaunes, fines, au bout de chaque rameau.
2. Le port grêle et ramifié, à feuilles de trèfle.

## Confusions et ce qui sépare
- **Trèfle** : bas, têtes rondes roses.
- **Luzerne** : têtes violettes.
- **Moutarde** : fleurs en croix au sommet.
- **Tanaisie** : boutons plats.

## Couleurs
- `#f5d22c` : deux fleurs sur trois.
- `#dcab18` : une fleur sur trois.
- `#6d9c46` : les folioles des côtés.
- `#4b7a32` : les tiges et la foliole du milieu.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Ohio State : https://u.osu.edu/osuweeds/weed-id/broadleaves/yellow-sweetclover
- NC State Extension : https://plants.ces.ncsu.edu/plants/melilotus-officinalis/
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 204 triangles, d 0.45, h 1.0.
- Ce qui reste faible : neuf fleurs par grappe pour une cinquantaine, trois fois trop grandes, et des grappes deux fois trop longues.
