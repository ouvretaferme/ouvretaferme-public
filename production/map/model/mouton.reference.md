# Mouton

Le mouton des prairies du paysage (`sceneHerd.js`), en troupeau de huit à dix-sept, un agneau (`agneau.js`) pour trois adultes. Un maillage
pour toutes les robes : le blanc, la frisure, la peau noire, rose ou rousse et les taches viennent de `MapSceneHerd.BREEDS`. La scène
l'agrandit de 1,2 à 1,5 fois et le voit de 3 à 110 pixels par mètre ; sous 15, elle prend `mouton.loin.js`.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Hauteur au garrot | 0,90 m | brebis de race bouchère, 0,70 à 0,75 m, grossie d'un quart pour se lire de loin |
| Tronc, toison comprise | 1,05 m de long, 0,60 m de large | cotes de race connues, aucune photo mesurée |
| Pattes visibles sous la toison | un tiers de la hauteur | plus courtes elles font une peluche, plus longues une chèvre |
| Écart entre les deux pattes d'une paire | 0,32 m derrière, 0,23 m devant | voie de 0,19 m derrière et 0,16 m devant (Silva et coll., 2024), grossie, et plus encore derrière : le jour entre les cuisses se lit de dos |

## La marche

| Mesure | Relevé | Dans la scène |
|---|---|---|
| Foulée | 0,65 à 0,70 m | 0,68 m |
| Part de la foulée où un pied porte | 59 à 62 % | 64 % |
| Ordre des pieds | arrière droit, avant droit, arrière gauche, avant gauche | le même |
| Durée d'une foulée | 0,56 à 0,63 s, au pas vif d'un couloir de mesure | 1,0 s, le pas d'une bête qui pâture |

Silva et coll., « Biomechanical gait analysis in sheep », Frontiers in Bioengineering and Biotechnology, 2024
(10.3389/fbioe.2024.1370101) : sept brebis, quatre-vingt-cinq foulées.

## Ce qui le fait reconnaitre

1. La toison : une masse ronde et profonde, en gros lobes, qui descend sur les cuisses et s'arrête aux coudes et aux jarrets. La scène
   peint celle des cuisses sur la patte (`hem`, dans `MapSceneHerd.GAITS`).
2. La tête courte et busquée, sombre ou rosée, coiffée d'un toupet de laine, tenue en avant et plus bas que le dos quand il marche, les
   oreilles tombantes.
3. Les pattes fines de la couleur de la tête, plus fortes au jarret et au boulet : droites du haut en bas, elles font de dos deux piquets.
4. De dos, une croupe large, deux fesses que sépare le sillon de la queue, et deux cuisses qui s'effilent jusqu'au jarret, du jour entre
   elles : sans cela, une boule sur deux piquets. Au-dessus, deux oreilles en feuille qui tombent de chaque côté de la nuque ; à
   l'horizontale, elles font des cornes.

## Avec quoi on le confond

| Objet | Ce qui l'en sépare |
|---|---|
| Une chèvre | toison ronde, encolure courte noyée dedans, toupet entre des oreilles tombantes, ni cornes ni barbiche |
| Un chien | tête busquée sans front marqué, queue courte, sabots |
| Un nuage ou un buisson | la tête et les pattes d'une autre couleur que la toison |
| Une vache | deux fois plus petit, contour bosselé, pattes sombres sous un corps clair |

## Couleurs

Trois matières, que la scène teint : la toison `#f3ecdc`, la peau `#3b322d` de la tête, des oreilles et des pattes, la corne `#241f1c` des
sabots. L'iris clair à pupille couchée est peint par la scène à l'ancre `oeil`.

## Modèle

896 triangles de près, 249 de loin, tirés du même script. Vingt os, dont trois par patte : la scène plie le genou et le jarret d'après
la place du sabot. De près, elle ajoute un sommet à chaque genou avant et dessine 900 triangles : replié sur une seule arête, il
finirait en pointe. De près, le corps et les pattes ne font qu'une peau : une cuisse posée dans la toison y ouvre une déchirure à chaque
pas. De loin, les pattes tiennent à la peau de la tête, sinon la réduction en fait des épines. L'ancre `boucle` place la boucle
d'identification sur l'oreille.
