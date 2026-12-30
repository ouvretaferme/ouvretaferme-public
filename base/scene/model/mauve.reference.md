# Mauve (Malva sylvestris) · fiche de référence

Une touffe en fleur.

## Proportions
- Hauteur : 90 à 150 cm. On retient 0,95 m.
- Emprise : d = 0,50 m, estimée, entre la digitale (0,45 m) et la guimauve (0,60 m).
- Pétales de 15 mm, donc une fleur de 3 à 4 cm, montrée à 15 cm : la même mesure que la guimauve du catalogue.
- Feuilles rondes à lobes peu profonds, au bout d'un pétiole nu.

## Traits qui font reconnaitre, dans l'ordre
1. La fleur rose violacé à cinq pétales échancrés, chacun marqué d'une veine sombre.
2. Des feuilles rondes, au bout de pétioles.
3. Des fleurs le long des tiges vertes, à l'aisselle des feuilles et au sommet, chacune dans un calice vert et tournée vers l'extérieur.

## Confusions et ce qui sépare
- **Guimauve** : fleurs rose très pâle à coeur pourpre, tout le feuillage gris vert.
- **Hibiscus** : tiges et calices rouges, feuilles découpées en doigts, une fois et demie plus haut.
- **Cosmos** : fleurs en plateau au-dessus d'un feuillage en fils.

## Couleurs
- `#c565bd` : les pétales.
- `#6a1f72` : les veines.
- `#4d8a3c` : les feuilles et les calices.
- `#7a9a4e` : les tiges et les pédoncules.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS, Malva sylvestris (jusqu'à 1,5 m, feuilles rondes au pied) : https://www.rhs.org.uk/plants/10799/malva-sylvestris/details
- Flora of the Burren (pétales de 15 mm, cinq lobes peu profonds) : https://flora-burren.linnaeus.naturalis.nl/linnaeus_ng/app/views/species/taxon.php?id=38178
- Malva sylvestris (90 à 120 cm, veines sombres) : https://en.wikipedia.org/wiki/Malva_sylvestris
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 240 triangles. Voisins de même port : hibiscus (135), guimauve (231).
- Ce qui reste faible : fleurs quatre à cinq fois plus grandes que nature. Les lobes des feuilles se réduisent à cinq pans, et les fleurs sont neuf par pied.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 8, beauté 6. Repris depuis, non relu par un juge : un calice sous chaque fleur et un pédoncule pour celles de côté, fleurs du sommet tournées vers l'extérieur, neuf fleurs au lieu de dix.
