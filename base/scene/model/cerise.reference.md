# Cerise · fiche de référence

Cerisier, Prunus avium, rosacées. Arbre adulte conduit en verger demi-tige, en feuilles, pendant la plus grande partie de la saison. Les cerises sont posées par le socle (`FRUITS`), pas par le modèle.

## Proportions
- Hauteur et emprise : **d = 4 m, h = 5 m** (consigne), rapport largeur sur hauteur 0,8. Plus haut que large : c'est le plus grand des fruitiers du verger.
- Tronc : droit, net, sans branche sur un bon tiers de la hauteur, soit 1,6 à 1,8 m dans le modèle (un demi-tige se greffe entre 1 et 1,5 m, la première charpentière part un peu au-dessus). 25 à 30 cm de diamètre, grossi à 40 cm pour tenir à l'échelle du jeu.
- Écorce : brun rouge, lisse et luisante, coupée de bandes horizontales claires (lenticelles en lanières). Trois bandes dans le modèle, grossies : une bande réelle fait 1 à 2 cm.
- Charpentières : quatre, fortes, qui partent du haut du tronc à 45° puis se redressent à la verticale, en candélabre. Elles restent visibles entre le tronc et le dessous du houppier.
- Houppier : un dôme haut et ample, étagé, de 2,3 m à 5 m, le plus large à 3 m du sol. Trois étages : quatre masses basses au bout des charpentières, deux masses à mi-hauteur, une tête.
- Feuilles : 6 à 15 cm, elliptiques et pointues, pendantes. À l'échelle du jeu une feuille ne fait pas un pixel : le modèle en pend une frange de vingt-huit, longues de 0,7 à 0,95 m, sous le bord des masses basses.
- Cerises : 2 à 2,5 cm, par deux ou trois au bout de longs pédoncules, pendues sous les rameaux.

Les proportions tiennent ensemble : des charpentières qui s'écartent à 1,15 m de l'axe et portent des masses de 0,95 m de rayon donnent 4,2 m d'emprise au plus large, et trois étages de 0,9 m au-dessus d'un tronc dégagé de 1,7 m ferment le dôme à 5 m.

## Traits qui font reconnaître, dans l'ordre
1. Un tronc droit brun rouge annelé de bandes claires, dégagé sur un tiers de la hauteur.
2. Un houppier haut, en dôme étagé, porté par des charpentières en candélabre.
3. Des feuilles longues qui pendent sous les masses, et dessous les cerises rouge vif en trios.

## Confusions et ce qui sépare
- **Pommier** : boule étalée, aussi large que haute ou plus, sur un tronc court gris brun. Le cerisier est plus haut que large, son tronc est long, rouge et annelé.
- **Poirier** : pyramide étroite, dressée, à flèche. Le cerisier est un dôme ample, sans pointe.
- **Prunier** : petit arbre buissonnant, houppier bas et diffus, tronc sombre. Le cerisier est grand, étagé, à tronc dégagé.
- **Pêcher** : gobelet bas et ouvert au centre, feuilles étroites en lanière. Le cerisier est plein, fermé en dôme.
- **Noyer** : couronne très large et basse sur un tronc gris clair. Le cerisier a le tronc brun rouge à bandes et un houppier plus haut que large.

## Couleurs (quatre au plus)
- Sombre : `#6b3a2c`, l'écorce du tronc et des charpentières, brun rouge.
- Clair : `#c08f72`, les bagues de lenticelles.
- Moyen : `#539b36`, les masses hautes et les feuilles pendantes, vert franc.
- Ombre : `#2f6e2c`, les masses basses.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **344 triangles**, **4 couleurs**, déclaré dans `OVER` (`base/scene/test/ModelSentinel.t.php`), famille de repli `tree`.
- Ce qui doit marcher : la vue « jeu » de la planche (rang à 20 px/m).

## Sources
- https://villars-burquin.ch/images/catalogue_arboretum_Villars-Burquin.pdf (écorce brun rouge, lisse et brillante, lenticelles qui se détachent en lanières horizontales)
- https://www.jardiner-malin.fr/fiche/prunus-avium.html (feuilles jusqu'à 15 cm de long sur 6 de large)
- https://www.futura-sciences.com/planete/definitions/botanique-merisier-8931/ (feuilles pendantes, long pédoncule)
- https://www.lalanguefrancaise.com/dictionnaire/definition/demi-tige (tronc de 1 à 1,5 m pour un fruitier demi-tige)
- Longueur du pédoncule, diamètre du tronc et nombre de charpentières : ordres de grandeur horticoles courants, non mesurés sur une source pendant cette passe.

## Jugement à l'aveugle (lot 53, t3 au banc, avec ses fruits)

3/3. Cerisier pour les trois juges, sûrs : tronc cerclé de lenticelles et bouquets rouges pendants.

## Jugement à l'aveugle (lot 55, t3 au banc, pédoncule à trois pans)

3/3, cerisier sûr pour les trois juges. Seul le pédoncule posé par le socle change (18 triangles au lieu de 50).

## Version 5.6, 2026-12-22
- Faiblesse du modèle précédent : le houppier est fait de sept rochers lisses, sans feuille, et le tronc n'a pas ses bagues claires.
- Trait retenu : un tronc haut brun rouge à deux bagues claires, cinq charpentières en candélabre, un dôme large en deux étages bordé de longues feuilles pointues qui pendent.
- Écart à la fiche : la fiche demandait trois bagues et quatre charpentières, le modèle porte deux bagues et cinq charpentières.
- Couleurs : `#3f8430` et `#4f9a35` retirées, `#539b36` pour le dessus du dôme ; les bagues sont en `#c08f72`, l'écorce reste `#6b3a2c`.
- Triangles 300 avant, 344 après, maximum 450.
- Source : cette fiche, aucune photo mesurée.
