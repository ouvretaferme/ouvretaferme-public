# Vesce · fiche de référence

Vesce de couvert, fabacées : *Vicia sativa* (vesce commune) et *Vicia villosa* (vesce velue), semées denses en couvert ou en fourrage, souvent mêlées à une céréale qui leur sert de tuteur. Seule, elle ne tient pas debout : ses tiges grêles rampent, s'accrochent les unes aux autres par leurs vrilles et font un tapis. L'état décrit est celui qu'elle garde la plus grande partie de sa saison, un tapis vert emmêlé en début de floraison. Le modèle prend le port et la feuille communs aux deux espèces, et les fleurs par deux à l'aisselle de la vesce commune. Reprise après le jugement à l'aveugle de la version u4 (1 juge sur 3, deux lectures « lavande ») : les folioles en barreaux fins faisaient un feuillage en lanières, le tapis écrasé disparaissait sur le rang et la vrille ne se voyait pas.

## Proportions
- Hauteur : un peu plus de 50 cm selon le Museum für Naturkunde de Berlin, 30 à 75 cm selon Illinois Wildflowers, 1 m et plus seulement avec un support (First Nature). En semis dense les pieds se tiennent les uns aux autres par leurs vrilles et le couvert monte. Retenu pour le modèle : **47 cm**, une touffe plus haute que large d'un tiers (rapport hauteur sur emprise de 1,33).
- Emprise : **35 cm** (consigne).
- Tiges : grêles, anguleuses, d'un vert pâle. Dans le modèle, **quatre** tiges montent du pied en se croisant.
- Feuilles : **pennées, 3 à 8 paires de folioles** (5 à 6 selon iNaturalist, 8 à 16 folioles selon l'université du Michigan). Retenu **cinq paires** par feuille, étroites et rangées en échelle, et **dix feuilles** attachées aux tiges, du pied à la tête. Folioles en **ovale tronqué**, large au bout et terminé par une courte pointe, 8 à 30 mm de long pour 5 à 13 mm de large. La foliole terminale est remplacée par une **vrille**, claire et recourbée dans le modèle.
- Stipules : 2 à 10 mm, dentées, invisibles à l'échelle du jeu (à l'opposé des grandes stipules du pois).
- Fleurs : chez la vesce commune, isolées ou par deux à l'aisselle, 12 à 30 mm, étendard violet et ailes rose pourpre. Chez la vesce velue, en **grappe unilatérale** sur un pédoncule qui sort du feuillage, les fleurs tubulaires pendant toutes du même côté, pourpre violacé (description de mémoire, sans source relue). Retenu : **quatre paires de fleurs** pourpres, au bout d'un court pédoncule parti de l'aisselle, tournées vers le dehors.
- Gousses : 3 à 5 cm, étroites, brunes à maturité, hors modèle.
- Échelle d'écran : à 20 px/m, avec l'exagération ×2,5, une feuille de 8 cm fait 4 px et une fleur de 2 cm fait 1 px. Le modèle grossit donc la feuille, la foliole et la fleur, et porte dix feuilles au lieu de vingt.

## Traits qui font reconnaître, dans l'ordre
1. La **feuille pennée à vrille** : cinq paires de folioles étroites, opposées en échelle le long d'un axe pâle, terminée par une **vrille recourbée**, plus claire que le feuillage.
2. Un **coussin emmêlé**, plus haut que large, de ces feuilles croisées à des hauteurs différentes, d'un vert tendre clair, sans tuteur ni axe central.
3. Quelques **paires de fleurs pourpres** à l'aisselle, tournées vers le dehors, moins présentes que le feuillage.

## Confusions et ce qui sépare
- **Lavande et sauge** : épis violets dressés en tête d'une touffe de feuilles en lanières gris-vert ou olive. La vesce a des folioles par paires d'un vert tendre, des vrilles, et ses fleurs sont peu nombreuses, à l'aisselle des feuilles.
- **Fenouil** (`fenouil.js`) : feuillage en fils, bulbe blanc. La vesce n'a aucune pièce filiforme en dehors de ses vrilles, et pas de bulbe.
- **Pois** (`pois.js`) : rideau palissé sur un grillage clair, grandes folioles rondes glauques par une à trois paires, fleurs blanches. La vesce n'a ni filet ni rideau, sa touffe tient seule, son vert est tendre et ses fleurs pourpres.
- **Lentille** : petit buisson bas à folioles minuscules et nombreuses, fleurs pâles isolées, vrille courte. La vesce a des folioles plus grandes, une vrille longue et des fleurs pourpres.
- **Luzerne** (`luzerne.n.js`) : touffe dressée de tiges droites, feuilles à trois folioles, grappes mauves au bout des tiges. Les feuilles de la vesce sont pennées à vrille et ses fleurs sortent à l'aisselle.
- **Haricot** (`haricot.js`) : deux perches brunes en A, grandes feuilles par trois en cœur. La vesce n'a aucun tuteur.
- **Pois de senteur** (`pois-de-senteur.n.js`) : colonne haute sur une rame, fleurs grandes et mêlées en tête. La vesce n'a pas de rame et ses fleurs, petites, restent sous le feuillage.

## Couleurs (quatre)
- Clair : `#e2f0a2`, les vrilles et les axes des feuilles.
- Moyen : `#8fce55`, la moitié des feuilles, d'un vert tendre ; `#4f9440`, l'autre moitié et les tiges. Leurs normales sont tirées vers le ciel pour qu'aucune ne vire à l'olive.
- Sombre et accent : `#a43cb4` (pourpre), les fleurs.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre : le socle pose les touffes à 0,7 × d, soit tous les 25 cm. La nappe à ce pas n'a pas été recapturée pour la version w5 ; la planche ne montre que le rang (`captures/vesce-n-w5-planche.png`).

## Sources
- [Museum für Naturkunde Berlin, Vicia sativa](https://naturblick.museumfuernaturkunde.berlin/species/portrait/16270?lang=en) : un peu plus d'un demi-mètre de haut.
- [Illinois Wildflowers, Common Vetch](https://illinoiswildflowers.info/weeds/plants/cm_vetch.html) : 30 à 75 cm, tiges peu ramifiées, fleurs isolées ou par deux à l'aisselle, stipules d'environ 6 mm.
- [First Nature, Vicia sativa](https://mail.first-nature.com/flowers/vicia-sativa.php) : 1 m et plus seulement sur un support, 3 à 8 paires de folioles.
- [iNaturalist, Common Vetch](https://www.inaturalist.org/guide_taxa/355870) : 5 à 6 paires de folioles, vrille terminale.
- [Université du Michigan, Vicia sativa](https://climbers.lsa.umich.edu/vicia-sativa) : 8 à 16 folioles, la terminale changée en vrille fourchue.
- [Flora of the Burren, Naturalis, Vicia sativa](https://flora-burren.linnaeus.naturalis.nl/linnaeus_ng/app/views/species/taxon.php?id=38652) : fleurs de 12 à 30 mm, presque sessiles.
- [HerbiGuide, Common Vetch](https://www.herbiguide.com.au/Descriptions/hg_common_vetch.htm) : folioles de 8 à 30 mm, gousses de 3 à 5 cm.

## Jugement à l aveugle (lot 63, version w5, plafond relevé à 120)

120 triangles, 4 couleurs. Deux juges sur trois, de justesse : un « vesce, hésitant » (folioles en paires, fils lus comme des
vrilles, fleurs violettes) et un « pois (ou vesce) à fleurs violettes », compté parce que l'espèce y est nommée. Le troisième ne
nomme rien (« buisson à petites feuilles vert clair »). Ce qui manque selon eux : les fleurs sont minuscules et basses, invisibles
sur le rang, et les folioles ne dessinent pas une feuille composée. Versions précédentes : t5 et r5 à 60 triangles (1/3), u4 à
120 (1/3, lue lavande).

## Version 5.6, 2026-12-22
- Port, changé : quatre tiges qui montent en se croisant. Dix feuilles partent d'elles, du pied à la tête, aucune ne flotte.
- Feuille, changée : cinq paires de folioles étroites en échelle, puis une vrille claire qui se recourbe.
- Fleurs, changées : quatre paires de fleurs violettes au bout d'un court pédoncule parti de l'aisselle, tournées vers le dehors, à la place des grappes pendantes.
- Couleurs : `#a4dc62` devient `#8fce55`, `#6e58d8` part, `#4f9440` arrive pour les tiges et la moitié des feuilles ; `#e2f0a2` et `#a43cb4` restent.
- Triangles 120 avant, 178 après, maximum 180.
- Source : cette fiche, aucune photo mesurée.
