# Gypsophile (Gypsophila elegans) · fiche de référence

Une touffe en fleur. L'annuelle est retenue ; la vivace a le même port en plus grand.

## Proportions
- Hauteur : 30 à 60 cm. On retient 0,45 m.
- Emprise : 45 cm pour 'Covent Garden'. On retient d = 0,40 m.
- Fleurs à cinq pétales de 1 à 1,3 cm, montrées à 4,7 cm, et des boutons entre elles.
- Des tiges qui fourchent plusieurs fois, presque sans feuilles.

## Traits qui font reconnaitre, dans l'ordre
1. Un nuage arrondi de points blancs, plus large que son pied.
2. Des brindilles fines qui fourchent de partout et tiennent chacune sa fleur.
3. Presque pas de feuilles, et aucun coeur jaune.

## Confusions et ce qui sépare
- **Camomille** : un coeur jaune bombé et des rayons blancs, sur un feuillage en fils.
- **Ammi** : de larges ombelles plates sur de hautes tiges.
- **Coriandre** : des ombelles blanches sur un feuillage découpé.

## Couleurs
- `#fbfafc` : les fleurs.
- `#e6dbe8` : les boutons.
- `#6f9a66` : les feuilles.
- `#5f8a4e` : les brindilles.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Gardenia, Gypsophila elegans (30 à 60 cm, port ramifié) : https://www.gardenia.net/plant/gypsophila-elegans-annual-babys-breath
- HowStuffWorks (fleurs d'un demi-pouce) : https://home.howstuffworks.com/annual-babys-breath.htm
- RHS, 'Covent Garden' : https://www.rhs.org.uk/plants/280961/gypsophila-elegans-covent-garden-white/details
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 240 triangles. Voisins de même port : camomille (175).
- Ce qui reste faible : fleurs environ quatre fois plus grandes que nature : plus petites, elles disparaitraient à 20 px/m. Trente-six points pour des centaines, donc un nuage clairsemé de près, et pâle sur l'herbe claire.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 8, beauté 6. Repris depuis, non relu par un juge : tiges du bas deux fois plus fines, brindilles qui gardent leur largeur sous la fleur.
