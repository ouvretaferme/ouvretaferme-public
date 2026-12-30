# Angélique (Angelica archangelica) · fiche de référence

## Proportions
- Hauteur 1,50 à 2,50 m (RHS). On retient 1,70 m et d = 0,90 m.
- Ombelles en boule, jusqu'à 25 cm de large (RHS), une grosse au sommet et deux plus petites sur des branches.
- Tige creuse, ronde, épaisse, jusqu'à 10 cm.

## Traits qui font reconnaitre, dans l'ordre
1. La grande ombelle en rayons séparés, chacun fini par une petite boule vert jaune.
2. La tige épaisse, vert clair, visible de haut en bas.
3. Les larges folioles sur un pétiole clair.

## Confusions et ce qui sépare
- **Livèche** : touffe pleine de feuilles vert sombre, petites ombelles plates jaunes.
- **Fenouil** : bulbe et fils.
- **Aneth et ammi** : ombelles plates, feuillage en fil.

## Couleurs
- `#d3e07f` : les ombelles.
- `#a9c452` : la tige, les pétioles et les rayons.
- `#7fa646` : les folioles claires.
- `#4f7f33` : les folioles sombres.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS : https://www.rhs.org.uk/plants/1274/angelica-archangelica/details
- Plantura : https://plantura.garden/uk/herbs/angelica/angelica-overview
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 222 triangles, d 0.9, h 1.7.
- Ce qui reste faible : douze rayons au lieu de plusieurs dizaines, et une ombelle deux fois trop large. Folioles entières, sans les dents du dessin.
