# Poule

Les poules du bourg compta (scénette D) et du plan 3D (`MapSceneHens`), cuites dans les deux paires. Au bourg, trois picorent au flanc du hangar et s'égaillent au clic. Sur le plan, cinq vivent dans l'herbe devant chaque poulailler que la structure a posé, sans répondre au clic. Source : poule pondeuse, citée de mémoire, et le modèle du POC (`3d-compta/bourg3d-plan/modeles/poule.js`), dont elle reprend l'échelle et le pivot du cou.

## Proportions

| Mesure | Valeur | Source |
|---|---|---|
| Hauteur | 1,07 m au sommet de la crête | grossie comme le reste du bourg (POC : 0,95 m) |
| Longueur | 1,02 m du bec à la queue | |
| Corps | une goutte, poitrine ronde en avant, l'aile couchée sur le flanc avec ses rémiges, queue relevée en éventail fermé, plumes séparées | |
| Pattes | 0,32 m, cuisses emplumées, tarses minces, trois doigts devant et un derrière | elles se lisent sous le corps à la vue de départ |
| Tête | crête de cinq pointes, deux barbillons, la joue rouge, l'œil doré à pupille noire peint sur la peau, bec court, le camail en pointes au cou | |

## Ce qui la fait reconnaitre

1. La crête et les barbillons rouges sur une tête blanche.
2. La silhouette en goutte, queue relevée.
3. Les pattes jaunes.

## Avec quoi on la confond

| Objet | Ce qui l'en sépare |
|---|---|
| Un canard | le bec court et pointu, la crête, la queue relevée |
| Un coq | la queue courte, sans faucilles |

## Couleurs

| Valeur | Couleur | Ce qu'elle colore |
|---|---|---|
| Clair | `#f6f3ea` (`P.blanc`) | le plumage |
| Moyen | `#f2b632` (`P.or`), `#d6452f` (`P.rouge`) | le bec, l'iris et les pattes ; la crête, les barbillons et la joue |
| Sombre | `#2c3136` (`P.noir`) | les pupilles, les filets entre les plumes de la queue et des ailes |

Les trois poules du POC portent `blanc`, `paille` et `tuile` : la scène change la couleur des pièces `#f6f3ea` (os `corps`, `tete` et les deux cuisses, `MapSceneHen.PLUMAGE`), le reste garde la sienne. Celles du plan portent `#f6f3ea`, `#b9553a` et `#e2b74e` (`MapSceneHens.PLUMAGES`).

## Modèle

`poule.js`, 756 triangles, 4 couleurs, plafond d'un objet 900. Emprise 1,02 m, 1,074 m de haut. À facettes. Origine entre les pattes, au sol, bec vers +Z. Os `corps` (pivot `[0, 0.5, 0]`) et `tete` (pivot `[0, 0.64, 0.22]`, au cou) : la tête plonge pour picorer par `rotation.x` positive, comme au POC (`scenettes.js:107`).

Chaque patte est faite de trois os, dont le pivot est l'articulation du haut : `cuisse-g` et `cuisse-d` (`[±0.104, 0.42, 0]`, à la hanche), `tarse-g` et `tarse-d` (`[±0.104, 0.22, 0]`, au jarret), `pied-g` et `pied-d` (`[±0.104, 0.03, 0.006]`, à la cheville), la gauche à +X. Les deux scènes les plient par le même code pour poser chaque pied sur son empreinte (`MapSceneHen.reach()`, `production/map/static/js/sceneGait.js`) ; au repos, tous les os sont à zéro.

Ligne de `MODELS` au bourg, qui la cuit chez lui par `accounting/town/model/common.json` : `'poule' => ['ceiling' => self::OBJECT, 'triangles' => 756, 'colors' => 4, 'reason' => "la poule, posée à trois exemplaires au sud de la place sans plan, au flanc ouest du hangar du champ avec un plan (TownAnimals)"]`.

Images de contrôle : `poule-profil.png`, `poule-face.png`.

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : une queue en quille, pas d'ailes, des yeux en billes qui dépassent.
- Trait retenu : une crête à cinq pointes, des barbillons, des ailes, une queue en éventail, des pattes minces. Pivots inchangés.
- Quatre couleurs inchangées ; `#2c3136` entre dans l'os `corps`, une pièce de plus. Les pièces `#f6f3ea` que la scène reteinte restent une par os.
- Triangles 894 avant, 756 après.
- Source : cette fiche, aucune photo mesurée.
- Le même jour, les pattes quittent l'os `corps` pour leurs six os. Aucun sommet ne bouge, 756 triangles comme avant.
