# Armoise commune (Artemisia vulgaris) · fiche de référence

Des tiges dressées en fleur, à la fin de l'été.

## Proportions
- Hauteur : 1 à 2 m. On retient 1,15 m, pour une emprise de 0,60 m estimée.
- Feuilles : 5 à 20 cm, découpées en lobes pointus, vert sombre dessus et blanches dessous. Le modèle les montre à 34 cm en bas, une sur trois retournée.
- Tiges souvent teintées de rouge, fleurs petites et ternes en panicules.

## Traits qui font reconnaitre, dans l'ordre
1. La feuille en lanières pointues, dont une partie montre son dessous argenté.
2. Les tiges pourpres, nues au pied.
3. Les panicules d'épis serrés, brun roux, au sommet.

## Confusions et ce qui sépare
- **Estragon** : feuilles étroites et entières, vert vif, sans tige rouge.
- **Chanvre** : une seule tige verte, feuilles en main ouverte.
- **Amarante** : un gros plumet rouge par tige, feuilles larges et entières.

## Couleurs
- `#3f6b38` : le dessus des feuilles.
- `#ced8ca` : le dessous.
- `#7c3f4e` : les tiges.
- `#a8704e` : les panicules.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Ohio State, weed guide : https://weedguide.cfaes.osu.edu/singlerecord.asp?id=75
- NC State Extension : https://plants.ces.ncsu.edu/plants/artemisia-vulgaris
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `upright`, `standing` : la récolte prend des rameaux et laisse le pied, comme pour l'estragon.

## Version 5.6, 2026-12-27
- 296 triangles. Voisins de même port : estragon (98), amarante (198).
- Ce qui reste faible : les panicules sont grosses, et plus rousses que la source ne le dit. L'armoise annuelle et l'absinthe, au feuillage plus fin ou argenté, n'ont pas ce modèle.
- Juge à l'aveugle, sur la première version : nommée, certitude 5, beauté 5. Il relevait des épis pris pour de jeunes feuilles jaunies, des feuilles en éclats de houx et un argenté invisible de loin : les trois sont refaits. Aucun juge n'a lu la version retouchée.
