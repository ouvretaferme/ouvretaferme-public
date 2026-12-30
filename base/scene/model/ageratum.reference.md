# Ageratum (Ageratum houstonianum) · fiche de référence

Sept pompons en coussin serré sur un tapis de feuilles ovales.

## Proportions
- Hauteur : 15 à 30 cm (NC State), 45 à 75 cm pour la variété à couper Blue Horizon (Gardenia). On retient 0,32 m, le port en coussin.
- Emprise : 25 à 45 cm (mêmes sources). On retient d = 0,35 m.
- Bouquet : 7 cm (Gardenia). Le modèle montre 15 cm.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Des pompons bleu mauve ronds, serrés, au bord effrangé.
2. De larges feuilles ovales au pied.
3. Une plante basse.

## Confusions et ce qui sépare
- **Statice** : plumeaux violets aplatis.
- **Campanule** : cloches.
- **Myosotis** : fleurs plates bleu ciel à oeil jaune.

## Couleurs
- `#9b93ea` : le corps des pompons.
- `#4f8a3c` : les tiges et les feuilles.
- `#7d74d2` : la frange sombre.
- `#b6b0f6` : les pans clairs.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/119116/ageratum-houstonianum-blue-horizon/details
- https://plants.ces.ncsu.edu/plants/all/ageratum-houstonianum/
- https://www.gardenia.net/plant/ageratum-houstonianum-blue-horizon-floss-flower
- Forme et couleurs : le dessin de l'espèce, symbole `ageratum` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 176 triangles.
- Ce qui reste faible : Une vraie tête porte des centaines de filets, le modèle une calotte à facettes et dix pointes : le duvet ne se lit que par le bord.
