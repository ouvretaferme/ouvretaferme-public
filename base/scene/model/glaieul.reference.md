# Glaïeul (Gladiolus) · fiche de référence

Deux hampes en fleur, comme deux bulbes plantés côte à côte.

## Proportions
- Hauteur : 1 à 1,50 m pour les hybrides de jardin, 1,33 à 1,63 m dans deux essais. On retient 1,10 m.
- Emprise : 10 cm par bulbe. On retient d = 0,35 m pour les deux hampes et leurs feuilles, estimée.
- Fleurs de 10 à 13 cm : le modèle les montre à 16 cm.
- Seize à dix-huit boutons par hampe, dont six ou sept ouverts : cinq ou quatre fleurs ouvertes et trois boutons sur le modèle.

## Traits qui font reconnaitre, dans l'ordre
1. Un épi dont toutes les fleurs regardent du même côté.
2. De grandes fleurs en entonnoir, à gorge crème, de plus en plus petites vers des boutons verts.
3. Des feuilles en sabre, rangées en éventail dans un même plan.

## Confusions et ce qui sépare
- **Digitale** : des clochettes pourpres qui pendent, sur une rosette de feuilles larges.
- **Delphinium** : une colonne bleue serrée, à feuilles découpées.
- **Muflier** : plus bas, un épi pointu à petites fleurs, des feuilles courtes.

## Couleurs
- `#f2654a` : les pétales.
- `#fbe2a4` : la gorge.
- `#5c9a48` : les feuilles.
- `#86ac54` : les hampes.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS, glaïeuls (1 à 1,5 m) : https://www.rhs.org.uk/plants/gladioli
- Essais de variétés (133 cm, 12 à 21 fleurs par épi) : https://doaj.org/article/7108f2ccb7aa41068214dc9b78c15ef4
- Brevet USPP358P (six ou sept fleurs ouvertes à la fois) : https://patents.google.com/patent/USPP358P/en
- Le corail est un choix, le glaïeul a presque toutes les couleurs.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 175 triangles. Voisins de même port : digitale (139), delphinium (169).
- Ce qui reste faible : vu de dos, l'épi montre l'envers des fleurs, sans la gorge claire.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 10, beauté 9. Modèle inchangé depuis.
