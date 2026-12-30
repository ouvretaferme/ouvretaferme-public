# Cerinthe (Cerinthe major, forme 'Purpurascens') · fiche de référence

Une touffe en fleur. La forme à bractées bleues est retenue : c'est celle des bouquets.

## Proportions
- Hauteur : 50 à 60 cm. On retient 0,50 m.
- Emprise : 50 à 60 cm, retenue à d = 0,40 m parce que la plante se serre en culture, estimée.
- Clochettes en tube, longues de 5 cm sur le modèle, en grappes pendantes sous les bractées.
- Feuilles charnues, bleu vert, sans pétiole, qui embrassent la tige.

## Traits qui font reconnaitre, dans l'ordre
1. Le bout des tiges courbé en crosse.
2. Des clochettes violettes qui pendent sous des bractées bleu sombre.
3. Des feuilles rondes bleu vert le long de la tige.

## Confusions et ce qui sépare
- **Bourrache** : étoiles bleu clair à cône noir, larges feuilles au pied.
- **Consoude** : touffe large de grandes feuilles vertes, petites cloches.
- **Campanule** : cloches dressées ou tournées de côté sur une tige droite.

## Couleurs
- `#5b2f8e` : les clochettes.
- `#3a55b0` : les bractées.
- `#7fa89a` : les feuilles.
- `#9dbf86` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Université du Wisconsin, Cerinthe major : https://hort.extension.wisc.edu/articles/honeywort-cerinthe-major/
- RHS, 'Purpurascens' : https://www.rhs.org.uk/plants/103798/cerinthe-major-purpurascens/details
- Gardeners' World (60 cm sur 60 cm) : https://www.gardenersworld.com/plants/cerinthe-major-purpurascens/
- Taille d'une clochette : non trouvée, estimée.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 200 triangles. Voisins de même port : bourrache (164), consoude (121).
- Ce qui reste faible : le bleu sombre et le violet sont proches : à 20 px/m, on lit une tache bleue sur du vert de gris, sans séparer clochettes et bractées. Le rang est sombre.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 9, beauté 8. Modèle inchangé depuis.
