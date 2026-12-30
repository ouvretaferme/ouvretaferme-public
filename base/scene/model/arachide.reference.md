# Arachide (Arachis hypogaea) · fiche de référence

Une touffe basse, et ses coques sorties de terre au pied le jour de la récolte.

## Proportions
- Hauteur : 30 à 50 cm. On retient 0,30 m, pour une emprise de 0,50 m estimée.
- Feuille : quatre folioles de 1 à 7 cm, par deux paires, montrées à 9 cm.
- Coque : 20 à 40 mm sur 10 à 20, étranglée au milieu. Elle est posée par la scène (`base/scene/static/js/fruit.js`, formes `arachide` et `coque`), à 11 cm sur 22.

## Traits qui font reconnaitre, dans l'ordre
1. La coque ouverte sur ses deux graines rousses, à côté de coques fermées.
2. La feuille à deux paires de folioles rondes, au bout d'un long pétiole.
3. Les petites fleurs jaunes dans le feuillage.

## Confusions et ce qui sépare
- **Pomme de terre** : feuilles sombres et grandes fleurs blanches au sommet.
- **Trèfle** : trois folioles à chevron, boules roses.
- **Fraise** : dôme serré, fruits rouges.

## Couleurs
- `#3f7a30` et `#5f9a3c` : les folioles.
- `#a3b35a` : les pétioles.
- `#f4c21f` : les fleurs.
- Coque : `#f0d6a4` et `#c69a5c`, intérieur `#fbeecb`, graines `#b4553a`.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Wikipedia, Peanut : https://www.wikipedia.org/wiki/Peanut
- Go Botany, Arachis hypogaea, pour les gousses.
- NC State Extension : https://plants.ces.ncsu.edu/plants/arachis-hypogaea/
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `bush`. L'espèce est dans `underground` (`fruit.js`) : ses coques restent en terre et ne se montrent qu'à l'arrachage.

## Version 5.6, 2026-12-27
- 150 triangles. Voisin de même port : pomme de terre (164).
- Ce qui reste faible : hors de la récolte, la plante se lit par ses folioles et ses fleurs seulement. À 20 px/m, la coque ouverte fait deux ou trois pixels.
- Juge à l'aveugle, sur la première version : nommée, certitude 10, beauté 7. Modèle inchangé depuis.
