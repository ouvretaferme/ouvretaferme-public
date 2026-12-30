# Caseille (Ribes × nidigrolaria) · fiche de référence

Un arbuste adulte en fruits, croisement du cassis et de la groseille à maquereau.

## Proportions
- Taille : 1,50 m sur 1,50 selon Truffaut. On retient 1,20 m sur 1,30, à côté du cassis (1,20 m d'emprise).
- Branches sans épines, longues et arquées. Feuilles petites, vernies, à lobes ronds.
- Baie : plus grosse que le cassis, presque noire. Elle est posée par la scène (`base/scene/static/js/fruit.js`, forme `gousse`, celle du cassis), à 8 cm. Celle du cassis est à 11 : les siennes se lisent en grappes, celles-ci une à une.

## Traits qui font reconnaitre, dans l'ordre
1. Des baies rondes presque noires, une à une ou par deux le long des branches.
2. Un port dressé et ouvert, tiges nues au pied.
3. Des feuilles claires, espacées.

## Confusions et ce qui sépare
- **Cassis** : dôme bas et fermé, baies en grappes qui pendent au bord.
- **Groseille** : longues grappes rouges au pied.
- **Myrtille** : boule serrée, baies bleues.

## Couleurs
- `#35682a`, `#4f8a34` et `#86b548` : les feuilles.
- `#8b6f58` : le bois.
- Fruit : `#2b1430`, vert `#9dbb58` avant maturité.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Truffaut : https://www.truffaut.com/caseille-josta-ab-pot-1-5-827032.html
- RHS : https://www.rhs.org.uk/plants/297045/ribes-x-nidigrolaria-f/details
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `berry`, donc ligneuse. Année : feuilles à partir de la mi-mars comme le cassis, faute de relevé. Fleur d'avril et mai trop petite pour se voir, comme celle du cassis. Fruits verts puis noirs (`UNRIPE`), récolte de juillet et août. Chute à la date commune des ligneux.

## Version 5.6, 2026-12-27
- 277 triangles. Voisins : groseille (287), cassis (423).
- Ce qui reste faible : les baies restent grosses au regard des feuilles. Le pied nu se voit plus que sur un arbuste bien garni.
- Juge à l'aveugle, sur la première version : lue comme un cassis, certitude 6, beauté 6. Il relevait des baies grosses comme des prunes : elles passent de 10 à 8 cm, le module n'a pas changé. Aucun juge n'a lu la version retouchée.
