---
name: bugfix
description: Corriger un bug signalé (devError, trace de production, capture, phrase d'une utilisatrice) en remontant à la cause plutôt qu'en faisant taire le symptôme, puis réparer par un script correctif la donnée que le code a abîmée. À invoquer dès qu'on demande de corriger une erreur (/bugfix [erreur ou lien]).
---

# Bugfix

Une erreur n'est pas le défaut, c'est l'endroit où il se voit. Elle dit qu'un état que le code
croyait impossible existe : une clé absente, un élément vide, un lien vers une ligne qui n'existe
plus. Le travail est de trouver **qui a produit cet état et pourquoi**, pas de rendre la ligne qui
lève tolérante à cet état.

**La cause d'abord, le symptôme jamais seul**. Une garde posée là où l'erreur lève (`??`, `isset()`, `empty()`, un
`if` qui saute l'élément, un `try`/`catch`, un filtre qui écarte la ligne) fait disparaître la
trace et laisse le défaut produire de nouvelles lignes fausses, que plus rien ne signale. C'est la
version « correctif » de la règle de `.claude/rules/code.md` sur la garde défensive, qui est un aveu.

## La boucle

1. **Relire l'erreur en entier, et sa famille**, avec sa date, sa structure et sa fréquence :
   `\dev\Error::model()->where('message LIKE "…%"')->sort(['id' => SORT_DESC])->getCollection()`.
   Une erreur vue une fois n'a pas la même cause qu'une erreur vue à chaque passage d'un cron.
2. **Reproduire sur la ligne exacte**, jamais sur une classe de problème : la structure, l'élément,
   le chemin (page, cron, API) de la trace.
3. **Nommer l'état anormal**, en une phrase vérifiable : « ce règlement pointe vers une vente qui
   n'existe plus ». Ce n'est pas encore la cause.
4. **Remonter à ce qui a produit cet état.** Poser la question « comment cette ligne est-elle
   arrivée là ? » et y répondre par les données : historiques (`sellingHistory`, journaux,
   `securingLog`), dates de création et de modification, `git log -S` sur le code en production à
   cette date. Reconstituer la chronologie jusqu'au geste qui a cassé l'invariant. Vérifier que
   cette cause explique **tout** le symptôme, pas une partie.
5. **Trancher d'où vient la cause**, parce que la suite en dépend :
   - **du code** : on corrige le code qui produit l'état, et on répare la donnée (étape 7) ;
   - **d'une saisie, d'un import ou d'un geste manuel** : le code n'a pas fauté, on ne corrige pas
     la donnée d'une structure à sa place. On s'arrête au garde qui empêche de recréer l'état, s'il
     en manque un, et on donne le diagnostic à l'utilisateur, qui décide de la réparation ;
   - **incertain** : poser la question à l'utilisateur avec la chronologie sous les yeux, plutôt que
     de choisir. Une question précise (« as-tu modifié ce règlement à la main ce soir-là ? »)
     tranche plus vite qu'une hypothèse.
6. **Corriger la cause, avec un test qui reproduit l'état fautif** et qui échoue sans le correctif
   (le prouver par un lancement correctif retiré). Le test porte sur ce qui produisait l'état, pas
   sur la ligne qui levait, et s'écrit avec le skill `test` chargé. Le correctif joue ensuite tous les
   tests qui passent par les fichiers touchés, pas seulement le sien (skill `codeur`, « Qui casse un
   test le répare »).
7. **Réparer la donnée abîmée**, et compter avant : combien de structures, combien de lignes portent
   la même trace. Un correctif qui ne va pas jusqu'à la donnée abîmée
   n'est pas fini, sinon l'erreur continue de lever sur les lignes déjà fausses.
8. **Rejouer le chemin de la trace** en dev (la page, ou le cron dans une transaction annulée) avant
   et après, et montrer que l'erreur ne sort plus, pour la bonne raison.

**Un défaut d'une route d'API ne se corrige pas sur cette route seule** : sa typologie se cherche sur toutes les routes, par un test qui les parcourt et reste comme garde.

**Un correctif qui écrit un texte visible** (un message d'erreur dans `Alert.u.php`, un état vide,
un libellé) le rédige avec le skill `redacteur` chargé,
et non avec les mots de la trace. Chacune de ses chaînes neuves porte sa ligne de verdict de
rédaction, écrite par son relecteur ou, sans relecteur, par la session elle-même (skill `relecteur`,
« Les textes d'écran »).

**Rendre tolérante la ligne qui lève n'arrive qu'en dernier, et seulement si l'état est légitime** :
un état que le produit permet par construction (un marché sans vente, un client sans adresse). Le
dire alors dans la livraison, avec ce qui rend l'état légitime. Un état qui n'existe que parce
qu'une donnée est cassée n'est pas légitime, même s'il existe en production.

## Le script correctif

Dès que la réparation touche plus d'une ligne, ou qu'elle doit être rejouée en production, elle
s'écrit en script et non en SQL collé dans la réponse. Le serveur est inaccessible (`ssh` interdit) :
c'est l'utilisateur qui joue, et il doit pouvoir le faire sans avoir suivi l'enquête.

- **Un script `<package>/page/configure/<nom>.p.php`, en `->cli()`**, qui passe par les Lib du
  module, jamais par `Module::model()->update()` en direct (`.claude/rules/code.md`, « Conventions ORM »).
  Modèle : `accounting/thirdParty/page/configure/electronicAddressClean.p.php`.
- **Lecture seule par défaut, écriture sur `write=1`.** Sans l'argument, il liste ce qu'il ferait,
  ligne par ligne : c'est ce qui se colle dans la réponse comme preuve avant l'écriture.
- **Idempotent** : il ne retrouve rien à faire au second lancement, et il le dit.
- **Borné** : un paramètre `structure=<id>` pour le jouer sur un seul cas, et `whereStructure()` sur
  toute requête de la base commune qui filtre une référence d'une base de structure (`.claude/rules/code.md`,
  « Sécurité multi-tenant »).
- **Un fichier de `migration/`**, écrit en étapes, le joue par une étape `- Nature : configure` qui
  nomme sa route, avec un bloc `php controle` qui imprime `A JOUER` puis `DEJA JOUEE` (`migration/README.md`,
  « Le format à étapes »). Une contribution extérieure livre le script sans ce fichier, que l'équipe
  écrit à la revue (`CONTRIBUTING.md`, règle 7).
- **Éprouvé en dev** sur la structure du signalement : lecture seule, puis `write=1`, puis lecture
  seule qui ne trouve plus rien, puis le chemin de la trace rejoué sans erreur.

Une réparation d'une seule ligne, due à un geste manuel, peut rester une requête à jouer à la main,
pourvu qu'elle soit bornée par son id **et** par la valeur attendue (`WHERE id = <id> AND sale = <vente
attendue>`), pour ne rien toucher si la ligne a bougé entre-temps. Elle se donne
en `php framework/lime.php -e prod -r '…'`, jamais en SQL nu.

## Ce que la livraison dit

Trois choses, dans cet ordre : **la cause** (la chronologie courte, avec les ids), **ce qui a été
corrigé** (le code et son test, ou « rien, le code n'a pas fauté » avec la raison), **la
réparation** (le script ou la requête, le nombre de lignes et de structures, ce qu'elle doit rendre
avant et après). Une livraison qui ne dit que « l'erreur ne sort plus » n'en dit pas la cause, donc
ne prouve pas qu'elle a été trouvée.
