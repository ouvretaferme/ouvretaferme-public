# Arbre fruitier, fiche de référence

Couvre `fruitier.js` (sans fruits), `fruitier.rouge.js`, `fruitier.or.js` et leur version de verger, `fruitier.verger.js`, `.verger.rouge.js` et `.verger.or.js`. Source : aucune photo. Le fruitier est l'arbre de
verger conduit en gobelet, pommier, poirier ou prunier en demi-tige : un tronc court, quatre charpentières qui s'ouvrent
dès la fourche, une masse de feuilles au bout de chacune, le centre vide. Il est vu de loin, et l'essence ne se lit qu'à la
couleur des fruits.

## Proportions

Relevées sur le modèle cuit (`base/scene/static/model/models.json`) et sur son script Blender.

| Mesure | Valeur | D'où elle vient |
|---|---|---|
| Couronne | 3,42 m de large, les fruits n'en dépassent pas | un demi-tige de verger adulte |
| Hauteur | 3,04 m | le fruitier reste à hauteur d'échelle, pour la cueillette |
| Tronc | 0,62 m, de la même écorce que les charpentières | il s'évase au pied et finit à la fourche |
| Charpentières | 4, ouvertes dès 0,66 m, coudées vers 1,2 m, et 2 branches de côté | le gobelet s'ouvre dès la fourche |
| Couronne | 6 masses de 46 faces, au bout des charpentières et des branches de côté | le gobelet garde son centre vide |
| Fruits | 10, et 7 dans un verger, de 0,36 m, un dôme de 8 triangles lissé dont le tour suit la peau des masses, 3 cm dessous | plus gros que nature pour se voir de haut |

## Traits qui le font reconnaitre, classés

1. Le gobelet : six masses de feuillage en couronne autour d'un centre vide, plus large que haut.
2. La fourche basse et nue sous la couronne, qu'aucun arbre de haie ni d'ornement ne porte.
3. Les fruits rouges ou dorés sur les masses, pour les variantes qui en portent.

## On le confond avec

| Objet | Ce qui l'en sépare |
|---|---|
| Le feuillu en boule (`arbre.js`) | le gobelet ouvert et la fourche basse ; le feuillu porte une boule pleine sur un tronc droit, plus haute que large |
| Le buisson (`buisson.js`) | le tronc et la fourche à nu |
| Un arbre d'ornement | la fourche basse, et les fruits pour les deux variantes qui en portent |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `feuille` `#4d9a4a` | les faces des masses tournées vers le soleil |
| Sombre | `feuilleSombre` `#2f7d3d` | les faces des masses à l'ombre |
| Bois | `boisSombre` `#6f4b32` | le tronc, les charpentières et les rameaux |
| Trait | `rouge` `#d6452f` ou `or` `#f2b632`, de `P` | les fruits de `fruitier.rouge` ou de `fruitier.or` |

## Modèles

| Slug | Triangles | Couleurs |
|---|---|---|
| `fruitier` | 361 | 3 |
| `fruitier.rouge` | 441 | 4 |
| `fruitier.or` | 441 | 4 |
| `fruitier.verger` | 242 | 3 |
| `fruitier.verger.rouge` | 298 | 4 |
| `fruitier.verger.or` | 298 | 4 |

Les trois premiers passent le plafond général de 300 et sont déclarés dans `OVER` (`base/scene/test/ModelSentinel.t.php`), sous le
plafond d'un objet, 900. La graine 1 est l'arbre tel que Blender le rend ; les 18 graines de `GRAINES` le déforment d'un seul tenant par `vary()`,
écrit à la main autour de `tree()`, comme `build()`. Une réexportation par l'export du skill 3d ne remplace que le corps de `tree()`. Le tronc est une pièce à part, sans nom, dans la couleur des charpentières (matière `#6f4b32 tronc`) : la scène y lit l'axe de l'arbre. La couronne porte le nom `feuillage`
et chaque fruit est sa propre pièce `fruit`, pour que la scène teinte les feuilles à la saison, fasse tomber les fruits un à un et
retire les deux l'hiver. Ancres : `cime`, `pied`.

## Le fruitier du verger
Un verger plante six arbres d'un coup, et une structure en pose cent. `fruitier.verger` est le même arbre à 298 triangles au lieu de 441 : la
même souche, les mêmes charpentières, un rameau sur deux, la couronne réduite d'un bloc de 262 à 158 triangles, sept fruits sur dix, chacun
reposé sur la peau réduite. Il vient de `fruitier.blend` par script (`fruitier.verger.blend`), et se refait après lui.

## Ce qui reste faible

- Le fruitier en fleur du prototype (bouquets blancs à la place des fruits) n'est pas cuit : aucune variante ne le demande.
- En fin de chute, les fruits rapetissés se rassemblent au cœur, sous le creux ouvert du gobelet, et se voient d'en haut, et de biais en gros plan. Sommets de fruit sans feuille au-dessus, sur 168 par arbre, mesurés dans Chrome sur les 17 fruitiers de la structure 7 (relecture du 2026-12-21) : aucun à 40 % de leur taille et au-dessus, 4 à 24 à 30 %, 76 à 88 à 20 %. Cela dure environ 6 jours par an (déduit du calendrier des fruits du test Trees). Accepté le 2026-12-21 sous mandat du chef de projet, sans verdict de l'utilisateur : la fenêtre est courte, le défaut ne se voit que de très près, et le correctif, un point de fonte par fruit sous sa propre masse, toucherait `accounting/town/static/js/townTrees.js` et le décor de `production/map`.

## Ce qui change (2026-12-21)
- Lu avant par les juges : arbre feuillu indéterminé ×3.
- Trait qui lève la confusion : Arbre fruitier de verger : gobelet ouvert sur tronc court, pied chaulé blanc, couronne de six masses ; fruits rouges ou jaunes dans les variantes.
- Ce qui le porte dans le modèle : Gobelet du pilote gardé, pied chaulé #e9e3d2, six masses de 46 faces, sept fruits nommés 'fruit'.
- Aucun fruit dans le creux du gobelet : un fruit que le semis y pose passe sur la face extérieure d'une masse (`L3/s4/blend/fruitier.py`). À mi-chute, quand les fruits fondent vers le cœur, chacun a encore une feuille au-dessus de lui, ce que le test Trees juge d'en haut (relecture du 2026-12-21).
- Les variantes `fruitier.rouge` et `fruitier.or` portent le même arbre, chargé de fruits rouges ou dorés.

## Ce qui change (2026-12-23)
- Le pied n'est plus chaulé : à l'ombre de la couronne, le blanc devenait un gris uni, lu tout l'été comme un plot de béton.
- Les fruits ne sont plus des losanges posés en saillie : chacun est un dôme rond dont le tour suit les feuilles.
