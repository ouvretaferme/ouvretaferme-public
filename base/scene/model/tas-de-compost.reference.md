# Tas de compost, fiche de référence

Source : aucune photo. Le gros tas de compost posé à même le sol, qu'on retourne et qu'on recharge.

## Proportions
| Mesure | Valeur | D'où elle vient |
|---|---|---|
| Emprise | 5 × 5,06 m | celle du modèle d'avant le 2026-12-22, que la scène et ses tests lisent |
| Hauteur | 3,1 m | la même |
| Dos | arrondi, allongé de 0,7 m, plus bas d'un côté | l'andain que l'emprise permet |
| Apport frais | 2,8 m de large, 1,4 m de haut | versé contre le tas, d'un seul côté |
| Mottes | cinq, au pied | |

## Traits qui le font reconnaitre, classés
1. La masse brune sombre au dos arrondi.
2. Les feuilles et les épluchures, dissymétriques et de tailles mêlées, en paquets qui se chevauchent sur la pente.
3. La paille claire par poignées, couchée sur la pente.
4. L'apport plus clair versé contre le tas.

## On le confond avec
| Objet | Ce qui l'en sépare |
|---|---|
| Un tas de terre ou un terril | la paille et les feuilles, le dos arrondi au lieu d'une pointe |
| Le compost en trois cases (`compost.js`) | ni planches ni cases |
| Le pierrier (`pierrier.js`) | brun et d'une seule masse |

## Couleurs
| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#cfae66` | la paille |
| Moyen | `#7d8f4c`, `#6e5744` | les feuilles ; l'apport frais et des plaques du tas |
| Sombre | `#5c4b3d` | le tas |

## Modèle
`tas-de-compost.js`, 292 triangles, 4 couleurs, plafond d'un objet 900 (599 triangles et une couleur avant le 2026-12-22). Emprise de 5,06 m, 3,1 m de haut. Généré par Blender depuis `tas-de-compost.blend` (skill 3d). Rigide, sans ancre.

## Ce qui reste faible
- Pas de vapeur : le matériau opaque de la scène en ferait des boules pleines.
- La hauteur de 3,1 m pour 5 m d'emprise interdit la forme d'un andain long.
