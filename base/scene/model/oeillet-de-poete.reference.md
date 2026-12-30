# Œillet de poète (Dianthus barbatus) · fiche de référence

Une touffe en fleur, l'état où la fleur se coupe.

## Proportions
- Hauteur : 30 à 60 cm. On retient 0,50 m.
- Emprise : 15 à 30 cm. On retient d = 0,30 m.
- Bouquet bombé, presque plat, de 8 à 13 cm de large. Le modèle le montre à 15 cm.
- Fleurs à cinq pétales, cramoisies, bordées de blanc. Six ou sept par bouquet, au lieu d'une vingtaine ou plus : elles sont donc plus larges que nature, le bouquet non.

## Traits qui font reconnaitre, dans l'ordre
1. Le bouquet bombé et serré de petites fleurs, au bout d'une tige raide.
2. Deux couleurs dans chaque fleur, le coeur sombre et le bord blanc.
3. Des feuilles vertes en fer de lance, par paires.

## Confusions et ce qui sépare
- **Phlox** : un panache rose uni, en pyramide, à petit oeil pâle.
- **Œillet** : une seule grosse fleur frangée par tige, feuillage gris bleu en ruban.
- **Zinnia** : un grand disque par tige, à coeur jaune.

## Couleurs
- `#a3163f` : les pétales.
- `#fbeaf0` : leur bord.
- `#4f8a3c` : les feuilles.
- `#86a052` : les tiges et les calices.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Dianthus barbatus (hauteur, largeur, bouquets ronds et denses) : https://plants.ces.ncsu.edu/plants/dianthus-barbatus/
- NDSU (bouquets de trois à cinq pouces) : https://ndsu.edu/pubweb/chiwonlee/plsc211/student%20papers/articles05/keizer,%20sarah/skeizer/skeizer.htm
- Le cramoisi bordé de blanc est un choix, l'espèce se sème presque toujours en mélange.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 205 triangles. Voisins de même port : phlox (114), oeillet (138).
- Ce qui reste faible : le bord blanc est un pentagone : de tout près, on ne voit pas les pétales dentés. Au rang, le feuillage vert compte autant que les fleurs.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 10 sur 10, beauté 9. Modèle inchangé depuis.
