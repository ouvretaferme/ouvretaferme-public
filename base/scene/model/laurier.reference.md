# Laurier (Laurus nobilis) · fiche de référence

## Proportions
- Libre, 8 à 12 m (RHS) ; en culture, tenu par la taille à 2 ou 3 m sur 1,50 à 2 m (KPU). On retient 2,20 m et d = 1,50 m, l'emprise de l'eucalyptus.
- Feuilles de 10 cm sur 2 à 4 cm, en ellipse pointue, coriaces.
- Silhouette en cône arrondi, dense dès le bas, sur plusieurs tiges.

## Traits qui font reconnaitre, dans l'ordre
1. Le cône dense, vert très sombre.
2. Les feuilles en ellipse qui sortent de la masse, en étoile au bout des rameaux.

## Confusions et ce qui sépare
- **Eucalyptus** : feuilles rondes bleutées, bois rouge visible.
- **Myrtille** : boule basse, vert bleu, baies.
- **Arbres fruitiers** : un tronc visible et des fruits.

## Couleurs
- `#2d5a30` : le corps et un quart des feuilles.
- `#417c3c` : la moitié des feuilles.
- `#6ea653` : un quart des feuilles.
- `#7c6846` : les tiges, rigides.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS : https://www.rhs.org.uk/plants/9876/laurus-nobilis-bay-tree-bay/details
- KPU : https://plantdatabase.kpu.ca/PlantPrint/lano
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 203 triangles, d 1.5, h 2.2.
- Ce qui reste faible : feuilles quatre fois trop grandes. À 20 px/m, on lit un arbuste persistant taillé, sans pouvoir dire lequel. Ni fleurs ni baies.
