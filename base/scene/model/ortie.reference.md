# Ortie (Urtica dioica) · fiche de référence

## Proportions
- Hauteur 60 cm à 2 m, 1 à 1,50 m pour la RHS. On retient 0,90 m, une ortie récoltée avant sa pleine taille, et d = 0,45 m.
- Feuilles opposées de 5 à 15 cm, à dents grossières.
- Fleurs en chatons crème à l'aisselle des feuilles.

## Traits qui font reconnaitre, dans l'ordre
1. La touffe serrée de tiges droites, à paires croisées de feuilles en coeur étroit, dentées, plus petites et plus serrées vers le haut.
2. Les chatons vert clair qui pendent aux aisselles.

## Confusions et ce qui sépare
- **Menthe** : basse, buissonnante, feuilles entières.
- **Mélisse** : boule vert citron.
- **Périlla et basilic** : feuilles rondes, port serré.

## Couleurs
- `#3f7a34` : une paire de feuilles sur deux.
- `#6aa24a` : l'autre paire.
- `#7d8f45` : les tiges.
- `#d4e08e` : les chatons.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS : https://www.rhs.org.uk/plants/18618/wd/details
- NC State Extension : https://plants.ces.ncsu.edu/plants/urtica-dioica/
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 220 triangles, d 0.45, h 0.9.
- Ce qui reste faible : deux ou trois dents par bord dans la moitié basse, aucune en haut. Les chatons se lisent de près, pas à 20 px/m. Cinq tiges pour une plante qui pousse en colonie.
