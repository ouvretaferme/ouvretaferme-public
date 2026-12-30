# Codeur, annexe : le CSS et l'écran

Annexe du skill `codeur` (`SKILL.md` du même dossier), qui dit quand la lire, dans « Les annexes ».

## Avant la première ligne de CSS

- Aucun `!important` nouveau sans justification dans le message de livraison : c'est le symptôme d'une échelle de couches éclatée.
- **Avant la première ligne de CSS, l'index par besoin de la page design system** (« Trouver un
  composant », skill `ui`, section « Trouver avant d'écrire »). Un `util-*` absent de
  `component.css` et `reboot.css` est une invention ; un composant nouveau y entre, avec sa
  présentation sur `Design.u.php`, et `dev/test package=design file=DesignSystemSentinel` reste vert.
  Une feuille de package ne redéfinit jamais un `util-*` ni un `th`.
- Les conventions que l'utilisateur redresse à chaque fois sont listées dans le skill `ui`
  (« Conventions de l'interface ») : les lire avant de livrer un écran, pas après son retour.
- **Les sentinelles de style se jouent à la première version d'une feuille**, avant de regarder les
  écrans : `CssSentinel` (`package=dev`), `SpaceScaleSentinel` et `PageHeaderSentinel` (`package=design`), une par une,
  et `HasSubjectSentinel` (`package=design`) dès qu'une règle porte un `:has()` : la condition se met sur la cellule visée
  quand ce qu'elle cherche la suit (`:has(~ …)`).
  Jouées en fin de lot, elles font reprendre des règles que les captures avaient déjà validées.
- **Une classe retirée d'une feuille se cherche aussi par son début.** Un nom écrit par morceaux
  (`'<préfixe>-'.$valeur`) échappe à la recherche du nom entier : `git grep --untracked -n "<préfixe>-'" -- '*.php' '*.js'`,
  avant de conclure que plus rien ne la porte.
- **Une règle ajoutée au socle se mesure aussi sur trois écrans hors du lot**, avant et après, dont un qui
  porte le composant sous une autre variante. Une condition qui nuance une règle du socle s'écrit en
  `:where()`, pour garder son poids : plus lourde, elle bat les remises à zéro que d'autres variantes
  posent plus bas, et le défaut se voit ailleurs que dans le lot.
