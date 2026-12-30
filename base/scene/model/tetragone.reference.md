# Tétragone (Tetragonia tetragonoides) · fiche de référence

Une plante qui s'étale, vue en pleine saison.

## Proportions
- Étalement : tiges couchées de 60 cm (NZ Flora) à 1 m. On retient d = 0,70 m, une plante cueillie.
- Hauteur : non trouvée. On retient 0,11 m.
- Feuille : en triangle ou en losange, 2 à 8 cm sur 1 à 5 (Victorian Resources). Le modèle montre 9 à 13 cm.
- Aucune photo mesurée. Les fleurs, les fruits et les organes sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Une étoile basse de tiges charnues pâles, qui rampent.
2. Des feuilles en triangle, mates, vert clair, espacées : la terre se voit entre elles.
3. Une petite fleur jaune à l'aisselle.

## Confusions et ce qui sépare
- **Épinard** : rosette sombre de feuilles rondes et dressées.
- **Pourpier** : petites feuilles rondes sur des tiges rouges.
- **Patate douce** : monticule vert olive, tubercules rouges.

## Couleurs
- `#c9dc9c` : les tiges.
- `#74b45c` : une feuille sur deux.
- `#a2d183` : l'autre.
- `#f6d43c` : les fleurs.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://vro.agriculture.vic.gov.au/dpi/vro/vrosite.nsf/pages/sip_nz_spinach
- https://nzflora.info/factsheet/Taxon/Tetragonia-tetragonoides.html
- Forme et couleurs : le dessin de l'espèce, symbole `tetragone` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 192 triangles, d 0.7 m, h 0.11 m.
- Ce qui reste faible : Les papilles brillantes du dessin ne sont pas montrées. Le jaune des fleurs vient du dessin accepté ; la source australienne les dit vertes. À 20 px/m, des étoiles vert clair ; les triangles ne se lisent que de près et de dessus. La feuille est une lame, sans tranche : l'épaisseur n'est que suggérée.
