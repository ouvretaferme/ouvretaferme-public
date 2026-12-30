# Courge · fiche de référence

Courge coureuse en pleine saison, conduite le long de sa planche : ses coureuses suivent le rang, sa nappe de feuilles couvre la planche et déborde un peu sur le passe-pied. Les fruits sont ceux du socle (`FRUITS.courge`, `static/js/fruit.js`), couchés à terre au bord du feuillage : le module ne les porte pas.

## Proportions
- Conduite, photo 1 : une nappe continue le long du rang, large de 1,35 fois la planche paillée (mesuré sur la photo, 500 px contre 370). Le module fait 1,84 sur 0,82 m, 2,2 fois plus long que large ; sur une planche de 80 cm, la scène lui donne 2,24 m de long et 1 m de feuillage, 1,25 fois la planche.
- Feuille, photo 1 : 0,27 à 0,30 de la largeur de la nappe, cinq lobes, penchée au-dehors sur les bords. Les grandes du module font 0,31 à 0,40 m, soit 0,38 à 0,49 de sa nappe : dix-sept feuilles plus grandes que sur la photo, qui se lisent à 20 px/m et tiennent dans 300 triangles.
- Hauteur : 0,42 m, les feuilles portées à 0,25 à 0,40 m sur des pétioles dressés, les plus basses à terre.
- Écart sur le rang : 1,8 m (6 pieds) entre rangs pour les coureuses selon le Connecticut, 1,8 à 3,6 m selon Johnny's Seeds. Le module se pose tous les 2,24 m sur 80 cm, bout à bout (`pitch` 1).

## Ce qui fait reconnaitre, dans l'ordre
1. Une nappe basse de très grandes feuilles à cinq lobes et nervures claires, plus longue que large.
2. Une coureuse claire qui file au sol d'un bout à l'autre et porte une jeune feuille à chaque bout.
3. Les courges posées au bord du feuillage, puis une ou deux grandes fleurs jaunes.

## Le fruit (`FRUITS.courge`)
- Côtes, photos 4 et 6 : une boule plus large que haute, tranchée du pédoncule au ventre. Huit côtes sur seize pans, le creux peint plus sombre que la crête (`#c25f14` contre `#fa9026`) : la lumière fondue des cultures n'y laisse pas lire le relief seul.
- Creux et pédoncule, photos 4 et 6 : les épaules rentrent vers un creux d'où sort un pédoncule sec, couleur paille (`#ccb982`), évasé au pied et penché.
- Pose, photo 5 : couché à terre à côté de ses feuilles, le ventre presque plat, orange de loin entre les feuilles.

## La butternut (`FRUITS.butternut`)
- Même pied et mêmes places que la courge, seul le fruit change. Sa planche se choisit par les tags de ses variétés, ceux de la structure puis ceux du référentiel : si l'une n'est pas une butternut, elle garde la courge orange (`SceneLib::getKind()`, `production/map/lib/Scene.l.php`).
- Silhouette, photos 7 et 8 : un ventre rond du côté de la fleur, une taille, un cou droit presque jusqu'au pédoncule. Photo 8, la chair est 1,7 fois plus longue que large et le cou fait 0,73 du ventre (893, 531 et 390 px). Le module l'étire et l'affine, 1,8 et 0,64 : entre les feuilles, le cou ne se compte qu'à la taille qui le sépare du ventre.
- Peau, photos 7 et 8 : beige rosé, mate, sans côtes. Le module la fait plus claire (`#f5dba6`) : la vraie a la couleur de la terre par défaut (`#e0b183`). Le bout de la fleur est ocre (`#e0b773`), le pédoncule brun de liège (`#7c6a3c`).
- Pose, photo 7 : couchée sur le ventre et le cou. Le module la met plutôt en travers du rang, où les feuilles n'en cachent pas un bout.

## Le potimarron (`FRUITS.potimarron`)
- Même pied, mêmes places et même choix que la butternut.
- Silhouette, photos 9 et 10 : une toupie, le ventre bas, l'épaule ronde qui remonte en col jusqu'au pédoncule. Une épaule droite en fait une cloche ou un poivron.
- Peau, photos 4 et 9 : rouge orangé, sans côtes creusées, des filets plus clairs du col au fond (`#df5226` sur `#d63c1c`). Sans eux, un fruit rouge et lisse se lit comme une tomate.
- Pédoncule, photos 4 et 9 : gros, liégeux, couleur paille, penché.

## La spaghetti (`FRUITS['courge-spaghetti']`, `FRUITS['courge-spaghetti-orange']`)
- Même pied, mêmes places et même choix que la butternut. « Orange » à côté de « Spaghetti » donne la seconde.
- Silhouette : un fruit oblong et lisse, deux fois plus long que large, sans côte, sans taille ni cou, au pédoncule épais (forme `oblongue`). La longueur le sépare du potimarron, surtout en orange.
- Peau : jaune pâle (`#f0dc7c`), ou orange (`#ee9a32`). Le pédoncule prend la même teinte, en plus sombre.
- Pose : couchée, en travers du rang, comme la butternut.
- Sans photo mesurée : la forme et les couleurs viennent de la demande.

## Confusions
- Courgette : une touffe ronde sans coureuse, tout part du même cœur.
- Melon, pastèque : nappe plus basse, feuilles plus petites et plus découpées.
- Patate douce : petites feuilles en cœur, tapis serré sans pétioles visibles.
- Butternut : de loin et vue par le bout, une boule beige, donc un melon ou une pomme de terre.
- Spaghetti : une butternut si elle a une taille, un melon jaune si elle en a la couleur vive. Le pied les sépare du melon, bien plus bas et aux feuilles plus petites.
- Potimarron : une tomate sans son col, un poivron quand son épaule est droite.

## Couleurs
- `#9cbf55` coureuses, pétioles et nervures · `#3f7a26` feuilles sombres · `#5c9a38` feuilles claires · `#f2b01e` fleurs.

## Version R18, 2026-12-23
- Avant : une rosette de 2,64 m d'emprise, dont les feuilles couvraient la planche voisine. Bornée à sa planche, elle devenait trop petite.
- Le modèle suit son rang (`aligned`), `fill` donne sa longueur en part de la largeur de la planche, et la scène le retourne une fois sur deux.
- Deux dômes inégaux, décalés de part et d'autre du rang : la planche ne répète pas le même monticule, et le pied retourné en montre un autre.
- Des feuilles basses descendent à terre dans les creux où la scène ne couche pas de courge, et la coureuse contourne ces places.
- 271 triangles, 4 couleurs.
- La jeune feuille de chaque bout tient à sa coureuse, dont la pointe la touche et la traverse de 2 mm. Elle flottait à 3 cm au-dessus.

## Sources
- Photo 1, planches paillées de plastique noir : NYSIPM, université Cornell, *Weeds in organic winter squash production*, 2021 : https://blogs.cornell.edu/nysipm/2021/09/30/weeds-in-organic-winter-squash-production-a-look-back-at-2021-field-research-part-one
- Photo 2, courges d'été en rang sur paillis (figure 4), pour le port des feuilles et la nappe continue : Small Farms, université Cornell, *Mulch for organic vegetables, grown in place*, 2017 : https://smallfarms.cornell.edu/2017/07/mulch-for-organic-vegetables-grown-in-place
- Photo 3, une butternut en place : https://commons.wikimedia.org/wiki/File:Butternut_squash,_Torre_-_geograph.org.uk_-_6741167.jpg (CC BY-SA 2.0).
- Photo 4, trois potimarrons vus de dessus : https://commons.wikimedia.org/wiki/File:Hokkaido_K%C3%BCrbis_-_panoramio.jpg (CC BY 3.0).
- Photo 5, un champ de courges mûres : https://commons.wikimedia.org/wiki/File:Cucurbita_Pumpkins.jpg (CC BY 3.0).
- Photo 6, une courge côtelée et son pédoncule, au sol : https://commons.wikimedia.org/wiki/File:Cucurbita_maxima_02_-_Orange.jpg (CC BY 2.5).
- Photo 7, une butternut mûre couchée près de sa coureuse : https://commons.wikimedia.org/wiki/File:Butternut-K%C3%BCrbis_im_Oktober_(43583887220).jpg (CC BY 2.0).
- Photo 8, une butternut de profil : https://commons.wikimedia.org/wiki/File:Butternut.jpg (domaine public).
- Photo 9, une caisse de potimarrons et leurs pédoncules : https://commons.wikimedia.org/wiki/File:Potimarron.JPG (CC BY-SA 4.0).
- Photo 10, des potimarrons sur un étal : https://commons.wikimedia.org/wiki/File:Potimarrons_en_Dordogne_2024.jpg (CC0).
- Écartements : État du Connecticut, fiche B960 (portal.ct.gov) ; Johnny's Selected Seeds.
