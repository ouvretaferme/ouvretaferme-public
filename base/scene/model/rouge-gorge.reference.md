# Rouge-gorge

Le rouge-gorge familier du thème « Matin calme », commandé par la scène d'animation le 2026-10-11 : il se pose près du jardinier
et repart. Deux poses, `rouge-gorge.js` posé et `rouge-gorge.vol.js` ailes ouvertes.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Longueur | 0,14 m | le rouge-gorge adulte, 12,5 à 14 cm |
| Hauteur posé | 0,08 m, exagérée à 0,097 m | silhouette ronde, tête dans les épaules ; poitrine et tête grossies pour se lire dès 45 px/m dans la scène (2026-10-12) |
| Plastron | face et poitrine, jusqu'au haut du corps | il déborde sur le dessus pour se voir d'en haut |

## Ce qui le fait reconnaitre

1. Le plastron orange de la face à la poitrine, visible de trois quarts et de dessus.
2. La silhouette ronde, sans cou, sur des pattes fines.
3. Le dos brun olive, qui encadre l'orange.

## Avec quoi on le confond

| Objet | Ce qui l'en sépare |
|---|---|
| Un moineau | aucun orange, dos rayé |
| Un bouvreuil mâle | poitrine rose, calotte noire, dos gris |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#ece6d8` | le ventre |
| Moyen | `#e0662a`, `#7a6a4f` | le plastron ; le dos, les ailes et la queue |
| Sombre | `#2a2622` | le bec, les yeux et les pattes |

## Modèle

Os `corps`, `tete`, `queue`, `aile-g`, `aile-d`, pivots identiques dans les deux poses, les pattes portées par `corps`. Chaque
Les deux modules sont exportés de Blender, depuis `rouge-gorge.blend` et `rouge-gorge.vol.blend` (skill `3d`) : corps et tête
d'une seule peau coupée au cou, que ferme une rotule portée par `corps`. Posé, 356 triangles et 4 couleurs, 0,138 m de long et
0,098 m de haut ; en vol, 354 triangles et 4 couleurs, 0,25 m d'envergure, ailes ouvertes à plat. Trois juges à l'aveugle sur
trois avaient nommé le modèle précédent dans les deux poses le 2026-10-12, de 70 à 84 sur 100 posé et de 58 à 62 en vol, où la pose se lit moins bien
que l'espèce.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : un corps anguleux où le plastron est coupé d'un trait droit, pas d'aile posé ; en vol, deux palettes séparées du corps par un jour.
- Trait retenu, posé : un corps en boule, une grosse tête sans cou, un plastron arrondi qui monte au front et entoure l'œil, un œil à reflet au ras de la tête, un bec fin, une aile pliée marquée de deux filets noirs, le ventre clair.
- Trait retenu, en vol : une aile courte et ronde attachée au flanc, six rémiges séparées par des filets noirs, le dessous clair bordé de brun, la queue étalée, pas de pattes : elles sont rentrées dans les plumes.
- Le relais : corps, tête, plastron et œil sont les mêmes dans les deux poses, sans bascule.
- Couleurs inchangées. `#2a2622` colore aussi les filets entre les plumes ; `#ece6d8` le dessous de l'aile en vol et le reflet de l'œil.
- Triangles, posé 292 avant, 356 après ; en vol 288 avant, 354 après.
- Posé, l'aile est centrée 8 mm à côté de la précédente ; son pivot n'a pas bougé.
- Source : cette fiche, aucune photo mesurée.
