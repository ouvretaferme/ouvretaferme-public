# Lavatère (Lavatera trimestris) · fiche de référence

Six fleurs ouvertes, une demi fermée et deux boutons.

## Proportions
- Hauteur : 50 cm à 1,20 m (RHS). On retient 0,90 m.
- Emprise : 10 à 50 cm (RHS). On retient d = 0,50 m.
- Fleur : 7 à 10 cm (RHS). Le modèle montre 20 cm.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. De très larges coupes rose pâle, presque sans découpe.
2. Un coeur en étoile pourpre.
3. Les fleurs en haut des tiges, le feuillage lobé dessous.

## Confusions et ce qui sépare
- **Mauve** : petites fleurs violettes le long de la tige.
- **Cosmos** : fleurs plates roses et blanches à coeur jaune, feuillage en fils.
- **Géranium** : coussin bas, fleurs rose vif à coeur blanc.

## Couleurs
- `#f083b2` : une moitié de chaque pétale.
- `#4f8f3c` : les feuilles et les tiges.
- `#a82a62` : l'étoile du coeur.
- `#fbb9d3` : l'autre moitié et le pistil.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/119872/lavatera-trimestris/details
- https://www.rhs.org.uk/plants/119256/lavatera-trimestris-silver-cup/details
- Forme et couleurs : le dessin de l'espèce, symbole `lavatere` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 196 triangles.
- Ce qui reste faible : Les moitiés claires et foncées des pétales dessinent un moulinet. Le bas des tiges est nu.
