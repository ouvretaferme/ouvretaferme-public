# Cataire (Nepeta cataria) · fiche de référence

## Proportions
- Hauteur et étalement de 50 cm à 1 m (RHS). On retient 0,60 m et d = 0,60 m, une touffe basse et étalée.
- Feuilles gris vert, en triangle à coeur, à grosses dents, jusqu'à 7,5 cm.
- Épis de 2,5 à 15 cm, fleurs blanches tachées de violet pâle.

## Traits qui font reconnaitre, dans l'ordre
1. La touffe basse et étalée de petites feuilles gris vert.
2. Les épis fins et lâches, bleu lavande, en étages espacés.

## Confusions et ce qui sépare
- **Agastache** : épis pleins violet foncé, feuillage vert vif.
- **Lavande** : coussin de feuilles étroites, hampes nues, épis violet foncé.
- **Sauge** : grandes feuilles argentées en boule, trois ou quatre épis courts.

## Couleurs
- `#9db597` : deux feuilles sur trois.
- `#6f9277` : les tiges et les autres feuilles.
- `#9d8fd6` : deux fleurs sur trois.
- `#cfc6ee` : une fleur sur trois.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS : https://www.rhs.org.uk/plants/81198/nepeta-cataria-catmint-cat-in-clover/details
- NC State Extension : https://plants.ces.ncsu.edu/plants/nepeta-cataria/
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 189 triangles, d 0.6, h 0.6.
- Ce qui reste faible : le bleu lavande demandé est celui des népétas de jardin : l'herbe aux chats vraie a des fleurs blanches tachées de violet pâle. Voisine de la sauge du catalogue, qui a de plus grandes feuilles argentées et moins d'épis. Feuilles sans dents.
