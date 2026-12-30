# Chayotte (Sechium edule, christophine) · fiche de référence

Une liane sur un palissage bas, en pleine saison, avec ses fruits.

## Proportions
- Palissage : 1,80 m (6 pieds) au moins selon l'université de Floride. Le module fait 1,80 m sur 0,90 m, sur les poteaux clairs du concombre.
- Feuilles : 8 à 15 cm, anguleuses. Le modèle les montre à 30 cm, pour qu'elles se comptent.
- Fruit : une poire vert pâle à sillons. Il est posé par la scène (`base/scene/static/js/fruit.js`, forme `chayotte`), à 16 cm sur 29, pédoncule compris : sa longueur réelle et l'écart entre pieds n'ont pas de source, ils sont estimés.

## Traits qui font reconnaitre, dans l'ordre
1. Le fruit en poire vert pâle, à cinq sillons plus sombres, pendu par son pédoncule au bout d'une tige.
2. De grandes feuilles à angles, plus claires en haut, qui laissent voir les fruits.
3. Le palissage clair, le long du rang.

## Confusions et ce qui sépare
- **Concombre** : même palissage, mais un feuillage plus serré, des étoiles jaunes, des fruits longs et sombres.
- **Kiwano** : fruits orange à pointes.
- **Kiwi** : une tonnelle, et des fruits bruns en dessous.

## Couleurs
- `#2f6b2a` et `#3f8a32` : les feuilles et la tige.
- `#7db44a` : les jeunes feuilles du haut et les vrilles.
- `#efe8d4` : le palissage.
- Fruit : `#e6f2b8`, sillons `#84a648`, pédoncule `#5f8f3a`.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Université de Floride, IFAS, HS1454 : https://ask.ifas.ufl.edu/publication/HS1454
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `staked`, `aligned` : le palissage suit le rang, comme celui du concombre.

## Version 5.6, 2026-12-27
- 254 triangles. Voisin de même port et de même support : concombre (275).
- Ce qui reste faible : vus de dessus, les fruits sont sous les feuilles. Les deux vrilles du haut ne se voient pas à 20 px/m.
- Juge à l'aveugle, sur la première version : nommée, certitude 8, beauté 7. Il relevait des fruits sans pédoncule, dont un dans le poteau : chacun pend maintenant par son pédoncule au bout d'une tige, à l'écart du palissage. Aucun juge n'a lu la version retouchée.
