# Molucelle (Moluccella laevis) · fiche de référence

Une touffe en fleur.

## Proportions
- Hauteur : 60 à 100 cm. On retient 0,80 m.
- Emprise : 30 à 45 cm. On retient d = 0,35 m.
- Calices en cloche ouverte, montrés à 10 cm de large.
- Des étages de cloches du bas au bout de la tige.

## Traits qui font reconnaitre, dans l'ordre
1. Les grandes cloches vert clair ouvertes vers dehors.
2. La petite fleur blanche au fond de la cloche.
3. Des tiges garnies par étages, sans rosette au pied.

## Confusions et ce qui sépare
- **Digitale** : un épi unique de clochettes qui pendent d'un seul côté, au-dessus d'une rosette.
- **Buplèvre** : collerettes jaune vert en ombelle, feuilles rondes percées.
- **Muflier** : fleurs roses et jaunes, bout pointu.

## Couleurs
- `#9fd35a` : les cloches.
- `#fbf6ee` : la fleur.
- `#4f8a3c` : les feuilles.
- `#7faa4c` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Moluccella laevis (60 à 90 cm sur 30 à 45) : https://plants.ces.ncsu.edu/plants/moluccella-laevis/common-name/shell-flowers
- RHS (épis denses, calices en cloche vert pâle) : https://www.rhs.org.uk/plants/156418/moluccella-laevis/details
- Largeur d'un calice : non trouvée, estimée.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 240 triangles. Voisins de même port : digitale (139), muflier (114).
- Ce qui reste faible : trois cloches par étage au lieu de six. La fleur blanche est un seul triangle.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 9, beauté 7. Modèle inchangé depuis.
