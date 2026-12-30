# Rose trémière (Alcea rosea) · fiche de référence

Trois hampes en fleur au-dessus de larges feuilles.

## Proportions
- Hauteur : 1,50 à 2,50 m (RHS). On retient 1,90 m.
- Emprise : 50 cm à 1 m (RHS), 30 à 60 cm (NC State). On retient d = 0,55 m.
- Fleur : 7,5 à 15 cm (NC State). Le modèle montre 24 cm en bas, 13 en haut.
- Feuilles : jusqu'à 20 cm, trois à sept lobes (NC State).
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Une très haute hampe couverte de larges fleurs plates.
2. Des fleurs de plus en plus petites, jusqu'aux boutons.
3. Un coeur jaune dans une gorge sombre.

## Confusions et ce qui sépare
- **Digitale** : un seul épi étroit de clochettes pendantes.
- **Guimauve** : fleurs pâles et espacées, feuillage gris.
- **Glaïeul** : épi serré rouge, feuilles en glaive.

## Couleurs
- `#e0548a` : les pétales.
- `#5f9040` : les feuilles et les tiges.
- `#9c2356` : des boutons.
- `#fbdc5e` : le coeur.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/57087/i-alcea-rosea-i/details
- https://plants.ces.ncsu.edu/plants/alcea-rosea
- Forme et couleurs : le dessin de l'espèce, symbole `rose-tremiere` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 292 triangles.
- Ce qui reste faible : Les fleurs du bas passent à l'ombre de celles du haut ; une seule couleur.
