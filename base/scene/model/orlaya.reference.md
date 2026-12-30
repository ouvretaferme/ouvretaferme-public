# Orlaya (Orlaya grandiflora) · fiche de référence

Une touffe en fleur.

## Proportions
- Hauteur : 60 à 75 cm. On retient 0,60 m, la moitié de l'aneth.
- Emprise : 30 cm. On retient d = 0,35 m.
- Ombelles plates de 8 à 12 cm, montrées à 13 cm, à peine plus que nature.
- Feuillage fin, comme celui d'une fougère, surtout au pied.

## Traits qui font reconnaitre, dans l'ordre
1. Le tour de sept grands pétales blancs, fendus en deux lobes, autour de petites fleurs sur un coussin vert.
2. Des ombelles plates, une par tige.
3. Une touffe basse et plumeuse.

## Confusions et ce qui sépare
- **Ammi** : près de deux fois plus haut, larges nuages blancs de petites étoiles égales.
- **Aneth** : ombelle en rayons nus, haute tige unique.
- **Didiscus** : ombelles bombées bleu pâle.

## Couleurs
- `#fdfcf8` : les pétales et les fleurettes.
- `#cfdcae` : le coussin du milieu.
- `#5f9a4a` : les feuilles.
- `#86a860` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Johnny's Seeds, Orlaya (60 à 75 cm) : https://www.johnnyseeds.com/growers-library/flowers/orlaya/orlaya-key-growing-information.html
- Gardenia (coeur de petites fleurs, anneau de grandes) : https://www.gardenia.net/plant/orlaya-grandiflora-white-lace-flower
- RHS, Orlaya grandiflora : https://www.rhs.org.uk/plants/24959/orlaya-grandiflora/details
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 217 triangles. Voisins de même port : ammi (148), aneth (223).
- Ce qui reste faible : quatre ombelles par pied, minces quand on les voit par la tranche. À 20 px/m, le blanc sur l'herbe claire est pâle, comme celui de l'ammi : c'est la hauteur qui les sépare.
- Un juge à l'aveugle, une lecture : lue ammi, de la même famille, certitude 7, beauté 6. Repris depuis, non relu par un juge : sept grands pétales fendus et séparés autour de six fleurettes posées sur un coussin vert, quatre ombelles au lieu de cinq.
