# Echinops (Echinops ritro) · fiche de référence

Une touffe en fleur, l'état où la tige se coupe et se sèche.

## Proportions
- Hauteur : 90 à 120 cm, 50 à 100 cm selon la RHS. On retient 1 m.
- Emprise : 60 à 75 cm, 10 à 50 cm selon la RHS. On retient d = 0,50 m.
- Boule de 2,5 à 5 cm, montrée à 13 cm, pointes comprises.
- Quatre à dix boules par tige ramifiée, ramenées à quatre par pied. Feuilles divisées en dents piquantes, vert sombre.

## Traits qui font reconnaitre, dans l'ordre
1. La boule bleu acier, ronde, hérissée de pointes courtes de même longueur.
2. De hautes tiges raides, gris argent.
3. De grandes feuilles de chardon aux dents pointues.

## Confusions et ce qui sépare
- **Bleuet** : une couronne plate de pétales bleu vif, feuillage en ruban gris.
- **Artichaut** : une grosse tête à écailles, des feuilles larges et argentées.
- **Phacélie** : des crosses mauves sur un feuillage découpé et mou.

## Couleurs
- `#4a63c9` : la boule et une pointe sur deux.
- `#8fa6ec` : les autres pointes.
- `#4f7a4e` : les feuilles.
- `#a9b8a4` : les tiges et les nervures.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Echinops ritro (90 à 120 cm, boules de 2,5 à 5 cm) : https://plants.ces.ncsu.edu/plants/echinops-ritro/
- RHS, Echinops ritro (feuilles piquantes, tiges argentées) : https://www.rhs.org.uk/plants/105703/echinops-ritro-l/details
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 232 triangles. Voisins de même port : delphinium (169), artichaut (242).
- Ce qui reste faible : boules deux à cinq fois plus grandes que nature : à l'échelle vraie, elles tiendraient dans un pixel. Quatre boules seulement par pied, et vingt pointes par boule pour des centaines de fleurons.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 6, beauté 6. Repris depuis, non relu par un juge : noyau rond, vingt pointes courtes de même longueur réparties également.
