# Alstroemère (Alstroemeria) · fiche de référence

Trois tiges en fleur, la fleur coupée du fleuriste.

## Proportions
- Hauteur : de 15 cm à plus de 1 m selon la variété (RHS). On retient 0,80 m.
- Emprise : 10 à 50 cm pour la plupart des variétés (RHS). On retient d = 0,40 m.
- Fleurs : dix trompettes de 7 cm de rayon, plus grosses qu'en vrai, pour que la tache se lise.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Des trompettes roses groupées en ombelle au bout de la tige.
2. Deux tépales du haut tachés de jaune, une raie pourpre au milieu.
3. Une tige feuillue jusqu'à l'ombelle.

## Confusions et ce qui sépare
- **Lys** : étoiles orange, seules et bien plus grandes, à coeur brun.
- **Phlox** : boules violettes sans jaune.
- **Tulipe** : une coupe fermée par tige.

## Couleurs
- `#e8628f` : les tépales.
- `#5f9a45` : les tiges et les feuilles.
- `#ffcf3f` : la tache.
- `#7d1f42` : la raie.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/88083/alstroemeria-hybrid/details
- Forme et couleurs : le dessin de l'espèce, symbole `alstroemere` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 182 triangles.
- Ce qui reste faible : La couleur est le rose du dessin de l'espèce, et non l'orangé `#e08a5a` de sa fiche : orange, elle se confondrait avec le lys.
