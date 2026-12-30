# Carthame (Carthamus tinctorius) · fiche de référence

Quatre têtes sur une tige raide et piquante.

## Proportions
- Hauteur : 0,5 à 1 m (RHS), 60 à 90 cm (Gardenia). On retient 0,80 m.
- Emprise : 30 à 45 cm (Gardenia). On retient d = 0,42 m.
- Tête : 1,25 à 4 cm (Wikipedia). Le modèle montre une houppe de 18 cm.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Une houppe de fils orange qui sort d'une boule verte.
2. Des bractées en épine autour de la boule.
3. Des feuilles raides et pointues.

## Confusions et ce qui sépare
- **Souci** : fleurs plates orange, plante basse.
- **Zinnia** : têtes plates.
- **Echinops** : boules bleues.

## Couleurs
- `#f8921f` : les fils du milieu.
- `#4d7d34` : les bractées, les tiges et une moitié des feuilles.
- `#d9480f` : les fils du tour.
- `#8fb45f` : la boule.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/28835/wd/details
- https://en.wikipedia.org/wiki/Safflower
- https://www.gardenia.net/plant/carthamus-tinctorius
- Forme et couleurs : le dessin de l'espèce, symbole `carthame` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 140 triangles.
- Ce qui reste faible : Les dents des feuilles ne sont pas dessinées. De dessus, la houppe se lit en étoile.
