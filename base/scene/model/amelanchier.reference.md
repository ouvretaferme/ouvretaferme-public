# Amélanchier (Amelanchier alnifolia et voisins) · fiche de référence

Un arbuste de verger, chargé de baies. Les fruits ne sont pas dans le module, voir plus bas.

## Proportions
- Hauteur : 1 à 5,50 m (NC State), 4 à 8 m à terme (RHS). On retient 2,90 m, un arbuste conduit pour la cueillette.
- Emprise : 2,50 à 4 m à terme (RHS). On retient d = 2,20 m.
- Baie : environ 1 cm (RHS). La scène en pose de 11 cm, par trois, qu'elle grossit comme les autres fruits.
- Aucune photo mesurée. Les fleurs, les fruits et les organes sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Un arbuste en vase, étroit au pied et large aux deux tiers, feuillu depuis le tiers bas.
2. De petites feuilles ovales, de deux verts.
3. Des grappes violettes, d'un violet plus clair sur un pied sur quatre.

## Confusions et ce qui sépare
- **Myrtille** : dôme bas et fermé, bleuté, sans pied visible.
- **Mûrier-ronce** : cannes nues, feuillage en haut seulement.
- **Noisetier** : houppier plein, grandes feuilles, noisettes.
- **Sureau** : plateaux noirs et blancs posés sur le dessus.

## Couleurs
- `#8a7b6e` : le bois, rigide.
- `#47782f` : le corps du houppier, sous les feuilles.
- `#6b9a45` : les feuilles.
- `#9cbf5e` : la moitié claire des feuilles.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Fruits
- Posés par la scène (`base/scene/static/js/fruit.js`), dix grappes de trois baies au plus, 600 triangles au plus. Les places sont relevées sur le module : un export qui le change les déplace.

## Sources
- https://plants.ces.ncsu.edu/plants/amelanchier-alnifolia
- https://www.rhs.org.uk/plants/1052/wd/details
- Forme et couleurs : le dessin de l'espèce, symbole `amelanchier` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 298 triangles, d 2.2 m, h 2.9 m.
- Ce qui reste faible : Le corps sombre se voit entre les feuilles, surtout de dessus ; sans ses baies, l'arbuste est anonyme.
