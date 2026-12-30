# Citronnelle (Cymbopogon citratus) · fiche de référence

## Proportions
- Hauteur 1 à 1,50 m, étalement 50 cm à 1 m (RHS). On retient 1 m et d = 0,90 m.
- Lames de 50 cm à 1 m sur 1,25 cm environ, dressées puis arquées.
- Bases renflées, crème, serrées en faisceau.

## Traits qui font reconnaitre, dans l'ordre
1. La fontaine de lames qui jaillissent et retombent.
2. Le faisceau de bases crème au pied.

## Confusions et ce qui sépare
- **Poireau** : un seul fût, feuilles bleutées en éventail.
- **Ciboule de Chine** : trois feuilles dressées.
- **Seigle et orge** : des épis.

## Couleurs
- `#7da63c` : un tiers des lames.
- `#a6c65c` : un tiers, clair.
- `#577f2c` : un tiers, sombre.
- `#efe8c4` : les bases.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS : https://www.rhs.org.uk/plants/22170/wd/details
- FAO Ecocrop : https://ecocrop.apps.fao.org/ecocrop/srv/en/cropView?id=841
- Lues dans les résultats d'une recherche, aucune photo mesurée. La partie montrée est celle du dessin de l'espèce dans `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version 5.6, 2026-12-29
- 195 triangles, d 0.9, h 1.0.
- Ce qui reste faible : les lames sont trois fois trop larges, le coude des lames du bas se voit, et la moitié du coeur est faite de lames plates. Le rose à la base du dessin n'est pas montré : ce serait une cinquième couleur.
