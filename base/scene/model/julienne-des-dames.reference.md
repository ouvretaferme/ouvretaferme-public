# Julienne des dames (Hesperis matronalis) · fiche de référence

Trois hautes tiges feuillées, vingt fleurs.

## Proportions
- Hauteur : 0,5 à 1 m (RHS). On retient 0,85 m.
- Emprise : 30 à 60 cm (NC State). On retient d = 0,40 m.
- Fleur : 1,3 à 2 cm. Le modèle montre 10 cm.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Quatre pétales en croix.
2. Des grappes lâches et arrondies, lilas, en haut de longues tiges.
3. Des feuilles jusqu'à mi-tige.

## Confusions et ce qui sépare
- **Phlox** : cinq pétales, rose vif, grappes massives, plante plus basse.
- **Giroflée** : épi serré.
- **Phacélie** : crosses.

## Couleurs
- `#b07fdc` : deux fleurs sur trois.
- `#4f8038` : les tiges et les feuilles.
- `#d9bff2` : les fleurs pâles.
- `#f4e39a` : le coeur.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/8681/wd/details
- https://plants.ces.ncsu.edu/plants/hesperis-matronalis
- https://mdc.mo.gov/discover-nature/field-guide/dames-rocket
- Forme et couleurs : le dessin de l'espèce, symbole `julienne-des-dames` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 116 triangles.
- Ce qui reste faible : À 20 px/m, un phlox plus pâle et plus haut : la croix ne se lit que de près. Les boutons du dessin n'y sont pas.
