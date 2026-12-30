# Relire un texte d'écran, chaîne par chaîne

Annexe du skill `redacteur`. Les règles sont dans `SKILL.md` ; cette page dit dans quel ordre on les
applique à une chaîne, comment on rend le verdict et comment on corrige. Elle vaut pour tout texte
qu'un écran affiche : libellé, bouton, titre, colonne, message de confirmation, d'erreur ou de
blocage, encart, page vide, info-bulle.

## Ce qu'on a sous les yeux

Pour chaque chaîne : son texte, l'écran qui l'affiche, et qui la lit (producteur, adhérent, bureau,
client, réseau, formateur), d'après le code qui choisit à qui elle s'affiche. Quand le code est là,
on lit aussi l'appel `s()`/`p()` à son `fichier:ligne`, la condition qui l'affiche, ce que valent
ses variables et ce que fait le geste qu'elle propose, puis ce qui l'entoure dans le `.u.php` : le
titre du panneau, l'onglet, l'en-tête de colonne, les libellés voisins, les valeurs de la liste, la
vingtaine de lignes autour de l'appel.
C'est ce contexte qui dit si un mot est de trop. Quand le code n'est pas là, on juge sur la chaîne
et sur l'écran nommé, et le verdict le dit (« non vérifié au code ») : on ne déclare pas un texte
faux sans l'avoir vu faux. Un texte que le code ne contient plus se juge tel qu'on le reçoit ; son
absence se note, elle n'en fait pas un défaut.

## Les six questions, dans l'ordre

On les pose toutes, dans cet ordre, à chaque chaîne. L'ordre compte : corriger la forme d'un texte
qui devait partir, ou qui est faux, est du travail perdu, et le fond pèse plus que la forme dans
les retours.

1. **Que doit comprendre la personne qui lit ?** Le geste qu'elle peut faire, ou l'état de ce
   qu'elle regarde, en quelques mots. Si on ne peut rien nommer, ou si l'écran le dit déjà
   (titre, onglet, valeur voisine), la chaîne est `SUPERFLU` et se retire. **Un texte court
   (libellé, titre, bouton, option, placeholder, étiquette, aide de champ) passe deux tests de
   plus**, parce que c'est là que le défaut passe inaperçu :
   - mot par mot contre son contexte : chaque mot que le panneau, l'onglet, la colonne, le libellé
     voisin ou les valeurs donnent déjà est `SUPERFLU` (« Client particulier » parmi les types de
     client devient « Particulier »), et le texte entier part quand tout est donné ;
   - lu seul, à sa place : le bouton dit-il son geste, l'option ce qu'elle fait, le titre ce que
     contient son bloc ? « OK », « Valider », « Aucune », « Non défini », un mot générique quand un
     mot précis existe, sont `AMBIGU` (« OK » sur un bouton qui ajoute devient « Ajouter »).
2. **Est-ce vrai au code ?** La date, la condition, le destinataire, la conséquence, le nom de la
   chose. Un écart est `FAUX` ; un texte juste pour un seul des rôles qui le lisent est `ROLE`.
   Sans le code, cette question ne rend un défaut que si la chaîne se
   contredit elle-même ou contredit son écran.
3. **Que manque-t-il pour ce geste ou cet état ?** L'unité ou la légende d'un nombre, le geste
   précis d'un bouton, la conséquence d'une confirmation et qui est prévenu, le geste qui lève un
   blocage, la suite d'une page vide. Ce qui manque est `MANQUE` ; un blocage qui donne sa cause
   sans le geste est `MECANIQUE`.
4. **Qu'y a-t-il en trop ?** Une phrase qui dit où est une chose, ce qu'un geste ajoute au menu, sur
   quoi cliquer, une position à l'écran : `DECRIT_INTERFACE`. Une phrase qui explique comment le
   logiciel raisonne : `MECANIQUE`. Ce qui redit l'écran : `SUPERFLU`. Un nom de classe, de
   propriété, de lot : `CHANTIER`. Ce qui vend, promet ou s'exclame : `PROMESSE`.
5. **La vue d'ensemble est-elle là ?** Une liste de conditions, de « sauf », de cas, de bornes, deux
   chiffres ou deux dates là où un suffit, une page d'entrée qui énumère les options :
   `MICRO_DETAIL`.
6. **La phrase se dit-elle ?** On la lit à voix haute, puis on passe les relevés de forme :
   - le sujet : `PRONOMINAL`, `SUJET_INVENTE`, `PASSIF` (seulement s'il tait une personne réelle),
     `NOUS` ;
   - le point de vue : `STYLE_MACHINE`, `TON` ;
   - la construction : `DEUX_POINTS`, `INFINITIF`, `MAL_TOURNEE` ;
   - les mots : `JARGON`, `AMBIGU`, `INCOMPREHENSIBLE` ;
   - la lettre : `ORTHO`, `REGLE_DEPOT`, `ANGLAIS`.

## Ce qui n'est pas un défaut

Une chaîne qui passe les six questions est saine, même si on l'aurait écrite autrement. On ne
propose pas de réécriture de goût, et on ne signale pas :
- un libellé court sans verbe, un nom de colonne, une valeur avec son nom (« 2 jours », « Non
  réglé », « À assoler ») ;
- un bouton à l'infinitif avec son objet (« Télécharger un relevé ») ;
- un passif ou un état quand aucune personne réelle ne fait le geste (« Le nom de votre compte sera
  utilisé par défaut si vous n'en indiquez pas », « Votre report n'est pas enregistré ») ;
- un pronominal réellement réfléchi ou que la langue impose (« s'inscrire », « il s'agit », « une
  erreur s'est produite » : `PRONOMINAL_ALLOWED` de `framework/dev/test/WritingSentinel.t.php`) ;
- un sujet non humain qui fait vraiment ce que dit le verbe (« Les moteurs de recherche sont
  susceptibles de lire tous les messages publics », « La boutique encaisse par carte ») ;
- un deux-points de phrase, qui introduit une explication ou une liste après une phrase complète ;
- une personne nommée à la troisième personne quand ce n'est pas elle qui lit (le bureau lit une
  phrase sur l'adhérent) ;
- un détail que le geste demande dans le cas courant (une date limite, un montant, un destinataire) ;
- « ferme » là où `CLAUDE.md`, « Rédaction », l'admet ;
- un mot qu'une ligne `confirmé` du lexique donne, et un mot qu'une ligne `à confirmer` refuse ;
- une forme compacte que le contexte suffit à lire, dans une cellule, une aide de champ, un pavé
  de touches ou une ligne de pièce (« Vide, sans limite. », « Valide → 01/09/2027 », « +1h »,
  « Débit du 09/12/2026 de 347,21 € », une abréviation d'unité du produit) : une ellipse n'est un
  défaut que si le lecteur ne peut pas la reconstruire avec ce qu'il voit ;
- un libellé de champ qui forme une phrase avec ses valeurs (« La livraison d'une absence est » /
  « reportée », « déduite ») ;
- un verbe d'événement dont une chose est le sujet (« Un autre rapprochement est arrivé au même
  instant ») ;
- l'« ici » d'une aide qui désigne son propre champ, et le libellé cité du geste dont dépend une
  conséquence que le lecteur doit connaitre ;
- une phrase qui ajoute au titre un seul fait qu'il ne dit pas (« Vous allez créer un lien pour
  inviter un producteur » sous « Inviter un producteur ») ;
- une mention que la loi impose, dans les termes de son texte ;
- « · » qui sépare les deux parties d'un libellé compact (« Impôt · Non renseigné ») ;
- les mots exacts que la personne qui tient le produit a donnés pour ce texte, prouvés par la
  citation de sa demande, pas par un lot qu'elle a recetté ; ses mots restent, mais un fait faux au
  code, un accord faux pour une valeur de la variable, un « ! » et une règle de `CLAUDE.md`,
  « Rédaction », se corrigent quand même, et une demande plus récente sur le même mot l'emporte.
  Une demande générale de retirer un mot (« compte » au lieu de « classe de compte ») ne vaut que là
  où ce mot a le sens qu'elle visait ;
- un titre d'onglet du navigateur en « <nom de la page> · {value} », sans article (« Grand livre ·
  {value} »), où la page garde le nom que lui donne le menu.

## Le verdict

Une ligne par chaîne :

```
sain
fautif · CODE[, CODE] · <correction>
ecran · CODE[, CODE] · <correction> · <condition> · <geste>
```

- Les codes sont ceux du tableau plus bas. Le premier est celui de la première question qui échoue,
  et il y en a trois au plus.
- La correction est le texte complet qui remplace la chaîne, avec ses variables (`{value}`) et ses
  balises (`<link>…</link>`). Un texte qui part s'écrit `(retirer le texte)`.
- Quand la correction dépend du code qu'on n'a pas vu, elle le dit après elle : « non vérifié au
  code : <ce qu'il faut vérifier> ».
- Quand le texte ne peut pas être juste sans que le code change (une condition d'affichage, un
  lien, un droit, une donnée, une variable qui rend l'accord faux, une branche jamais affichée),
  le verdict est `ecran · CODE · <correction du texte> · <condition> · <geste>`. La remarque dit
  sous quelle condition et quel geste le code fait : « le lien ne s'affiche qu'à qui gère la
  comptabilité », « ajouter le bouton « Paramétrer les relevés » quand le partage est accepté ».
  « Écran à revoir » seul ne dit rien à celui qui code, et la remarque ne se glisse jamais dans la
  correction, qui reste le texte affiché. Quand deux relectures concordent, la ligne retenue garde
  cette condition et ce geste. Une entrée de message qu'aucun code ne lève et une chaîne d'une
  branche morte se retirent avec leur code, verdict `ecran`. Un message est mort aussi quand il est
  rangé du mauvais côté d'un `Alert.u.php` (un refus se lit dans `getError()`, une réussite dans
  `getSuccess()` : il se déplace, il ne se retire pas), et quand il part dans un attribut `data-…`
  qu'aucun JS ni aucune feuille de style ne lit (`git grep -n "<attribut>"`, et sa forme `dataset`
  ou `qsa` en JS). `fautif` veut dire que seul le texte change.
- La correction, celle de qui arbitre entre deux relectures comprise, repasse les six questions
  avant de partir.
- Un défaut vu hors du périmètre demandé (le libellé voisin, le même mot dans un autre package) se
  rend dans une liste à part, avec son `fichier:ligne`. Il n'entre pas dans les verdicts et ne se
  corrige pas sans accord, parce que personne ne l'a jugé.
- Deux relectures d'un même texte se confrontent sous la même version de ce skill, celle de l'amont
  le jour de la confrontation. Quand l'une a été faite sous une version plus ancienne, les lignes où
  elles divergent se rejugent sous la version en vigueur.

## La phrase telle qu'elle s'affiche

Une chaîne jugée seule cache ce que voit la personne : un « son » clair dans sa phrase devient ambigu une
fois le titre et le geste assemblés. Chaque
chaîne neuve qui porte « son », « sa », « ses », « leur » ou « leurs » se relit donc dans la phrase
complète, titre et geste assemblés, chaque variable remplacée par une valeur. Le relecteur écrit la
phrase et ce que chaque possessif désigne, sur une ligne, deux champs séparés par une
tabulation :

```
Cette facture est de 90,00 €. Son client a réglé 50,00 €.	son client = la facture
```

- Une phrase couvre toutes les chaînes qui la composent. Plusieurs possessifs se séparent par « ; »,
  avec une espace de chaque côté.
- Un possessif que l'on hésite à expliquer est `AMBIGU` : la chaîne nomme la chose.

## Ce que le lecteur a compris

Un verdict « sain » par chaîne ne prouve pas qu'un écran se comprend : celui qui connaît la fonctionnalité
complète seul ce que la phrase tait. Un écran neuf, ou un bloc réécrit qui dit quoi faire, passe donc une
lecture de plus. Quelqu'un qui n'a pas écrit les textes et à qui personne n'a expliqué la fonctionnalité lit
le bloc entier, titre et boutons compris, sans le code. Il écrit pour chaque cas ce que la personne doit
faire, sur quelle pièce ou quelle déclaration, et pour quel montant. L'auteur compare ensuite avec ce que
l'écran veut dire. Une erreur ou une hésitation refait la phrase, et l'explication donnée au lecteur n'y
change rien.

## Les tournures refusées

Une tournure que l'utilisateur corrige s'ajoute ici, pour ne pas lui revenir sur un autre écran. Elle est
refusée selon ce qu'elle désigne : « ses écritures » reste juste pour un compte, un journal ou un cahier
de caisse. Les formes et les choses désignées se séparent par une virgule, au singulier pour les choses.

| Tournure | Quand elle désigne | Correction |
|---|---|---|
| son écriture, ses écritures, leur écriture, leurs écritures | vente, facture, avoir, règlement | « l'écriture comptable correspondante » dans un constat, « l'écriture comptable » dans un geste |
| sa période, sa TVA, leur période, leur TVA | déclaration | la phrase nomme la déclaration : « la TVA de la déclaration oubliée » |

## Corriger

- **Partir de la question 1.** On écrit ce que la personne doit comprendre, puis la phrase la plus
  courte qui le dit. On ne repart pas des mots fautifs pour les déplacer.
- **Retirer plutôt que réécrire** quand la question 1 ne nomme rien, quand la chaîne redit l'écran,
  décrit l'interface, explique la mécanique hors blocage, ou quand un titre redit l'onglet. On retire
  le texte, jamais la fonction, le lien ou la donnée qu'il accompagne. Si le retrait rend le geste
  introuvable, c'est l'écran qui est à revoir, pas la phrase à allonger.
- **Raccourcir avant de reformuler** : retirer un mot (« Vue Séries » devient « Séries », « Il y a 2
  jours » devient « 2 jours ») règle souvent la chaîne sans en réécrire le reste.
- **Ne pas inventer de sujet.** L'ordre est le geste de qui lit, une personne réelle, puis le passif
  ou un état. On contrôle la correction : son sujet peut-il, en vrai, faire ce que dit le verbe ? Un
  compte ne garde rien, une vente ne porte rien, un montant n'attend pas de réponse, Ouvretaferme
  ne retrouve rien.
- **Répéter le nom plutôt que le remplacer.** Un « celui-ci », « y », « en », « le », « son » ou
  « cette part » mis pour faire court est ce qui rend le plus souvent une correction obscure. Pour
  chacun, on dit à voix haute le nom qu'il remplace : si un autre nom de la phrase ou du titre
  au-dessus peut lui convenir, ou si aucun nom n'a été écrit, le nom s'écrit. « Après cette
  correction, vous ne pourrez plus corriger le solde initial », pas « Vous ne pourrez plus corriger
  ce cahier après celle-ci ».
- **Une phrase ne se lit que d'une façon.** Un complément est compris avec le mot qui le précède :
  « Collez l'adresse de la vidéo sur YouTube » envoie coller l'adresse sur YouTube, « Collez
  l'adresse d'une vidéo YouTube » non. Pour chaque complément introduit par « sur », « de », « avec »
  ou « depuis », on cherche à quel autre mot il pourrait se rattacher, et on le rapproche du sien.
  Quand la phrase donne deux montants ou deux dates, celui qui commande le geste vient d'abord, et
  l'autre a sa propre phrase.
- **Ne pas allonger.** Une correction n'est pas plus longue que l'original, sauf pour combler un
  `MANQUE`, et combler un manque ajoute un mot (une unité, un verbe, un destinataire), rarement une
  phrase. Un souci d'exactitude ne fait pas entrer une condition de plus : c'est le `MICRO_DETAIL`
  qu'on retirait.
- **Aucun geste que le code ne prouve.** Même pour combler un `MANQUE`, la correction ne propose
  que ce qui lève vraiment le refus : « Fermez-le et ouvrez-en un nouveau », proposé pour un poste
  sans sceau, n'avait aucun appui au code.
- **Garder toute l'information.** Une correction qui perd ce que disait le texte est fautive, même
  plus courte : « {value} distributions sont payées, dont {other} » perd que les absences comptent
  comme payées.
- **Ne pas réintroduire un défaut.** La correction repasse les six questions. Les retours que
  l'on voit le plus : un « nous » qui revient, une chose qui agit, un deux-points, « a bien été »,
  une description de l'écran (« ici », « ci-dessous »), une ellipse que le lecteur doit reconstruire.
- **Les mots déjà en usage.** Le lexique du domaine, puis le
  libellé que le produit donne déjà à la même chose : `git grep -n "s('<mot>" -- <package>`. Un
  libellé en usage qui porte lui-même un défaut (« Inviter à rejoindre l'AMAP » pour un adhérent
  déjà membre) se corrige partout dans le même lot, ou pas du tout.
- **Le contrat de la chaîne ne bouge pas** : le comportement, la condition, la route, la donnée
  affichée restent. `s()` et `p()` gardent leurs paramètres ; une variable que le texte ne cite plus
  se retire de l'appel.
  Un titre garde aussi le mot que son appel met en valeur (`word:` de `DesignUi::getStartPoster()`),
  ou les deux changent ensemble : l'écran lève quand le mot manque.
- **Juste dans chaque parcours qui l'affiche.** Une chaîne que deux modes partagent (exercice
  comptable ou année civile, première clôture ou réouverture) se lit dans le code qui choisit le
  mode, et sa correction vaut pour chacun. Sinon le verdict est `ecran`, qui sépare la chaîne.
- **Aucune affirmation de droit ajoutée.** Une correction ne pose pas une règle fiscale ou juridique
  que l'original ne disait pas, et n'en élargit pas la portée : « facturée sans TVA », pas
  « exonérée », une vente sans TVA n'étant pas toujours exonérée. Un texte de droit garde le terme
  du texte (« n'est déductible qu'à 80 % », pas « ne se déduit » ni « vous ne déduisez »), et sa
  correction passe par le verdict de droit (skill `compta`, « Le texte qui fait foi »).
- **Le message selon son rôle.** Une confirmation dit la conséquence et qui est prévenu ; une erreur
  ou un blocage, le geste qui le lève ; une page vide, quoi faire ensuite ; un bouton, son geste.
  Un refus dit qu'il refuse, sinon on y lit l'état de l'écran : il donne le geste (« Retirez la TVA
  de cette charge sans justificatif », pas « Une charge sans justificatif est passée sans TVA
  déduite »), ce qui n'est pas possible (« Vous ne pouvez pas ajouter de photo à ce critère », pas
  « Pas de photo pour ce critère ») ou ce qui n'a pas eu lieu (« Votre report n'est pas enregistré »).
- **Une chaîne corrigée se cherche partout où elle est citée**, avant de rendre la correction :
  `git grep --untracked -nF "<début de l'ancien texte>" -- ':!main/secret*' ':!.claude'`. La même
  phrase vit souvent dans un autre package, dans un test qui la compare, dans `/doc/` ou dans une
  leçon (`accounting/training/content/`), qui nomment sinon un libellé disparu. Un test, une aide et
  une leçon suivent dans le même lot. Une phrase jumelle passe d'abord les six questions à sa place,
  son écran et son lecteur n'étant pas les mêmes, et va dans la liste à part quand elle est hors du
  périmètre demandé.
- **Un lot de corrections se relit à froid avant de partir.** Celui qui corrige a l'original en tête
  et comprend sa phrase grâce à lui. Un lecteur neuf reçoit donc les seuls textes corrigés, avec le
  fichier et la ligne où ils s'affichent, jamais l'original ni le motif, et rend `clair` ou `obscur`
  pour chacun, sans en sauter. Il n'ouvre le code que pour ceux qui l'ont arrêté, afin de voir si
  l'écran autour lève le doute. Un `obscur` se reprend, et sa reprise se vérifie au code comme une
  première correction.

## Les codes

Les quatre défauts que rapporte la relecture du produit, et le fond, qui pèse le plus. `AUTRE` et
`NON_TEXTE` (un retour sur la disposition, la couleur ou le comportement) servent à classer des
retours, pas à juger une chaîne : un verdict ne les emploie pas.

| Code | Défaut | Ce qu'il nomme | Repérer |
|---|---|---|---|
| `FAUX` | fond | Le texte dit autre chose que le code ou la donnée affichée | Seulement contre le code : condition, calcul, date, destinataire |
| `ROLE` | fond | Une chaîne lue par deux rôles, juste pour un seul | La condition d'affichage et les droits ; un tiers nommé (« Un administrateur peut… ») ; corriger en séparant par rôle ou en n'affichant le geste qu'à qui peut le faire, verdict `ecran` |
| `MANQUE` | fond | L'information dont la personne a besoin n'est pas là | Nombre nu, valeur sans unité, bouton vague, confirmation sans conséquence |
| `PROMESSE` | fond | Ton qui vend, point d'exclamation, avantage annoncé | « ! », « bénéficiez », « simple », « facilement », « plus simple », « en quelques clics », « 100 % » |
| `SUPERFLU` | vue d'ensemble | Le texte n'apprend rien : il redit le titre, l'évident, l'écran | Titre qui redit l'onglet, surtitre, introduction, astuce, « Vue », « Il y a » |
| `MICRO_DETAIL` | vue d'ensemble | Cas limite, condition, chiffre ou exception à la place de ce qu'est la chose | « sauf », « seulement si », « ou … ou », « de {min} à {max} », énumération |
| `MECANIQUE` | vue d'ensemble | Le texte explique comment le logiciel raisonne, ou un blocage donne sa cause sans le geste | Refus sans impératif ; « parce que », « tant que » qui décrivent la règle interne |
| `CHANTIER` | vue d'ensemble | Le texte cite le code ou le chantier | Nom de classe, de propriété, de méthode, de lot |
| `DECRIT_INTERFACE` | décrit l'interface | Où est une chose, ce qu'un geste ajoute au menu, ce que montre un autre écran, une position | « menu », « onglet », « bouton », « à droite », « ci-dessous », « par le bouton » |
| `AMBIGU` | peu compréhensible | Un mot ou un libellé se lit de deux façons | « le/la » là où il y en a plusieurs, pronom à deux antécédents, libellé employé ailleurs pour autre chose, deux libellés pour le même geste |
| `JARGON` | peu compréhensible | Mot du code, de l'interne ou d'un autre écran à la place du mot du produit | Nom de propriété, unité interne, synonyme d'un mot du lexique |
| `INCOMPREHENSIBLE` | peu compréhensible | On ne comprend pas ce que le texte veut dire, sans qu'un seul mot en soit la cause | Libellé abstrait, états juxtaposés, parenthèse qui retourne le sens |
| `MAL_TOURNEE` | mal tournée | Phrase raide, elliptique, qu'une personne ne dirait pas | Lecture à voix haute ; ellipse à reconstruire ; libellé à rallonge |
| `PRONOMINAL` | mal tournée | Un pronominal à sens passif (« se règle », « se vend ») | `grep` de `SKILL.md`, « La forme des phrases », puis le sens |
| `SUJET_INVENTE` | mal tournée | Une chose, un groupe ou le logiciel fait un geste de personne | Sujet non humain + lire, porter, garder, attendre, ouvrir, retrouver |
| `PASSIF` | mal tournée | Un passif qui tait la personne réelle qui fait le geste | « être » + participe, quand on sait qui agit (vous, l'adhérent, le producteur) |
| `NOUS` | mal tournée | Le logiciel ou l'équipe parle en « nous » dans un écran | `\bnous\b`, `\bnotre\b`, `-nous\b` |
| `STYLE_MACHINE` | mal tournée | Point de vue de la machine, formule administrative | « a bien été », « Veuillez », « Confirmez-vous », un objet qui attend ou envoie |
| `TON` | mal tournée | Registre qui ne va pas : oral, ou la personne qui lit nommée à la troisième personne | « Pas réglé », « le déclarant » dans un texte qu'il lit |
| `DEUX_POINTS` | mal tournée | « Sujet : ce qui lui arrive », ou un deux-points qui tient lieu de phrase | ` : ` dans la chaîne ou entre deux morceaux concaténés |
| `INFINITIF` | mal tournée | Phrase d'appel à l'action à l'infinitif ou au « son », « merci de » | Infinitif + « son/sa/ses » en tête ; « merci de » |
| `ORTHO` | mal tournée | Élision, accord, pluriel, typographie, souvent nés d'une variable | « de {…} », nombre figé devant `{value}`, décimale à point, « ... » au lieu de « … » |
| `REGLE_DEPOT` | mal tournée | Règle de `CLAUDE.md`, « Rédaction », et le « î » de `SKILL.md` | `WritingSentinel` pour le cadratin ; « ferme » hors exceptions |
| `ANGLAIS` | mal tournée | Message du cadriciel ou de l'API resté en anglais | Chaîne anglaise devant l'utilisateur, message d'exception affiché |

## Paires corrigées

Corrections retenues à la relecture du produit. L'« après » est un modèle ; une correction proposée
par une session et refusée figure à la fin, comme contre-modèle.

### Le fond

| Code | Avant | Après |
|---|---|---|
| `FAUX` | Vous pourrez saisir vos stocks à partir du dernier jour de l'exercice. | Vous pourrez saisir vos stocks dès le lendemain du dernier jour de l'exercice. |
| `FAUX` | Envoyée le | Créée le |
| `FAUX` | Envoyer les certificats et le replay | Envoyer les documents de fin de formation |
| `MANQUE` | caisses | caisses de 12 kg |
| `MANQUE` | + Fait | + Récolté |
| `MANQUE` | 32 | 32 % |
| `PROMESSE` | Vous pouvez connecter votre compte bancaire directement sur Ouvretaferme pour ne pas avoir à importer vos relevés bancaires manuellement ! | Vous pouvez connecter votre compte bancaire directement sur Ouvretaferme pour ne pas avoir à importer vos relevés bancaires manuellement. |
| `PROMESSE` | Salon de comptabilité sur Discord réservé aux abonnés | (retirer le texte) |
| `PROMESSE` | Avec votre offre {offer}, vous bénéficiez d'une commission préférentielle SumUp… | Pendant votre essai de l'offre {offer}, votre commission SumUp est de {rate} au lieu de {ratePublic}. |

### Micro-détail à la place de la vue d'ensemble

| Code | Avant | Après |
|---|---|---|
| `SUPERFLU` | Colonnes du tableau | (retirer le texte) |
| `SUPERFLU` | Numéro de TVA intracommunautaire (fiche d'un client) | Numéro de TVA |
| `SUPERFLU` | Vue Séries | Séries |
| `SUPERFLU` | Il y a 2 jours | 2 jours |
| `SUPERFLU` | Votre IA agit sur {structure} une fois que vous l'avez autorisée. | (retirer le texte) |
| `MICRO_DETAIL` | La liste montre les espèces dont une série est à récolter cette semaine, en cours de récolte, ou récoltée cette semaine ou la semaine dernière. | La liste montre les espèces dont une série est en cours de récolte, mais vous pouvez en ajouter d'autres. |
| `MICRO_DETAIL` | de {min} à {max} par échéance | environ {value} par échéance |
| `MICRO_DETAIL` | Votre cotisation de 20,00 € … n'est pas encore réglée (tuile de la cotisation) | à régler |
| `MICRO_DETAIL` | Un compte Ouvretaferme permet d'ouvrir un sujet, de répondre, de commenter, de réagir et de voter. | Rejoignez Ouvretaferme pour échanger entre producteurs. |
| `MICRO_DETAIL` | Posez vos questions dans les salons, par thème ou par production, et répondez à celles des autres. | Échangez dans des salons thématiques et suivez ceux qui vous intéressent. |
| `MICRO_DETAIL` | Trouvez les fermes et les membres de la communauté, et lisez la fiche de chacun. | Trouvez et découvrez les fermes et les membres de la communauté. |
| `MECANIQUE` | Importez votre premier relevé bancaire | Connectez votre compte bancaire |
| `MECANIQUE` | Un instantané part de la ferme que vous affichez dans la communauté, et vous n'en affichez aucune. | Choisissez une ferme pour pouvoir poster un instantané. |
| `MECANIQUE` | Vous ne pouvez supprimer qu'une espèce que vous avez ajoutée et qui n'a plus de race. | Supprimez d'abord les races de cette espèce, ou désactivez-la si elle vient du référentiel. |
| `MECANIQUE` | Sans personnalisation, la date reprend les prix et financements de la formation et suit leurs changements. | Prix et financements de la formation |
| `CHANTIER` | La valeur envoyée pour la propriété proPriceInitial n'est pas acceptée | Le prix de base doit être plus élevé que le prix remisé |

### Texte qui décrit l'interface

| Code | Avant | Après |
|---|---|---|
| `DECRIT_INTERFACE` | Votre premier panier ajoute la page Paniers au menu, où vous composez chaque livraison | Le contenu d'un panier change à chaque livraison |
| `DECRIT_INTERFACE` | La ferme ouvre cette page par le bouton Partager de son onglet 3D. | (retirer le texte) |
| `DECRIT_INTERFACE` | Pages proposées à droite des sujets | Ressources proposées |

### Tournure peu compréhensible

| Code | Avant | Après |
|---|---|---|
| `AMBIGU` | OK (bouton qui ajoute une récolte) | Ajouter |
| `AMBIGU` | Aucune (option d'une liste de fermes) | Ne pas afficher de ferme |
| `AMBIGU` | Mon adhésion (titre d'une liste de permanences) | Mes permanences de l'année |
| `AMBIGU` | Télécharger le relevé | Télécharger un relevé |
| `AMBIGU` | Une ligne au-dessus reporte déjà tout ce qui reste de cette écriture. Saisissez sa part pour en laisser à celle-ci. | La ligne au-dessus reporte déjà tout ce qui reste de cette écriture. Réduisez sa part pour en laisser à cette ligne. |
| `JARGON` | Livraisons (lu par l'adhérent d'une AMAP) | Distributions |
| `JARGON` | Date du document | Date du justificatif |
| `JARGON` | Elle est affichée sur votre page de membre. | Elle est affichée sur votre page de profil. |
| `INCOMPREHENSIBLE` | Part de la valeur, par espèce | En € par espèce sur l'année |
| `INCOMPREHENSIBLE` | Les moteurs de recherche lisent tout message qu'un visiteur sans compte peut lire. | Les moteurs de recherche sont susceptibles de lire tous les messages publics. |
| `INCOMPREHENSIBLE` | Solde 284,00 € · jusqu'à la fin du contrat | Réglé jusqu'à la fin du contrat |

### Phrase mal tournée

| Code | Avant | Après |
|---|---|---|
| `MAL_TOURNEE` | …et votre report n'a rien changé. | Votre report n'est pas enregistré. |
| `MAL_TOURNEE` | Assolement à définir | À assoler |
| `MAL_TOURNEE` | Application de la TVA | TVA appliquée |
| `MAL_TOURNEE` | Avant votre premier message, prenez connaissance des règles de la communauté. | Avant de publier votre premier message, prenez connaissance des <link>règles de la communauté</link>. |
| `PRONOMINAL` | Cette échéance ne se reporte plus. | Vous ne pouvez plus reporter cette échéance. Elle est réglée, déjà reportée, son chèque est reçu, ou aucune échéance ne la suit. |
| `PRONOMINAL` | La TVA du gazole ne se déduit qu'à 80 % pour un véhicule de tourisme. | La TVA du gazole n'est déductible qu'à 80 % pour un véhicule de tourisme. |
| `PRONOMINAL`, `DECRIT_INTERFACE` | …ce qui explique que le report des soldes ci-dessus ne s'équilibre pas à lui seul. | Sans le résultat, le report des soldes n'est pas équilibré. |
| `STYLE_MACHINE` | Veuillez choisir la forme juridique de votre exploitation. | Choisissez la forme juridique de votre structure. |
| `PRONOMINAL` | Un abonnement réglé par la cagnotte ne se vend pas en ligne | La boutique encaisse par carte, jamais par la cagnotte. |
| `SUJET_INVENTE` | La vente vaut 0 € mais porte un règlement de 15,83 €, corrigez la vente avant | Le client a réglé {amount} pour une vente à 0 €, <link>corrigez la vente</link> avant |
| `SUJET_INVENTE` | Sans nom choisi, vos messages portent celui de votre compte. | Le nom de votre compte sera utilisé par défaut si vous n'en indiquez pas. |
| `SUJET_INVENTE`, `DECRIT_INTERFACE` | Les membres lisent le nom de cette ferme après le vôtre sur chacun de vos messages, sauf un message anonyme. | Le nom de votre ferme sera affiché avec chacun de vos messages, sauf lorsque vous postez en anonyme. |
| `SUJET_INVENTE` | Ouvretaferme ne retrouve pas la TVA de certaines créances, et les compte pour leur montant TTC. | La TVA de certaines créances n'est pas retrouvée, et elles sont comptées pour leur montant TTC. |
| `PASSIF` | Le second adhérent peut encore être désigné après la signature. | Vous pourrez choisir le second adhérent après la signature. |
| `PASSIF` | Les souscriptions déjà signées sont servies jusqu'au terme de leur contrat. | Le producteur livre les souscriptions déjà signées jusqu'au terme de leur contrat. |
| `NOUS` | Nous proposons ce mode de règlement et appliquons cette remise sur chaque nouvelle vente de ce client, pas sur celles déjà créées. | Ces choix ne modifient pas les ventes déjà créées. |
| `NOUS` | Nous n'avons pas pu enregistrer ce message, merci de le reprendre. | Ce message n'est pas enregistré, reprenez-le. |
| `NOUS` | Quelqu'un d'autre vient de reporter cette livraison. Nous n'avons rien reporté. | Quelqu'un d'autre vient de reporter cette livraison. Votre report n'est pas enregistré. |
| `NOUS` | Nous avons enregistré l'adhésion et marqué sa cotisation payée. | L'adhésion est enregistrée, et sa cotisation marquée payée. |
| `NOUS` | Nous ne préviendrons plus le bureau des demandes par e-mail. | Le bureau ne reçoit plus les demandes par e-mail. |
| `NOUS` | Nous déduisons vos livraisons de ce jour du montant de vos contrats. | Vos livraisons de ce jour sont déduites du montant de vos contrats. |
| `NOUS` | Déposez ce que vous a remis votre cabinet, nous reprenons votre comptabilité. | Déposez ce que vous a remis votre cabinet, l'équipe de Ouvretaferme reprend votre comptabilité. |
| `NOUS` | Nous n'amortissons pas cette part. | La valeur résiduelle n'est pas amortie. |
| `NOUS` | Gardez les dates d'origine, ou contactez-nous. | Gardez les dates d'origine, ou contactez l'équipe de Ouvretaferme. |
| `STYLE_MACHINE` | La boutique de l'AMAP a bien été ouverte. | La boutique de l'AMAP est ouverte. |
| `STYLE_MACHINE` | Non défini | Aucun |
| `DECRIT_INTERFACE` | Les applications que vous autorisez à accéder aux données de la structure s'afficheront ici, avec leurs accès. (sous le titre de la liste vide) | (retirer le texte) |
| `STYLE_MACHINE` | Un montant envoyé au TPE pour la vente n°{value} attend encore sa réponse. Attendez qu'il soit payé ou annulez l'envoi. | Le paiement de la vente n°{value} est en cours sur le TPE. Attendez qu'il aboutisse ou annulez l'envoi. |
| `STYLE_MACHINE` | Confirmez-vous ne reprendre … | Ignorer les séries restant à reprendre ? |
| `TON` | Pas réglé | Non réglé |
| `TON` | Votre fiche de l'AMAP vient d'être rattachée à un autre compte. | Votre fiche de l'AMAP est maintenant rattachée à un autre compte. Contactez le bureau de l'AMAP. |
| `DEUX_POINTS` | Dotations aux amortissements, étalements de subvention, charges et produits constatés d'avance : la clôture les calcule depuis vos fiches. | Les dotations aux amortissements et aux dépréciations, ainsi que les étalements de subvention, sont calculés depuis vos fiches. |
| `DEUX_POINTS` | Les produits : 1 produit | 1 produit |
| `DEUX_POINTS` | Non adhérentes : {value} | `p()` : {value} non adhérente / {value} non adhérentes |
| `INFINITIF` | Créer une fiche à son application pour pouvoir la partager. | Créez une fiche pour pouvoir partager votre application. |
| `INFINITIF` | Utiliser la même adresse que la livraison (case à cocher) | Même adresse que la livraison |
| `ORTHO` | Le règlement de {customer} | Règlement, avec {customer} en sous-titre |
| `ORTHO` | Il manque 5 informations pour VIVEA. | `p()` : Il manque {value} information pour VIVEA. / Il manque {value} informations pour VIVEA. |
| `ORTHO` | 5.5 % | 5,5 % |
| `ORTHO` | Routes en erreur (valeur d'un filtre) | Route en erreur |
| `REGLE_DEPOT` | Hors saison — reprise en {month} | Hors saison, reprise en {month} |
| `REGLE_DEPOT` | Dupliquer la ferme | Dupliquer la structure |
| `ANGLAIS` | Task is not a harvest | Vous ne pouvez saisir une quantité récoltée que sur une intervention de récolte. |
| `ANGLAIS` | This product does not follow its stock | Activez le suivi du stock de ce produit avant de poser ou de faire varier son stock. |

### Contre-modèles

Des corrections proposées qui portent elles-mêmes un défaut, à ne pas reproduire.

| Correction proposée | Défaut |
|---|---|
| Vente payée, pas encore comptée dans le marché. Ne la refaites pas : le client a déjà payé. | `INCOMPREHENSIBLE`, `DEUX_POINTS` : refusée à la relecture, « c'est incompréhensible » |
| Votre compte garde les coordonnées que vous saisissez ici pour vos prochaines inscriptions. | `SUJET_INVENTE` : un compte ne garde rien ; le passif d'origine était admis, sans « ci-dessous » |
| Un administrateur peut l'y ajouter depuis la page des postes de caisse. | `ROLE` : nomme un tiers pour couvrir deux lecteurs ; « On ne comprend rien ». Le lien ne s'affiche qu'à qui gère, l'autre lit l'état |
| {value} distributions sont payées, dont {other} | Perd que les absences comptent comme payées : une correction garde toute l'information |
| Une correction qui remplace un « Nous … » par un autre « nous » | `NOUS` : relire la correction par les six questions |
| Les formations où vous vous inscrivez et celles de vos réseaux paraitront ici. | `DECRIT_INTERFACE` : une page vide dit l'état ou le geste, pas l'avenir de l'écran |
| Dans l'onglet Régions, la comparaison s'ouvre sur cette région. | `PRONOMINAL` : correction d'arbitre non relue ; « la comparaison part de cette région » |
| Écran à revoir. | Remarque d'écran sans condition ni geste : le codeur ne sait pas quoi changer |
