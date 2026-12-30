# Vache

La vache des prairies du paysage (`sceneHerd.js`), en troupeau de cinq à dix, un veau (`veau.js`) pour trois adultes. Un maillage pour
toutes les robes : montbéliarde, pie noire, charolaise, limousine et brune viennent de `MapSceneHerd.BREEDS`, qui place les taches, teint le
mufle et règle le pis. Une robe unie garde toujours ses cornes : de dos, sans elles ni taches, rien ne dirait la vache. La scène l'agrandit
de 1,2 à 1,5 fois et la voit de 3 à 110 pixels par mètre ; sous 15, elle prend `vache.loin.js`.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Hauteur au garrot | 1,40 m | 1,38 m en moyenne chez les laitières comme chez les allaitantes, de 1,28 à 1,63 m |
| Tronc, de la pointe de l'épaule à la fesse | 1,6 m | tronc plus long que haut, cotes de race connues |
| Largeur aux hanches, au ventre, aux épaules | 0,65 m, 0,80 m et 0,65 m | de dos, le bassin est aussi carré que le ventre est rond |
| Encolure à sa base | 0,54 m de haut, 0,55 m de large | elle prolonge le garrot sans cassure ; plus étroite, elle fait de dos un cou de cheval |
| Tête, au front | 0,32 m de large | plus étroite, elle disparait de dos derrière l'encolure |
| Écart entre les deux pattes d'une paire | 0,36 m derrière, 0,32 m devant | serrées, elles font de dos un corps en quille |
| Tête haute, à l'arrêt | la nuque un peu au-dessus du dos | dressée à la verticale, elle fait une chèvre |

## La marche

| Mesure | Relevé | Dans la scène |
|---|---|---|
| Part de la foulée où un pied porte | 64 à 69 % | 66 % |
| Durée d'un appui | 0,87 s | 1,1 s, pour une foulée de 1,1 m : le pas d'une bête qui pâture |
| Ordre des pieds | arrière, puis avant du même côté | le même |
| Course verticale du garrot et du sacrum | 4 à 5 cm | le corps s'abaisse quand une patte est tendue |

Relevé de dix-sept vaches au pas, PMC8294546.

## Ce qui la fait reconnaitre

1. Le tronc en caisse longue : dos droit, hanches saillantes, croupe large, flanc creusé, ventre profond. De dos, l'encolure se resserre
   du garrot à la nuque sans cassure.
2. La tête en coin, front large et mufle carré, oreilles à l'horizontale, portée en avant du corps.
3. Le pis entre les cuisses et la queue pendante à toupet.

## Avec quoi on la confond

| Objet | Ce qui l'en sépare |
|---|---|
| Une chèvre | de dos, croupe aussi large que le ventre, encolure épaisse et basse |
| Un cheval | hanches saillantes, tête courte, pis, ni crinière ni croupe ronde |
| Un cochon | pattes plus hautes, tête détachée du corps, queue longue |
| Un mouton | deux fois plus haute, contour lisse |

## Couleurs

Trois matières, que la scène teint : la robe `#f1e8d9`, la peau `#d9a08d` du mufle et du pis, la corne `#4a3f36` des sabots et des cornes.
L'oeil est peint par la scène à l'ancre `oeil`, qui doit être sur la peau : enfouie sous elle, l'oeil n'apparait pas.

## Modèle

892 triangles de près, 249 de loin, tirés du même script. Vingt-quatre os, dont trois par patte : la scène plie le genou et le jarret d'après
la place du sabot. Une seule peau du mufle à la croupe ; seuls les cornes, les oreilles et le pis sont des pièces à part, que la scène règle
ou retire d'une bête à l'autre.
