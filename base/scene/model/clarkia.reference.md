# Clarkia, ou godétia (Clarkia amoena) · fiche de référence

Trois tiges, huit coupes et trois boutons.

## Proportions
- Hauteur : 0,5 à 1 m (RHS), 60 à 90 cm (Gardenia). On retient 0,60 m.
- Emprise : 25 à 30 cm (Gardenia). On retient d = 0,32 m.
- Fleur : 5 à 7 cm (Gardenia). Le modèle montre 13 cm.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Quatre larges pétales roses, une tache cramoisie sur chacun.
2. Des coupes étagées le long de tiges raides.
3. Des boutons pointus.

## Confusions et ce qui sépare
- **Lavatère** : cinq pétales sans tache, plante plus haute.
- **Phlox** : boules serrées.
- **Cosmos** : huit pétales, coeur jaune.

## Couleurs
- `#f58fb0` : un pétale sur deux.
- `#5f9145` : les tiges et les feuilles.
- `#c42560` : les taches et les boutons.
- `#fdcfda` : les pétales pâles et le coeur.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/84578/wd/details
- https://www.gardenia.net/plant/clarkia-amoena
- https://floraseries.landcareresearch.co.nz/taxa/0a71b872-c6cf-435a-a35b-f99fda7aeb1c
- Forme et couleurs : le dessin de l'espèce, symbole `clarkia` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 147 triangles.
- Ce qui reste faible : À 20 px/m, les taches se mêlent au rose. Une tige porte trois fleurs au plus, là où une vraie en porte une dizaine.
