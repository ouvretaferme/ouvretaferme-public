# Absinthe (Artemisia absinthium) · fiche de référence

## Proportions
- Hauteur 50 cm à 1 m, étalement 10 à 50 cm (RHS). On retient 0,80 m et d = 0,60 m, le port étalé d'une touffe installée.
- Feuilles longues de 15 cm au plus, découpées en lobes ronds, qui raccourcissent vers le haut.
- Panicule sur le tiers haut, des capitules jaunes de quelques millimètres.

## Traits qui font reconnaitre, dans l'ordre
1. Le gris argenté de tout le pied.
2. Un seul feuillage finement découpé, du pied jusque dans les tiges fleuries.
3. Les petits boutons jaunes qui pendent le long des rameaux.

## Confusions et ce qui sépare
- **Armoise** : tiges pourpres, feuilles vert sombre en lanières, épis brun roux.
- **Sauge** : boule basse, épis violets.

## Couleurs
- `#ccd6c6` : une feuille sur deux.
- `#a9bba6` : les autres feuilles.
- `#7f9a86` : les tiges et les nervures.
- `#e3bd22` : les boutons.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS, Artemisia absinthium : https://www.rhs.org.uk/plants/1625/wd/details
- RHS, 'Lambrook Mist' (feuilles de 15 cm) : https://www.rhs.org.uk/plants/101981/artemisia-absinthium-lambrook-mist/details
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 216 triangles, d 0.6, h 0.8.
- Ce qui reste faible : boutons encore trois à quatre fois plus gros que nature, à la limite de ce qui se voit à 20 px/m. Le rang est pâle sur l'herbe claire. Le capitule qui pend vient du dessin accepté, la RHS parle de panicules dressées.
