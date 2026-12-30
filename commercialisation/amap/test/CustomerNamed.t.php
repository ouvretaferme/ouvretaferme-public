<?php
namespace amap;

/**
 * Le nom d'un adhérent quand la fiche client du producteur en porte un autre que sa fiche de l'AMAP : chaque écran
 * prenait l'un ou l'autre selon la méthode qui l'écrivait.
 *
 * 1. chez le producteur, chaque écran le nomme par sa fiche client, celle de ses factures et de ses cagnottes ;
 * 2. au bureau et chez l'adhérente, les mêmes écrans gardent le nom de l'AMAP ;
 * 3. chez le producteur, une liste se range par le nom qu'elle affiche, bilan d'un contrat et son export compris ;
 * 4. une seconde adhérente, qui n'a pas de fiche chez le producteur, y garde son nom de l'AMAP ;
 * 5. le nom que le producteur lui donne ne se lit pas du côté de l'AMAP, même par l'adresse d'un panneau du producteur ;
 * 6. le message qui suit « Encaisser » sur la feuille nomme l'adhérente comme son rang ;
 * 7. sur la feuille imprimée du producteur, « Compté avec » renvoie au rang qui porte la vente par le nom de ce rang ;
 * 8. une vente qui refuse un report, une annulation ou un changement de jour nomme l'adhérente comme la connait le côté
 *    qui fait le geste, au panneau comme au refus ;
 * 9. la liste d'attente d'un contrat la nomme de même.
 *
 * Décor : `BalanceFixtureTest`.
 *
 * Lancement : dev/test package=amap file=CustomerNamed
 */
class CustomerNamedTest extends BalanceFixtureTest {

	/** Le prénom de la fiche de l'AMAP, et celui que le producteur a donné à sa cliente. */
	private const string IN_AMAP = 'Agathe';
	private const string AT_PRODUCER = 'Bertrande';

	public function testEachSideReadsItsOwnName(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene();

		$eContract = $eSubscription['contract'];
		$eDistribution = $this->nth($cDistribution, 0);
		$eDistributionFree = $this->nth($cDistribution, 1);
		$eSubscriptionDistribution = $this->subscriptionDistribution($eSubscription, $eDistribution);

		$pathProducer = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'];
		$pathAmap = 'ferme/'.$this->amap;

		$panels = fn(string $side) => [
			'« Changer de produit »' => substr(SubscriptionUi::urlUpdateProduct($eSubscription, $side), 1),
			'« Résilier la souscription »' => substr(SubscriptionUi::urlCancel($eSubscription, $side), 1)
		];

		$this->connect($this->userProducer);

		$this->assertNamed(self::AT_PRODUCER, self::IN_AMAP, 'chez le producteur', [
			'la fiche de la souscription' => substr(SubscriptionUi::url($this->getStructure($this->structureFirst), $eSubscription), 1),
			'le contrat' => $pathProducer.'/contrats/'.$eContract['id'],
			'la feuille' => $pathProducer.'/distributions/'.$eDistribution['id'].'/feuille',
			'le panneau d\'une absence' => substr(SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution, Subscription::PRODUCER), 1),
			'« Poser une absence »' => substr(SubscriptionDistributionUi::urlAbsentNew($eSubscription, Subscription::PRODUCER), 1),
			'« Annuler ma livraison »' => substr(DistributionHolderUi::urlCancel($eProducer, $eDistribution), 1),
			'« Reporter ma livraison »' => substr(DistributionHolderUi::urlPostpone($eProducer, $eDistribution), 1).'&postponedTo='.$eDistributionFree['id'],
			'« Changer de second adhérent »' => substr(SubscriptionUi::urlUpdateSecond($eSubscription), 1)
		] + $panels(Subscription::PRODUCER));

		$this->connect(self::USER);

		$this->assertNamed(self::IN_AMAP, self::AT_PRODUCER, 'au bureau', [
			'la fiche de la souscription' => substr(SubscriptionUi::urlCollective($eSubscription), 1),
			'le contrat' => $pathAmap.'/producteurs/'.$eProducer['id'].'/contrats/'.$eContract['id'],
			'la feuille' => $pathAmap.'/distributions/'.$eDistribution['id'].'/feuille',
			'« Annuler la distribution »' => 'amap/distribution:cancel?id='.$eDistribution['id'],
			'« Reporter une livraison »' => 'amap/distribution:postpone?id='.$eDistribution['id'].'&producer='.$eProducer['id'].'&postponedTo='.$eDistributionFree['id']
		] + $panels(Subscription::AMAP));

		$this->assertNamedIn($this->sheetPdf($eProducer, $eDistribution, $eProducer), self::AT_PRODUCER, self::IN_AMAP, 'la feuille imprimée du producteur');
		$this->assertNamedIn($this->sheetPdf($eProducer, $eDistribution), self::IN_AMAP, self::AT_PRODUCER, 'la feuille imprimée du bureau');

	}

	/** Ce que l'AMAP et l'adhérente font d'une souscription arrive chez le producteur sous le nom de sa cliente, dans l'e-mail et dans « À traiter ». */
	public function testWhatReachesTheProducerReadsItsClient(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription] = $this->namedScene();

		// Sans `build()` : une demande d'arrêt que `SubscriptionStopTest` éprouve, prise parmi les dates qu'elle propose.
		$eSubscriptionRequest = SubscriptionRequestLib::getNewStop(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()));
		$eSubscriptionRequest['distribution'] = $eSubscriptionRequest['cDistributionOpen']->last();

		SubscriptionRequestLib::create($eSubscriptionRequest);

		$eSubscriptionRequestRead = SubscriptionRequestLib::getForMail($eSubscriptionRequest);

		$mails = [
			'une souscription signée' => MailUi::getSubscriptionSignedCopyMail(SubscriptionLib::getForMail($eSubscription)),
			'une demande d\'arrêt' => MailUi::getSubscriptionRequestStopMail($eSubscriptionRequestRead),
			'une résiliation demandée par le bureau' => MailUi::getSubscriptionRequestCancelMail($eSubscriptionRequestRead)
		];

		$eSubscriptionRequestChange = SubscriptionRequestLib::getForMail($eSubscriptionRequest)->merge(['type' => SubscriptionRequest::CHANGE, 'product' => $eSubscription['product']]);
		SubscriptionRequestLib::prepareChange($eSubscriptionRequestChange);

		$mails['un changement de produit'] = MailUi::getSubscriptionRequestCreatedMail($eSubscriptionRequestChange);

		$eSubscriptionByAmap = SubscriptionLib::getForMailByAmap($eSubscription);
		$eSubscriptionByAmap['eSubscriptionBefore'] = SubscriptionLib::getForMailByAmap($eSubscription);

		foreach([SubscriptionLib::BY_AMAP_CANCEL, SubscriptionLib::BY_AMAP_PRODUCT, SubscriptionLib::BY_AMAP_PAYMENT] as $gesture) {
			$mails['un geste du bureau, '.$gesture] = MailUi::getSubscriptionByAmapProducerMail($eSubscriptionByAmap, $gesture);
		}

		foreach($mails as $mail => $parts) {
			$this->assertNamedIn(implode('', $parts), self::AT_PRODUCER, self::IN_AMAP, 'l\'e-mail pour '.$mail);
		}

		$html = new SubscriptionRequestUi()->getProducer(SubscriptionRequestLib::getWaitingByProducer($eProducer));

		$this->assertNamedIn($html, self::AT_PRODUCER, self::IN_AMAP, '« À traiter »');

	}

	/** Les règlements ne se lisent que chez le producteur : le rang, son menu et le pointage portent le même nom. */
	public function testEveryPaymentOfTheProducerReadsItsClient(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription] = $this->namedScene(Contract::SCHEDULE);

		$dueAt = SubscriptionPayment::model()
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC])
			->getValue('dueAt');

		$path = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements';

		$this->assertNamed(self::AT_PRODUCER, self::IN_AMAP, 'chez le producteur', [
			'l\'onglet des échéances' => $path.'?mode=scheduled',
			'la page d\'une échéance' => $path.'/echeances/'.$dueAt
		]);

		$this->assertNamedIn($this->pointagePdf($eProducer, $dueAt), self::AT_PRODUCER, self::IN_AMAP, 'le pointage imprimé');

	}

	public function testASaleOfTheProducerReadsItsClient(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution] = $this->namedScene();

		$eDistribution = $this->nth($cDistribution, 0);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');

		$eSale = SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistribution['id']))->first();
		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		$this->assertNamed(self::AT_PRODUCER, self::IN_AMAP, 'chez le producteur', [
			'« À chaque distribution »' => 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=sale'
		]);

	}

	/** Agathe devient Bertrande chez le producteur : elle y passe derrière Barnabé, qu'elle précède au bureau. */
	/** Point 6. */
	public function testCollectingOnTheSheetNamesTheRow(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene();

		$eDistribution = $this->nth($cDistribution, 0);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistribution['id']));

		foreach([
			'producer' => [$this->userProducer, $this->structureFirst, 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'], self::AT_PRODUCER, self::IN_AMAP],
			'amap' => [self::USER, $this->amap, 'ferme/'.$this->amap, self::IN_AMAP, self::AT_PRODUCER]
		] as $origin => [$user, $structureId, $path, $named, $other]) {

			$this->connect($user);

			$eSubscriptionRow = $this->viewData($path.'/distributions/'.$eDistribution['id'].'/feuille')->cProducer[$eProducer['id']]['cSubscription'][$eSubscription['id']];

			$action = $this->executePageAction('amap/sheet:doPay', $input = [
				'id' => $structureId,
				'origin' => $origin,
				'producer' => $eProducer['id'],
				'distribution' => $eDistribution['id'],
				'subscription' => $eSubscriptionRow['id'],
				'method' => $eSubscriptionRow['cMethod']->first()['id']
			]);

			$this->assertEquals(\ViewAction::class, get_class($action), 'témoin : l\'encaissement est refusé');

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

			$this->assertNamedIn(AlertUi::getSuccess(...$data->success), $named, $other, 'le message de l\'encaissement, origine '.$origin);

			$this->executePage('amap/sheet:doPayCancel', ['key' => $data->paid['key']] + $input);

		}

	}

	/** Point 7 : deux contrats dont l'un est partagé, « l'un ou l'autre », et une seule vente pour les deux. */
	public function testThePrintedSheetSendsBackToTheRowByItsName(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene();

		$eStructureAmap = $this->getStructure($this->amap);
		$eDistribution = $this->nth($cDistribution, 0);

		$this->connect(self::USER);

		$eContractOther = $this->contractOther($eStructureAmap, $eSubscription['contract'], $cDistribution, $this->sceneProduct);
		$this->tune($eContractOther, ['paymentMode' => Contract::SALE]);

		$eSubscriptionOther = $this->engage($eStructureAmap, $eContractOther, $eSubscription['customer'], $this->sceneProduct, $this->scenePoint, $cDistribution);

		// Sans `build()`, comme au point 4.
		Subscription::model()->update($eSubscriptionOther, ['customerSecond' => $this->customer($eStructureAmap, 'Clothilde'), 'secondPickup' => Subscription::EITHER]);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		$this->connect($this->userProducer);
		SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistribution['id']));

		foreach([
			[$this->sheetPdf($eProducer, $eDistribution, $eProducer), self::AT_PRODUCER, self::IN_AMAP, 'la feuille imprimée du producteur'],
			[$this->sheetPdf($eProducer, $eDistribution), self::IN_AMAP, self::AT_PRODUCER, 'la feuille imprimée du bureau']
		] as [$html, $named, $other, $screen]) {
			$this->assertTrue(preg_match('/Compté avec [^<]*'.$named.'/', $html) === 1, $screen.' ne renvoie pas au rang qui porte la vente');
			$this->assertNamedIn($html, $named, $other, $screen);
		}

	}

	public function testAListOfTheProducerIsSortedByTheNameItShows(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene(Contract::SCHEDULE, 'Barnabé');

		$dueAt = SubscriptionPayment::model()
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC])
			->getValue('dueAt');

		$pathProducer = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'];
		$pathAmap = 'ferme/'.$this->amap;

		$sheet = '/distributions/'.$this->nth($cDistribution, 0)['id'].'/feuille';
		$contract = '/contrats/'.$eSubscription['contract']['id'];

		$screens = [
			'la feuille' => $pathProducer.$sheet,
			'le contrat' => $pathProducer.$contract,
			'l\'onglet des échéances' => $pathProducer.'/reglements?mode=scheduled',
			'la page d\'une échéance' => $pathProducer.'/reglements/echeances/'.$dueAt
		];

		foreach($screens as $screen => $path) {
			$this->assertTrue($this->precedes($this->renderRoute($path), 'Barnabé', self::AT_PRODUCER), $screen.' du producteur range ses clients sous un autre nom que le sien');
		}

		$this->connect(self::USER);

		$this->assertTrue($this->precedes($this->renderRoute($pathAmap.$sheet), self::IN_AMAP, 'Barnabé'), 'la feuille du bureau range les adhérents sous le nom du producteur');
		$this->assertTrue($this->precedes($this->renderRoute($pathAmap.'/producteurs/'.$eProducer['id'].$contract), self::IN_AMAP, 'Barnabé'), 'le contrat vu du bureau range les adhérents sous le nom du producteur');

	}

	public function testTheBalanceOfAContractPaidAtEachDeliveryNamesHerBySide(): void {
		$this->assertBalanceNamed(Contract::SALE);
	}

	/** La cagnotte est celle de la fiche client : le bureau y lit pourtant la fiche de l'AMAP. */
	public function testTheBalanceOfAContractPaidByItsWalletNamesHerBySide(): void {
		$this->assertBalanceNamed(Contract::WALLET);
	}

	/** Le panneau d'archivage d'un contrat qui laisse une livraison à régler, puis son bilan et l'export du bilan. */
	private function assertBalanceNamed(string $paymentMode): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene($paymentMode, 'Barnabé');

		$eContract = $eSubscription['contract'];
		$eDistribution = $this->nth($cDistribution, 0);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		$this->deliver($eContract, $eDistribution);

		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($cDistribution->last()))->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$sides = [
			'chez le producteur' => [$this->userProducer, self::AT_PRODUCER, self::IN_AMAP, 'producer'],
			'au bureau' => [self::USER, self::IN_AMAP, self::AT_PRODUCER, 'amap'],
			// Une origine forgée : le producteur n'est pas du bureau.
			'chez le producteur qui se dit du bureau' => [$this->userProducer, self::AT_PRODUCER, self::IN_AMAP, 'amap']
		];

		foreach($sides as $where => [$user, $named, $other, $origin]) {

			$this->connect($user);

			$body = $this->archivePanel($eContract, $origin)['body'];

			$this->assertNamedIn($body, $named, $other, $where.', le panneau d\'archivage');
			$this->assertEquals($origin === 'amap' and $user === self::USER, $this->precedes($body, $named, 'Barnabé'), $where.', le panneau d\'archivage range sous un autre nom que le sien');

		}

		$this->connect($this->userProducer);
		$this->archiveWith($eContract);

		$tab = '/contrats/'.$eContract['id'].'/bilan';

		$this->assertNamed(self::AT_PRODUCER, self::IN_AMAP, 'chez le producteur', ['le bilan du contrat' => 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].$tab]);

		$this->connect(self::USER);
		$this->assertNamed(self::IN_AMAP, self::AT_PRODUCER, 'au bureau', ['le bilan du contrat' => 'ferme/'.$this->amap.'/producteurs/'.$eProducer['id'].$tab]);

		foreach($sides as $where => [$user, $named, , $origin]) {

			$this->connect($user);

			$action = $this->executePageAction('amap/contract:exportBalance', ['id' => $eContract['id'], 'origin' => $origin], 'GET');
			$lines = new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action);

			$this->assertEquals(($named === self::AT_PRODUCER) ? ['Barnabé', $named] : [$named, 'Barnabé'], array_column(array_slice($lines, 1), 1), $where.', l\'export du bilan nomme ou range autrement que l\'écran');

		}

	}

	/** La seconde adhérente n'est cliente que de l'AMAP : le producteur la nomme comme elle. */
	public function testTheSecondMemberKeepsItsNameAtTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene(second: 'Camille');

		$eCustomerSecond = $this->customer($this->getStructure($this->amap), 'Clothilde');

		// Sans `build()` : la désignation est éprouvée par `SubscriptionInvitationTest`, et seul compte ici ce que l'écran nomme.
		Subscription::model()->update($eSubscription, ['customerSecond' => $eCustomerSecond, 'secondPickup' => Subscription::EITHER]);

		$eSubscriptionDistribution = $this->subscriptionDistribution($eSubscription, $this->nth($cDistribution, 0));

		$this->connect($this->userProducer);

		foreach([
			'la feuille' => 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/distributions/'.$this->nth($cDistribution, 0)['id'].'/feuille',
			'le panneau d\'une absence' => substr(SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution, Subscription::PRODUCER), 1)
		] as $screen => $url) {

			$html = $this->renderRoute($url);

			$this->assertTrue(str_contains($html, 'Clothilde'), $screen.' nomme la seconde adhérente');
			$this->assertNamedIn($html, self::AT_PRODUCER, self::IN_AMAP, $screen.' partagée');

		}

		// Le jour où Clothilde retire seule, elle passe derrière Camille, que la titulaire précéderait.
		Subscription::model()->update($eSubscription, ['secondPickup' => Subscription::ALTERNATE, 'secondFrom' => $this->getDeliveryDate($this->nth($cDistribution, 0))]);

		$this->assertTrue(
			$this->precedes($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/distributions/'.$this->nth($cDistribution, 1)['id'].'/feuille'), 'Camille', 'Clothilde'),
			'la feuille range la seconde adhérente, qui retire seule, au rang de la titulaire'
		);

	}

	/** Le nom qu'un producteur donne à sa cliente ne sort pas de chez lui, l'adresse d'un panneau fût-elle la sienne. */
	public function testTheNameOfTheProducerStaysAtTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene();

		$eSubscriptionDistribution = $this->subscriptionDistribution($eSubscription, $this->nth($cDistribution, 0));

		// Une référente n'est membre que de l'AMAP, quand le compte du bureau l'est aussi de la structure productrice
		$this->customer($this->getStructure($this->amap), 'Référente', $this->getUser($this->userEmployee));

		$this->connect(self::USER);
		$this->designate($eProducer, $this->getUser($this->userEmployee));

		// Sans `build()` : le réglage qui laisse la référente poser une absence avant le délai, que `SubscriptionAbsenceTest` éprouve.
		$eProducer['absenceBy'] = new \Set([Producer::CUSTOMER, Producer::REFERENT]);
		Producer::model()->select(['absenceBy'])->update($eProducer);

		$this->connect($this->userEmployee);

		$html = $this->renderRoute(substr(SubscriptionDistributionUi::urlAbsent($eSubscriptionDistribution, Subscription::PRODUCER), 1));

		$this->assertNamedIn($html, self::IN_AMAP, self::AT_PRODUCER, 'le panneau d\'une absence ouvert par la référente');

	}

	/** La vente porte la fiche du producteur : le bureau, qui ne la connait pas, y lisait un nom que son AMAP n'a pas. */
	public function testASaleThatRefusesNamesItsCustomerOnEachSide(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene();

		$eDistribution = $this->nth($cDistribution, 0);
		$eDistributionHost = $this->nth($cDistribution, 1);

		SaleLib::createByDistribution($eProducer, $eDistribution);

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDistribution['shopDate'])
			->whereCustomer($eSubscription['customerProducer'])
			->get();

		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		$postpone = ['producer' => $eProducer['id'], 'postponedTo' => $eDistributionHost['id']];

		$this->connect(self::USER);

		$this->assertNamed(self::IN_AMAP, self::AT_PRODUCER, 'au bureau', [
			'le panneau d\'annulation' => 'amap/distribution:cancel?id='.$eDistribution['id'],
			'le panneau de report' => 'amap/distribution:postpone?id='.$eDistribution['id'].'&'.http_build_query($postpone)
		]);

		$this->assertRefusalNamed(self::IN_AMAP, self::AT_PRODUCER, 'au bureau', [
			'l\'annulation' => ['amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]],
			'le changement de jour' => ['amap/distribution:doUpdate', ['id' => $eDistribution['id'], 'deliveryDate' => date('Y-m-d', strtotime($this->getDeliveryDate($eDistribution).' + 1 day')), 'slotStart' => '', 'slotEnd' => '']],
			'le report' => ['amap/distribution:doPostpone', ['id' => $eDistribution['id']] + $postpone]
		]);

		$this->connect($this->userProducer);

		$this->assertRefusalNamed(self::AT_PRODUCER, self::IN_AMAP, 'chez le producteur', [
			'le report' => ['amap/index:doPostponeDelivery', ['id' => $this->structureFirst, 'distribution' => $eDistribution['id']] + $postpone]
		]);

	}

	/** La date annulée fait suivre le panier qu'elle accueillait, et la vente livrée de la date suivante refuse le geste. */
	public function testTheSaleOfTheNextDateNamesItsCustomerInTheAmap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription, $cDistribution] = $this->namedScene();

		$eDistributionHost = $this->nth($cDistribution, 1);
		$eDistributionNext = $this->nth($cDistribution, 2);

		$this->connect(self::USER);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doPostpone', [
			'id' => $this->nth($cDistribution, 0)['id'],
			'producer' => $eProducer['id'],
			'postponedTo' => $eDistributionHost['id']
		]), 'témoin : la livraison ne se reporte pas');

		SaleLib::createByDistribution($eProducer, $eDistributionNext);

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDistributionNext['shopDate'])
			->whereCustomer($eSubscription['customerProducer'])
			->get();

		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		$this->connect(self::USER);

		$this->assertRefusalNamed(self::IN_AMAP, self::AT_PRODUCER, 'au bureau', [
			'l\'annulation de la date d\'accueil' => ['amap/distribution:doCancelCollection', ['ids' => [$eDistributionHost['id']]]]
		]);

	}

	public function testTheWaitingListNamesItsCustomerOnEachSide(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription] = $this->namedScene();

		$this->tune($eSubscription['contract'], ['places' => 5]);

		// Sans `ContractWaitingLib::create()`, qui veut un contrat complet que l'adhérente ne tient pas : seul compte ici son nom.
		$eContractWaiting = new ContractWaiting(['contract' => $eSubscription['contract'], 'customer' => $eSubscription['customer'], 'listedAt' => \Clock::datetime()]);
		ContractWaiting::model()->insert($eContractWaiting);

		$path = '/contrats/'.$eSubscription['contract']['id'].'/attente';

		$this->connect($this->userProducer);
		$this->assertNamed(self::AT_PRODUCER, self::IN_AMAP, 'chez le producteur', ['la liste d\'attente' => 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].$path]);

		$this->connect(self::USER);
		$this->assertNamed(self::IN_AMAP, self::AT_PRODUCER, 'au bureau', ['la liste d\'attente' => 'ferme/'.$this->amap.'/producteurs/'.$eProducer['id'].$path]);

	}

	/** Le refus de chaque geste nomme l'adhérente, et par ce nom seulement. */
	private function assertRefusalNamed(string $named, string $other, string $where, array $gestures): void {

		foreach($gestures as $gesture => [$path, $input]) {

			$action = $this->executePageAction($path, $input);

			$this->assertTrue($action instanceof \FailAction, 'témoin : '.$where.', '.$gesture.' n\'est pas refusé');

			if($action instanceof \FailAction) {
				$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
				$this->assertNamedIn(is_string($fail) ? $fail : implode(' ', array_column($fail->format(), 1)), $named, $other, $where.', le refus pour '.$gesture);
			}

		}

	}

	/** Chaque écran nomme l'adhérente, et par ce nom seulement. */
	private function assertNamed(string $named, string $other, string $where, array $screens): void {

		foreach($screens as $screen => $path) {

			$this->assertNamedIn($this->renderRoute($path), $named, $other, $where.', '.$screen);
		}

	}

	private function assertNamedIn(string $html, string $named, string $other, string $screen): void {

		$this->assertTrue(str_contains($html, $named), $screen.' ne la nomme pas '.$named);
		$this->assertFalse(str_contains($html, $other), $screen.' la nomme '.$other);

	}

	private function precedes(string $html, string $first, string $next): bool {

		$position = strpos($html, $first);
		$positionNext = strpos($html, $next);

		return ($position !== FALSE and $positionNext !== FALSE and $position < $positionNext);

	}

	private function sheetPdf(Producer $eProducer, Distribution $eDistribution, Producer $eProducerSide = new Producer()): string {

		$data = $this->pdfData($eProducer['amap'], $eDistribution, $eProducerSide);

		return new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected);

	}

	/** Le pointage d'une échéance par la route que `PdfLib::build()` signe. */
	private function pointagePdf(Producer $eProducer, string $date): string {

		$url = \Lime::signRemote('selling', '/amap/subscriptionPayment:getPdf?id='.$eProducer['id'].'&date='.$date);

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
		$_SERVER['REQUEST_URI'] = $url;

		try {
			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('amap/subscriptionPayment:getPdf', $get, 'GET'));
		} finally {
			$_SERVER['REQUEST_URI'] = $requestUri;
		}

		return new PdfUi()->getPointage($data->eProducer, $data->date, $data->withYear, $data->cSubscriptionPaymentPaid, $data->cSubscriptionPaymentDue, $data->figures, $data->today);

	}

	/**
	 * Une souscription signée, réglée au mode demandé, dont le producteur a renommé la cliente, et celle d'un second
	 * client qu'il n'a pas renommé.
	 *
	 * @return array{Producer, Subscription, \Collection}
	 */
	private function namedScene(string $paymentMode = Contract::SALE, ?string $second = NULL): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$this->sceneProduct = $eProduct;
		$this->scenePoint = $ePoint;

		$this->tune($eContract, ['paymentMode' => $paymentMode]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, self::IN_AMAP), $eProduct, $ePoint, $cDistribution);

		if($second !== NULL) {
			$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $second), $eProduct, $ePoint, $cDistribution);
		}

		// Sans `build()` : le nom qu'un producteur donne à sa cliente ne dépend pas de l'AMAP, et ce test le veut autre.
		$this->inStructure($this->getStructure($this->structureFirst), function() use($eSubscription) {
			\selling\Customer::model()
				->whereId($eSubscription['customerProducer'])
				->update(['firstName' => self::AT_PRODUCER, 'lastName' => 'ZZCHEZ LE PRODUCTEUR', 'name' => self::AT_PRODUCER.' ZZCHEZ LE PRODUCTEUR']);
		});

		$this->connect($this->userProducer);

		return [$this->producer($eContract), SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $cDistribution];

	}

	private function subscriptionDistribution(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select('id')
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

}
