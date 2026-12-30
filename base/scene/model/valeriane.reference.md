# Valériane (Valeriana officinalis) · fiche de référence

Trois hautes tiges en fleur.

## Proportions
- Hauteur : 1 à 1,50 m (RHS). On retient 1,30 m.
- Emprise : 0,50 à 1 m (RHS), 45 cm en pépinière. On retient d = 0,50 m.
- Tête : non trouvée. Le modèle montre 20 cm au bout, 13 sur les côtés.
- Aucune photo mesurée. Les fleurs, les fruits et les organes sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Trois têtes bombées rose pâle par tige, une au bout et deux de côté.
2. De hautes tiges nues, dressées.
3. Des feuilles en échelle, à folioles étroites.

## Confusions et ce qui sépare
- **Phlox** : grosses têtes rose vif, port trapu.
- **Verveine officinale** : candélabre de fils, fleurs minuscules.
- **Ammi** : même port, ombelles blanches et plates.

## Couleurs
- `#7da968` : les tiges.
- `#4f8a48` : les folioles.
- `#f7dbe8` : les fleurettes.
- `#d896b9` : le fond des têtes.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/18738/wd/details
- https://www.gardenersworld.com/how-to/grow-plants/how-to-grow-valerian
- Forme et couleurs : le dessin de l'espèce, symbole `valeriane` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 287 triangles, d 0.5 m, h 1.3 m.
- Ce qui reste faible : De tout près, les fleurettes sont des triangles posés sur un cône. Une ligne de triangles clairs peut se lire comme un motif.
