# Salsifis (Tragopogon porrifolius) · fiche de référence

Une gerbe de feuilles étroites sur une longue racine mince.

## Proportions
- Racine : 20 à 25 cm sur 2,5. Le module la montre à 37 cm sur 7, plus grosse que nature, comme la carotte et le panais du catalogue.
- Hauteur totale : 0,66 m, racine comprise. Un tiers de la racine reste sous terre (`sink`). Emprise : 0,42 m, estimée.
- Feuilles : longues et étroites comme celles d'une herbe.

## Traits qui font reconnaitre, dans l'ordre
1. La racine droite et mince : crème et marquée de brun.
2. La gerbe de brins pliés, qui retombent en pointe.
3. Quelques radicelles.

## Confusions et ce qui sépare
- **Scorsonère** : larges feuilles en fer de lance, racine noire. Elle a son modèle depuis le 2026-12-29.
- **Panais** : racine large et ronde, feuilles à lobes.
- **Poireau** : fût blanc, larges feuilles bleutées en éventail.
- **Carotte** : racine orange, feuillage découpé.
- **Daïkon** : racine blanche épaisse, feuilles larges.

## Couleurs
- `#efe4c4` : la peau.
- `#cdb283` : ses marques brunes.
- `#5f9a68` : les feuilles.
- `#93bf82` : les feuilles claires.
- Le clair et le sombre d'une même couleur viennent des normales écrites dans le module.

## Sources
- Cornell Cooperative Extension : https://rvpadmin.cce.cornell.edu/uploads/doc_439.pdf
- Aucune photo mesurée.

## Contraintes du chantier
- Contrat `build(THREE, helpers)`, voir `base/scene/CLAUDE.md`. Plafond **300 triangles**, **4 couleurs** (`base/scene/test/ModelSentinel.t.php`).
- Famille `fanes`, `sink` 0,33 comme le panais. `pitch` 0,8 : le rang est plus serré que celui du panais, un choix fait à l'œil. Récolte couchée en long (`STICKS`, `fruit.js`).

## Version 5.6, 2026-12-27
- 167 triangles. Voisins de même port : carotte (130), poireau (140), panais (278).
- Ce qui reste faible : à 20 px/m le salsifis se lit surtout par sa gerbe, la racine crème se confond avec la terre claire.
- Juge à l'aveugle, sur la première version : nommé, certitude 7 et beauté 6. Il relevait une racine courte et trapue, et un damier blanc : la racine est plus longue et plus fine, la peau enlevée fait une bande. Aucun juge n'a lu la version retouchée.
