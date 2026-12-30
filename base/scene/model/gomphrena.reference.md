# Gomphrena (Gomphrena globosa) · fiche de référence

Une touffe en fleur, l'état où la fleur se coupe et se sèche.

## Proportions
- Hauteur : 15 à 60 cm. On retient 0,45 m.
- Emprise : 15 à 30 cm. On retient d = 0,30 m.
- Boule de 2,5 à 4 cm selon les variétés, montrée à 7 cm, un peu plus haute que large.
- Tiges qui fourchent, feuilles larges et opposées, deux petites sous chaque boule.

## Traits qui font reconnaitre, dans l'ordre
1. La boule magenta faite de bractées serrées, à pointe claire, sans creux ni coeur visible.
2. Deux petites feuilles juste sous la boule.
3. Des tiges rousses au-dessus d'un feuillage large.

## Confusions et ce qui sépare
- **Trèfle** : boules plus pâles, posées sur des feuilles à trois folioles marquées d'un chevron, au ras du sol.
- **Scabieuse** : une couronne plate de pétales sur une longue tige nue.
- **Craspedia** : boule jaune et lisse, tige nue, feuilles gris argent.

## Couleurs
- `#c01c86` : les bractées.
- `#e873bd` : une bractée sur trois.
- `#5f9440` : les feuilles.
- `#a8784e` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Gomphrena globosa (15 à 60 cm, 15 à 30 cm de large) : https://plants.ces.ncsu.edu/plants/gomphrena-globosa/
- Université de Floride : https://ask.ifas.ufl.edu/publication/FP234
- Le magenta est un choix, la fleur est aussi rose, blanche ou rouge.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 225 triangles. Voisins de même port : scabieuse (90), trèfle (201).
- Ce qui reste faible : boules deux fois plus grandes que nature. Cinq boules par pied. De tout près, les bractées sont grosses et la boule ressemble à celle d'un trèfle, posée plus haut.
- Un juge à l'aveugle, une lecture : lue pivoine, gomphrena au second choix, certitude 5, beauté 5. Repris depuis, non relu par un juge : boule pleine autour d'un noyau fermé, bractées plus courtes et plus nombreuses, cinq boules au lieu de six.
