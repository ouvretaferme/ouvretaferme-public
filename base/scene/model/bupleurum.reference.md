# Buplèvre (Bupleurum rotundifolium) · fiche de référence

Une annuelle de bouquet, en fleur.

## Proportions
- Hauteur : 30 cm selon la RHS. On retient 0,60 m, hauteur estimée d'une plante cultivée pour la fleur coupée, sans source mesurée.
- Emprise : d = 0,30 m, celle de la renoncule et de la scabieuse, estimée.
- Feuilles rondes que la tige traverse.
- Petites fleurs jaunes entourées d'une collerette de cinq bractées jaune vert, par ombelles.

## Traits qui font reconnaitre, dans l'ordre
1. Les collerettes jaune vert à petit coeur jaune, en ombelles.
2. Les feuilles rondes percées par la tige.
3. Un port dressé et ramifié.

## Confusions et ce qui sépare
- **Aneth** : ombelle jaune en rayons fins, feuillage en fils.
- **Moutarde** : croix jaune franc, feuilles découpées au pied.
- **Alchémille** : touffe basse à feuilles plissées, fleurs en mousse sans coeur.

## Couleurs
- `#b2cf45` : les bractées.
- `#f0d22e` : le coeur.
- `#6f9f6a` : les feuilles.
- `#8fae5a` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS, Bupleurum rotundifolium : https://www.rhs.org.uk/Plants/24950/wd/Details
- Taille de l'ombelle : non trouvée, estimée. Une collerette du modèle tient lieu d'une ombelle entière, et le pied en porte huit.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 154 triangles. Voisins de même port et de même écartement : ammi (148) et moutarde (127).
- Ce qui reste faible : de près, une collerette peut se lire comme une fleur jaune vert à cinq pétales ; les feuilles percées lèvent le doute.
- Juge à l'aveugle du 27/12, sans liste ni indice : nommé juste, certitude 7 sur 10, beauté 6, sur la version à 198 triangles. Défaut dit : feuilles en assiettes. Le modèle a été allégé depuis et n'a pas été relu.
