# Panicaut (Eryngium alpinum, E. planum) · fiche de référence

Six têtes sur une plante entièrement bleutée.

## Proportions
- Hauteur : 50 cm à 1 m (RHS). On retient 0,80 m.
- Emprise : 10 à 50 cm (RHS). On retient d = 0,50 m.
- Tête : 4 cm sur 2 ; bractées de 2,5 cm (planum) à 6 cm (alpinum). Le modèle montre des têtes de 11 cm, bractées de 12.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Un dé bleu dressé dans une collerette de bractées en pointe.
2. Des tiges et des feuilles bleu argenté, sans vert.
3. Un port ramifié.

## Confusions et ce qui sépare
- **Echinops** : boules rondes sans collerette, feuillage vert.
- **Bleuet** : fleurs plates, tiges vertes.
- **Nigelle** : fleurs bleu pâle sur un feuillage vert en fils.

## Couleurs
- `#2f5fa8` : deux faces du dé sur trois.
- `#8db4cc` : les bractées et les feuilles.
- `#6fa0e0` : la troisième face.
- `#5b84b8` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/6778/eryngium-alpinum/details
- https://www.rhs.org.uk/plants/24972/eryngium-planum/details
- https://hortflora.rbg.vic.gov.au/taxon/ada6e01c-5340-11e7-b82b-005056b0018f
- Forme et couleurs : le dessin de l'espèce, symbole `eryngium` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 232 triangles.
- Ce qui reste faible : Les bractées sont lisses, sans dents. À 20 px/m, la collerette se fond en un halo pâle.
