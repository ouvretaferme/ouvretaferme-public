<?php
namespace amap;

/**
 * Les rangs des règlements au téléphone, dans l'onglet du producteur, sur la page d'une échéance et sur la page
 * Cagnottes du bureau.
 *
 * 1. chaque rang portait une roue : il ouvre son menu, dont la première entrée mène où mène son nom au bureau ;
 * 2. « Règlement » se redisait à chaque rang, et « Chèque à remettre » aussi quand toute la date attend ses chèques :
 *    la tête de la date les compte, et le rang ne dit que ce qui s'en écarte. Une date où un règlement est venu
 *    d'un autre moyen garde l'état de chacun ;
 * 3. sous « Chèques à remettre », un rang redisait le titre du groupe : il compte ses chèques ;
 * 4. « Créditer » se posait à côté de la roue d'une cagnotte : il est dans le menu et au glissé, le bouton reste au
 *    bureau ;
 * 5. la page Cagnottes du bureau nommait un adhérent comme le client du producteur, et non comme sa fiche dans l'AMAP.
 *
 * Décor : `SubscriptionFixtureTest`, douze distributions à 50 €, la date du jour posée à la première.
 *
 * Lancement : dev/test package=amap file=PaymentRows
 */
class PaymentRowsTest extends SubscriptionFixtureTest {

	/** Même raison que `SheetTest::tearDown()` : les moyens se mémoïsent par processus. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache(new \structure\Structure(['id' => $this->structureFirst]));

	}

	/** Points 1 et 2. */
	public function testAScheduledRowOpensItsMenu(): void {

		[$eProducer, $dueDates, $cSubscription] = $this->checkScene();

		if($eProducer === NULL) {
			return;
		}

		// L'onglet ajoute à la date du jour la prochaine, repliée.
		foreach([
			['l\'onglet', '/reglements?mode=scheduled', 2 * count($cSubscription)],
			['la page de l\'échéance', '/reglements/echeances/'.$dueDates[0], count($cSubscription)]
		] as [$name, $path, $count]) {

			$rows = $this->rows('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].$path, '.amap-payment-schedule > .util-table-row:not([data-checks])');

			$this->assertEquals($count, count($rows), 'témoin : '.$name.' n\'a pas un rang par adhérent et par date');

			foreach($rows as $row) {
				$this->assertRowOpens($row, $name);
				$this->assertEquals(0, $row->querySelectorAll('[data-label="Règlement"]')->length, $name.' redit « Règlement » à chaque rang');
				$this->assertEquals(1, $row->querySelectorAll('.util-list-swipe [data-ajax="/amap/subscriptionPayment:doReceiveCheck"]')->length, 'le chèque reçu ne se note pas au glissé sur '.$name);
			}

		}

	}

	/** Point 2. */
	public function testTheHeadOfTheDateCountsItsChecks(): void {

		[$eProducer, $dueDates, $cSubscription] = $this->checkScene();

		if($eProducer === NULL) {
			return;
		}

		$tab = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=scheduled';
		$date = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements/echeances/'.$dueDates[0];

		$this->assertEquals(['2 chèques à remettre', 0], $this->checksSaid($tab, $dueDates[0]), 'la tête de la date ne compte pas ses chèques, ou chaque rang les redit');
		$this->assertTrue(str_contains($this->flatten($this->renderRoute($date)), '2 échéances à régler · 2 chèques à remettre'), 'la page de l\'échéance ne compte pas ses chèques en tête');
		$this->assertEquals(0, $this->countSaid($date), 'chaque rang de la page redit « Chèque à remettre »');

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($cSubscription[0], $dueDates[0])]));

		$this->assertEquals(['1 chèque à remettre', 0], $this->checksSaid($tab, $dueDates[0]), 'un chèque reçu compte encore en tête, ou ramène l\'état des autres');
		$this->assertTrue(str_contains($this->flatten($this->renderRoute($tab)), 'Chèque reçu par le producteur'), 'le rang ne dit plus que son chèque est reçu');

		// Les espèces acceptées en plus, seule Agathe, dont un chèque est reçu, en doit encore un à la date suivante.
		$this->tune($cSubscription[0]['contract'], ['paymentMethods' => [$this->methodCheck()['id'], $this->methodCash()]]);

		$this->assertEquals([NULL, 1], $this->checksSaid($tab, $dueDates[0]), 'une date sans chèque à remettre en annonce, ou le rang qui en doit un ne le dit plus');
		$this->assertEquals('1 chèque à remettre', $this->checksSaid($tab, $dueDates[1])[0], 'la tête d\'une date aux moyens mêlés tait son chèque');

	}

	/** Point 3. */
	public function testTheChecksGroupCountsWithoutRepeatingItsTitle(): void {

		[$eProducer, $dueDates, $cSubscription] = $this->checkScene();

		if($eProducer === NULL) {
			return;
		}

		SubscriptionPaymentLib::receiveChecks(new \Collection([$this->payment($cSubscription[0], $dueDates[0])]));

		$texts = [];

		foreach($this->rows('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=scheduled', '[data-checks]') as $row) {

			$this->assertEquals(0, $row->querySelectorAll('[data-label]')->length, 'un rang du groupe redit sa colonne');
			$this->assertEquals(1, $row->querySelectorAll('.util-table-stack-action-below [data-ajax="/amap/subscriptionPayment:doReceiveChecks"]')->length, 'le bouton dispute sa ligne au nom');

			$texts[] = $this->flatten($row->innerHTML);

		}

		$this->assertEquals(2, count($texts), 'témoin : le groupe n\'a pas ses deux adhérents');
		$this->assertTrue(str_contains($texts[0], '11 chèques sur 12'), 'le rang ne dit pas combien de chèques restent sur combien');
		$this->assertTrue(str_contains($texts[1], '12 chèques'), 'le rang ne compte pas ses chèques');
		$this->assertFalse(str_contains($texts[1], ' sur '), 'un rang sans chèque reçu parle de ceux qui le sont');
		$this->assertFalse(preg_match('/à remettre/u', implode(' ', $texts)) === 1, 'un rang redit le titre du groupe');

	}

	/** Point 1, sur facture. */
	public function testAnInvoicedRowOpensItsMenu(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $eDistribution] = $this->modeScene(Contract::INVOICE);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		SaleLib::createByDistribution($eProducer, DistributionLib::getById($eDistribution['id']));

		foreach(\selling\Sale::model()->select(\selling\Sale::getSelection())->whereShopDate($eDistribution['shopDate'])->getCollection() as $eSale) {
			$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);
		}

		$rows = $this->rows('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=invoice', '.amap-payment-invoiced > .util-table-row');

		$this->assertDiffer(0, count($rows), 'témoin : aucun rang sur facture');

		foreach($rows as $row) {
			$this->assertRowOpens($row, 'l\'onglet des factures');
			$this->assertEquals(0, $row->querySelectorAll('[data-label="Livraisons"]')->length, 'chaque rang redit « Livraisons »');
		}

	}

	/** Points 1, 4 et 5. */
	public function testAWalletRowOpensItsMenuAndKeepsTheNameOfTheAmap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eSubscription] = $this->modeScene(Contract::WALLET);

		// Sans `build()` : le nom qu'un producteur donne à son client ne dépend pas de l'AMAP, et ce test le veut autre.
		$this->inStructure($this->getStructure($this->structureFirst), function() use($eSubscription) {
			\selling\Customer::model()
				->whereId($eSubscription['customerProducer'])
				->update(['firstName' => 'Bertrande', 'lastName' => 'ZZCHEZ LE PRODUCTEUR', 'name' => 'Bertrande ZZCHEZ LE PRODUCTEUR']);
		});

		$this->connect($this->userProducer);
		[$row] = $this->rows('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=wallet', '.amap-payment-wallet > .util-table-row');

		$this->assertRowOpens($row, 'l\'onglet des cagnottes');
		$this->assertTrue(str_contains($row->querySelector('.util-list-subject')->textContent, 'Bertrande'), 'le producteur ne lit pas le nom de son client');

		$credit = '[href*="/amap/wallet:credit"]';

		$this->assertEquals(1, $row->querySelectorAll('.btn.hide-sm-down'.$credit)->length, 'le bouton « Créditer » reste sur la carte');
		$this->assertEquals(1, $row->querySelectorAll('.dropdown-item.hide-md-up'.$credit)->length, '« Créditer » manque au menu du téléphone');
		$this->assertEquals(1, $row->querySelectorAll('.util-list-swipe '.$credit)->length, '« Créditer » manque au glissé');

		$this->connect(self::USER);
		[$row] = $this->rows('ferme/'.$this->amap.'/cagnottes-adherents', '.amap-payment-wallet > .util-table-row');

		$this->assertRowOpens($row, 'la page Cagnottes du bureau');
		$this->assertTrue(str_contains($row->querySelector('.util-list-subject')->textContent, 'Agathe'), 'le bureau lit le nom que le producteur donne à son client');

		foreach([
			'« Créditer »' => 'amap/wallet:credit?id='.$eProducer['id'].'&customer='.$eSubscription['customerProducer']['id'],
			'« Créditer des cagnottes »' => 'amap/wallet:creditCollection?id='.$eProducer['id'],
			'l\'historique' => 'amap/subscriptionPayment:history?id='.$eProducer['id'].'&customer='.$eSubscription['customerProducer']['id'].'&origin=amap'
		] as $panel => $path) {

			$html = $this->renderRoute($path);

			$this->assertEquals([TRUE, FALSE], [str_contains($html, 'Agathe'), str_contains($html, 'Bertrande')], $panel.' ne nomme pas l\'adhérente comme la page Cagnottes');

		}

	}

	/** Le rang entier ouvre son menu, dont la première entrée, au téléphone seul, mène où mène son nom au bureau. */
	private function assertRowOpens(\Dom\Element $row, string $where): void {

		$name = $row->querySelector('a.util-list-subject');
		$item = $row->querySelector('.dropdown-list .dropdown-item');

		$this->assertTrue($row->classList->contains('util-table-row-open'), 'un rang ne s\'ouvre pas sur '.$where);
		$this->assertEquals(1, $row->querySelectorAll('.util-table-row-menu')->length, 'un rang garde sa roue sur '.$where);
		$this->assertTrue($name->classList->contains('util-table-row-name'), 'le nom reste un second lien dans la carte sur '.$where);
		$this->assertEquals(0, $row->querySelectorAll('.util-table-stack-action > a.btn')->length, 'un bouton posé à même la cellule couvre le rang sur '.$where);
		$this->assertEquals([$name->getAttribute('href'), TRUE], [$item?->getAttribute('href'), $item?->classList->contains('hide-md-up')], 'le menu ne commence pas par la page du nom sur '.$where);

	}

	/** Le compte de chèques que dit la tête de la date, et combien de ses rangs disent « Chèque à remettre ». */
	private function checksSaid(string $path, string $date): array {

		$title = $this->flatten($this->document($path)->getElementById(SubscriptionPaymentUi::getScheduledTitleId($date))->innerHTML);

		return [
			(preg_match('/[0-9]+ chèques? à remettre/u', $title, $matches) === 1) ? $matches[0] : NULL,
			$this->countSaid($path)
		];

	}

	private function countSaid(string $path): int {

		$count = 0;

		foreach($this->rows($path, '.amap-payment-schedule > .util-table-row:not([data-checks])') as $row) {
			$count += substr_count($this->flatten($row->innerHTML), 'Chèque à remettre');
		}

		return $count;

	}

	/** @return list<\Dom\Element> */
	private function rows(string $path, string $selector): array {
		return iterator_to_array($this->document($path)->querySelectorAll($selector), FALSE);
	}

	private function document(string $path): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString($this->renderRoute($path), LIBXML_NOERROR);
	}

	/** Agathe et Basile sur un échéancier au chèque seul, qui en attend dès la signature ; les espèces s'y ajoutent ensuite. */
	private function checkScene(): array {

		if(
			$this->assertFixtures() === FALSE or
			$this->assertDecorPresent($this->methodCheck()->notEmpty(), 'le chèque actif de la structure productrice') === FALSE
		) {
			return [NULL, [], []];
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$dueDates = $cDistribution->makeArray(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution));
		sort($dueDates);

		// Sans `build()` : le décor veut un état du contrat, que `ContractPaymentScheduleTest` éprouve par la marche du
		// règlement.
		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => $dueDates,
			'paymentCounts' => [12],
			'paymentMethods' => [$this->methodCheck()['id']],
			'paymentMethodDefault' => $this->methodCheck()
		]);

		$this->connect($this->userProducer);

		$cSubscription = array_map(
			fn(string $firstName) => $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $firstName), $eProduct, $ePoint, $cDistribution),
			['Agathe', 'Basile']
		);

		$this->setClock($dueDates[0].' 12:00:00');

		return [$this->producer($eContract), $dueDates, $cSubscription];

	}

	/** Agathe sur un contrat réglé à ce mode. */
	private function modeScene(string $paymentMode): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$this->tune($eContract, ['paymentMode' => $paymentMode]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		return [$this->producer($eContract), SubscriptionLib::getById($eSubscription['id']), $this->nth($cDistribution, 0)];

	}

	private function methodCheck(): \payment\Method {
		return $this->inStructure($this->getStructure($this->structureFirst), fn() => \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), \payment\MethodLib::CHECK));
	}

	private function payment(Subscription $eSubscription, string $dueAt): SubscriptionPayment {
		return SubscriptionPaymentLib::getForPay(SubscriptionPayment::model()->whereSubscription($eSubscription)->whereDueAt($dueAt)->getValue('id'));
	}

}
