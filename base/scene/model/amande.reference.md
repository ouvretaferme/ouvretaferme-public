# Amandier (Prunus dulcis) · fiche de référence

Un arbre de verger, amandes mûres dans leur écale ouverte. Les fruits ne sont pas dans le module.

## Proportions
- Hauteur : 4 à 8 m à terme (RHS). On garde les 3,30 m du catalogue.
- Emprise : cime étalée et claire (Université américaine de Beyrouth). On garde d = 3,50 m.
- Feuille : lancéolée, 9 à 14 cm (Utah State). Le modèle montre environ 55 à 65 cm.
- Fruit : 2,5 à 7,5 cm, l'écale se fend et tombe (Utah State), vert gris et duveteuse (Wikipédia). Proposition : 21 cm avant le grossissement de la scène.
- Aucune photo mesurée. Les cotes viennent des résumés de recherche des pages citées, non ouvertes. Feuilles, fruits et racine sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Une cime étalée en touffes séparées, le ciel entre elles.
2. Des amandes brunes qui sortent d'une écale vert gris fendue.
3. Des feuilles longues et étroites, en étoile au bout des branches, sur un bois sombre.

## Confusions et ce qui sépare
- **Pêcher** : gobelet à rameaux rouges, rideau de feuilles pendantes, grosses pêches orange.
- **Abricotier** : parasol plein vert vif, fruits orange.
- **Noisetier** : plusieurs tiges, houppier plein.

## Couleurs
- `#54473e` : le bois, rigide.
- `#4f7a3c` : le coeur des touffes.
- `#7da24f` : les feuilles.
- `#abc67c` : la moitié claire des feuilles.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Fruits
- Posés par la scène (`base/scene/static/js/fruit.js`) : au plus seize amandes en deux pièces, 28 triangles à elles deux, 448. Les places sont relevées sur le module : un export qui le change les déplace.

## Sources
- https://extension.usu.edu/treebrowser/catalog/almond
- https://www.rhs.org.uk/plants/13964/almond/details
- https://landscapeplants.aub.edu.lb/Plants/GetPDF/3bb6f8ef-b447-49a3-a9d1-16cffdfbec63
- https://en.wikipedia.org/wiki/Almond
- Le dessin de l'espèce, symbole `amande` de `crop/plant/static/image/plants.svg`, ne montre que l'organe récolté.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 292 triangles, d 3.5 m, h 3.3 m.
- Ce qui reste faible : Les écales claires pâlissent la cime au rang, où l'amande n'est qu'un point brun. Le coeur des touffes montre de grandes facettes à hauteur d'homme.
