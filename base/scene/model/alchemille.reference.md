# Alchémille (Alchemilla mollis) · fiche de référence

Une touffe en fleur. Alchemilla mollis est retenue parmi les alchémilles : c'est celle des jardins et des bouquets.

## Proportions
- Hauteur : 30 à 45 cm. On retient 0,38 m, fleurs comprises.
- Emprise : 45 à 60 cm. On retient d = 0,45 m.
- Feuilles rondes de 7,6 à 15 cm, à 7 à 11 lobes, plissées en éventail. Le modèle les montre jusqu'à 18 cm.
- Fleurs minuscules, jaune vert, en nuées lâches au-dessus des feuilles.

## Traits qui font reconnaitre, dans l'ordre
1. La feuille ronde plissée en éventail, au bord festonné.
2. La mousse de fleurettes jaune vert.
3. Un dôme bas et large.

## Confusions et ce qui sépare
- **Capucine** : feuilles rondes et plates, vert vif, fleurs orange et rouges.
- **Oseille** : feuilles dressées en fer de lance, sans fleur.
- **Buplèvre** : même jaune vert, mais dressé : des étoiles à coeur jaune sur des tiges, et des feuilles lisses que la tige perce.

## Couleurs
- `#cdd83a` : les fleurettes.
- `#a9b93a` : les tiges.
- `#7fa866` : un pli de feuille sur deux.
- `#5f8c50` : l'autre pli.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Alchemilla mollis : https://plants.ces.ncsu.edu/plants/alchemilla-mollis
- University of Wisconsin, Alchemilla mollis : https://mastergardener.extension.wisc.edu/files/2015/12/Alchemilla_mollis.pdf
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 197 triangles. Voisins de même port et de même écartement : capucine (161).
- Ce qui reste faible : une fleurette est un seul triangle : de tout près, on voit des éclats jaunes plutôt que des fleurs. À 20 px/m, le pli des feuilles se perd et le rang peut se confondre avec celui du buplèvre, plus haut.
- Juge à l'aveugle du 27/12, sans liste ni indice : nommée juste, certitude 9 sur 10, beauté 7. Défaut dit : fleurs en gros triangles épars.
