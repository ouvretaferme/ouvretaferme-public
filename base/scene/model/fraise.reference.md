# Fraisier · fiche de référence

Plant adulte en pleine saison, au potager, en fleurs et en fruits (variété courante, remontante ou non). Les fraises mûres sont posées par la scène (`base/scene/static/js/fruit.js` : cinq fraises couchées sur la terre, la pointe au-dehors, de 0,465 à 0,48 fois l'emprise du pied et longues de 0,2 à 0,26 fois cette emprise), pas par le modèle. L'entrée du catalogue déclare la part de la planche que le pied couvre au plus (`fill`, 0,76), pour que les fraises y tiennent aussi. Elle déclare aussi l'écart sur le rang (`pitch`, 1,265), qui règle la largeur où le second rang s'ouvre : au pas commun (1,25) il s'ouvre à 1,97 m, trop tôt pour deux rangs, et les fraises sortent de la planche de 1,7 cm au pire ; à 1,265 il s'ouvre à 2 m, où elles sortent de 0,9 cm au pire, sous le centimètre que `base/scene/test/BedFit.t.php` accepte.

## Proportions
- Plant : touffe basse en dôme, 20 à 25 cm de haut pour 25 à 40 cm d'emprise (fiches variétales Truffaut : 25 × 25 cm pour 'Ciflorette', 'Maestro', 'Anaïs', 'Surprise des Halles' ; 30 cm entre plants au potager). Rapport hauteur sur emprise ≈ 0,55 à 0,7 : plus large que haut, nettement plus bas qu'une touffe de persil. Le modèle est plus bas, sa raison est sous « Version 5.6 ».
- Pas de tige : toutes les feuilles partent d'un cœur (la couronne) au ras du sol. 10 à 20 feuilles sur un plant adulte.
- Pétiole : long et grêle, 7 à 20 cm au jardin (descriptions variétales USPTO : 7,0 cm pour 'Crystalina', 17,4 cm pour 'DrisStrawEighteen', jusqu'à 30-40 cm sur des plants forcés). Il monte à 30-60° de la verticale, et les feuilles extérieures se couchent vers le bord.
- Limbe : **trifolié**, trois folioles au bout du pétiole sur des pétiolules de quelques millimètres, donc serrées en trèfle. Foliole terminale de 6 à 11 cm, presque ronde ou ovale (longueur ≈ largeur, ACIA : « aussi longue que large », base obtuse), les deux latérales un peu plus petites et asymétriques, écartées de 60-80° de la terminale.
- Bord des folioles nettement **denté** (15 à 25 dents par foliole), dents larges et arrondies, nervures en creux, foliole un peu pliée en V le long de la nervure centrale.
- Folioles tenues presque à plat, face supérieure vers le ciel : de dessus, le plant est un tapis de trèfles ronds qui se chevauchent.
- Cohérence : un pétiole de 12 cm à 40° de la verticale monte de 9 cm et s'écarte de 8 cm ; avec une foliole de 8 cm presque à plat au-dessus, la feuille culmine vers 12-15 cm au cœur (20-25 cm pour les plus dressées) et s'étend à 15-18 cm du pied, soit 30-36 cm d'emprise. Ça tient.
- Fleurs : petites (2 à 3 cm), cinq pétales blancs ronds autour d'un cœur jaune, sur des hampes plus courtes que les feuilles, en bordure de touffe.

## Traits qui font reconnaître, dans l'ordre
1. Les fraises rouges couchées au bord de la touffe (posées par la scène).
2. La feuille en trèfle : trois folioles larges, rondes et dentées, serrées au bout d'un pétiole nu. C'est le trait que le modèle doit porter.
3. Une touffe basse en dôme, plus large que haute, sans tige, vert franc à vert sombre ; quelques fleurs blanches à cinq pétales.

## Confusions et ce qui sépare
- **Persil** : touffe dressée, plus haute que large, feuilles finement découpées en folioles pointues et nombreuses. Le fraisier est bas et en dôme, et chaque feuille n'a que trois folioles larges et rondes.
- **Roquette** : rosette de feuilles allongées en lyre, lobes le long de la nervure, sans pétiole nu. Le fraisier porte un trèfle rond au bout d'un pétiole.
- **Épinard, mâche** : rosettes de feuilles entières, lisses, sans découpe ni dents. Le fraisier a trois folioles dentées par feuille.
- **Trèfle, haricot** : le trèfle est minuscule et le haricot grimpe ; le fraisier est une touffe ronde de 30 cm, aux folioles dentées.
- **Patate douce** : tapis rampant de feuilles en cœur ; ses tubercules rose vif se sont déjà lus en fraises.

## Couleurs (quatre au plus)
- Sombre : `#2e6a2b`, une moitié de chaque foliole basse, et le dôme qui ferme la touffe.
- Moyen : `#4f8f39`, l'autre moitié des folioles basses, et une moitié des folioles claires du dessus.
- Clair : `#fbf6ee`, les fleurs (l'accent de `base/scene/model/species.json`).
- Vert jaune : `#93b548`, l'autre moitié des folioles claires, le cœur des fleurs, et les pétioles, à peine visibles en jeu.
Le rouge des fraises (`#e3242b`, socle) doit trancher sur les deux verts : pas de rouge dans le plant, qui se confondrait avec les fruits.

## Sources
- Truffaut, fiches plants de fraisier ('Ciflorette', 'Surprise des Halles', 'Maestro', 'Anaïs', 'Mount Everest') : hauteur et largeur à maturité ; feuilles à trois folioles dentées au bout d'un pétiole grêle. https://www.truffaut.com/fraisier-ciflorette-bio-barquette-3-plants-937596.html
- Agence canadienne d'inspection des aliments, descriptions variétales de *Fragaria × ananassa* : pétiole long, foliole terminale aussi longue que large, base obtuse, marge crénelée. https://active.inspection.gc.ca/francais/plaveg/pbrpov/cropreport/str/str126f.pdf
- Brevets de plantes USPTO (PP25867 'Crystalina', PP23107, PP31233, PP32305…) : foliole terminale 5,9 à 10,9 cm, pétiole 7 à 39 cm, pétiolules de quelques millimètres, 15 à 25 dents par foliole. https://image-ppubs.uspto.gov/dirsearch-public/print/downloadPdf/PP25867

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Ce qui doit marcher : la vue « jeu » (rang à 20 px/m), où le plant fait une quinzaine de pixels, avec les fraises du socle autour. La couronne de fraises dépasse des feuilles du bord, pour rester visible.

## Version 5.6, 2026-12-22
- Trait 2, précisé : neuf feuilles à trois folioles larges, pliées sur leur nervure et échancrées au bout, serrées en trèfle, cinq sombres couchées au bord entre les fraises, quatre claires au-dessus. Une jeune feuille au coeur montre le trèfle entier, et un dôme sombre ferme la touffe sous les feuilles claires.
- Fleurs : trois fleurs blanches à cinq pétales séparés et coeur vert jaune, posées au ras des feuilles claires.
- Hauteur : 20,2 cm avant, 15,7 après, pour la même emprise de 35 cm, soit 0,45 fois l'emprise au lieu de 0,58. Les feuilles claires montent comme avant (14,9 cm puis 15,1). Les fleurs (20,2 cm) et la jeune feuille (18,3 cm) les dépassaient et se détachaient de la touffe : elles sont redescendues à 14,7 et 15,7 cm. Le plan 3D étire la hauteur d'un quart au plus (`crop.size()`), et le pied s'y lit à 0,56 fois son emprise jusqu'à 92 cm de planche, puis descend à 0,45 à partir de 1,15 m.
- Couleurs : `#8fa04a` devient `#93b548`, qui porte aussi une moitié de chaque foliole claire.
- Triangles 138 avant, 201 après, maximum 207.
- Trait 1, changé : la scène pose cinq fraises de 23 triangles, couchées sur la terre au bord de la touffe, la pointe au-dehors, l'épaule ronde, avec une collerette verte à cinq sépales et un pédoncule, chacune à sa taille, sur deux teintes, au lieu de cinq cônes debout. En tout 316 triangles, 188 avant.
- Fraise couchée, 2026-12-23 : le dessous de la collerette et le dedans de l'épaule sont fermés, sans quoi la terre se voyait au travers. 23 triangles par fraise avant, 33 après, même silhouette. En tout 366 triangles, 316 avant.
- Source : cette fiche, aucune photo mesurée.
