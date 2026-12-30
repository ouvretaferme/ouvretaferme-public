# Amourette (Briza maxima) · fiche de référence

Trois chaumes, quinze épillets en coeur.

## Proportions
- Hauteur : 10 à 60 cm (Kew), 0,5 à 1 m au plus (RHS). On retient 0,50 m.
- Emprise : 10 à 50 cm (RHS). On retient d = 0,36 m.
- Épillet : 14 à 25 mm sur 8 à 15 (Kew). Le modèle montre environ 7 cm sur 7, soit un coeur plus large que le vrai, comme le dessin.
- Aucune photo mesurée. Les fleurs sont grossies à dessein : à leur taille vraie, elles disparaissent à 20 px/m.

## Traits qui font reconnaitre, dans l'ordre
1. Des épillets en coeur, plats et bombés, qui pendent.
2. Des fils arqués.
3. Un beige doré clair.

## Confusions et ce qui sépare
- **Avoine** : gouttes étroites, deux fois plus haute.
- **Orge** : épis à longues barbes.
- **Lagurus** : épis ovales dressés.

## Couleurs
- `#dfc67e` : une moitié du coeur.
- `#8db257` : les feuilles.
- `#b99b52` : les fils et les chaumes.
- `#f6ebba` : l'autre moitié.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- https://www.rhs.org.uk/plants/76294/wd/details
- https://www.kew.org/data/grasses-db/www/imp01570.htm
- https://vicflora.rbg.vic.gov.au/flora/taxon/b69b4c51-96ea-4f2c-b27e-f885dd76a69f
- Forme et couleurs : le dessin de l'espèce, symbole `briza` de `crop/plant/static/image/plants.svg`.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).

## Version du 2026-12-29
- 108 triangles.
- Ce qui reste faible : Un coeur se voit par la tranche sous certains angles. À 20 px/m, une nuée de points dorés : le coeur ne se lit pas.
