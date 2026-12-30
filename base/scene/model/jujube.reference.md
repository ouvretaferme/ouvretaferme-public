# Jujubier (Ziziphus jujuba) · fiche de référence

Un arbre en récolte, jujubes brun rouge et quelques-unes encore jaunes. Les fruits ne sont pas dans le module.

## Proportions
- Hauteur : 4,50 à 10,50 m (Floride). On garde les 3,60 m du catalogue, un sujet conduit.
- Emprise : cime irrégulière à branches pendantes (Virginia Tech). On garde d = 2,80 m.
- Feuille : ovale, 2,5 à 5 cm, vert vif et vernie (Floride). Le modèle montre environ 40 cm.
- Fruit : ovale ou rond, 1,3 à 2,5 cm (Virginia Tech). Proposition : 15 cm avant le grossissement de la scène.
- Aucune photo mesurée. Les cotes viennent des résumés de recherche des pages citées, non ouvertes. Feuilles, fruits et racine sont grossis à dessein.

## Traits qui font reconnaitre, dans l'ordre
1. Un port léger, plus haut que large, dont les rameaux retombent.
2. Des branches en zigzag, bien lisibles l'hiver.
3. De petites olives brun rouge par deux, sous les feuilles.

## Confusions et ce qui sépare
- **Cerisier** : dôme plein sur un tronc rouge et bagué, cerises rouge vif sur le dessus.
- **Pêcher** : gobelet bas, longues feuilles étroites.
- **Olivier** : absent du catalogue.

## Couleurs
- `#75695b` : le bois, rigide.
- `#3c7a2c` : l'axe des rameaux et une moitié de feuille sur deux.
- `#5f9e38` : les feuilles.
- `#94c552` : la moitié claire.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Fruits
- Posés par la scène (`base/scene/static/js/fruit.js`) : au plus trente jujubes de 20 triangles, 600. Les places sont relevées sur le module : un export qui le change les déplace.

## Sources
- https://ask.ifas.ufl.edu/publication/ST680
- https://dendro.cnre.vt.edu/dendrology/syllabus/factsheet.cfm?ID=1108
- https://www.asu.edu/lib/camartin/plants/Plant%20html%20files/ziziphusjujube.html
- Le dessin de l'espèce, symbole `jujube` de `crop/plant/static/image/plants.svg`, ne montre que l'organe récolté.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 300 triangles, d 2.8 m, h 3.6 m.
- Ce qui reste faible : Vu de dessus, les feuilles cachent les fruits. Sans eux, un jeune arbre léger que rien ne nomme en été. Les épines ne sont pas montrées.
