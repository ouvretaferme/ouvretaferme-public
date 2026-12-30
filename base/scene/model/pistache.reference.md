# Pistachier (Pistacia vera) · fiche de référence

Un arbre femelle en récolte, en grappes roses. Les fruits ne sont pas dans le module.

## Proportions
- Hauteur et étalement : 6 à 9 m l'un et l'autre (Utah State). On garde d = 3,60 m et h = 3,00 m, plus large que haut.
- Feuille : 10 à 20 cm (Wikipédia), trois ou cinq folioles arrondies de 4 à 6 cm (Trees and Shrubs Online). Le modèle en montre trois, de 50 à 60 cm.
- Fruit : 2 à 2,5 cm, en grappes, rougeâtre ou brun clair (Utah State). Proposition : des grappes de six, 20 cm par fruit avant le grossissement de la scène.
- Aucune photo mesurée. Les cotes viennent des résumés de recherche des pages citées, non ouvertes. Feuilles, fruits et racine sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Un parasol bas, plus large que haut, sur un tronc court divisé à hauteur de genou.
2. Des grappes roses sur le dessus et au bord.
3. Des feuilles à trois larges folioles rondes, vert gris.

## Confusions et ce qui sépare
- **Noyer** : boule vert vif de feuilles pointues sur un fût pâle, noix brunes.
- **Abricotier** : parasol vert vif, bois rouge, fruits orange.
- **Cerisier** : frange de feuilles pendantes, tronc bagué.

## Couleurs
- `#7a6e63` : le bois, rigide.
- `#3f6b3f` : le dessous du parasol.
- `#6f9558` : le dessus et une moitié de foliole sur deux.
- `#a4bd76` : les folioles.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Fruits
- Posés par la scène (`base/scene/static/js/fruit.js`) : au plus onze grappes de 48 triangles, 528. Les places sont relevées sur le module : un export qui le change les déplace.

## Sources
- https://extension.usu.edu/treebrowser/catalog/pistachio
- https://treesandshrubsonline.org/articles/pistacia/pistacia-vera/
- https://en.wikipedia.org/wiki/Pistachio
- Le dessin de l'espèce, symbole `pistache` de `crop/plant/static/image/plants.svg`, ne montre que l'organe récolté.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 300 triangles, d 3.6 m, h 3.0 m.
- Ce qui reste faible : Le dessus garde de grandes facettes nues entre les feuilles. Le rose franc vient du catalogue : la source dit rougeâtre ou brun clair.
