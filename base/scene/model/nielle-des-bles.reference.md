# Nielle des blés (Agrostemma githago) · fiche de référence

Une touffe en fleur.

## Proportions
- Hauteur : 60 à 100 cm. On retient 0,80 m.
- Emprise : 30 à 45 cm. On retient d = 0,35 m.
- Fleur de 2,5 à 5 cm, montrée à 10 cm sans les sépales.
- Sépales étroits et pointus, plus longs que les pétales : une fois et demie leur longueur sur le modèle.

## Traits qui font reconnaitre, dans l'ordre
1. Les cinq longues pointes vertes qui dépassent entre les pétales.
2. Une fleur rose violacé ouverte en coupe, à coeur blanc.
3. De longues tiges fines, à feuilles étroites comme de l'herbe.

## Confusions et ce qui sépare
- **Cosmos** : fleurs plates roses et blanches à petit coeur jaune, feuillage en fils.
- **Oeillet** : fleur double frangée, feuillage gris bleu.
- **Lin** : petites fleurs bleu pâle.

## Couleurs
- `#c04fa4` : les pétales.
- `#fbeef8` : le coeur.
- `#4f7a3e` : les sépales et le calice.
- `#86a36c` : les feuilles et les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Common corncockle (25 à 50 mm, sépales plus longs que les pétales) : https://en.wikipedia.org/wiki/Common_corncockle
- NC State, Agrostemma githago (60 à 90 cm sur 30 à 45) : https://plants.ces.ncsu.edu/plants/agrostemma-githago
- RHS (60 à 90 cm, fleurs de 5 cm) : https://www.rhs.org.uk/plants/47005/agrostemma-githago/details
- Longueur des sépales : non trouvée, estimée.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 165 triangles. Voisins de même port : cosmos (189).
- Ce qui reste faible : fleurs deux fois plus grandes que nature. Les veines sombres des pétales ne sont pas dessinées. À 20 px/m, les pointes vertes se perdent et le rang tient au rose violacé à coeur blanc.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 8, beauté 7. Repris depuis, non relu par un juge : tiges qui gardent leur largeur jusqu'au calice.
