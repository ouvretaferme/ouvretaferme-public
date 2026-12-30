<?php
namespace amap;

/**
 * Où se comptent les paniers reportés d'une souscription : à la date qui les sert, sur la fiche de
 * l'adhérent comme dans la grille des mois du producteur (glaçon du 2026-12-22).
 *
 * 1. deux livraisons reportées à la même date y comptent deux paniers, chacun nommé par sa date
 *    d'origine : la fiche n'en comptait qu'un, le dernier lu. La date d'accueil refuse alors
 *    l'absence en les nommant, et le document remis à l'adhérent les cite aussi ;
 * 2. une date d'accueil que l'adhérent n'a pas retenue n'a qu'une ligne sur sa fiche, qui porte les
 *    deux paniers : elle en avait une par panier ;
 * 3. la grille du mois ne coche plus la date quittée, et la date d'accueil porte la quantité ;
 * 4. le montant d'un mois suit le panier reporté au mois d'après, comme les paniers de la frise, et
 *    les mois d'une souscription s'additionnent toujours en son montant ;
 * 5. un panier reporté après la fin du contrat reste au mois de sa date d'origine : il n'a aucune
 *    colonne où se compter, et le montant du mois le perdrait ;
 * 6. le panneau « Résilier » dit chaque panier qui se servira encore après la fin choisie, à sa date
 *    d'accueil : il en annonçait trois sur neuf quand le troisième se servait un mois plus tard ;
 * 7. une absence reportée après la fin se sert encore quand le producteur annule la livraison qu'elle a quittée,
 *    et le panneau « Résilier » l'annonce ; que sa vente soit annulée, elle ne se sert plus nulle part, et le
 *    panneau la tait.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de dix jeudis lue depuis le 1er juin 2026 : cinq en
 * juillet, quatre en août, un en septembre. Les livraisons sont reportées par le geste du producteur
 * (`DistributionHolderLib::postponeDelivery()`), sur le panneau que sa page prépare.
 *
 * Aucun courriel ne part : `MailSetting::$devSendOnly` est vidé, et `SendLib::send()` rend la main
 * en dev pour toute adresse qui n'y est pas.
 *
 * Lancement : dev/test package=amap file=PostponedCount
 */
class PostponedCountTest extends SubscriptionFixtureTest {

	public function init(): void {

		parent::init();

		$this->seedAmapBlank();

		\mail\MailSetting::$devSendOnly = [];

	}

	public function testTwoDeliveriesPostponedToTheSameDateCountTwice(): void {

		[$eContract, $eSubscription, $cDistribution] = $this->postponeScene();

		if($eContract->empty()) {
			return;
		}

		$eDistributionHost = $this->nth($cDistribution, 6);

		$this->postpone($eContract, $this->nth($cDistribution, 3), $eDistributionHost);
		$this->postpone($eContract, $this->nth($cDistribution, 4), $eDistributionHost);

		$lines = $this->sheet($eSubscription);

		$this->assertEquals([1.0, []], $lines['2026-08-06'], 'témoin : une date sans report ne sert pas son seul panier');
		$this->assertEquals([3.0, ['2026-07-23', '2026-07-30']], $lines['2026-08-13'], 'la date d\'accueil ne compte pas son panier et les deux reportés, chacun de sa date');
		$this->assertEquals([0.0, []], $lines['2026-07-23'], 'la date quittée sert encore un panier');

		$eSubscriptionDistributionHost = SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistributionHost)
			->get();

		SubscriptionDistributionLib::prepareHosting($eSubscriptionDistributionHost);

		$this->assertFalse($eSubscriptionDistributionHost->acceptRelease(), 'une date qui accueille deux paniers accepte une absence');

		$this->assertEquals(2, substr_count($this->engagement($eSubscription), 'et le panier du'), 'le document de l\'adhérent ne cite pas les deux paniers reportés');

	}

	public function testAHostDateOutsideTheSubscriptionHasOneLine(): void {

		// Le 3 septembre n'est pas au contrat : le geste du producteur l'y ajoute, et la souscription
		// signée n'en porte aucune ligne.
		[$eContract, $eSubscription, $cDistribution] = $this->postponeScene(outside: TRUE);

		if($eContract->empty()) {
			return;
		}

		$this->postpone($eContract, $this->nth($cDistribution, 3), $this->nth($cDistribution, 9));
		$this->postpone($eContract, $this->nth($cDistribution, 4), $this->nth($cDistribution, 9));

		$dates = [];

		foreach($this->member($eSubscription) as $eSubscriptionDistribution) {
			$dates[] = $this->getDeliveryDate($eSubscriptionDistribution['distribution']);
		}

		$this->assertEquals(1, count(array_keys($dates, '2026-09-03', TRUE)), 'la date d\'accueil n\'a pas une seule ligne sur la fiche');
		$this->assertEquals([2.0, ['2026-07-23', '2026-07-30']], $this->sheet($eSubscription)['2026-09-03'], 'la date d\'accueil ne porte pas les deux paniers reportés');

	}

	public function testTheMonthFollowsTheDateThatServesTheBasket(): void {

		[$eContract, $eSubscription, $cDistribution] = $this->postponeScene();

		if($eContract->empty()) {
			return;
		}

		[$pricesBefore, $basketsBefore, $amountBefore] = $this->months($eContract, $eSubscription);

		$price = $pricesBefore['2026-09'];

		$this->assertTrue($price > 0.0, 'le décor ne porte pas de prix, et les montants ne prouveraient rien');
		$this->assertEquals([5.0, 4.0, 1.0], array_values($basketsBefore), 'témoin : la saison n\'a pas ses cinq, quatre et un paniers');

		$this->postpone($eContract, $this->nth($cDistribution, 3), $this->nth($cDistribution, 6));
		$this->postpone($eContract, $this->nth($cDistribution, 4), $this->nth($cDistribution, 6));

		[$prices, $baskets, $amount] = $this->months($eContract, $eSubscription);

		$this->assertEquals([3.0, 6.0, 1.0], array_values($baskets), 'la frise ne compte pas les paniers au mois qui les sert');
		$this->assertEquals([3 * $price, 6 * $price, $price], array_values($prices), 'le montant du mois ne suit pas les paniers reportés');
		$this->assertEquals([$amountBefore, $amountBefore], [$amount, round(array_sum($prices), 2)], 'le report change le montant, ou les mois ne s\'additionnent plus en lui');

		$eContractRead = $this->readMonth($eContract, '2026-07');
		$cell = fn(int $position): string => new \ReflectionMethod(ContractUi::class, 'getPeriodCell')->invoke(NULL, $eContractRead['cSubscription'][$eSubscription['id']], $this->nth($cDistribution, $position), $eContractRead['eDistributionNext']);

		$this->assertEquals('1', strip_tags($cell(2)), 'témoin : une date servie n\'attend pas son panier');
		$this->assertEquals([FALSE, ''], [str_contains($cell(3), \Asset::icon('check2')), strip_tags($cell(3))], 'la date quittée est encore cochée, ou y écrit une quantité');
		$this->assertEquals([0.0, 3.0], [$eContractRead['cSubscription'][$eSubscription['id']]['quantitiesServed'][$this->nth($cDistribution, 3)['id']], $eContractRead['cSubscription'][$eSubscription['id']]['quantitiesServed'][$this->nth($cDistribution, 6)['id']]], 'la grille ne sert pas les paniers à la date d\'accueil');
		$this->assertEquals('3', strip_tags($cell(6)), 'la case de la date d\'accueil ne dit pas ses trois paniers');

	}

	public function testABasketServedAfterTheContractKeepsItsMonth(): void {

		[$eContract, $eSubscription, $cDistribution] = $this->postponeScene(outside: TRUE);

		if($eContract->empty()) {
			return;
		}

		[$pricesBefore, , $amountBefore] = $this->months($eContract, $eSubscription);

		$this->postpone($eContract, $this->nth($cDistribution, 3), $this->nth($cDistribution, 9));

		[$prices, $baskets, $amount] = $this->months($eContract, $eSubscription);

		$this->assertEquals(['2026-07' => 4.0, '2026-08' => 4.0], $baskets, 'témoin : le panier parti après la fin du contrat compte encore dans la frise');
		$this->assertEquals($pricesBefore, $prices, 'le panier servi après la fin du contrat sort du montant de son mois');
		$this->assertEquals([$amountBefore, $amountBefore], [$amount, round(array_sum($prices), 2)], 'les mois ne s\'additionnent plus au montant de la souscription');

	}

	public function testTheCancelPanelSaysTheBasketsServedAfterTheEnd(): void {

		[$eContract, $eSubscription, $cDistribution] = $this->postponeScene();

		if($eContract->empty()) {
			return;
		}

		$panel = fn(int $position): array => $this->cancelPanel($eSubscription, $this->nth($cDistribution, $position));

		$rows = fn(int $left, string ...$days) => [
			[s("Distributions"), s("{value} sur {total}", ['value' => $left, 'total' => 10])],
			...array_map(fn(string $day) => [s("Panier reporté"), s("servi le {value}", \util\DateUi::numeric($day, \util\DateUi::DATE))], $days)
		];

		$this->assertEquals($rows(5), $panel(4), 'témoin : une souscription sans report annonce un panier servi après sa fin');

		$this->postpone($eContract, $this->nth($cDistribution, 4), $this->nth($cDistribution, 7));
		$this->postpone($eContract, $this->nth($cDistribution, 3), $this->nth($cDistribution, 6));

		$this->assertEquals($rows(5, '2026-08-13', '2026-08-20'), $panel(4), 'le panneau ne dit pas les deux paniers reportés après la fin, dans l\'ordre des dates');
		$this->assertEquals($rows(4, '2026-08-13'), $panel(3), 'le panneau dit un panier que la résiliation retire');
		$this->assertEquals($rows(7, '2026-08-20'), $panel(6), 'le panneau dit un panier servi le jour de la fin, ou tait celui d\'après');

		// Ce que le panneau annonce est bien servi : la date d'accueil garde le panier reporté, sans le sien.
		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $this->getDeliveryDate($this->nth($cDistribution, 3)),
			'canceledReason' => 'zzTest report'
		]);

		$this->connect(self::USER);

		$this->assertEquals([1.0, ['2026-07-23']], $this->sheet($eSubscription)['2026-08-13'] ?? NULL, 'le panier annoncé après la fin n\'est pas servi');

	}

	public function testTheCancelPanelSaysAMovedBasketAsLongAsItIsServed(): void {

		[$eContract, $eSubscription, $cDistribution] = $this->postponeScene();

		if($eContract->empty()) {
			return;
		}

		$eSubscriptionDistribution = SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($this->nth($cDistribution, 3))
			->get();

		SubscriptionDistributionLib::absent($eSubscriptionDistribution, ['postponedTo' => (string)$this->nth($cDistribution, 6)['id']]);

		$postponed = fn(): array => array_column(array_filter(
			$this->cancelPanel($eSubscription, $this->nth($cDistribution, 4)),
			fn(array $row) => $row[0] === s("Panier reporté")
		), 1);

		$this->assertEquals([s("servi le {value}", \util\DateUi::numeric('2026-08-13', \util\DateUi::DATE))], $postponed(), 'témoin : le panneau tait l\'absence reportée après la fin');

		$this->connect(self::USER);

		$this->assertEquals([2.0, ['2026-07-23']], $this->sheet($eSubscription)['2026-08-13'] ?? NULL, 'témoin : la date d\'accueil ne sert pas le panier reporté');

		$this->cancelDelivery($eContract, $this->nth($cDistribution, 3));

		$this->assertEquals([s("servi le {value}", \util\DateUi::numeric('2026-08-13', \util\DateUi::DATE))], $postponed(), 'le panneau tait un panier déplacé avant l\'annulation de la livraison qu\'il a quittée');

		$this->connect(self::USER);

		$this->assertEquals([2.0, ['2026-07-23']], $this->sheet($eSubscription)['2026-08-13'] ?? NULL, 'l\'annulation de la livraison quittée retire le panier de sa date d\'accueil');

		SaleLib::createByDistribution($eContract['producer'], $this->nth($cDistribution, 6));

		\selling\SaleLib::updatePreparationStatusCollection(
			\selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereShopDate($this->nth($cDistribution, 6)['shopDate'])
				->whereCustomer(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['customerProducer'])
				->getCollection(),
			\selling\Sale::CANCELED
		);

		$this->assertEquals([], $postponed(), 'le panneau annonce un panier que sa vente annulée ne sert plus');

	}

	/** Les lignes du panneau « Résilier » du producteur, sans la dernière, qui dit le montant. */
	private function cancelPanel(Subscription $eSubscription, Distribution $eDistributionLast): array {

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/subscription:cancel', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER, 'endAt' => $this->getDeliveryDate($eDistributionLast)], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$rows = [];
		preg_match_all('#<dt>(.*?)</dt>\s*<dd>(.*?)</dd>#s', new SubscriptionUi()->cancel($data->e, $data->cDistribution)->body, $rows, PREG_SET_ORDER);

		return array_slice(array_map(fn(array $row) => [strip_tags($row[1]), strip_tags($row[2])], $rows), 0, -1);

	}

	/**
	 * Une saison de dix jeudis et une souscription signée sur toutes les dates du contrat. Avec
	 * `$outside`, le contrat finit le 31 août et le producteur ne tient pas le jeudi 3 septembre.
	 */
	private function postponeScene(bool $outside = FALSE): array {

		if($this->assertFixtures() === FALSE) {
			return [new Contract(), new Subscription(), new \Collection()];
		}

		$this->connect(self::USER);

		$this->setClock('2026-06-01 10:00:00');

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(10);

		$kept = $cDistribution->getIds();

		if($outside) {

			$eDistributionLast = $this->nth($cDistribution, 9);

			$this->tune($eContract, ['endAt' => '2026-08-31']);

			// Un état que le bureau produit en retirant le producteur d'une date, écrit ici avant toute
			// souscription.
			DistributionHolder::model()
				->whereProducer($eContract['producer'])
				->whereDistribution($eDistributionLast)
				->delete();

			$kept = array_values(array_diff($kept, [$eDistributionLast['id']]));

		}

		$eCustomer = $this->customer($eStructureAmap, 'Adèle', email: 'zztest.accueil.adele@example.org');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution, $kept);

		return [$eContract, $eSubscription, $cDistribution];

	}

	/** Le report d'une livraison, posé par le producteur sur ce que le panneau de sa page prépare. */
	private function postpone(Contract $eContract, Distribution $eDistribution, Distribution $eDistributionHost): void {

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/index:postponeDelivery', [
			'id' => $this->structureFirst,
			'producer' => $eContract['producer']['id'],
			'distribution' => $eDistribution['id'],
			'postponedTo' => $eDistributionHost['id']
		], 'GET');

		$eDistributionHolder = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistributionHolder;

		DistributionHolderLib::postponeDelivery($eDistributionHolder, ['postponedTo' => $eDistributionHost['id']], 'producer');

	}

	/** L'annulation d'une livraison par le producteur, sur ce que le panneau de sa page prépare. */
	private function cancelDelivery(Contract $eContract, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/index:cancelDelivery', [
			'id' => $this->structureFirst,
			'producer' => $eContract['producer']['id'],
			'distribution' => $eDistribution['id']
		], 'GET');

		DistributionHolderLib::cancelDelivery(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eDistributionHolder, ['message' => '']);

	}

	/** Les lignes que la fiche de l'adhérent montre, préparées comme sa page les prépare. */
	private function member(Subscription $eSubscription): \Collection {

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());
		$cSubscriptionDistribution = SubscriptionDistributionLib::getBySubscription($eSubscriptionRead);

		SubscriptionDistributionLib::fillInContract($eSubscriptionRead, $cSubscriptionDistribution);
		SubscriptionLib::fillAmounts($eSubscriptionRead, $eSubscriptionRead['keptInContract'], $eSubscriptionRead['absentInContract']);
		SubscriptionDistributionLib::fillWithdrawn($eSubscriptionRead, $cSubscriptionDistribution);
		SubscriptionDistributionLib::fillWithdrawnReplaced($eSubscriptionRead);

		$eSubscriptionRead['absencesLeft'] = SubscriptionLib::getAbsencesLeft($eSubscriptionRead, SubscriptionDistributionLib::countBySubscription($eSubscriptionRead));
		SubscriptionDistributionLib::fillGestures($eSubscriptionRead, $cSubscriptionDistribution);

		return SubscriptionDistributionLib::getForMember($eSubscriptionRead, $cSubscriptionDistribution);

	}

	/** Par jour de la fiche : les paniers remis, et le jour d'origine de ceux qui y sont reportés. */
	private function sheet(Subscription $eSubscription): array {

		$lines = [];

		foreach($this->member($eSubscription) as $eSubscriptionDistribution) {

			$origins = $eSubscriptionDistribution['cSubscriptionDistributionHosted']->makeArray(fn(SubscriptionDistribution $eSubscriptionDistributionHosted) => $this->getDeliveryDate($eSubscriptionDistributionHosted['distribution']));

			$lines[$this->getDeliveryDate($eSubscriptionDistribution['distribution'])] = [(float)$eSubscriptionDistribution['quantity'], $origins];

		}

		return $lines;

	}

	/** Le contrat tel que l'onglet Adhérents le prépare pour ce mois. */
	private function readMonth(Contract $eContract, string $month): Contract {

		$action = $this->executePageAction('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'], ['month' => $month], 'GET');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eContract;

	}

	/** Par mois daté : ce que la souscription y doit et les paniers de la frise, puis son montant. */
	private function months(Contract $eContract, Subscription $eSubscription): array {

		$prices = [];
		$baskets = [];

		$this->connect($this->userProducer);

		$months = array_keys(array_filter($this->readMonth($eContract, '2026-07')['periodMonths'], fn(?array $monthData) => $monthData !== NULL));

		foreach($months as $month) {

			$eContractRead = $this->readMonth($eContract, $month);

			$prices[$month] = $eContractRead['cSubscription'][$eSubscription['id']]['amountMonth'];
			$baskets[$month] = $eContractRead['periodMonths'][$month]['baskets'];

		}

		return [$prices, $baskets, round($eContractRead['cSubscription'][$eSubscription['id']]['amount'], 2)];

	}

}
?>
