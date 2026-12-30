# Craspedia (Craspedia globosa, Pycnosorus globosus) · fiche de référence

Une touffe en fleur, l'état où la tige se coupe et se sèche.

## Proportions
- Hauteur : tiges raides de 50 à 70 cm. On retient 0,60 m.
- Emprise : aucune trouvée pour l'espèce. On retient d = 0,30 m, celle de la scabieuse, estimée.
- Boule de 2,5 à 4 cm de large, montrée à 6,5 cm.
- Feuilles étroites et laineuses, en touffe au ras du sol ; la tige n'en porte pas.

## Traits qui font reconnaitre, dans l'ordre
1. La boule jaune d'or, ronde et pleine, sans pétale.
2. Une seule boule au bout de chaque longue tige nue.
3. Une touffe basse de feuilles étroites, gris argent.

## Confusions et ce qui sépare
- **Rudbeckia** : des pétales jaunes qui retombent sous un cône noir.
- **Immortelle** : une étoile à pétales pointus, sur des tiges feuillues.
- **Tagète** : un pompon orange et brun sur un buisson vert sombre.

## Couleurs
- `#f7cf1b` : la boule.
- `#dc9f12` : son dessous.
- `#a3b39a` : les feuilles.
- `#8a9c6e` : les tiges.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- RHS, Craspedia globosa (60 cm, tête de 3 cm) : https://www.rhs.org.uk/plants/128737/craspedia-globosa/details
- Cut Flower Exports of Africa (têtes de 3 à 4 cm) : https://www.idtools.org/id/cutflowers/key/Cut_Flower_Exports_of_Africa/Media/Html/Fact_sheets/Craspedia.htm
- Gardenia, 'Golf Beauty' (feuillage étroit, vert argent, laineux) : https://www.gardenia.net/plant/craspedia-globosa-golf-beauty
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Fleur en parterre (`parterre`) : la scène pose les touffes à 0,7 × d avec un léger désordre.

## Version 5.6, 2026-12-27
- 194 triangles. Voisins de même port : rudbeckia (89).
- Ce qui reste faible : la boule est lisse : le grain des fleurons ne se voit pas. Le pied est maigre, comme la plante.
- Un juge à l'aveugle, une lecture : juste au premier choix, certitude 10, beauté 8. Modèle inchangé depuis.
