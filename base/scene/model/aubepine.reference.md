# Aubépine (Crataegus monogyna) · fiche de référence

Un petit arbre taillé pour la cueillette, à l'automne. Les fruits ne sont pas dans le module, voir plus bas.

## Proportions
- Hauteur : 4 à 8 m à terme (RHS). On retient 3,00 m, un sujet taillé.
- Emprise : 4 à 8 m à terme (RHS). On retient d = 2,60 m.
- Cenelle : diamètre non trouvé, environ 1 cm. La scène en pose de 11 cm, par trois, qu'elle grossit comme les autres fruits.
- Aucune photo mesurée. Les fleurs, les fruits et les organes sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Une tête ronde et sombre sur un tronc court et tortueux, divisé bas.
2. Des bouquets serrés de petits fruits rouges.
3. Des feuilles à lobes, et quelques épines aux branches.

## Confusions et ce qui sépare
- **Pommier** : boule claire, fruits seuls et deux fois plus gros.
- **Cerisier** : feuillage qui pend en frange, tronc bagué.
- **Grenadier** : buisson à plusieurs tiges, gros fruits.

## Couleurs
- `#7a6a5a` : le bois et les épines, rigides.
- `#2f5a28` : le dessous du houppier.
- `#3f7030` : le dessus.
- `#6f9c43` : une moitié de feuille sur trois ou presque.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Fruits
- Posés par la scène (`base/scene/static/js/fruit.js`), dix grappes de trois baies au plus, 600 triangles au plus. Les places sont relevées sur le module : un export qui le change les déplace.

## Sources
- https://www.rhs.org.uk/plants/4775/crataegus-monogyna/details
- https://woodlandtrust.org.uk/trees-woods-and-wildlife/british-trees/a-z-of-british-trees/hawthorn/
- Forme et couleurs : le dessin de l'espèce, symbole `aubepine` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 298 triangles, d 2.6 m, h 3.0 m.
- Ce qui reste faible : Les lobes des feuilles se lisent de près seulement. Le houppier garde de grandes facettes.
