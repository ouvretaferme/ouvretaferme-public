# Pois chiche (Cicer arietinum) · fiche de référence

Un petit buisson qui murit, gousses beiges en bas et encore vertes en haut.

## Proportions
- Hauteur : 20 à 100 cm. On retient 0,42 m, pour une emprise de 0,46 m estimée.
- Feuille : 11 à 15 folioles. Le modèle en porte huit, en deux rangs, et une au bout.
- Gousse : renflée, 12 à 35 mm sur 8 à 20. Elle est montrée à 6 cm, comme les gousses des autres légumineuses du catalogue, grossies elles aussi.

## Traits qui font reconnaitre, dans l'ordre
1. La gousse courte et gonflée, finie en bec, une à une au bout d'un pédoncule.
2. La feuille en peigne, vert gris, chaque foliole ovale tenue à sa nervure.
3. Un buisson ouvert, plus large que haut.

## Confusions et ce qui sépare
- **Soja** : larges folioles par trois, gousses serrées contre la tige.
- **Lentille** : plus fine, plus dense, gousses petites et plates.
- **Vesce** : même feuille en plume, mais des grappes pourpres.

## Couleurs
- `#5f8a58` et `#7fa56c` : les folioles, les nervures et les tiges.
- `#e3cb8e` : la gousse mure.
- `#b7bd6c` : la gousse encore verte.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- PROTA, Cicer arietinum : https://uses.plantnet-project.org/en/Cicer_arietinum_(PROTA)
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `bush`. Les gousses sont dans le module, comme celles du soja : elles se montrent dès que le pied est adulte, et la récolte l'emporte entier.

## Version 5.6, 2026-12-27
- 294 triangles. Voisins de même port : soja (155), vesce (178).
- Ce qui reste faible : les triangles de plus que le soja sont dans les folioles. À 20 px/m, les gousses font un ou deux pixels.
- Juge à l'aveugle, sur la première version : nommé, certitude 8, beauté 5. Il relevait des gousses trop grosses, une gousse ouverte en forme d'oeil et des folioles détachées : les gousses sont plus petites, toutes fermées et tenues, les folioles ovales partent de la nervure. Aucun juge n'a lu la version retouchée.
