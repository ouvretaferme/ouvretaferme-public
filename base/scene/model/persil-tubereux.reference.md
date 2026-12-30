# Persil tubéreux (Petroselinum crispum var. tuberosum) · fiche de référence

Un pied de première année, la racine montrée hors de terre.

## Proportions
- Hauteur des feuilles : 10 à 50 cm (RHS), 30 à 45 cm (Rare Seeds). On retient 0,66 m avec la racine, dont près de la moitié en terre.
- Emprise : on retient d = 0,36 m, celle du panais.
- Racine : longue, blanche, effilée (Gardeners' World), longueur non trouvée.
- Aucune photo mesurée. Les fleurs, les fruits et les organes sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Une touffe serrée de persil plat, vert foncé, à trois pointes.
2. Une racine presque blanche, fine, quatre à cinq fois plus longue que large, dont l'épaule seule sort de terre.
3. De longs pétioles clairs.

## Confusions et ce qui sépare
- **Panais** : épaule deux fois plus large, feuillage vert clair à folioles.
- **Persil** : touffe au sol, sans racine.
- **Salsifis** : racine en fil, feuilles en herbe.

## Couleurs
- `#f6efda` : la racine.
- `#d3c298` : ses rides.
- `#14642c` : les folioles.
- `#4f9a42` : les pétioles et quelques jeunes folioles.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/41216/petroselinum-crispum-var-tuberosum/details
- https://gardenersworld.com/how-to/grow-plants/how-to-grow-parsley-root
- https://www.rareseeds.com/products/parsley-seeds-hamburg-rooted
- Forme et couleurs : le dessin de l'espèce, symbole `persil-tubereux` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 281 triangles, d 0.36 m, h 0.66 m.
- Ce qui reste faible : La racine est dans l'ombre du feuillage, comme celle du panais. À 20 px/m, la touffe foncée et la racine mince le séparent du panais, dont la famille reste la même.
