# Hérisson

Le hérisson d'Europe du thème « Matin calme », commandé par la scène d'animation le 2026-10-11 : il trotte au pied des haies à
l'aube. Une pose, `herisson.js`, en marche, museau en avant.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Longueur | 0,25 m de la croupe à la truffe | le hérisson adulte, 20 à 30 cm |
| Hauteur | 0,12 m | dôme bas, pattes presque cachées |
| Museau | un cinquième de la longueur, pointu | ce qui le sépare d'une souche ou d'un rocher |

## Ce qui le fait reconnaitre

1. Le museau pointu et clair, terminé par une truffe noire.
2. Le dôme hérissé, pointes claires sur fond brun, couchées vers l'arrière.
3. Les pattes courtes, à peine visibles sous la jupe.

## Avec quoi on le confond

| Objet | Ce qui l'en sépare |
|---|---|
| Un porc-épic | trois fois plus grand, longs piquants dressés |
| Une pomme de pin ou une pierre | ni museau ni pattes ; c'est ce qu'il devient vu de dos |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#c9b89a` | la pointe des piquants |
| Moyen | `#b8946b`, `#5e4e3e` | la face, le ventre et la jupe ; le fond des piquants |
| Sombre | `#1c1a1a` | la truffe et les yeux |

## Modèle

Os `corps` (dôme et ventre) et `tete` (museau, yeux, truffe), pivots [0, .061, 0] et [.045, .04, 0], à la place qu'ils
avaient dans le modèle écrit à la main. Chaque patte est un os à part, de la cuisse aux doigts, qui pivote à la hanche :
`patte-avant-g` [.043, .045, -.05], `patte-avant-d` [.043, .045, .05], `patte-arriere-g` [-.066, .045, -.056] et `patte-arriere-d`
[-.066, .045, .056], la gauche à -Z. La scène les fait marcher (`MapSceneHedgehog`). Modelé dans Blender (skill `3d`), source `herisson.blend` posée à côté du module : le
corps et ses pattes sont une seule peau fondue, coupée au sol puis réduite, la tête une seconde peau dont l'arrière se cache
sous le front du manteau. Le manteau est un dôme lisse sous six rangs de piquants pleins, couchés vers l'arrière. `herisson.js`
fait 394 triangles et 4 couleurs, déclaré dans `OVER` (`base/scene/test/ModelSentinel.t.php`), pour 0,277 m d'emprise et 0,130 m de haut.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : un manteau de grandes facettes, qui se lit comme une pomme de pin ou une pierre ; pas d'oreille, des pattes en moignon.
- Trait retenu : un dôme lisse sous six rangs de piquants pleins couchés vers l'arrière, 36 en tout, irréguliers, la base prise dans la peau ; les clairs vont par trois, pour faire des taches qui se voient encore à 20 px/m, les autres sont bruns à pointe claire ; deux petites oreilles ; un museau en pointe, brun clair au-dessus et clair dessous ; quatre pattes à trois doigts.
- Couleurs : `#5e4e3e` remplace `#6b5a48` au fond des piquants et au dôme, plus foncé pour que les pointes se détachent. `#c9b89a` colore aussi le dessous du museau et le reflet de l'œil. `#b8946b` et `#1c1a1a` inchangées.
- Triangles 298 avant, 394 après.
- Source : cette fiche, aucune photo mesurée.
- Le même jour, les quatre pattes quittent l'os `corps` pour avoir le leur. Aucun sommet ne bouge, 394 triangles comme avant.
