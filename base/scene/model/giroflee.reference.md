# Giroflée des jardins (Matthiola incana) · fiche de référence

La giroflée des bouquets, en fleur, à fleurs simples.

## Proportions
- Hauteur : 30 à 90 cm. On retient 0,60 m.
- Emprise : 30 à 45 cm de large. On retient d = 0,30 m, celle du muflier, qui se plante aussi serré.
- Un épi de fleurs qui occupe la moitié haute de la tige, et deux plus petits.
- Feuilles étroites, longues, gris vert.

## Traits qui font reconnaitre, dans l'ordre
1. L'épi épais de fleurs à quatre pétales en croix.
2. Des boutons serrés au sommet, vert et mauve pâle.
3. Un feuillage gris vert, étroit, au pied.

## Confusions et ce qui sépare
- **Lupin** : un épi pointu, violet à pointe blanche, sur des feuilles en étoile.
- **Muflier** : un épi pointu à bouton vert, rose et jaune, à petites fleurs en gueule.
- **Phlox** : un panache large, vert sombre au pied.

## Couleurs
- `#c26fc4` : les pétales.
- `#eccdec` : la pointe des boutons.
- `#93ab8c` : les feuilles.
- `#6f8f66` : les tiges et le calice des boutons.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Université de Floride, Matthiola incana (30 à 75 cm, port dressé) : https://ask.ifas.ufl.edu/publication/FP402
- RHS, Matthiola incana (feuillage étroit, gris vert) : https://www.rhs.org.uk/plants/48284/matthiola-incana/details
- Largeur de l'épi et d'une fleur : non trouvées, estimées. Le mauve est un choix, la giroflée est aussi blanche, rose, pourpre ou crème.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 234 triangles. Voisins de même port : muflier (114), lupin (123), phlox (114).
- Ce qui reste faible : la forme double, fréquente en bouquet, n'est pas montrée. La gorge claire des fleurs n'est pas dessinée.
- Un juge à l'aveugle, une lecture : lue muflier, giroflée au second choix, certitude 6, beauté 6. Repris depuis, non relu par un juge : fleurs à quatre pétales en croix au lieu de collerettes à cinq pans, plus de coeur pâle dressé, boutons au sommet.
