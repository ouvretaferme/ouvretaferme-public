# Pile de caisses de récolte, fiche de référence

Source : aucune photo. Les caisses sont les caisses de plastique de 60 × 40 cm où se ramasse la récolte, posées en tas près d'un
bâtiment ou au bout d'une planche. La caisse seule que porte le paysan est `caisse.js`.

## Proportions

| Mesure | Valeur | D'où elle vient |
|---|---|---|
| Une caisse | 0,6 × 0,4 × 0,3 m | le format européen des caisses de récolte |
| Rebord | 3 cm de débord, 7 cm de haut | la lèvre qui se pose sur la caisse du dessous quand on les gerbe |
| La pile | 4 caisses, dont une gerbée | 1,3 × 1 m au sol, 0,68 m de haut |
| Récolte | trois salades ou six tomates par caisse pleine | les salades de 0,2 sur 0,3 m, 6 à 8 cm au-dessus du bord ; les tomates de 0,15 m, au ras du bord |
| Rotation | 6 à 16° d'une caisse à l'autre | posées à la main |

## Traits qui la font reconnaitre, classés

1. Des caisses de couleur franche, aucune d'équerre avec sa voisine.
2. Le rebord qui déborde et sépare deux caisses gerbées.
3. La récolte qui dépasse de trois d'entre elles, rouge ou vert clair.

## On la confond avec

| Objet | Ce qui l'en sépare |
|---|---|
| Une caisse seule (`caisse.js`) | le nombre, et la caisse gerbée |
| La cuve (`cuve.js`) | plus basse que large, de plusieurs couleurs, sans cage |
| Un tas de briques ou de parpaings | les couleurs franches et la récolte qui dépasse |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#d3e8a0` ; `feuilleClaire` `#9ccc65` | le cœur des salades ; leurs feuilles |
| Moyen | `bleu` `#3b6fb5` ; `orSombre` `#c98a12` | deux caisses bleues ; la caisse jaune |
| Trait | `rouge` `#d6452f` | la caisse rouge, les tomates |

## Modèle

`caisses.js`, 234 triangles, 5 couleurs, plafond d'un objet 900. Généré par Blender depuis `caisses.blend` (skill 3d). Sans ancre.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : des caisses bouchées par un couvercle, un dôme lisse pour récolte.
- Trait retenu : des caisses creuses, au dedans évasé, un rebord qui a son dessus, et trois salades ou six tomates par caisse pleine à la place du dôme. La pile de deux se pose rebord sur rebord, les deux autres s'en écartent.
- Couleurs : cinq. `#d3e8a0`, le cœur des salades, remplace `#b9553a` ; la caisse brique passe à `#d6452f`.
- Triangles 156 avant, 234 après, maximum 234.
- Récolte : trois salades de 0,2 sur 0,3 m, de 6 à 8 cm au-dessus du bord, ou six tomates de 0,15 m qui affleurent.
- Source : cette fiche, aucune photo mesurée.
