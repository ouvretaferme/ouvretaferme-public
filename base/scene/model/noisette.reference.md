# Noisetier (Corylus avellana) · fiche de référence

Une cépée sans tronc, feuillée, avec ses noisettes. L'hiver, le bois nu porte ses chatons.

## Proportions
- Hauteur : 4 à 8 m à l'état libre, 2,5 à 4,5 m pour un sujet de jardin. On retient 3 m, pour une emprise de 2,80 m : la taille des autres fruitiers du catalogue.
- Feuilles : 5 à 10 cm, rondes, à pointe courte. Le modèle les montre à 50 cm, posées sur un houppier d'un seul tenant.
- Noisette : 2 cm environ, dans une collerette dentée qui en couvre une bonne part. Elle est posée par la scène (`base/scene/static/js/fruit.js`, formes `noisette` et `collerette`), à 17 cm, pendue à la lisière du houppier.
- Chatons : 2 à 8 cm, montrés à 30 cm.

## Traits qui font reconnaitre, dans l'ordre
1. La noisette brune au milieu d'une collerette vert clair déchirée.
2. Six perches parties de la souche, sans tronc.
3. Les chatons jaunes sur le bois nu, de l'automne au printemps.

## Confusions et ce qui sépare
- **Noix** : un tronc gris unique, un dôme de folioles, des fruits orangés sans collerette.
- **Sureau** : ombelles blanches et noires.
- **Figue** : feuilles en main, fruits violets.

## Couleurs
- `#4a7d33` et `#7aaa42` : le houppier.
- `#a08f78` : le bois.
- `#d8bd4e` : les chatons.
- Fruit : `#d4924c`, collerette `#b9d66c`, les deux verts, `#b4cc72`, avant maturité.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- CREA Mont-Blanc, noisetier : https://spot.creamontblanc.org/fiches-especes/noisetier
- Purdue Arboretum : https://www.arboretum.purdue.edu/explorer/?p=16075
- RHS : https://www.rhs.org.uk/plants/4511/corylus-avellana/details
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `tree`, donc ligneuse. Année : feuilles à partir du 1er avril (`LEAFING`, `production/map/static/js/scene.js`), une estimation, le CREA donnant la mi-mars à la fin mai jusqu'à 1 800 m. Fleur : les chatons du bois, aucune ligne dans `FLOWERING`. Fruits verts puis bruns (`UNRIPE`). Chute à la date commune des ligneux.

## Version 5.6, 2026-12-27
- 296 triangles. Voisins : sureau (297), noix (426).
- Ce qui reste faible : le houppier garde de grandes facettes entre les feuilles. Les chatons sont déjà ouverts et jaunes à l'automne, alors qu'ils s'ouvrent en janvier.
- Juge à l'aveugle, sur la première version : nommée, certitude 7, beauté 5. Il relevait un dessus plat et de gros fruits dressés, pris de loin pour des fleurs : les fruits pendent à la lisière, plus petits, sous un houppier bombé. Aucun juge n'a lu la version retouchée.
