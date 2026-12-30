# Trèfle (Trifolium, forme du trèfle violet) · fiche de référence

Une touffe en fleur. Le trèfle violet est retenu parmi les trèfles : c'est le plus haut et le plus coloré, donc le plus lisible. La culture ne dit pas toujours lequel est semé.

## Proportions
- Hauteur : 20 à 61 cm. On retient 0,36 m.
- Emprise : d = 0,35 m, celle de la luzerne et de la vesce.
- Folioles : 2 à 3 cm sur 1 à 1,5 cm, trois par feuille, marquées d'un chevron pâle. Le modèle les montre plus grandes, pour qu'elles se comptent de près.
- Têtes : boules de 1 à 3,8 cm, montrées à 6,5 cm, faites de fleurons en écailles dont la pointe dépasse.

## Traits qui font reconnaitre, dans l'ordre
1. La feuille à trois folioles, avec son chevron.
2. La boule rose violacé hérissée de fleurons, avec une feuille juste dessous.
3. Une touffe basse et feuillue.

## Confusions et ce qui sépare
- **Luzerne** : plus haute, folioles étroites, petites grappes violettes pointues.
- **Vesce** : feuilles en plume à nombreuses folioles, fleurs pourpres le long de la tige.
- **Scabieuse** : tête à couronne bordeaux et coussin pâle, sur de longues tiges nues.

## Couleurs
- `#c4559c` : les fleurons.
- `#dc8cbf` : les fleurons clairs.
- `#5c9a42` : les feuilles et les tiges.
- `#b9d68e` : le chevron.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Missouri Department of Conservation, red clover : https://mdc.mo.gov/discover-nature/field-guide/red-clover
- Ohio State, OSU Weeds : https://u.osu.edu/osuweeds/?p=2660
- VicFlora, Trifolium pratense : https://vicflora.rbg.vic.gov.au/flora/taxon/d696e3c0-77b6-4528-b4ed-39fb98e44a1b
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 201 triangles. Voisins de même port et de même écartement : vesce (178).
- Ce qui reste faible : les fleurons sont gros : de tout près, la tête peut évoquer un bouton d'artichaut. Un trèfle blanc ou incarnat aura une fleur de la mauvaise couleur.
- Juge à l'aveugle du 27/12, sans liste ni indice : nommé juste, certitude 9 sur 10, beauté 6. Défaut dit : tête en polyèdre lisse, trop grosse. La tête a été refaite depuis et n'a pas été relue.
