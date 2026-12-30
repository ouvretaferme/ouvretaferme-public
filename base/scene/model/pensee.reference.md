# Pensée (Viola tricolor, Viola × wittrockiana) · fiche de référence

Un coussin bas en fleur. La forme est celle de la pensée des jardins, à grandes fleurs, plus lisible que la pensée sauvage dont les fleurs sont petites.

## Proportions
- Hauteur : 10 à 23 cm. On retient 0,20 m.
- Emprise : 20 à 30 cm. On retient d = 0,25 m.
- Fleur plate de 3 à 5 cm, montrée à 11 cm sur le modèle pour que le masque se lise.
- Cinq pétales arrondis : deux en haut, deux de côté, un large en bas.

## Traits qui font reconnaitre, dans l'ordre
1. Le masque presque noir au milieu d'une fleur plate, tournée vers qui la regarde.
2. Deux couleurs franches dans la même fleur, violet en haut et jaune en bas.
3. Un coussin au ras du sol, couvert de fleurs.

## Confusions et ce qui sépare
- **Capucine** : feuilles rondes vert clair, petites fleurs orange et rouges.
- **Campanule** : clochettes violettes sur une tige dressée.
- **Anémone** : coeur noir rond et centré, pétales égaux, sur des tiges nues.

## Couleurs
- `#6a3fb5` : les pétales du haut, une fleur entière.
- `#f6c92a` : les pétales du bas.
- `#26103c` : le masque.
- `#4f8f3a` : les feuilles et les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- NC State, Viola × wittrockiana : https://plants.ces.ncsu.edu/plants/viola-x-wittrockiana
- RHS : https://www.rhs.org.uk/plants/360339/viola-x-wittrockiana-cool-wave-series-p/details
- Clemson, Pansies : https://hgic.clemson.edu/factsheet/pansies
- Les couleurs sont un choix : la pensée en a beaucoup d'autres.
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 136 triangles. Voisins de même port et de même écartement : capucine (161).
- Ce qui reste faible : les fleurs sont deux à trois fois plus grandes que nature. Vue de dessus, la touffe laisse un creux au milieu.
- Juge à l'aveugle du 27/12, sans liste ni indice : nommée juste, certitude 10 sur 10, beauté 7. Défaut dit : fleurs énormes.
