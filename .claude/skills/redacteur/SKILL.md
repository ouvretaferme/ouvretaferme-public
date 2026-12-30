---
name: redacteur
description: Règles de rédaction d'un texte que lit une personne qui utilise le logiciel (texte d'un écran, libellé, bouton ou message, news du blog, article d'aide à la comptabilité, section de /doc/) : ce que le texte doit dire, ce qu'il peut affirmer au regard du code, le ton, la forme des phrases, et la relecture d'un texte d'écran chaîne par chaîne, avec un verdict « sain » ou « fautif », son code de défaut et sa correction. Chargé par les skills news et article, et à invoquer avant d'écrire, de relire ou de corriger un tel texte (/redacteur [texte ou fichier]).
---

# Rédiger pour l'utilisateur

Un texte du produit s'adresse à une personne qui se sert du logiciel pour tenir sa structure. Elle
le lit pour savoir ce qu'elle peut faire, ce qu'elle obtient, où, et à quelle condition. Chaque
phrase qui ne lui sert pas à cela lui coûte de la lecture.

Ce skill porte ce qui vaut pour tous ces textes.
Les règles de `CLAUDE.md`, « Rédaction », s'appliquent avant celles-ci et ne sont pas
recopiées ici.

Un texte d'écran (libellé, bouton, titre, message, encart, confirmation, page vide) se relit chaîne
par chaîne par la procédure de `relecture.md`, à côté de ce fichier, lue en entier avant de relire,
de corriger ou d'écrire un lot de tels textes : les six questions dans leur ordre, ce qui n'est pas
un défaut, le verdict `sain`, `fautif · CODE[, CODE] · correction` ou `ecran` quand le code doit changer, la façon de corriger et les
paires corrigées. Les règles qu'elle applique sont ici, une fois.

## Ce que le texte doit dire

- **Une chose que la personne doit comprendre : un geste qu'elle peut faire, ou l'état de ce
  qu'elle regarde.** Avant d'écrire ou de juger un texte, on nomme cette chose en quelques mots, et
  qui lit (producteur, adhérent, bureau, client, réseau). Un texte dont on ne peut pas la nommer se
  retire, sans retirer la fonction qu'il accompagne.
- **La vue d'ensemble, pas le micro-détail.** Le texte dit ce que la chose représente dans le
  travail de qui lit : ce qu'elle change, pour qui, et ce qui suit. Il ne liste pas des conditions,
  des « sauf », des cas limites, des bornes « de {min} à {max} » ou deux dates là où un mot courant
  suffit (« environ {value} par échéance », « demain matin »). Une borne de saisie qui vient d'une
  règle métier s'écrit (un délai de 1 à 30 jours), celle du type d'une colonne jamais (« de 0 à 255
  jours »). Réduire une énumération ne la ferme pas : « par exemple » ou le nom de la catégorie,
  sinon la liste devient fausse pour les cas sortis. Le détail utile dans un cas rare sort
  du texte, ou va sur l'écran qui sert ce cas. Une cellule, une tuile ou une étiquette dit l'état
  en un ou deux mots (« à régler »), sans redire le montant ou l'objet qu'elle porte déjà. Une
  possibilité hors du produit (saisir la justice) n'entre pas dans un texte d'écran. Une règle qui
  énumère passe en liste (« Montrez » / « Ne montrez pas »), pas en phrase à « ni … ni … ». Une page d'entrée tient en une idée par phrase, sans
  liste d'options : « Échangez dans des salons thématiques et suivez ceux qui vous intéressent »,
  pas « Posez vos questions dans les salons, par thème ou par production, et répondez à celles des
  autres ».
- **Ce que le geste demande ne manque pas.** Un nombre porte sa légende et son unité (« 32 % »,
  « caisses de 12 kg »), un bouton nomme le geste précis qu'il fait (« + Récolté », pas « + Fait »), une
  confirmation la conséquence et qui est prévenu, un message de blocage le geste qui le lève, une
  page vide le geste suivant. Ce n'est pas du micro-détail : le micro-détail ne sert que dans un cas
  rare, le manque empêche d'agir ou de lire l'état dans le cas courant.
- **Ce qui n'apprend rien se retire** : un titre qui redit l'onglet, un surtitre, une phrase
  d'introduction, une astuce, « Vue » ou « Il y a » devant ce qui se lit sans, une phrase qui redit
  le libellé ou la valeur voisine. Retirer est la correction la plus fréquente d'un texte d'écran.
  Un titre qui redit l'onglet se juge aussi au téléphone : s'il y est le seul repère quand les
  onglets sont repliés, il reste.
- **Cela vaut mot par mot pour un texte court** : libellé, titre, bouton, option, placeholder,
  étiquette, aide de champ. Chaque mot que son contexte donne déjà (le titre du panneau, l'onglet,
  l'objet de la page, l'en-tête de colonne, le libellé voisin, les valeurs de la liste) se retire,
  et le texte entier quand tout est donné. « Numéro de TVA » dans la fiche d'un client, pas « Numéro
  de TVA intracommunautaire » ; « Particulier » parmi les types de client, pas « Client
  particulier » ; « Accueil », pas « Accueil de Ouvretaferme » ; ni « AMAP » en tête de l'espace
  d'une AMAP. Le placeholder d'une recherche dit ce qu'on peut taper (« Nom, catégorie… »), jamais
  « Chercher » seul ni « Chercher une espèce » au-dessus d'une liste d'espèces. Une aide de champ ne
  redit pas le libellé ni l'évident, et dit court ce que vaut le champ vide (« Vide, sans limite. »).
  Une contrainte que le formulaire impose de lui-même (une photo par jour) ne s'annonce pas.
- **Une page vide dit l'état ou le geste, pas l'avenir de l'écran.** « Aucune série cette
  année », ou le geste qui remplit la liste ; jamais « s'afficheront ici », « paraitront ici » ni
  « seront listés ici », qui décrivent l'écran et vont souvent avec un pronominal.
- **Un message de blocage ou une page vide donne le geste qui lève le blocage**, pas le mécanisme
  qui l'a produit : « Choisissez une ferme pour pouvoir poster un instantané », pas « Un instantané
  part de la ferme que vous affichez, et vous n'en affichez aucune ». Quand plusieurs gestes lèvent
  le blocage, le texte pousse celui qu'on attend d'abord de la personne (connecter son compte
  bancaire avant d'importer un relevé). Une erreur sous un champ qui donne la valeur admise (« ne
  couvre que 3 distributions ») vaut geste. Quand le geste est hors de la main de qui lit, le texte
  dit l'état (« Le TPE a besoin du réseau »), sans mécanique ; si seul ce lecteur voit la chaîne, il
  peut nommer le rôle qui lève le blocage (« Seul un utilisateur qui gère la comptabilité
  peut… »). Hors blocage non plus, le texte
  n'explique pas comment le logiciel raisonne.
- **Un texte de l'écran ne décrit pas l'interface.** Un encart, une aide, un libellé ou un message
  ne dit pas ce qu'un geste ajoute au menu, où se trouve une page, ce que montre un autre écran, sur
  quoi cliquer ensuite, ni une position (« à droite », « ci-dessous ») : l'interface le montre
  elle-même, et la phrase qui le dit vieillit au premier déplacement sans que rien le signale. Il dit
  ce qu'est la chose et la règle métier que l'écran ne peut pas montrer. « Le contenu d'un panier
  change à chaque livraison » reste ; « Votre premier panier ajoute la page Paniers au menu, où vous
  composez chaque livraison » se retire. Quand le geste suivant ne se trouve pas sans la phrase,
  c'est l'écran qui se refait (`.claude/rules/code.md`, « CSS et maquettes »). Un lien vers
  l'endroit où le geste se fait n'est pas une description (« depuis la <link>page des postes de
  caisse</link> ») ; un nom de page ou une position sans lien en est une. Restent permis aussi le
  « ici » d'une aide qui désigne son propre champ, le libellé cité du geste dont dépend une
  conséquence à connaitre, le bouton qui lève un refus quand c'est le seul geste possible, et, sur
  une page publique lue sans compte, le nom d'une section des paramètres, faute de lien possible.
  Pas de sentinelle :
  ce qui sépare une règle métier d'une description d'écran est le sens, pas la forme. Dans un
  fichier exporté qui se lit d'un bout à l'autre (archive, CSV), « ci-dessous » désigne la suite du
  fichier et n'en est pas une.

## Ce que le texte peut affirmer

- **Ce que fait le code, et rien d'autre.** Un texte d'écran se juge avec le code qui l'affiche :
  la condition sous laquelle il paraît, la donnée qu'il cite, ce que fait le geste qu'il propose.
  Chaque affirmation (date, condition, destinataire, conséquence, nom de la chose, unité) se vérifie
  là avant de partir, avec le `fichier:ligne` qui la fonde gardé pour la relecture. Le texte faux et
  l'information manquante sont les défauts les plus fréquents des textes d'écran, et aucune forme ne
  les trahit : une relecture qui ne lit que la chaîne passe à côté. Quand la spécification et le code divergent, le texte dit ce que
  fait le code, et l'écart se signale à qui tient la spécification. Une absence se prouve plus
  largement qu'une présence : un réglage dit « sans effet », une option dite inutilisée, se juge
  sur tous les lecteurs de sa colonne (`git grep -n "<propriété>"`), pas sur le seul écran qui
  l'affiche.
- **Un geste conseillé se joue avant d'être écrit**, dans le vrai formulaire, jusqu'à son résultat, dans
  chacun des cas où la phrase s'affiche (chaque tenue comptable, chaque rôle), et avant toute
  relecture. Lire le code ne suffit pas : il ne montre ni un refus de l'étape suivante, ni une valeur
  que le formulaire ajoute seul, et une relecture d'une phrase jamais jouée se refait en entier.
- **Juste pour chaque personne qui la lit.** Le lecteur d'une chaîne se lit dans le code qui
  choisit à qui elle s'affiche (le droit, la condition, la méthode qui trie les refus), il ne se
  suppose pas. Une chaîne que lisent deux rôles et qui n'est juste que pour l'un se sépare par
  rôle, et quand un seul peut agir, le geste (lien, bouton) ne s'affiche qu'à lui, l'autre lisant un
  état. On n'écrit pas la phrase qui couvre tout le monde en nommant un tiers (« Un
  administrateur peut l'y ajouter depuis la page des postes de caisse ») : « On ne comprend rien ».
  C'est l'écran qui change, pas la phrase qui s'allonge. Quand retirer le geste laisse l'autre lecteur devant un bloc vide, la
  correction écrit aussi son texte d'état (« Le remboursement n'est pas encore indiqué comme
  reçu », pour qui consulte sans pouvoir l'indiquer).
- **Une règle fiscale ou un chiffre qui peut changer** se relit sur sa source.
  Une mention que la loi impose garde les termes de son texte, et ce qu'elle impose de dire reste,
  jusqu'à l'emplacement d'un bouton qu'elle exige : seule la forme de ce qui l'entoure se juge
  par ce skill.
- **Un avantage ne s'annonce que si le code le donne** à qui remplit la condition. Un service que
  l'équipe rend à la main, ou que rien dans le produit ne garantit (un salon réservé aux abonnés),
  ne figure pas dans une offre ni dans un écran.
- **Aucun chiffre d'usage** (nombre de structures, d'utilisateurs) qui ne vienne d'une mesure en
  production.
- **Le pourquoi d'abord, l'interface par une capture.** Une aide ou une news dit à quoi sert
  l'outil, quand s'en servir et comment lire ce qu'il rend ; ce qui est à l'écran se montre par une
  capture recadrée, prise sur une structure de décor sans donnée réelle, et ne se décrit pas en
  prose. Une aide ne nomme un geste que s'il ne se voit pas sur la capture et qu'on en a besoin pour
  obtenir le résultat. Une interface qu'il faut décrire pas à pas est une interface à revoir, pas un
  texte à allonger.
- **Ce qui disparaît ou change d'endroit se dit**, dans une news ou une aide de `/doc/`, en une
  phrase factuelle, là où le lecteur le cherchera.
- **La documentation et les erreurs de l'API suivent les mêmes règles de forme que l'écran**,
  même lues par le seul développeur d'un client.
- **Ni le code ni le chantier** : pas de lot, de décision, de test, de nom de classe ou de
  propriété, pas de message d'erreur du cadriciel ou de l'API resté en anglais devant l'utilisateur.

## Le ton

- **« Vous » pour qui lit, et l'interface ne parle pas au nom de Ouvretaferme.** Un écran, un
  libellé, un message ou un e-mail que le produit envoie n'a pas de « nous » qui désigne l'équipe :
  la personne qui le reçoit, souvent l'adhérent ou le client d'une structure, ne sait pas qui parle.
  Le « nous » d'une structure qui parle à ses clients reste (« Aucun producteur ne nous livre », sur
  le site d'une AMAP). Une news ou un article signés par l'équipe gardent leur « nous ». Le sujet
  devient la personne qui agit, ou un état (plus bas, « La forme des phrases »), et l'équipe se
  nomme quand elle agit vraiment, sauf dans une page d'aide, qui ne renvoie jamais vers
  elle. La personne qui lit ne se
  nomme pas à la troisième personne (« le déclarant », « l'adhérent ») dans un texte qui lui
  parle. Un rôle s'écrit par une tournure sans genre (« la personne référente », « l'équipe »),
  jamais par un point médian (« référent·e »), y compris dans un export.
- **Factuel et sobre.** Chaque phrase dit ce que la personne fait ou ce qu'elle obtient. Pas
  d'adjectif qui vend (« puissant », « simple », « intuitif »), pas de point d'exclamation, pas de
  promesse commerciale : un comparatif qui vante (« plus simple »), « en quelques clics »,
  « seulement », « exactement » ou « 100 % » en sont une, à qui que le texte s'adresse. N'annoncez pas dans un écran une fonction qui n'existe pas encore. Dire quand un résultat sera là n'en est pas une.
- **Fluide, naturel et direct.** Le texte se dit comme une personne le dirait à une autre, du point
  de vue de qui lit et non de ce que fait la machine : « Votre archive sera prête demain matin, avec un
  e-mail pour vous prévenir. », pas « Elle sera préparée dans la nuit du 02/12 au 03/12, et un e-mail
  vous préviendra. » : l'e-mail qui prévient est le défaut, « un e-mail pour vous prévenir » ne
  l'est pas. Des mots courants plutôt que la précision technique, un sujet qui agit plutôt
  qu'un objet qui attend ou prévient, un état plutôt qu'une formule administrative (« La boutique
  est ouverte », pas « a bien été ouverte » ; « Ignorer les séries restant à reprendre ? », pas
  « Confirmez-vous ne reprendre… »), une idée par phrase. Les règles de forme de ce skill et de
  `CLAUDE.md` écartent des tournures, elles ne justifient pas une phrase contournée : quand les
  respecter rend la phrase raide, on la réécrit autrement. Contrôle avant de rendre : chaque phrase
  relue à voix haute, et celle qu'on ne dirait pas telle quelle à quelqu'un se réécrit.
- **Le bouton, le libellé et la phrase n'ont pas la même forme.** Un bouton ou un lien dit son
  geste à l'infinitif avec son objet (« Télécharger un relevé »), ou par le mot court qui le nomme
  (« + Récolté »), ou, dans un menu ou un badge, par l'état qu'il donne (« Vente annulée »). Le
  libellé d'une case, d'une colonne ou d'une rubrique est un nom, sans verbe
  (« Même adresse que la livraison », « À assoler »), et un libellé d'état dit l'état (« TVA
  appliquée », pas « Application de la TVA »). Un libellé de champ qui forme une phrase avec ses
  valeurs (« La livraison d'une absence est » suivi de « reportée », « déduite ») est admis. Une
  phrase qui demande d'agir s'écrit à l'impératif et au « vous » : « Créez une fiche
  pour pouvoir partager votre application », jamais à l'infinitif avec un « son », ni « Veuillez »,
  ni « merci de » (« Merci d'indiquer votre adresse » devient « Indiquez votre adresse »), ni
  « est à » suivi d'un infinitif quand c'est le lecteur qui agit (« La facture est à envoyer »
  devient « Envoyez la facture »), tournure admise dans un libellé d'état (« À classer »). Le
  geste nomme le contrôle tel qu'il est : « Choisissez Oui » pour un choix oui ou non, pas
  « Cochez ».
- **Un texte court se comprend seul, à sa place.** Ni bouton « OK », « Valider » ou « Oui » quand
  son geste a un verbe : il dit ce geste (« Ajouter », « Enregistrer », « Je m'engage »). Dans un
  parcours, le bouton nomme l'étape suivante quand elle a un nom, et « Continuer » ne reste que si
  elle n'en a pas. Une confirmation pose le geste en question avec le libellé de son bouton
  (« Supprimer cet article de la vente ? »), jamais « Continuer ? » ni « Voulez-vous continuer ? ».
  La description d'un type de notification dit au présent ce qui la déclenche, sans impératif. Une
  option vide dit ce qu'elle fait (« Ne pas afficher de ferme », pas « Aucune ») ; une valeur absente
  s'affiche « Aucun », jamais « Non défini », et une option de date sans jour dit « Sans jour ».
  Une pastille qui fait couple avec son contraire dit « Non » suivi de l'état (« Non envoyé »,
  « Non publiée »), comme « Non réglé ». Un lien dit ce qu'il ouvre (« Voir la page
  officielle »), pas une adresse ; un titre de liste dit ce qu'elle contient. Le contrôle : sans le
  reste de l'écran, sait-on ce que fait ce bouton, ce que vaut cette option, ce que montre ce bloc ?
  Un mot générique (« Unité », « À venir », « Actualités », « Lire la documentation ») échoue quand
  un mot précis existe.
- **Les mots de la personne, pas ceux du code ni de l'écran.** Une chose se nomme comme le produit la
  nomme ailleurs pour elle (« justificatif », pas « document » ; « e-mail », jamais « courriel »),
  et le lexique du domaine le tient. Le mot dépend aussi de qui
  lit : en AMAP, « distribution » pour l'adhérent (« Tout en distribution »), « livraison » admise
  chez le producteur et le bureau pour le geste du producteur (« Garder "livraison" »), « panier »
  pour ce qui se compte ou se reçoit. Une ligne `confirmé` du lexique oblige dans sa portée, un mot
  qu'elle donne n'est jamais du jargon, et elle tranche entre deux relectures qui se contredisent
  (« suivre » pour un référent, refusé par la ligne `amap\Referent`) ; une ligne `à confirmer`
  éclaire, elle ne rend pas un texte fautif. Une page se nomme par le titre que
  le produit lui donne (« page de profil », pas « page de membre »), un format de fichier par son
  nom courant (« Format TXT », « Format CSV »), sauf quand la loi le nomme. Un compte se dit dans
  l'unité qu'elle reconnaît (un nombre de pages, pas de modules), un libellé abstrait se remplace par
  ce qu'elle voit (« En € par espèce sur l'année », pas « Part de la valeur, par espèce »).
- **Un mot, une chose.** Le même mot ne désigne pas deux choses du même écran, le même geste ne
  porte pas deux libellés, et un libellé déjà en usage ailleurs pour la même chose se reprend tel
  quel (`git grep` sur les chaînes du dépôt, hors du package compris). Un objet garde le même nom
  sur tous les écrans qui le montrent, ceux de l'équipe comme ceux de la structure ; entre deux
  noms, le mot français l'emporte, sauf s'il désigne déjà autre chose dans le produit. L'article défini suppose une chose unique
  (« Télécharger un relevé » quand il y en a plusieurs), un pronom n'a qu'un antécédent possible.

## La forme des phrases

- **Le sujet de la phrase se choisit dans cet ordre : le geste de la personne qui lit, une personne
  réelle, sinon le passif ou un état.** « Choisissez une ferme… », « Le bureau reçoit les
  demandes », puis « Le nom de votre compte sera utilisé par défaut ». Le passif ou l'état sont
  donc admis quand aucune personne réelle ne fait le geste, et fautifs quand une personne réelle le
  fait et que la phrase la tait (« Le second adhérent peut encore être désigné » devient « Vous
  pourrez choisir le second adhérent »). Le passif est donc juste pour un refus que personne ne
  peut lever, quand la personne qui a agi est inconnue (« Un poste de caisse vient d'être ouvert sur
  ce marché »), et quand le seul actif possible aurait une chose pour sujet (« Vos livraisons de ce
  jour sont déduites du montant de vos contrats »). Une structure qui agit par ses membres (l'AMAP,
  le bureau, le réseau) est une personne réelle pour un geste qu'elle fait (« Nommer l'AMAP :
  oui »), pas pour un verbe de personne pris pour un état (« L'AMAP garde 2 places »). Jamais un sujet inventé
  pour éviter le passif, une chose ou le logiciel qui fait un geste de personne : « Vos messages portent ce nom », « Votre
  compte garde vos coordonnées », « Ouvretaferme ouvre le panneau ». Un tel détour décrit souvent
  l'interface en prime : « Les membres lisent le nom de cette ferme après le vôtre sur chacun de vos
  messages, sauf un message anonyme » devient « Le nom de votre ferme sera affiché avec chacun de
  vos messages, sauf lorsque vous postez en anonyme », un passif sans position à l'écran. Le contrôle : le sujet peut-il faire, en vrai, ce que dit le verbe ? Une telle
  phrase passe toutes les règles de forme et personne ne la dirait. Un verbe d'événement (arriver, partir, changer, expirer, échouer) a une chose pour
  sujet sans qu'elle soit inventée ; « porter », « garder », « lire » n'en ont pas, sauf dans les
  tournures figées où la chose ne fait aucun geste (« porter un nom », « porter une marque »,
  « porter sur un jour »). Le logiciel n'est jamais sujet d'un geste, même pour une tâche qu'il fait
  seul : elle se dit par son résultat ou au passif (« Les écritures sont créées
  automatiquement »). « Dans Ouvretaferme », « sur Ouvretaferme » et « Ouvretaferme ne fournit
  pas encore … », qui dit ce que le produit n'offre pas, restent. « Attendre »
  est admis quand la chose attend la personne qui lit (« Un panier vous attend »), fautif quand
  elle attend un traitement (« Ce débit attend encore sa confirmation »). Ni « nous » dans une interface (plus haut, « Le ton »), ni pronominal à sens
  passif (« il se calcule »), qui reste quand le verbe est réellement réfléchi (« s'inscrire »).
  « S'affiche » se remplace par l'état (« Aucune série cette année ») ou par un verbe dont le sujet
  agit, pas par « apparait ».
  Contrôle, pour les textes de `s()`, `p()` et des JS : `WritingSentinel` relève le pronominal, en
  cliquet sur l'existant, dont `PRONOMINAL_ALLOWED` tient les verbes admis ; aucun test ne relève
  le sujet inventé ni le passif qui tait une personne, qui se jugent au sens. Avant de rendre,
  relevé à faire sur le fichier, puis chaque ligne lue au sens, sujet compris :
  `grep -nE " se [a-zéèê]+(e|ent|it|ient)\b| s'[a-zéèê]+(e|ent|it|ient)\b|\bport(e|ent)\b" <fichier>`
- **Pas de tournure « sujet : ce qui lui arrive »**, ni dans une chaîne de `s()`/`p()`, ni dans un
  `' : '` que le PHP intercale entre deux morceaux. Comme le tiret cadratin, c'est un tic d'IA, pas
  l'écriture du logiciel. On écrit
  une vraie phrase (« Anatole Roy ne voit plus ce que le groupe partage »), ou une construction
  graphique qui porte le lien sans le dire : le libellé au-dessus de sa valeur, deux colonnes d'un
  tableau, un avant barré suivi de l'après, ou la valeur avec son nom (« {value} non adhérentes »,
  pas « Non adhérentes : {value} »). Pas de sentinelle : ce qui sépare la tournure fautive d'un
  deux-points de phrase (« Conservez chaque auto-facture reçue : c'est votre pièce ») est le sens,
  pas la forme. Sur un ticket ou un document imprimé, « Numéro de TVA : … » est la forme d'un
  champ, saine. Ne pas redresser l'existant en passant, le retirer sur une ligne qu'on réécrit.
- **Une chaîne à variable s'accorde avec toutes ses valeurs.** Jamais « de », « le » ou « la »
  devant un nom en variable qui peut commencer par une voyelle (« il faut l'élision devant une
  voyelle ») : le nom passe derrière un nom commun (« du producteur {producer} »), en sous-titre,
  ou, dans un titre, derrière le séparateur déjà en usage (« {tab} · {amap} »). Un nom en variable
  sans genre fixe (une région, une structure) ne commande aucun accord : la phrase se tourne
  autour, ou le nom passe en libellé au-dessus de sa valeur (chaque région au-dessus de son prix
  moyen, pas « Grand Est est plus chère que France »).
  `Notice::elides()` (`community/forum/ui/Notice.u.php`) reste propre au forum : tant qu'elle n'en
  sort pas, on ne la recopie pas.
  La marque garde son « de Ouvretaferme ». Le nombre passe par `p()` quand il
  varie, une décimale s'écrit avec une virgule (« 5,5 % »). Le nom d'un type, d'une catégorie ou
  d'une unité, dans un filtre ou une liste de choix, s'écrit au singulier (« Route en erreur »,
  « Balayage »).
- **Jamais de « î »** : « boite », pas « boîte ».
- **Un libellé de l'écran se cite entre guillemets, tel qu'il s'affiche**, quand une aide ou une news
  le nomme : bouton, page, onglet, menu, filtre. Le gras reste à ce que le texte répond, sinon les noms de
  boutons s'y fondent, et il se perd dans une case de tableau. Un libellé dit ce qu'on obtient, il ne sert pas
  à enchainer des gestes.

## Relire avant l'utilisateur

Un relecteur neuf passe avant l'utilisateur. Il reçoit l'adresse du texte et ce skill, jamais le
récit de la fonctionnalité, et rend la liste des phrases à reprendre, chacune avec son verdict de
`relecture.md`. Celui qui a écrit le texte a le code en tête et lit ce qu'il a voulu dire.
