# Œillet (Dianthus caryophyllus) · fiche de référence

Une touffe en fleur, l'oeillet du fleuriste.

## Proportions
- Hauteur : jusqu'à 80 cm. On retient 0,55 m.
- Emprise : d = 0,30 m, celle de la renoncule et de la scabieuse ; aucune emprise trouvée pour l'oeillet.
- Feuilles : étroites, opposées, gris vert à bleu vert, jusqu'à 15 cm.
- Fleur double : trois volants plissés superposés, à cinq, quatre et deux dents, sur un long calice vert en tube.

## Traits qui font reconnaitre, dans l'ordre
1. La tête double à volants plissés et bord frangé.
2. Le feuillage étroit gris bleu, que peu de fleurs du catalogue ont.
3. Le calice en tube sous la fleur.

## Confusions et ce qui sépare
- **Zinnia** : disque plat magenta ou orange à coeur jaune, feuilles larges et vertes ; l'oeillet est bombé, sans coeur, sur un feuillage glauque.
- **Renoncule** : boule lisse de coupes emboitées, feuillage vert vif au ras du sol.
- **Coquelicot** : quatre pétales rouges à coeur noir.

## Couleurs
- `#e0406c` : trois têtes sur quatre.
- `#f6b3c6` : la quatrième tête.
- `#86a99a` : les feuilles et les tiges.
- `#5b8573` : les calices.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Dianthus caryophyllus : https://plants.ces.ncsu.edu/plants/dianthus-caryophyllus
- Carnation (80 cm, feuilles de 15 cm, pétales frangés) : https://en.wikipedia.org/wiki/Carnation
- Diamètre de la fleur et emprise : non trouvés, estimés.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 138 triangles. Voisins de même port et de même écartement : zinnia (87) et renoncule (84).
- Ce qui reste faible : le haut de la fleur est assez plat, et les feuilles hautes sont réduites à un brin. À 20 px/m, la frange ne se lit pas : ce sont le feuillage gris bleu et les têtes rouge rosé et roses qui séparent le rang de ses voisins.
- Juge à l'aveugle du 27/12, sans liste ni indice : nommé juste, certitude 9 sur 10, beauté 7, sur la version à 174 triangles. Défaut dit : corolle trop plate. Le modèle a été allégé depuis et n'a pas été relu.
