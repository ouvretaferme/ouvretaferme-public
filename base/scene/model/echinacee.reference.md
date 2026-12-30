# Échinacée (Echinacea purpurea) · fiche de référence

Touffe en pleine floraison, l'état où la plante se montre et se vend, en fleur coupée comme en plante médicinale.

## Proportions
- Hauteur : tiges de 60 à 180 cm selon les flores, jusqu'à 1,20 m pour 25 cm d'emprise dans la monographie citée. On retient 0,80 m, plus haut que la rudbeckia (0,60 m).
- Emprise : d = 0,40 m, celle de la rudbeckia, dont elle a le port et le rang.
- Port : une rosette basse de feuilles en fer de lance, puis des tiges raides, presque nues, une seule tête au bout de chacune.
- Tête : un cône bombé, hérissé, et neuf ligules étroites qui retombent. Le modèle les montre à 10 cm de rayon, plus grandes que nature, pour qu'elles se lisent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Le gros cône bombé, orangé, à piquants, posé en haut de la fleur.
2. Les ligules roses étroites qui retombent en jupe.
3. Des têtes seules au bout de hautes tiges raides.

## Confusions et ce qui sépare
- **Rudbeckia** : même port et même jupe, mais jaune d'or à cône noir.
- **Cosmos** : fleurs plates roses et blanches à petit coeur jaune, sur un buisson de fils ; ici le cône dépasse et les feuilles sont larges.
- **Marguerite** : rayons blancs étalés, coeur jaune plat.

## Couleurs
- `#d65fa6` : les ligules.
- `#e07a22` : les piquants et le haut du cône.
- `#8a3514` : le creux et le pied du cône.
- `#4a7a35` : les feuilles et les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NYBG, monographie (tiges, 120 × 25 cm) : https://sweetgum.nybg.org/science/world-flora/monographs-details/?irn=9694
- Echinacea purpurea (60 à 180 cm) : https://www.wikiwand.com/en/articles/Echinacea_purpurea
- Kew, Plants of the World Online (cône orangé) : https://powo.science.kew.org/taxon/1174497-2
- Diamètre du cône et longueur des ligules : non trouvés, estimés.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 151 triangles. Voisins de même port et de même écartement : rudbeckia (89) et cosmos (189).
- Ce qui reste faible : trois têtes seulement par pied.
- Juge à l'aveugle du 27/12, sans liste ni indice : nommée juste, certitude 10 sur 10, beauté 8.
