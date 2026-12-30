# Clôtures, fiche de référence

Couvre `cloture.mouton.js`, `cloture.ganivelle.js`, `cloture.rigide.js`, `cloture.electrique.js` et le piquet seul de chacune,
`cloture.<modèle>.bout.js`. Source : les clôtures du prototype de la scène de décor, où le grillage était
un motif peint et devient ici de la géométrie. Une travée porte son piquet à z = 0 et court selon +Z jusqu'au piquet de la
suivante ; la scène la répète le long d'une ligne dessinée, l'étire de 0,7 à 1,3 fois, et ferme le dernier segment par le
piquet seul. Les fils, les lattes et les rubans sont des lames à deux faces, le matériau du décor n'en éclairant qu'une.

## Proportions

| Modèle | Travée | Piquet | Remplissage | Triangles, par mètre |
|---|---|---|---|---|
| Mouton | 3 m | bois sombre à six pans, 12 cm, 1,3 m, scié en biseau | 6 fils horizontaux serrés au pied, 7 verticaux, de 3 cm à 1,01 m | 68, 23 par mètre |
| Ganivelle | 2,5 m | bois clair à cinq pans, 12 cm, 1,32 m, taillé en pointe | 12 lattes de 7 à 9 cm coupées en biais, de 1,1 à 1,24 m, 2 rangs de fil, un devant et un derrière | 71, 28 par mètre |
| Rigide | 2,5 m | carré vert sombre de 6 cm, 1,38 m, coiffe noire | panneau de 5 cm à 1,28 m, 6 fils horizontaux dont deux paires qui font les plis, 10 verticaux | 76, 30 par mètre |
| Électrique | 5 m | plastique blanc de 7 cm au pied et 5 en tête, 1,05 m, étrier à 14 cm, un isolateur noir de 8 sur 7,5 cm à chaque ruban | 2 rubans de 4,8 cm à 45 et 90 cm, fléchis de 4 cm au milieu | 60, 12 par mètre |

Les piquets seuls font 16 triangles (mouton), 15 (ganivelle), 12 (rigide) et 36 (électrique). Le piquet électrique porte
son étrier et ses deux isolateurs. Un piquet reste sous le plafond de tout module (`base/scene/test/ModelSentinel.t.php`).

Les mailles sont plus larges que les vraies (25 cm au lieu de 5 pour le panneau rigide, 7 à 9 cm de latte au lieu de 5,5) et les
fils épaissis à 2,4 cm, le piquet électrique grossi d'une fois et demie : à l'échelle de la scène, une clôture se lit à son
rythme et à ses jours, pas à son grain.

## Traits qui les font reconnaitre, classés

1. La couleur du piquet et du remplissage : bois sombre et fil gris, châtaignier, vert, blanc et orange.
2. Le rythme du remplissage : grille carrée, lattes pointues, grille verticale serrée, deux rubans.
3. La hauteur : le ruban électrique reste sous le mètre, le panneau rigide monte au-dessus.
4. Les isolateurs noirs du piquet électrique, les deux plis du panneau rigide.

## On les confond entre elles

| Objet | Ce qui l'en sépare |
|---|---|
| Mouton et rigide | le piquet rond en bois contre le poteau carré vert, le fil gris contre le panneau vert |
| Ganivelle et une palissade | les jours entre les lattes et leurs pointes inégales |
| Électrique et un fil tendu | l'orange des rubans |

## Couleurs

| Modèle | Clair | Moyen | Sombre |
|---|---|---|---|
| Mouton | coupe du piquet `bois` `#c79a62` | fil `#7f888b` | piquet `boisSombre` `#6f4b32` |
| Ganivelle | piquet `bois` `#c79a62` | lattes `#b48457` et `#9e7048` | fil `#5d5a55` |
| Rigide | | panneau `#2f5a3c` | poteau `#244630`, coiffe `noir` `#2c3136` |
| Électrique | piquet `#f6f3ea` | rubans `#ee8a2e` | isolateurs `noir` `#2c3136` |

## Version 5.6, 2026-12-22
- Électrique, faiblesse du modèle précédent : des rubans contre un piquet nu, sans isolateur, pliés en V, et des piquets qui ne se voient pas à l'échelle du jeu. Retenu : les rubans passent dans un isolateur, fléchissent en trois segments et vrillent un peu. Travée 48 triangles avant, 60 après ; piquet 32 avant, 36 après.
- Ganivelle, faiblesse du modèle précédent : neuf planches de 10 cm taillées en crayon, une palissade, un seul fil posé devant. Retenu : douze lattes, chacune sa largeur, sa pente, sa hauteur et sa coupe, la première et la dernière à 15 cm du poteau. Travée 81 avant, 71 après ; piquet 19 avant, 15 après.
- Mouton, faiblesse du modèle précédent : un poteau équarri, des mailles de 60 cm, un fil si clair qu'il disparait dans l'herbe. Retenu : un piquet rond scié en biseau, des mailles qui se resserrent au pied. Travée 60 avant, 68 après ; piquet 20 avant, 16 après.
- Rigide, faiblesse du modèle précédent : une grille plate, sans pli. Retenu : deux plis, faits chacun de deux fils serrés dont celui du bas avance de 2,5 cm, et des verticaux qui dépassent en picots au-dessus du dernier fil. Travée 76 avant, 76 après ; piquet 24 avant, 12 après.
- Source : cette fiche, aucune photo mesurée.
