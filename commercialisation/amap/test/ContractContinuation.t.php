<?php
namespace amap;

/**
 * La reconduction par l'adhérent : quand le producteur publie la copie d'un contrat
 * (`ContractLib::duplicate()`), l'adhérent qui avait signé l'original la reprend lui-même depuis
 * « Mes contrats », ou répond qu'il ne la reprend pas.
 *
 * Ce qui s'y prouve :
 * 1. la copie désigne son original, et perd ce lien quand l'original est supprimé ;
 * 2. le bloc de la saison classe chaque copie : à reprendre, pas encore publiée, écartée avec sa
 *    raison, déjà reprise, déclinée ; une fiche sans saison précédente n'a pas de bloc ;
 * 3. le formulaire de la copie s'ouvre rempli d'après la saison passée, formule comprise, et la
 *    formule reste à choisir parmi celles de la copie (Q3) ; la commande par date reprend la
 *    dernière commande sur chaque date (Q2) ; le règlement particulier suit l'adhérent (Q4) ;
 * 4. un brouillon décliné ne compte nulle part : ni dans la grille du contrat, ni dans ses
 *    souscriptions à signer, ni dans les contrats en cours de l'adhérent, ni sur la feuille ;
 * 5. un identifiant forgé ne répond pour rien et n'écrit rien, et un `renewedFrom` posté est
 *    remplacé par la valeur que le serveur dérive ;
 * 6. deux réponses qui se croisent, refus contre refus ou refus contre invitation du producteur,
 *    dans les deux ordres, n'écrivent qu'une ligne, le refus qui n'écrit rien le dit, et le refus
 *    attend le verrou du contrat ;
 * 7. l'e-mail de la saison ne part qu'une fois, et la copie ne se note annoncée qu'avec au moins un
 *    destinataire ; il ne part qu'à une copie ouverte, à sa publication ou au geste qui la rouvre, et
 *    une copie fermée puis rouverte ne l'envoie pas deux fois ; « Publier » dit combien le recevront ;
 * 8. deux souscriptions signées sur l'original : la plus récente est reprise ;
 * 9. l'envoi groupé (`doSubscribeSelection`) reprend chaque copie sur la souscription de l'adhérent,
 *    quel que soit le `renewedFrom` posté ;
 * 10. un refus après la souscription de la copie n'écrit rien, et le dit (`continuation.answered`) ;
 * 11. la vente d'un producteur qui n'accueille plus de ligne écarte la copie de ce producteur, et
 *     d'aucun autre, la fiche sans compte retrouvant la sienne chez lui ;
 * 12. la ligne à reprendre annonce le prix et le montant que la carte « En cours », ou le formulaire
 *     d'une commande par date, porteront ;
 * 13. une copie n'est une suite que si elle commence après la dernière date de l'original : sur les
 *     mêmes dates, c'est un contrat de plus, sans e-mail, sans ligne à reprendre et sans adhérent
 *     attendu ;
 * 14. l'adhérent qui n'a rien répondu se relance depuis la copie, sauf quand tous ses produits sont
 *     désactivés : sa ligne le dit.
 *
 * Aucun e-mail n'atteint personne : les fiches du décor sont en example.org, et `SendLib::send()`
 * rend la main en dev pour une adresse hors de `MailSetting::$devSendOnly`.
 *
 * Décor : celui de `SubscriptionFixtureTest`. L'original est le contrat de la scène, signé par
 * Alice, dont la fiche est reliée au compte que les écrans de l'adhérent connectent. La copie couvre
 * les mêmes distributions, à venir, et l'original recule à la saison passée une fois signé et copié
 * (`copy()`). La course de verrou joue sur le décor semé pour elle (`seedRace()`).
 *
 * Lancement : dev/test package=amap file=ContractContinuation
 */
class ContractContinuationTest extends SubscriptionFixtureTest {

	public function init(): void {

		parent::init();

		$this->seedRace();

	}

	public function testTheCopyKnowsItsOriginalUntilItIsDeleted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , , , $eContractCopy] = $this->continuationScene();

		$this->assertEquals($eContract['id'], $eContractCopy['duplicatedFrom']['id'], 'la copie ne désigne pas son original');

		// Une copie de la copie, toutes deux en brouillon : la première se supprime.
		$eContractSecond = $this->copy($eContract, open: FALSE);
		$eContractThird = $this->copy($eContractSecond, open: FALSE);

		$this->assertEquals($eContractSecond['id'], $eContractThird['duplicatedFrom']['id'], 'la copie d\'une copie ne désigne pas la sienne');

		ContractLib::delete($eContractSecond);

		$this->assertTrue($this->read($eContractThird)['duplicatedFrom']->empty(), 'la copie garde le lien vers un original supprimé');

	}

	public function testTheBlockSaysWhatEachContractBecomes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene(open: FALSE);

		// Une fiche sans saison précédente n'a pas de bloc.
		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');

		$this->assertTrue($this->continued($eCustomerBruno)->empty(), 'une fiche sans saison précédente a des contrats à reprendre');

		// La copie en brouillon accompagne le bloc sans l'ouvrir.
		$cSubscriptionContinued = $this->continued($eCustomerAlice);

		$this->assertEquals([$eContractCopy['id'] => SubscriptionLib::CONTINUATION_UNPUBLISHED], $this->continuations($cSubscriptionContinued), 'la copie en brouillon n\'est pas dite à venir');
		$this->assertFalse(SubscriptionLib::hasContinuationsAnswerable($cSubscriptionContinued), 'une copie en brouillon ouvre le bloc');

		$this->open($eContractCopy);

		// Un second contrat de la saison, complet sur sa copie : la ligne reste, écartée avec sa raison.
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->engage($eStructureAmap, $eContractOther, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		$eContractOtherCopy = $this->copy($eContractOther);
		$this->tune($eContractOtherCopy, ['places' => 1]);
		$this->engage($eStructureAmap, $eContractOtherCopy, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$cSubscriptionContinued = $this->continued($eCustomerAlice);

		$this->assertEquals([
			$eContractCopy['id'] => SubscriptionLib::CONTINUATION_READY,
			$eContractOtherCopy['id'] => SubscriptionLib::CONTINUATION_EXCLUDED
		], $this->continuations($cSubscriptionContinued), 'le bloc ne classe pas la copie ouverte et la copie complète');

		$this->assertEquals(SubscriptionLib::RENEW_FULL, $cSubscriptionContinued[$eContractOtherCopy['id']]['renewRefusal'], 'la copie complète ne dit pas pourquoi elle est écartée');
		$this->assertTrue(SubscriptionLib::hasContinuationsAnswerable($cSubscriptionContinued), 'une copie à reprendre n\'ouvre pas le bloc');
		$this->assertEquals($eSubscriptionAlice['id'], $cSubscriptionContinued[$eContractCopy['id']]['id'], 'la ligne ne reprend pas la souscription d\'Alice');

		// L'accueil de l'adhérent porte le bloc et retire la copie de « À rejoindre ».
		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$eStructureAmap['id'], ['id' => $eStructureAmap['id']]);

		$this->assertTrue($data->cSubscriptionContinued->offsetExists($eContractCopy['id']), 'l\'accueil n\'a pas la ligne à reprendre');
		$this->assertFalse($data->cContractOpen->offsetExists($eContractCopy['id']), 'la copie à reprendre est aussi proposée dans « À rejoindre »');

		$html = html_entity_decode(new SubscriptionUi()->getContractsNext($eStructureAmap, $data->cSubscriptionContinued), ENT_QUOTES);

		$this->assertTrue(str_contains($html, s("Ne pas reprendre ce contrat ? Vous pourrez encore le signer tant que ses souscriptions sont ouvertes.")), 'un seul contrat à reprendre se décline au pluriel');

		// Reprise, la copie quitte le bloc.
		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractCopy, $eCustomerAlice, $eProduct, $ePoint, $cDistribution), 'Alice ne reprend pas la copie');

		$this->assertEquals([
			$eContractOtherCopy['id'] => SubscriptionLib::CONTINUATION_EXCLUDED
		], $this->continuations($this->continued($eCustomerAlice)), 'la copie reprise reste dans le bloc');

	}

	/** La formule d'une copie qui en porte deux par part se nomme « × 2 » partout où elle se reprend, comme sur la fiche du contrat. */
	public function testTheContinuedFormulaSaysItsQuantity(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, , $eContractCopy] = $this->continuationScene();

		// Sans `build()` : le décor veut la quantité de la formule sur la copie seule, pas le formulaire du contrat.
		ContractProduct::model()
			->whereContract($eContractCopy)
			->update(['number' => 2.0]);

		$named = encode($eProduct['name']).'&nbsp;'.ContractProductUi::getQuantity(\product\ProductLib::getById($eProduct['id'], \product\Product::getSelectionWithoutPlant()), 2.0, times: TRUE);

		$this->connect($this->userProducer);

		$data = $this->viewData('amap/contract:renew', ['id' => $eContractCopy['id']]);

		$this->assertEquals(NULL, $data->refusal, 'témoin : la copie ne reprend aucune souscription');
		$this->assertTrue(str_contains(new ContractUi()->renew($data->e, $data->cContractSource, $data->eContractSource, $data->cSubscriptionSource, $data->refusal, $data->placesLeft, $data->placesReady)->body, $named), 'la reconduction du producteur tait la quantité de la formule');

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$eStructureAmap['id'], ['id' => $eStructureAmap['id']]);

		$this->assertTrue(str_contains(new SubscriptionUi()->getContractsNext($eStructureAmap, $data->cSubscriptionContinued), $named), 'le contrat qui repart tait la quantité de la formule');

		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractCopy, $eCustomerAlice, $eProduct, $ePoint, $cDistribution), 'témoin : Alice ne reprend pas la copie');

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$data = $this->viewData('amap/'.$eStructureAmap['id'], ['id' => $eStructureAmap['id']]);

		$this->assertTrue(str_contains(new HomeUi()->getTileContracts($data->eStructure, $data->cSubscriptionNamed, $data->cContractWaiting, $data->cContractOpen, $data->contractsContinuedReady), $named), 'la tuile Contrats tait la quantité de la formule');

	}

	public function testTheFormStartsFromLastSeasonAndTheFormulaStaysToChoose(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		// Q4 : une dérogation que le producteur a accordée à Alice. Écrite sans `build()` : le mode de
		// règlement d'une souscription ne se poste pas, il se règle sur la fiche par le producteur, et
		// c'est cette valeur reprise que le test veut.
		$eSubscriptionAlice['paymentMode'] = Subscription::SCHEDULE;
		Subscription::model()->select(['paymentMode'])->update($eSubscriptionAlice);

		// Q3 : la copie propose une seconde formule.
		$eProductSecond = $this->formula($eContractCopy, 5.0);

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$eStructureAmap['id'].'/contrats/'.$eContractCopy['id'].'/souscrire', ['id' => $eStructureAmap['id'], 'contract' => $eContractCopy['id']]);

		$this->assertEquals($eProduct['id'], $data->eSubscription['product']['id'], 'le formulaire ne reprend pas la formule de la saison passée');
		$this->assertEquals($ePoint['id'], $data->eSubscription['shopPoint']['id'], 'le formulaire ne reprend pas le point de la saison passée');

		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractCopy, $eCustomerAlice, $eProductSecond, $ePoint, $cDistribution), 'la seconde formule de la copie se refuse');

		$eSubscriptionCopy = $this->held($eContractCopy, $eCustomerAlice);

		$this->assertEquals(
			[$eProductSecond['id'], $eSubscriptionAlice['id'], Subscription::SIGNED, Subscription::SCHEDULE],
			[$eSubscriptionCopy['product']['id'], $eSubscriptionCopy['renewedFrom']['id'], $eSubscriptionCopy['status'], $eSubscriptionCopy['paymentMode']],
			'la reprise n\'écrit pas la formule choisie, la souscription reprise ou le règlement particulier'
		);

	}

	public function testAnOrderByDateStartsFromTheLastOrder(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice', $this->getUser($this->userEmployee), 'zzcontinuation.alice@example.org');

		$number = [];

		foreach($cDistribution as $eDistribution) {
			$number[$eDistribution['id'].'_'.$eProduct['id']] = 2;
			$number[$eDistribution['id'].'_'.$eProductSecond['id']] = 1;
		}

		$this->engageGrid($eStructureAmap, $this->read($eContract), $eCustomerAlice, $ePoint, $number);

		$eContractCopy = $this->copy($eContract);

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$eStructureAmap['id'].'/contrats/'.$eContractCopy['id'].'/souscrire', ['id' => $eStructureAmap['id'], 'contract' => $eContractCopy['id']]);

		$expected = [];

		foreach($cDistribution as $eDistribution) {
			$expected[$eDistribution['id']] = [$eProduct['id'] => 2.0, $eProductSecond['id'] => 1.0];
		}

		$this->assertEquals($this->sorted($expected), $this->sorted($data->eSubscription['order']), 'la commande par date ne reprend pas la dernière commande sur chaque date');

	}

	public function testADeclinedDraftCountsNowhere(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , , $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		$this->connect($this->userEmployee);

		$this->assertEquals([\ReloadAction::class, NULL], $this->decline($eStructureAmap, [$eContractCopy['id']]), 'Alice ne peut pas répondre qu\'elle ne reprend pas');
		$this->assertEquals([\FailAction::class, 'Subscription::continuation.answered'], $this->decline($eStructureAmap, [$eContractCopy['id']]), 'une copie déjà déclinée se décline de nouveau');

		$cSubscriptionDeclined = $this->onContract($eContractCopy);

		$this->assertEquals(1, $cSubscriptionDeclined->count(), 'le refus n\'écrit pas un seul brouillon');

		$eSubscriptionDeclined = $cSubscriptionDeclined->first();

		$this->assertEquals(
			[Subscription::DRAFT, $eSubscriptionAlice['id'], TRUE, NULL],
			[$eSubscriptionDeclined['status'], $eSubscriptionDeclined['renewedFrom']['id'], $eSubscriptionDeclined['declinedAt'] !== NULL, $eSubscriptionDeclined['invitedAt']],
			'le refus n\'écrit pas un brouillon décliné qui reprend la souscription d\'Alice'
		);

		// Nulle part : la grille et l'onglet du contrat, ses souscriptions à signer, ses adhérents à
		// reconduire, les contrats en cours d'Alice, la feuille de la première date.
		$this->assertFalse(SubscriptionLib::getByContract($eContractCopy)->offsetExists($eSubscriptionDeclined['id']), 'le brouillon décliné est dans la grille du contrat');
		$this->assertEquals(0, SubscriptionLib::countByContract($eContractCopy), 'l\'onglet compte le brouillon décliné');
		$this->assertTrue(SubscriptionLib::getContinuationsAwaitedByContract($this->read($eContractCopy), Contract::PRODUCER)->empty(), 'Alice, qui a répondu, est encore à reconduire');
		$this->assertFalse(SubscriptionLib::getRunningByAmapAndCustomer($eStructureAmap, $eCustomerAlice)->offsetExists($eSubscriptionDeclined['id']), 'le brouillon décliné est un contrat en cours d\'Alice');
		$this->assertFalse($this->engaged($this->producer($eContract), $this->nth($cDistribution, 0))->offsetExists($eSubscriptionDeclined['id']), 'le brouillon décliné est sur la feuille');

		$eProducer = $this->producer($eContractCopy);
		$eProducer['walletsDueByContract'] = [];
		$eProducer['holds'] = 0;

		$eContractAwaited = $this->read($eContractCopy);
		ContractLib::fillAwaited($eProducer, new \Collection([$eContractAwaited['id'] => $eContractAwaited]), new \Collection());

		$this->assertEquals(0, $eContractAwaited['subscriptionsToSign'], 'le brouillon décliné attend une signature chez le producteur');

		// Le bloc garde la ligne, qui mène au brouillon.
		$cSubscriptionContinued = $this->continued($eCustomerAlice);

		$this->assertEquals([$eContractCopy['id'] => SubscriptionLib::CONTINUATION_DECLINED], $this->continuations($cSubscriptionContinued), 'le bloc ne dit pas qu\'Alice a décliné');
		$this->assertEquals($eSubscriptionDeclined['id'], $cSubscriptionContinued[$eContractCopy['id']]['eSubscriptionDeclined']['id'], 'la ligne déclinée ne mène pas au brouillon');

		// Ni dans « À rejoindre » de l'accueil, dont la route de souscription renverrait à l'accueil.
		$data = $this->viewData('amap/'.$eStructureAmap['id'], ['id' => $eStructureAmap['id']]);

		$this->assertTrue($data->cSubscriptionContinued->offsetExists($eContractCopy['id']), 'l\'accueil n\'a pas la ligne déclinée');
		$this->assertFalse($data->cContractOpen->offsetExists($eContractCopy['id']), 'la copie déclinée est aussi proposée dans « À rejoindre »');

	}

	public function testTheDeclineTakesEveryContractTheBlockOffers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		// Alice a signé un second contrat de la saison, Bruno un troisième qu'Alice n'a pas pris.
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$eSubscriptionAliceOther = $this->engage($eStructureAmap, $eContractOther, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');

		$eContractBruno = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->engage($eStructureAmap, $eContractBruno, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$eContractOtherCopy = $this->copy($eContractOther);
		$eContractBrunoCopy = $this->copy($eContractBruno);

		$this->connect($this->userEmployee);

		// Le second contrat décoché, et la copie de Bruno glissée dans l'envoi : le refus vaut pour les
		// deux lignes du bloc d'Alice, et pour elles seules.
		$this->assertEquals([\ReloadAction::class, NULL], $this->decline($eStructureAmap, [$eContractCopy['id'], $eContractBrunoCopy['id']]), 'Alice ne peut pas répondre qu\'elle ne reprend pas');

		$this->assertEquals(
			[$eContractCopy['id'] => $eSubscriptionAlice['id'], $eContractOtherCopy['id'] => $eSubscriptionAliceOther['id']],
			[
				$eContractCopy['id'] => $this->held($eContractCopy, $eCustomerAlice)['renewedFrom']['id'],
				$eContractOtherCopy['id'] => $this->held($eContractOtherCopy, $eCustomerAlice)['renewedFrom']['id']
			],
			'le refus ne reprend pas chaque souscription d\'Alice sur sa copie'
		);
		$this->assertEquals(
			[Subscription::DRAFT, TRUE, Subscription::DRAFT, TRUE],
			[
				$this->held($eContractCopy, $eCustomerAlice)['status'], $this->held($eContractCopy, $eCustomerAlice)['declinedAt'] !== NULL,
				$this->held($eContractOtherCopy, $eCustomerAlice)['status'], $this->held($eContractOtherCopy, $eCustomerAlice)['declinedAt'] !== NULL
			],
			'le contrat décoché n\'est pas décliné avec l\'autre'
		);
		$this->assertTrue($this->onContract($eContractBrunoCopy)->empty(), 'la copie de Bruno postée par Alice reçoit une ligne');

		$this->assertEquals([
			$eContractCopy['id'] => SubscriptionLib::CONTINUATION_DECLINED,
			$eContractOtherCopy['id'] => SubscriptionLib::CONTINUATION_DECLINED
		], $this->continuations($this->continued($eCustomerAlice)), 'le bloc ne dit pas qu\'Alice a décliné ses deux contrats');

		// Plus rien à décliner : le second envoi le dit et n'écrit rien.
		$this->assertEquals([\FailAction::class, 'Subscription::continuation.answered'], $this->decline($eStructureAmap), 'un bloc sans ligne à reprendre se décline encore');
		$this->assertEquals([1, 1], [$this->onContract($eContractCopy)->count(), $this->onContract($eContractOtherCopy)->count()], 'le second refus écrit un brouillon');

	}

	public function testTheRowsToAnswerComeFirst(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, , $eContractCopy] = $this->continuationScene();

		// Un second contrat, complet sur sa copie, dont le nom vient avant celui de la copie ouverte.
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->engage($eStructureAmap, $eContractOther, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		$eContractOtherCopy = $this->copy($eContractOther);
		$this->tune($eContractOtherCopy, ['places' => 1, 'name' => 'zzTest A '.uniqid()]);
		$this->tune($eContractCopy, ['name' => 'zzTest Z '.uniqid()]);

		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');
		$this->engage($eStructureAmap, $eContractOtherCopy, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		// Le tableau compare l'ordre des clés : la ligne à reprendre passe devant la ligne écartée.
		$this->assertEquals([
			$eContractCopy['id'] => SubscriptionLib::CONTINUATION_READY,
			$eContractOtherCopy['id'] => SubscriptionLib::CONTINUATION_EXCLUDED
		], $this->continuations($this->continued($eCustomerAlice)), 'la ligne écartée passe devant la ligne à reprendre');

	}

	public function testForgedIdsWriteNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		// Bruno a signé un second contrat de la saison, qu'Alice n'a pas pris.
		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$eSubscriptionBruno = $this->engage($eStructureAmap, $eContractOther, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$eContractOtherCopy = $this->copy($eContractOther);

		$this->connect($this->userEmployee);

		// Un `renewedFrom` posté n'est jamais lu : celui de Bruno sur la copie d'Alice laisse la
		// souscription qu'elle reprend, et sur une copie sans saison pour elle, aucune.
		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractCopy, $eCustomerAlice, $eProduct, $ePoint, $cDistribution, ['renewedFrom' => $eSubscriptionBruno['id']]), 'Alice ne reprend pas sa copie');
		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractOtherCopy, $eCustomerAlice, $eProduct, $ePoint, $cDistribution, ['renewedFrom' => $eSubscriptionBruno['id']]), 'Alice ne souscrit pas la copie de Bruno');

		$this->assertEquals($eSubscriptionAlice['id'], $this->held($eContractCopy, $eCustomerAlice)['renewedFrom']['id'], 'le renewedFrom posté remplace celui que le serveur dérive');
		$this->assertTrue($this->held($eContractOtherCopy, $eCustomerAlice)['renewedFrom']->empty(), 'le renewedFrom posté est écrit');

	}

	public function testTheSelectionTakesEachCopyFromItsOwnSeason(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		// Bruno a signé un second contrat de la saison, qu'Alice n'a pas pris.
		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$eSubscriptionBruno = $this->engage($eStructureAmap, $eContractOther, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$eContractOtherCopy = $this->copy($eContractOther);

		$this->connect($this->userEmployee);

		// Les deux copies d'un envoi, chacune avec la souscription de Bruno postée en `renewedFrom`.
		$input = [
			'id' => $eStructureAmap['id'],
			'contract' => [],
			'product' => [],
			'number' => [],
			'shopPoint' => [],
			'kept' => [],
			'renewedFrom' => []
		] + $this->consent();

		foreach([$eContractCopy, $eContractOtherCopy] as $eContractSelected) {

			$contract = $eContractSelected['id'];

			$input['contract'][$contract] = $contract;
			$input['product'][$contract] = $eProduct['id'];
			$input['number'][$contract] = 1;
			$input['shopPoint'][$contract] = $ePoint['id'];
			$input['kept'][$contract] = $cDistribution->getIds();
			$input['renewedFrom'][$contract] = $eSubscriptionBruno['id'];

		}

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscription:doSubscribeSelection', $input), 'Alice ne souscrit pas les deux copies d\'un envoi');

		$this->assertEquals(
			[Subscription::SIGNED, $eSubscriptionAlice['id']],
			[$this->held($eContractCopy, $eCustomerAlice)['status'], $this->held($eContractCopy, $eCustomerAlice)['renewedFrom']['id']],
			'l\'envoi groupé ne reprend pas la souscription d\'Alice sur sa copie'
		);
		$this->assertTrue($this->held($eContractOtherCopy, $eCustomerAlice)['renewedFrom']->empty(), 'le renewedFrom posté dans l\'envoi groupé est écrit');

	}

	public function testADeclineAfterSubscribingWritesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		$this->connect($this->userEmployee);

		// Le bloc lu avant la souscription, comme une seconde page restée ouverte.
		$cSubscriptionStale = $this->ready($eCustomerAlice);

		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractCopy, $eCustomerAlice, $eProduct, $ePoint, $cDistribution), 'Alice ne souscrit pas sa copie');

		$this->assertEquals([\FailAction::class, 'Subscription::continuation.answered'], $this->decline($eStructureAmap, [$eContractCopy['id']]), 'la copie souscrite se décline encore');

		$fw = new \FailWatch();

		$this->assertEquals(0, SubscriptionLib::declineContinuation($cSubscriptionStale), 'le refus lu avant la souscription écrit un brouillon');
		$this->assertTrue($fw->has('Subscription::continuation.answered'), 'le refus qui n\'écrit rien ne le dit pas');

		$this->assertEquals(
			[1, Subscription::SIGNED, $eSubscriptionAlice['id']],
			[$this->onContract($eContractCopy)->count(), $this->held($eContractCopy, $eCustomerAlice)['status'], $this->held($eContractCopy, $eCustomerAlice)['renewedFrom']['id']],
			'la souscription d\'Alice ne reste pas seule et signée sur la copie'
		);

	}

	public function testTwoAnswersWriteOneLineInBothOrders(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , $eCustomerAlice, $eSubscriptionAlice, $eContractCopy] = $this->continuationScene();

		// Refus contre refus : deux lectures du bloc, deux envois.
		$cSubscriptionFirst = $this->ready($eCustomerAlice);
		$cSubscriptionSecond = $this->ready($eCustomerAlice);

		$this->assertEquals(1, SubscriptionLib::declineContinuation($cSubscriptionFirst), 'le premier refus n\'écrit pas');

		$fw = new \FailWatch();

		$this->assertEquals(0, SubscriptionLib::declineContinuation($cSubscriptionSecond), 'le second refus écrit un second brouillon');
		$this->assertTrue($fw->has('Subscription::continuation.answered'), 'le second refus, qui n\'écrit rien, ne le dit pas');
		$this->assertEquals(1, $this->onContract($eContractCopy)->count(), 'deux refus laissent deux lignes');

		// L'invitation du producteur d'abord, le refus ensuite, sur une seconde copie.
		$eContractSecond = $this->copy($eContract);

		$cSubscriptionStale = $this->ready($eCustomerAlice);
		$cSubscriptionReport = SubscriptionLib::getRenewal($eContract, SubscriptionLib::getNewForRenewal($eContractSecond));

		$this->assertEquals(1, SubscriptionLib::renew($cSubscriptionReport, [$eSubscriptionAlice['id']]), 'le producteur n\'invite pas Alice');
		$this->assertEquals(0, SubscriptionLib::declineContinuation($cSubscriptionStale->find(fn(Subscription $eSubscriptionFrom) => $eSubscriptionFrom['eContractContinued']->is($eContractSecond))), 'le refus passe après l\'invitation');
		$this->assertEquals(1, $this->onContract($eContractSecond)->count(), 'l\'invitation et le refus laissent deux lignes');

		// Le refus d'abord, l'invitation ensuite, sur une troisième.
		$eContractThird = $this->copy($eContract);

		$cSubscriptionReport = SubscriptionLib::getRenewal($eContract, SubscriptionLib::getNewForRenewal($eContractThird));

		$this->assertEquals(1, SubscriptionLib::declineContinuation($this->ready($eCustomerAlice)->find(fn(Subscription $eSubscriptionFrom) => $eSubscriptionFrom['eContractContinued']->is($eContractThird))), 'le refus n\'écrit pas');
		$this->assertEquals(0, SubscriptionLib::renew($cSubscriptionReport, [$eSubscriptionAlice['id']]), 'l\'invitation passe après le refus');
		$this->assertEquals(1, $this->onContract($eContractThird)->count(), 'le refus et l\'invitation laissent deux lignes');

	}

	/** La source est fabriquée : sans le verrou, le geste lève avant d'écrire. */
	public function testTheDeclineWaitsForTheContract(): void {

		if($this->assertRace() === FALSE) {
			return;
		}

		$this->assertWaitsForTheRaceContract(
			'\\amap\\SubscriptionLib::declineContinuation(new \\Collection([new \\amap\\Subscription([
				"id" => 0,
				"eContractContinued" => new \\amap\\Contract(["id" => '.$this->raceContract.']),
				"eSubscriptionRenewed" => new \\amap\\Subscription(["customer" => new \\selling\\Customer(["id" => 0])])
			])]));',
			'le refus n\'attend pas le verrou du contrat'
		);

	}

	public function testTheSeasonMailLeavesOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , , , , , , $eContractCopy] = $this->continuationScene();

		$this->assertEquals(1, ContractLib::notifyContinuation($eContractCopy), 'l\'e-mail de la saison ne part pas vers Alice');
		$this->assertEquals(0, ContractLib::notifyContinuation($this->read($eContractCopy)), 'l\'e-mail de la saison part deux fois');
		$this->assertTrue($this->read($eContractCopy)['continuationEmailedAt'] !== NULL, 'l\'envoi n\'est pas noté sur la copie');

	}

	public function testNoRecipientLeavesTheSeasonUnmarked(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		// Bruno a signé l'original sans compte : l'accueil n'est pas sa porte, il n'est pas prévenu.
		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');
		$this->engage($eStructureAmap, $eContract, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$eContractCopy = $this->copy($eContract);

		$this->assertEquals(0, ContractLib::notifyContinuation($eContractCopy), 'l\'e-mail de la saison part vers une fiche sans compte');
		$this->assertEquals(NULL, $this->read($eContractCopy)['continuationEmailedAt'], 'la copie se dit annoncée alors que personne n\'a été prévenu');

	}

	/**
	 * L'e-mail dit à Alice qu'elle peut souscrire : une copie publiée fermée ne l'envoie pas, le geste
	 * qui la rouvre l'envoie, et la fermer puis la rouvrir ne l'envoie pas une seconde fois.
	 */
	public function testTheSeasonMailWaitsForTheSubscriptionsToOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , , , $eContractOpen] = $this->continuationScene(open: FALSE);

		$eContractClosed = $this->copy($eContract, open: FALSE);

		$this->assertEquals([\ReloadAction::class, NULL], $this->closeSubscriptions($eContractClosed, $this->day(-1)), 'la clôture du brouillon ne s\'écrit pas');

		ContractLib::publish($this->read($eContractOpen));
		ContractLib::publish($this->read($eContractClosed));

		$this->assertTrue($this->read($eContractOpen)['continuationEmailedAt'] !== NULL, 'la copie publiée ouverte ne prévient pas Alice');
		$this->assertEquals(NULL, $this->read($eContractClosed)['continuationEmailedAt'], 'la copie publiée fermée prévient Alice');

		$this->assertEquals([\ReloadAction::class, NULL], $this->closeSubscriptions($eContractClosed, $this->day(1)), 'la clôture reportée ne s\'écrit pas');

		$emailedAt = $this->read($eContractClosed)['continuationEmailedAt'];

		$this->assertTrue($emailedAt !== NULL, 'la copie rouverte ne prévient pas Alice');

		// Une minute plus tard, pour qu'un second envoi se voie à son heure.
		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+1 minute')));

		$this->closeSubscriptions($eContractClosed, $this->day(-1));
		$this->closeSubscriptions($eContractClosed, $this->day(1));

		$this->assertEquals($emailedAt, $this->read($eContractClosed)['continuationEmailedAt'], 'la copie fermée puis rouverte prévient Alice une seconde fois');
		$this->assertEquals(0, ContractLib::notifyContinuation($this->read($eContractClosed)), 'l\'e-mail de la saison part deux fois');

	}

	/**
	 * Un contrat ouvert dupliqué sur ses propres dates est un contrat de plus : Alice, qui tient
	 * l'original, n'a rien à reconduire, et l'accueil le lui propose comme les autres. La même copie
	 * redevient une suite quand l'original est d'une saison passée.
	 */
	public function testACopyOnTheSameDatesIsOneMoreContract(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice', $this->getUser($this->userEmployee), 'zzcontinuation.alice@example.org');
		$eSubscriptionAlice = $this->engage($eStructureAmap, $eContract, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		$eContractCopy = $this->duplicate($eContract);

		$this->assertEquals([$eContract['startAt'], $eContract['endAt']], [$eContractCopy['startAt'], $eContractCopy['endAt']], 'témoin : la copie n\'est pas sur les dates de l\'original');

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/contract:doPublish', ['id' => $eContractCopy['id']]), 'le contrat de plus ne se publie pas');

		$this->assertEquals(NULL, $this->read($eContractCopy)['continuationEmailedAt'], 'le contrat de plus prévient Alice comme une reconduction');
		$this->assertTrue(SubscriptionLib::getContinuationsAwaitedByContract($this->read($eContractCopy), Contract::PRODUCER)->empty(), 'le contrat de plus attend la réponse d\'Alice');

		$sheet = html_entity_decode($this->renderRoute($this->pathContract($eContractCopy)), ENT_QUOTES);

		$this->assertTrue(str_contains($sheet, s("Aucun e-mail n'annonce ce contrat aux adhérents, le bureau de l'AMAP peut leur écrire.")), 'la fiche du contrat de plus ne dit pas que personne n\'est prévenu');
		$this->assertFalse(str_contains($sheet, 'contrat précédent'), 'la fiche du contrat de plus parle d\'un contrat précédent');

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$eStructureAmap['id'], ['id' => $eStructureAmap['id']]);

		$this->assertTrue($data->cSubscriptionContinued->empty(), 'l\'accueil propose à Alice de reconduire un contrat en cours');
		$this->assertTrue($data->cContractOpen->offsetExists($eContractCopy['id']), 'l\'accueil ne propose pas le contrat de plus à souscrire');

		$this->endSeason($eContract);

		$this->assertEquals([$eContractCopy['id'] => SubscriptionLib::CONTINUATION_READY], $this->continuations($this->continued($eCustomerAlice)), 'témoin : la copie d\'un contrat fini n\'est pas à reprendre');
		$this->assertEquals([$eSubscriptionAlice['id']], SubscriptionLib::getContinuationsAwaitedByContract($this->read($eContractCopy), Contract::PRODUCER)->getIds(), 'témoin : la copie d\'un contrat fini n\'attend pas Alice');
		$this->assertEquals(1, ContractLib::notifyContinuation($this->read($eContractCopy)), 'témoin : la copie d\'un contrat fini ne prévient pas Alice');

	}

	/** La suite commence après la dernière date de l'original, jamais ce jour-là. */
	public function testAContinuationStartsAfterTheLastDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , , , $eContractCopy] = $this->continuationScene(open: FALSE);

		// La dernière date de l'original en direct : `build()` la voudrait sur une date tenue, et la
		// borne se joue à un jour près.
		$this->tune($eContract, ['endAt' => $eContractCopy['startAt']]);
		$this->assertFalse($this->read($eContractCopy)->isContinuation(), 'une copie qui commence le dernier jour de l\'original en est la suite');

		$this->tune($eContract, ['endAt' => new \DateTimeImmutable($eContractCopy['startAt'])->modify('-1 day')->format('Y-m-d')]);
		$this->assertTrue($this->read($eContractCopy)->isContinuation(), 'une copie qui commence le lendemain n\'est pas la suite de l\'original');

		$this->assertFalse($this->read($eContract)->isContinuation(), 'un contrat qui n\'est la copie d\'aucun autre est une suite');

	}

	/**
	 * « Publier » dit combien d'adhérents l'e-mail préviendra, sur la fiche comme sur la marche, et
	 * autant le reçoivent. Un contrat de plus, ou une suite publiée close, ne prévient personne et ne
	 * l'annonce pas.
	 */
	public function testPublishingSaysHowManyMembersAreWarned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice', $this->getUser($this->userEmployee), 'zzcontinuation.alice@example.org');
		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');

		$this->engage($eStructureAmap, $eContract, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$eContractCopy = $this->copy($eContract, open: FALSE);

		$one = '1 adhérent du contrat précédent recevra un e-mail qui annonce ce contrat.';

		$this->assertEquals([TRUE, TRUE], $this->announces($eContractCopy, $one), '« Publier » ne dit pas qu\'Alice, seule à avoir un compte, sera prévenue');

		$eCustomerChloe = $this->customer($eStructureAmap, 'Chloé', $this->getUser($this->userProducer), 'zzcontinuation.chloe@example.org');
		$this->tune($eContract, ['startAt' => $eContractCopy['startAt'], 'endAt' => $eContractCopy['endAt']]);
		$this->engage($eStructureAmap, $eContract, $eCustomerChloe, $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([FALSE, FALSE], $this->announces($eContractCopy, 'contrat précédent'), '« Publier » annonce un e-mail pour un contrat de plus');

		$this->endSeason($eContract);

		$two = '2 adhérents du contrat précédent recevront un e-mail qui annonce ce contrat.';

		$this->assertEquals([TRUE, TRUE], $this->announces($eContractCopy, $two), '« Publier » ne compte pas les deux adhérents prévenus');

		$this->assertEquals([\ReloadAction::class, NULL], $this->closeSubscriptions($eContractCopy, $this->day(-1)), 'la clôture du brouillon ne s\'écrit pas');
		$this->assertEquals([FALSE, FALSE], $this->announces($eContractCopy, 'contrat précédent'), '« Publier » annonce un e-mail qu\'une copie close n\'envoie pas');

		$this->assertEquals([\ReloadAction::class, NULL], $this->closeSubscriptions($eContractCopy, $this->day(1)), 'la clôture reportée ne s\'écrit pas');

		$this->open($eContractCopy);

		$this->assertEquals(2, ContractLib::notifyContinuation($this->read($eContractCopy)), 'l\'e-mail ne part pas au nombre d\'adhérents annoncé');

	}

	public function testAMemberWithoutAnswerIsNotRemindedOfProductsDisabled(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eProduct, , , , , $eContractCopy] = $this->continuationScene();

		$this->connect($this->userProducer);

		$row = fn() => array_map(fn(string $text) => substr_count($this->renderRoute($this->pathContract($eContractCopy)), $text), ['>Sans réponse<', '>Relancer</a>', '>Produits désactivés<']);

		$this->assertEquals([1, 1, 0], $row(), 'témoin : la ligne d\'Alice, sans réponse, ne se relance pas');

		$this->disable($eProduct);

		$this->assertEquals([1, 0, 1], $row(), 'la copie relance un adhérent alors que tous ses produits sont désactivés, ou ne dit pas pourquoi elle ne le relance pas');

	}

	/** Changer le type d'une copie ne coupe une annonce que si la copie est une suite. */
	public function testChangingTheTypeWarnsOnlyOnAContinuation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , , , , $eContractCopy] = $this->continuationScene(open: FALSE);

		$this->assertTrue($this->warnsOnType($eContractCopy), 'changer le type d\'une suite ne dit pas que l\'e-mail ne partira pas');

		$this->tune($eContract, ['startAt' => $eContractCopy['startAt'], 'endAt' => $eContractCopy['endAt']]);

		$this->assertFalse($this->warnsOnType($eContractCopy), 'changer le type d\'un contrat de plus parle d\'un e-mail qui n\'existe pas');

	}

	public function testTheLatestSignedSubscriptionIsTaken(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice', $this->getUser($this->userEmployee), 'zzcontinuation.alice@example.org');
		$eSubscriptionAlice = $this->engage($eStructureAmap, $eContract, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		// R-18 : le producteur engage Alice une seconde fois sur l'original.
		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+1 minute')));
		$eSubscriptionLatest = $this->engage($eStructureAmap, $eContract, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		$this->assertTrue($eSubscriptionLatest->is($eSubscriptionAlice) === FALSE, 'témoin : la seconde souscription est la première');

		$eContractCopy = $this->copy($eContract);

		$cSubscriptionContinued = $this->continued($eCustomerAlice);

		$this->assertEquals(SubscriptionLib::CONTINUATION_READY, $cSubscriptionContinued[$eContractCopy['id']]['continuation'], 'la copie n\'est pas à reprendre');
		$this->assertEquals($eSubscriptionLatest['id'], $cSubscriptionContinued[$eContractCopy['id']]['id'], 'la reprise ne part pas de la souscription la plus récente');

	}

	/**
	 * La ligne à reprendre annonce le prix de la distribution et le montant de la saison, et ce sont
	 * ceux que la carte « En cours » porte une fois la copie reprise.
	 */
	public function testTheRowAnnouncesThePriceTheCardWillShow(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , $eProduct, $ePoint, $cDistribution, $eCustomerAlice, , $eContractCopy] = $this->continuationScene();

		$eSubscriptionFrom = $this->continued($eCustomerAlice)[$eContractCopy['id']];
		$kept = $eSubscriptionFrom['eSubscriptionRenewed']['cDistributionKept']->count();

		$this->assertEquals(SubscriptionLib::CONTINUATION_READY, $eSubscriptionFrom['continuation'], 'témoin : la copie n\'est pas à reprendre');
		$this->assertEquals(3.5, $eSubscriptionFrom['amountDistributionShownRenewed'], 'la ligne n\'annonce pas le prix de la formule de la copie');
		$this->assertEquals(round($kept * 3.5, 2), $eSubscriptionFrom['amountShownRenewed'], 'la ligne n\'annonce pas le montant des dates qu\'elle retient');

		// Le chiffrage de l'écran ne se pose pas sur la souscription que « Je ne reprends pas » écrit.
		$this->assertFalse($eSubscriptionFrom['eSubscriptionRenewed']->offsetExists('served'), 'le chiffrage de la ligne a posé ses dates servies sur la souscription construite');
		$this->assertFalse($eSubscriptionFrom['eSubscriptionRenewed']->offsetExists('paymentsPlanned'), 'le chiffrage de la ligne a posé son échéancier sur la souscription construite');

		$this->connect($this->userEmployee);

		$this->assertEquals([\RedirectAction::class, NULL], $this->subscribeCopy($eStructureAmap, $eContractCopy, $eCustomerAlice, $eProduct, $ePoint, $cDistribution), 'Alice ne reprend pas la copie');

		$data = $this->viewData(ltrim(SubscriptionUi::urlContracts($eStructureAmap), '/'));

		$eSubscriptionCard = $data->cSubscriptionRunning->find(fn(Subscription $eSubscription) => $eSubscription['contract']->is($eContractCopy))->first();

		$this->assertTrue($eSubscriptionCard->notEmpty(), 'témoin : la copie reprise n\'a pas de carte « En cours »');
		$this->assertEquals($eSubscriptionCard['amountDistributionShown'], $eSubscriptionFrom['amountDistributionShownRenewed'], 'la ligne annonce un autre prix que la carte');
		$this->assertEquals($eSubscriptionCard['amountShown'], $eSubscriptionFrom['amountShownRenewed'], 'la ligne annonce un autre montant que la carte');

	}

	/**
	 * Une commande par date n'a pas de prix de distribution : sa ligne annonce le montant de la saison,
	 * le même que le formulaire de la copie rempli d'après la dernière commande.
	 */
	public function testAnOrderByDateRowAnnouncesTheFormAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice', $this->getUser($this->userEmployee), 'zzcontinuation.alice@example.org');

		$number = [];

		foreach($cDistribution as $eDistribution) {
			$number[$eDistribution['id'].'_'.$eProduct['id']] = 2;
			$number[$eDistribution['id'].'_'.$eProductSecond['id']] = 1;
		}

		$this->engageGrid($eStructureAmap, $this->read($eContract), $eCustomerAlice, $ePoint, $number);

		$eContractCopy = $this->copy($eContract);

		$eSubscriptionFrom = $this->continued($eCustomerAlice)[$eContractCopy['id']];

		$this->connect($this->userEmployee);

		$data = $this->viewData('amap/'.$eStructureAmap['id'].'/contrats/'.$eContractCopy['id'].'/souscrire', ['id' => $eStructureAmap['id'], 'contract' => $eContractCopy['id']]);

		$this->assertEquals(NULL, $eSubscriptionFrom['amountDistributionShownRenewed'], 'une commande par date annonce un prix de distribution');
		$this->assertTrue($eSubscriptionFrom['amountShownRenewed'] > 0, 'témoin : la ligne n\'annonce aucun montant');
		$this->assertEquals($data->eSubscription['amountShown'], $eSubscriptionFrom['amountShownRenewed'], 'la ligne annonce un autre montant que le formulaire');

	}

	/**
	 * La vente d'Alice chez le producteur sur la première date, livrée, n'accueille plus de ligne :
	 * la copie qui retiendrait cette date est écartée, et la ligne nomme la date refusée.
	 */
	public function testASaleThatRefusesLinesExcludesTheCopy(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, , , $cDistribution, $eCustomerAlice, , $eContractCopy] = $this->continuationScene();

		$eDistributionFirst = $this->nth($cDistribution, 0);

		$cSale = SaleLib::createByDistribution($this->producer($eContract), $eDistributionFirst);

		if($this->assertDecorPresent($cSale->notEmpty(), 'la vente d\'Alice sur la première date') === FALSE) {
			return;
		}

		$this->assertEquals([$eContractCopy['id'] => SubscriptionLib::CONTINUATION_READY], $this->continuations($this->continued($eCustomerAlice)), 'témoin : une vente qui accueille encore des lignes écarte la copie');

		$this->updatePreparationStatus($cSale->first(), \selling\Sale::DELIVERED);

		$cSubscriptionContinued = $this->continued($eCustomerAlice);

		$this->assertEquals([$eContractCopy['id'] => SubscriptionLib::CONTINUATION_EXCLUDED], $this->continuations($cSubscriptionContinued), 'la copie qui retient une date refusée par la vente reste à reprendre');
		$this->assertEquals(SubscriptionLib::RENEWAL_PREPARING, $cSubscriptionContinued[$eContractCopy['id']]['renewal'], 'la copie écartée ne dit pas que la vente refuse une date');
		$this->assertEquals([$eDistributionFirst['id']], $cSubscriptionContinued[$eContractCopy['id']]['cDistributionPreparing']->getIds(), 'la ligne écartée ne nomme pas la seule date refusée');

	}

	/**
	 * Bruno a signé l'original sans compte, et la fiche chez le producteur se retrouve par les deux
	 * autres voies de `getCustomerProducer()`. Aucune route ne passe une telle fiche à
	 * `getContinuations()` : chacune la lit par le compte connecté. La branche se prend donc par le
	 * Lib, qui la garde pour tout appelant futur.
	 */
	public function testAFileWithoutAccountFindsItsProducerFile(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerBruno = $this->customer($eStructureAmap, 'Bruno', email: 'zzcontinuation.bruno@example.org');
		$eSubscriptionBruno = $this->engage($eStructureAmap, $eContract, $eCustomerBruno, $eProduct, $ePoint, $cDistribution);

		$eContractCopy = $this->copy($eContract);

		$eCustomerProducer = SubscriptionLib::getById($eSubscriptionBruno['id'])['customerProducer'];

		$this->assertTrue($eCustomerProducer->notEmpty(), 'témoin : la signature de Bruno n\'a pas posé de fiche chez le producteur');

		$cSubscriptionContinued = $this->continued($eCustomerBruno);

		$this->assertEquals([$eContractCopy['id'] => SubscriptionLib::CONTINUATION_READY], $this->continuations($cSubscriptionContinued), 'la copie de Bruno n\'est pas à reprendre');
		$this->assertEquals($eCustomerProducer['id'], $cSubscriptionContinued[$eContractCopy['id']]['eSubscriptionRenewed']['customerProducer']['id'], 'la reprise de Bruno ne retrouve pas sa fiche chez le producteur');

		// La fiche retrouvée est bien celle dont on lit les ventes.
		$cSale = SaleLib::createByDistribution($this->producer($eContract), $this->nth($cDistribution, 0));

		if($this->assertDecorPresent($cSale->notEmpty(), 'la vente de Bruno sur la première date') === FALSE) {
			return;
		}

		$this->updatePreparationStatus($cSale->first(), \selling\Sale::DELIVERED);

		$this->assertEquals(SubscriptionLib::RENEWAL_PREPARING, $this->continued($eCustomerBruno)[$eContractCopy['id']]['renewal'], 'la vente de Bruno qui refuse une date n\'écarte pas sa copie');

	}

	/**
	 * Chloé a un compte, et sa fiche chez le producteur n'en porte aucun : le bureau l'a ajoutée depuis
	 * les clients du producteur, qui l'y relie (`CustomerLinkLib`). La reprise la retrouve par ce lien,
	 * comme la signature, au lieu d'en créer une seconde.
	 */
	public function testAnAccountFindsItsLinkedProducerFile(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eUser = $this->getUser($this->userEmployee);
		$eStructureProducer = $this->getStructure($this->structureFirst);

		if($this->assertDecorPresent(\selling\CustomerLib::getByUserAndStructures($eUser, new \Collection([$eStructureProducer['id'] => $eStructureProducer]))->empty(), 'aucune fiche du producteur au compte de Chloé') === FALSE) {
			return;
		}

		$eCustomerChloe = $this->customer($eStructureAmap, 'Chloé', $eUser);
		$eCustomerOrigin = $this->customer($eStructureProducer, 'Chloé');

		CustomerLinkLib::create(new CustomerLink([
			'customer' => $eCustomerChloe,
			'producer' => $eStructureProducer,
			'customerProducer' => $eCustomerOrigin
		]));

		$eSubscriptionChloe = $this->engage($eStructureAmap, $eContract, $eCustomerChloe, $eProduct, $ePoint, $cDistribution);

		$this->assertEquals($eCustomerOrigin['id'], SubscriptionLib::getById($eSubscriptionChloe['id'])['customerProducer']['id'], 'témoin : la signature de Chloé ne prend pas sa fiche d\'origine');

		$eContractCopy = $this->copy($eContract);

		$this->assertEquals($eCustomerOrigin['id'], $this->continued($eCustomerChloe)[$eContractCopy['id']]['eSubscriptionRenewed']['customerProducer']['id'], 'la reprise de Chloé ne retrouve pas sa fiche d\'origine');

	}

	/**
	 * Alice tient un contrat chez deux producteurs, sur les mêmes distributions du collectif. Seule la
	 * vente du premier refuse la première date : sa copie est écartée, celle du second reste à reprendre.
	 */
	public function testARefusingSaleExcludesOnlyItsProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution, $eCustomerAlice, , $eContractCopy] = $this->continuationScene();

		$this->connect(self::USER);

		$eStructureSecond = $this->getStructure($this->structureSecond);
		$eProducerSecond = $this->link($this->structureSecond);

		$distributions = [];

		foreach($cDistribution as $eDistribution) {
			$distributions[] = $eDistribution;
		}

		$this->hold($eProducerSecond, $cDistribution, ...$distributions);

		$eContractSecond = $this->contract(
			$eProducerSecond,
			$this->getDeliveryDate($this->nth($cDistribution, 0)),
			$this->getDeliveryDate($this->nth($cDistribution, $cDistribution->count() - 1))
		);

		$eCatalogSecond = $this->ownCatalog($this->shop($eStructureAmap), $eStructureSecond);
		$eProductSecond = $this->product(4.5, $eStructureSecond);

		$this->offer($eCatalogSecond, $eProductSecond, $eStructureSecond);
		$this->line($eContractSecond, $eProductSecond, $eCatalogSecond);
		$this->open($eContractSecond);

		$this->connect($this->userProducer);

		$this->engage($eStructureAmap, $eContractSecond, $eCustomerAlice, $eProductSecond, $ePoint, $cDistribution);

		$eContractSecondCopy = $this->copy($eContractSecond);

		$eDistributionFirst = $this->nth($cDistribution, 0);

		$cSale = SaleLib::createByDistribution($this->producer($eContract), $eDistributionFirst);

		if($this->assertDecorPresent($cSale->notEmpty(), 'la vente d\'Alice chez le premier producteur') === FALSE) {
			return;
		}

		$this->updatePreparationStatus($cSale->first(), \selling\Sale::DELIVERED);

		$cSubscriptionContinued = $this->continued($eCustomerAlice);

		$this->assertEquals([
			$eContractSecondCopy['id'] => SubscriptionLib::CONTINUATION_READY,
			$eContractCopy['id'] => SubscriptionLib::CONTINUATION_EXCLUDED
		], $this->continuations($cSubscriptionContinued), 'la vente d\'un producteur écarte la copie de l\'autre, ou épargne la sienne');

		$this->assertEquals([$eDistributionFirst['id']], $cSubscriptionContinued[$eContractCopy['id']]['cDistributionPreparing']->getIds(), 'la copie du premier producteur ne nomme pas la date refusée');

		// La vente du second producteur sur la même date, qui accueille encore des lignes, ne lève pas le
		// refus du premier.
		$cSaleSecond = SaleLib::createByDistribution($this->producer($eContractSecond), $eDistributionFirst);

		if($this->assertDecorPresent($cSaleSecond->notEmpty(), 'la vente d\'Alice chez le second producteur') === FALSE) {
			return;
		}

		$this->assertEquals([
			$eContractSecondCopy['id'] => SubscriptionLib::CONTINUATION_READY,
			$eContractCopy['id'] => SubscriptionLib::CONTINUATION_EXCLUDED
		], $this->continuations($this->continued($eCustomerAlice)), 'la vente ouverte du second producteur lève le refus du premier');

	}

	/**
	 * L'original signé par Alice, et sa copie pour la saison suivante (`copy()`), ouverte ou non.
	 *
	 * @return array{0: \structure\Structure, 1: Contract, 2: \product\Product, 3: \shop\Point, 4: \Collection, 5: \selling\Customer, 6: Subscription, 7: Contract}
	 */
	private function continuationScene(bool $open = TRUE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eCustomerAlice = $this->customer($eStructureAmap, 'Alice', $this->getUser($this->userEmployee), 'zzcontinuation.alice@example.org');
		$eSubscriptionAlice = $this->engage($eStructureAmap, $eContract, $eCustomerAlice, $eProduct, $ePoint, $cDistribution);

		$eContractCopy = $this->copy($eContract, $open);

		return [$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomerAlice, $eSubscriptionAlice, $eContractCopy];

	}

	/**
	 * La copie qui prend la suite de ce contrat : elle couvre les dates à venir du producteur, et
	 * l'original est d'une saison passée (`Contract::isContinuation()`).
	 */
	private function copy(Contract $eContract, bool $open = TRUE): Contract {

		$eContractCopy = $this->duplicate($eContract);

		$this->endSeason($eContract);

		if($open) {
			$this->open($eContractCopy);
		}

		return $this->read($eContractCopy);

	}

	/** La copie de ce contrat sur les dates à venir de son producteur, par le geste du producteur. */
	private function duplicate(Contract $eContract): Contract {

		$eContractRead = $this->read($eContract);

		// Le compte que `doDuplicate` pose avant de construire la copie (`Contract::startAt.heldDates`).
		$eContractRead['producer']['holds'] = DistributionHolderLib::countUpcomingByProducer($eContractRead['producer']);

		$cDistributionHeld = DistributionHolderLib::getUpcomingByProducer($eContractRead['producer']);

		return ContractLib::duplicate($eContractRead, NULL, [
			'startAt' => $this->getDeliveryDate($cDistributionHeld->first()),
			'endAt' => $this->getDeliveryDate($cDistributionHeld->last())
		]);

	}

	/**
	 * Ce contrat reculé à la saison passée. `build()` refuserait la période, qui ne couvre aucune date
	 * tenue : le décor signe sur des dates à venir, et la saison d'un vrai contrat finit d'elle-même.
	 */
	private function endSeason(Contract $eContract): void {
		$this->tune($eContract, ['startAt' => $this->day(-70), 'endAt' => $this->day(-7)]);
	}

	private function read(Contract $eContract): Contract {
		return ContractLib::getByProducerAndId($this->producer($eContract), $eContract['id']);
	}

	/** L'adresse de la fiche d'un contrat chez son producteur. */
	private function pathContract(Contract $eContract): string {
		return 'ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/contrats/'.$eContract['id'];
	}

	/**
	 * La confirmation de « Publier » porte ce texte, sur la fiche puis sur la dernière marche. Un écran
	 * sans « Publier » arrête le test : l'absence du texte ne voudrait plus rien dire.
	 *
	 * @return array{0: bool, 1: bool}
	 */
	private function announces(Contract $eContract, string $text): array {

		$this->connect($this->userProducer);

		$announces = [];

		foreach(['', '/publier'] as $screen) {

			$html = $this->renderRoute($this->pathContract($eContract).$screen);

			if(preg_match('/data-ajax="\/amap\/contract:doPublish"[^>]* data-confirm="([^"]*)"/', $html, $match) !== 1) {
				throw new \Exception('« Publier » manque sur '.$this->pathContract($eContract).$screen);
			}

			$announces[] = str_contains(html_entity_decode($match[1], ENT_QUOTES), $text);

		}

		$this->connect(self::USER);

		return $announces;

	}

	/** La confirmation de la marche « Le type de contrat » parle-t-elle de l'e-mail du contrat précédent, aucun réglage saisi ne se perdant. */
	private function warnsOnType(Contract $eContract): bool {

		$eContractRead = $this->read($eContract);
		$eContractRead['profileSettings'] = FALSE;
		$eContractRead['producer']['holds'] = DistributionHolderLib::countUpcomingByProducer($eContractRead['producer']);

		return str_contains(html_entity_decode(new ContractUi()->getUpdateProfile($this->getStructure($this->structureFirst), $eContractRead), ENT_QUOTES), 'contrat précédent');

	}

	/** La clôture changée par le panneau « Les souscriptions » du producteur, le reste de la règle tel quel. */
	private function closeSubscriptions(Contract $eContract, string $subscriptionEndAt): array {

		return $this->executePage('amap/contract:doUpdateRule', [
			'id' => $eContract['id'],
			'rule' => ContractLib::RULE_SUBSCRIPTIONS,
			'places' => '',
			'subscriptionEndAt' => $subscriptionEndAt,
			'subscriptionDelay' => '',
			'subscriptionLate' => Contract::DENIED,
		]);

	}

	/** La grille `[distribution][produit] => quantité`, triée et en nombres, pour se comparer à une autre. */
	private function sorted(array $order): array {

		ksort($order);

		foreach($order as $distribution => $products) {
			ksort($products);
			$order[$distribution] = array_map(floatval(...), $products);
		}

		return $order;

	}

	/** @return array<int, string> L'état de chaque ligne du bloc, indexé par la copie. */
	private function continuations(\Collection $cSubscriptionContinued): array {

		$continuations = [];

		foreach($cSubscriptionContinued as $contract => $eSubscriptionFrom) {
			$continuations[$contract] = $eSubscriptionFrom['continuation'];
		}

		return $continuations;

	}

	/** Le bloc de la saison d'une fiche, sur les contrats que son collectif ouvre, comme l'accueil le lit. */
	private function continued(\selling\Customer $eCustomer): \Collection {
		return SubscriptionLib::getContinuations($eCustomer, SubscriptionLib::getSubscribableByAmap($eCustomer['structure']));
	}

	/** Les lignes à reprendre du bloc d'Alice, comme `doDeclineContinuation` les passe. */
	private function ready(\selling\Customer $eCustomer): \Collection {
		return $this->continued($eCustomer)->find(fn(Subscription $eSubscriptionFrom) => $eSubscriptionFrom['continuation'] === SubscriptionLib::CONTINUATION_READY);
	}

	/** « Je ne reprends pas », avec les cases que la page aurait postées : la route n'en lit aucune. */
	private function decline(\structure\Structure $eStructureAmap, array $contracts = []): array {
		return $this->executePage('amap/subscription:doDeclineContinuation', ['id' => $eStructureAmap['id'], 'selection' => array_map(strval(...), $contracts)]);
	}

	/** « Je m'engage » sur la copie, comme le formulaire le poste, et ce que `$extra` y ajoute. */
	private function subscribeCopy(\structure\Structure $eStructureAmap, Contract $eContractCopy, \selling\Customer $eCustomer, \product\Product $eProduct, \shop\Point $ePoint, \Collection $cDistribution, array $extra = []): array {
		return $this->executePage('amap/subscription:doSubscribe', $this->post($eContractCopy, $eCustomer, $eProduct, $ePoint, $cDistribution->getIds()) + $this->consent() + $extra);
	}

	/** Toutes les lignes écrites sur ce contrat, brouillons déclinés compris. */
	private function onContract(Contract $eContract): \Collection {

		return Subscription::model()
			->select(Subscription::getSelection())
			->whereContract($eContract)
			->getCollection(NULL, NULL, 'id');

	}

	private function held(Contract $eContract, \selling\Customer $eCustomer): Subscription {
		return $this->onContract($eContract)->find(fn(Subscription $eSubscription) => $eSubscription['customer']->is($eCustomer))->first();
	}

}
?>
