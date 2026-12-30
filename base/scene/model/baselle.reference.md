# Baselle (Basella alba, forme à tiges pourpres) · fiche de référence

Deux tiges enroulées sur un tuteur.

## Proportions
- Hauteur : 0,90 à 1,80 m (NC State). On retient 1,40 m.
- Emprise : 0,60 à 0,90 m (NC State). On retient d = 0,50 m, l'écart d'un pied tuteuré.
- Feuille : ovale à ronde, en coeur (Floride, Guam), taille non trouvée. Le modèle montre 12 à 20 cm.
- Aucune photo mesurée. Les fleurs, les fruits et les organes sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Des tiges pourpres qui s'enroulent, visibles entre les feuilles.
2. De larges feuilles en coeur, épaisses, sur deux verts.
3. Une colonne étroite sur un tuteur.

## Confusions et ce qui sépare
- **Haricot à rames** : deux perches en A, feuilles par trois.
- **Pois de senteur** : fleurs roses et violettes, feuillage maigre.
- **Épinard** : rosette au sol.

## Couleurs
- `#b89568` : le tuteur.
- `#a83a6e` : les tiges et les pétioles.
- `#2f7d45` : une moitié de feuille.
- `#56a052` : l'autre.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://plants.ces.ncsu.edu/plants/all/basella-alba/
- https://mastergardener.extension.wisc.edu/files/2015/12/Basella_alba.pdf
- Forme et couleurs : le dessin de l'espèce, symbole `baselle` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 191 triangles, d 0.5 m, h 1.4 m.
- Ce qui reste faible : À hauteur d'homme, les feuilles du milieu se voient par la tranche. À 20 px/m, le pourpre se réduit à quelques pixels.
