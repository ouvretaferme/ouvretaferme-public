# Tester, annexe : jouer un cas difficile

Lue quand un cas de la liste ne se joue pas simplement.

## Un refus qui annule la transaction

La méthode tourne dans une transaction que le produit n'a pas en production (`ModuleModel::openTestTransaction()`). Le `rollBack()` du produit défait ce que le produit a écrit et laisse le décor semé avant lui. Deux façons de faire :

- **Comparer l'avant et l'après.** Lire l'état une fois le décor posé, jouer le refus, puis vérifier son nom et relire le même état. Un compte attendu à zéro reste rouge si le décor en porte déjà. Modèle : `accounting/company/test/ResetRollBack.t.php`.
- **Quitter la transaction** quand une seconde connexion ou un second processus doit lire ce que le geste a validé. `outsideTestTransaction()` joue le geste seul et rouvre la transaction, `closeTestTransaction()` la ferme pour la suite de la méthode, et la classe se déclare alors par `CLOSED_BY_TEST` et dans `DECLARED_CLOSED_BY_TEST` de `framework/dev/test/TransactionSentinel.t.php`. Ce qui s'écrit ensuite reste en base : un nom unique par cas, et `tearDown()` qui retire tout ce qu'un produit fautif aurait laissé. Un tel test ne se coupe pas et ne se lance pas sous un délai, celui de l'outil qui le lance compris : `tearDown()` ne tournerait pas. Modèle : `crop/series/test/CsvImportAtomic.t.php`. Le retrait ne vise que les lignes que ce lancement a créées et celles d'un lancement tué, reconnues à leur âge ou retirées sous un verrou, et **un compteur partagé qu'il a fait avancer reste où il est** : entre sa lecture et sa remise, un autre test a pu prendre un numéro, que la remise redonnerait et que la base refuserait comme doublon. Un cas qui peut se passer de numéro sème sans, modèle `commercialisation/payment/test/PaymentStateLock.t.php`. Tout cas qui valide un numéro sur la structure, ou qui y signe une vente validée, prend le même verrou nommé, celui du trait `commercialisation/selling/test/DecorLockFixture.php`, même s'il ne juge ni la numérotation ni la chaine : il ferait sinon rougir celui qui les juge. Un règlement payé signe la vente d'un particulier : un test qui en écrit un dès `setUp()` prend le verrou là et le rend dans `tearDown()`, modèle `commercialisation/payment/test/PaymentStateLock.t.php`. Une ligne validée dont le produit lit la dernière date de la structure, comme une facture, se date du 1000-01-01, la plus ancienne date de MySQL : un autre test joué au même moment, sous une horloge figée ou sur un exercice ancien, verrait sinon la sienne refusée ou changée de jour. Modèle : `createInvoice()` dans `commercialisation/payment/test/PaymentStateLock.t.php`.
- **Jouer un second processus** par `$this->startLime($code)`, ou `startProgram()` pour un autre programme, jamais par `proc_open()`. `readLine()` en lit une ligne pendant qu'il tourne, `finish()` attend sa fin et rend son code et ses sorties, `stop()` l'arrête. Pour une course, il écrit d'abord son `CONNECTION_ID()`, et `waitBlockedQuery($m, $connection)` rend la requête où MySQL dit qu'il attend un verrou de ligne : une durée lue dans `PROCESSLIST` prendrait une requête lente pour une requête bloquée. Modèle : `commercialisation/shop/test/PaymentSucceededLock.t.php`. Contrôle : `DynamicCallSentinel`.

Un point de reprise garde les verrous et l'instantané de la transaction : un verrou que le produit rend par son `rollBack()` en production reste tenu ici jusqu'à la fin de la méthode.

Le cas est bon quand il rougit sur le produit fautif **et** passe au vert sous un correctif d'essai. Un cas rouge des deux côtés ne garde rien.

## Une panne au milieu du geste

Choisir une donnée que l'écriture refuse et que l'analyse laisse passer : un doublon que seule la base voit, une borne contrôlée au second élément, un état changé entre l'affichage et l'envoi. Celle que la base seule sait rendre se joue par un déclencheur, posé et retiré par le trait `base/structure/test/TriggerFixture.php`, jamais à la main : l'instruction attendrait sans limite une table qu'un autre test tient, et les requêtes de la dev sur cette table derrière elle. Modèle : `commercialisation/selling/test/MarketDeviceAtomic.t.php`.

## Une marge sous un plafond

Une lecture qui passe près d'un plafond de mémoire ou de délai ne prouve aucune marge : sous le seuil, une même lecture passe une fois et échoue la suivante. Lire sous deux fractions du plafond, trop écartées pour tomber toutes deux dans cette bande, modèle `testMemoryLeavesMargin()` dans `accounting/invoicing/test/FacturxRead.t.php`. Une limite réglée sur la machine change d'un poste à l'autre : le test la pose lui-même et la rend ensuite, modèle `playWithImageLimits()` dans `accounting/proof/test/ProofFixture.t.php`.

## Un avertissement que le test provoque

Il se déclare avant le geste, par `$this->expectWarning('<début exact du texte>')`, dans la méthode de test et non dans `setUp()`. Le lanceur le tait jusqu'à la fin de la méthode, compte tous les autres, et fait échouer le cas s'il ne se lève pas. Un `set_error_handler()` reste juste pour recueillir un avertissement que le test juge ensuite, ou pour le lever en exception. L'e-mail que le réseau fermé refuse se déclare par `expectRefusedMail()` (`base/mail/test/RefusedMailFixture.php`), qui lit le nom du fournisseur en service.

## Une tâche de fond

Sous la transaction du test, `QueueLib::run()` croit que le consommateur a laissé la sienne ouverte et compte la tâche en échec. Servir la tâche par son consommateur, `\queue\QueueLib::getConsumer($action)($eTask)` (`framework/queue/lib/Queue.l.php:124`), dans l'état du cron : `\Database::setPackages()` avec les seuls packages de la configuration, `\structure\Structure::resetConnected()`, `\ModuleModel::resetDatabases()` et `\user\ConnectionLib::setOnline(new \user\User())`. Tout se remet en place dans un `finally`. Un droit ou un package qui dépend de la personne connectée lâche dans cet état, et c'est ce que le cas doit voir.

## Une classe d'appui

Le lanceur ne charge que le `.t.php` du test joué, et n'y joue que la classe qui porte son nom : une classe d'appui déclarée dans un autre `.t.php` n'est jamais chargée, et le test lève « Class … not found ». Une classe de test par fichier, et l'appui dans un `.php` sans `.t`, chargé en tête par `require_once __DIR__.'/<Nom>.php'`. Modèle : `PageReplayFixture.php`, chargé par `base/structure/test/AttackBenchSentinel.t.php`.

## Un rôle, deux structures

Chaque rôle se joue par un membre du décor qui le tient. Après un changement de rôle ou d'appartenance écrit par le test, `\structure\MemberLib::clearCache()` (`base/structure/lib/Member.l.php:406`).

## Les lignes communes du décor

Une ligne commune du décor (réglage d'une structure, visite d'un membre) s'écrit le moins possible : d'autres tests la lisent au même moment, et deux écritures se bloquent.

- **Un test qui écrit plusieurs de ces lignes prend d'abord les réglages de la structure**, par `\structure\FixtureLib::lockRegimeRows()`, en `setUp()` ou en tête de la méthode, avant un client, une vente, une fonctionnalité, une connexion de paiement ou une famille de produits : créer un client ou une vente prend déjà le compteur de la configuration des ventes. Pris dans le même ordre, deux tests s'attendent ; dans un ordre propre à chaque cas, ils s'interbloquent. `AccountingTest` le fait pour les tests qui en héritent. Modèle : `setUp()` dans `commercialisation/selling/test/ProductEvent.t.php`. Une aide appelée au milieu d'un cas prend le compteur seul : son appelant le tient peut-être déjà, et la configuration de la structure passerait après lui. Modèle : `linkManual()` dans `connector/stripe/test/StripeFixture.t.php`.
- Un interblocage qui revient d'un passage à l'autre se cherche dans l'ordre des écritures de sa méthode, avant d'accuser le test qui tournait en face.
- **Un calcul long se joue avant de prendre ces lignes**, ou sur une structure que le test sème : elles se tiennent jusqu'à la fin de la méthode, et les autres tests de la structure attendent.
- **Un test ne lit que les pièces qu'il a créées.** Un test à deux connexions valide les siennes en base, sur la même structure, le temps de son cas : une liste que le produit rend pour toute la structure (ce que propose une clôture, les ventes d'une période) les porte alors aussi. Retrouver sa pièce par son identifiant avant de la cocher, de la compter ou de l'additionner, modèle `getCandidate()` dans `accounting/financialYear/test/ClosingAccrualCash.t.php`. Un cas qui juge la liste entière se joue sur une structure qu'il sème.

## Un rouge qui redevient vert

Un second lancement vert ne dit pas ce qui avait fait rougir le premier, et le rouge reviendra chez quelqu'un d'autre.

- **Lire le premier refus en entier.** Une pièce, un montant ou une date que le cas n'a pas posés viennent d'ailleurs.
- **Chercher ce qui tournait à côté.** `dev/test:lock` dit les passes en cours. Peuvent valider en base les tests qui ne descendent pas de `TransactionTest`, et ceux qui appellent `outsideTestTransaction()` ou `closeTestTransaction()`.
- **Alterner les passes du cas rouge**, trois au moins de chaque : seul, puis pendant que le test soupçonné se relance en boucle. Rouge à côté de lui et jamais sans lui, c'est lui, même si une passe à côté de lui reste verte : ses lignes ne restent en base que le temps de son cas. Rouge aussi sans lui, chercher dans le cas une heure, un tirage au hasard ou une lecture sans tri.
- **Une cause qui reste inconnue se dit dans le rendu**, avec le message du rouge : ce test ne compte pas parmi les verts.

## Lire une réponse

- L'adresse d'une redirection, le message d'un rechargement et les données d'une vue se lisent sur l'action levée ; une vue se rend par `getView()` (`framework/core/Test.php`).
- Le HTML d'une page rejouée : données lues sur la `ViewAction`, puis la vue rendue par `getView()` et son gabarit, modèle `checkBody()` dans `accounting/bank/test/ReconciliationInvoicingSold.t.php`.
- La raison d'un refus `NotAction` : `getRefusedText()` (`base/structure/test/PageReplayFixture.php:397`).
- Un fichier reçu par une page se pose par `\Upload::simulate()`. Celui que le produit dépose par `\storage\DriverLib` dans la transaction d'un `TransactionTest` part avec elle ; ce qu'écrivent un second processus ou un `file_put_contents()`, le test le retire.
- La recherche plein texte ne voit pas une ligne créée dans la transaction du test : emprunter un élément du décor permanent.
- Redis est hors transaction : ne lire et n'effacer que les clés du décor.

## Lire une contre-épreuve

- Lire **quel** cas rougit. Une faute attrapée par un autre cas que celui qu'elle vise laisse le premier sans preuve.

