# Hirondelle

Les hirondelles du bourg compta (scénette R) et du plan 3D (`MapSceneSwallows`), cuites dans les deux paires. Au bourg, trois parcourent tout le décor, bourg et champ, dans une bande de 30 à 42 m de haut, d'avril à septembre, sans répondre au clic. Source : hirondelle rustique, citée de mémoire, et le modèle du POC (`3d-compta/bourg3d-plan/modeles/hirondelle.js`), dont elle reprend l'échelle (la scène la grossit encore de 1,91, `TownAnimals.SWALLOWS.scale`).

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Envergure | 1,62 m | grossie pour se lire de loin (POC : 1,5 m) |
| Longueur | 1,16 m, filets de la queue compris | les filets font presque la moitié de la longueur, comme sur l'oiseau |
| Ailes | en faux, étroites, pointe rejetée en arrière, les rémiges détachées au bord de fuite | |
| Queue | fourchue, deux filets longs | |

## Ce qui la fait reconnaitre

1. La queue fourchue à deux longs filets, des taches blanches sur les plumes.
2. Les ailes en faux.
3. Le dos bleu nuit, le ventre blanc, le front et la gorge roux, séparés du ventre par un collier bleu nuit.

## Avec quoi on la confond

| Objet | Ce qui l'en sépare |
|---|---|
| Un martinet | le ventre blanc, la gorge rousse, les filets de la queue |
| Un corbeau en vol | la taille, les ailes étroites |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#f6f3ea` (`P.blanc`) | le ventre, les taches de la queue, la doublure des ailes vue de dessous |
| Moyen | `#a8452f` | le front et la gorge |
| Sombre | `#22304f` | le dos, les ailes, la queue, le bec |

## Modèle

`hirondelle.js`, 420 triangles, 3 couleurs, plafond d'un objet 900. Emprise 1,62 m, 0,16 m d'épaisseur. À facettes, ailes et filets en lames. Origine au milieu du corps (pas au sol : elle ne se pose jamais), bec vers +Z. Os `corps` (pivot `[0, 0, 0]`), `aile-g` (pivot `[0.06, 0.03, 0]`, à +X, la gauche de l'oiseau) et `aile-d` (pivot `[-0.06, 0.03, 0]`) ; les ailes battent par `rotation.z`, positive lève `aile-g`, négative lève `aile-d`.

Ligne de `MODELS` au bourg, qui la cuit chez lui par `accounting/town/model/common.json` : `'hirondelle' => ['ceiling' => self::OBJECT, 'triangles' => 420, 'colors' => 3, 'reason' => "l'hirondelle, à trois exemplaires au-dessus de tout le décor d'avril à septembre, sans ombre (TownAnimals)"]`.

Images de contrôle : `hirondelle-dessous.png`, `hirondelle-profil.png`.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : des ailes sans plumes, un ventre et une gorge à peine visibles.
- Trait retenu : des ailes en faux à rémiges, une doublure et un ventre clairs, le front et la gorge roux. Pivots inchangés.
- Trois couleurs inchangées ; `#f6f3ea` entre dans `aile-g` et `aile-d`, une pièce de plus sur chacune.
- Triangles 484 avant, 420 après.
- Source : cette fiche, aucune photo mesurée.
