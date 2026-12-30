# Agneau

Le petit des moutons du paysage (`sceneHerd.js`, `MapSceneHerd.YOUNG`), un pour trois adultes. Il est modelé à la hauteur du mouton : la
scène le réduit et lui prête sa robe ; ses foulées sont plus courtes, 0,62 m à la taille du modèle. Sous 15 pixels par mètre, elle prend `agneau.loin.js`.

## Proportions

Cotes prises sur les modèles, à la même hauteur de dos (0,96 m et 0,99 m) avant que la scène ne réduise l'agneau. Les écarts viennent des
traits connus d'un agneau de quelques semaines, aucune photo n'a été mesurée.

| Mesure | Agneau | Mouton |
|---|---|---|
| Longueur du tronc, sur la hauteur du dos | 0,85 | 1,06 |
| Largeur du tronc, laine comprise | 0,51 m | 0,60 m |
| Largeur de la tête | 0,28 m | 0,20 m |
| Dessous du ventre, sur la hauteur du dos | 0,45 | 0,40 |
| Largeur du genou | 0,10 m | 0,08 m |

## Ce qui le fait reconnaitre

1. Une grosse tête ronde, au museau court, coiffée d'un bonnet de laine d'une oreille à l'autre.
2. Une laine rase et serrée : la scène resserre ses mèches une fois et demie (`fleece`, dans `MapSceneHerd.GAITS`).
3. Des pattes longues, laineuses jusqu'aux genoux et aux jarrets, et une queue de laine qui pend. La scène peint cette laine
   sur la patte (`hem`) : modelée en étui, elle laisse sortir une patte coupée net. De dos, deux cuisses écartées, comme sa mère.
4. Une toison brune claire, `#c3a07c` : plus sombre, elle fait un ourson ou un chien.

## Avec quoi on le confond

| Objet | Ce qui l'en sépare |
|---|---|
| Un chevreau | queue de laine pendante, oreilles tombantes, bonnet de laine, ni cornes ni barbiche |
| Un chien | museau busqué, sabots, laine jusqu'aux genoux |
| Un mouton adulte | tête plus large pour le corps, corps court, pattes d'une demi-hauteur |

## Couleurs

Les trois matières du mouton : la toison `#f3ecdc`, la peau `#3b322d` de la tête, des oreilles et des pattes, la corne `#241f1c` des sabots.
Une toison brune ne se sépare de la face sombre que par la frisure et le bonnet. L'iris est peint par la scène à l'ancre `oeil`.

## Modèle

900 triangles de près, 244 de loin, tirés du même script. Vingt os, comme le mouton, dont trois par patte, et comme lui une seule peau du corps aux pattes.
