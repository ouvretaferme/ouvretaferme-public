<?php
namespace amap;

/**
 * Ce que doit un adhérent qui a plusieurs ventes livrées à régler, dans « À chaque distribution » du producteur.
 *
 * 1. le constat d'origine : les ventes en retard d'un même adhérent se suivaient sous leurs dates sans que rien ne les
 *    additionne. Un groupe en tête dit combien il en a et leur somme, et disparait quand il n'en reste qu'une ;
 * 2. un adhérent qui n'a qu'une vente à régler n'y est pas, ni la distribution à venir dans la somme, même
 *    le jour où une autre vente de cette distribution est déjà livrée ;
 * 3. une vente sans état de règlement, que « Marquer réglée » ne sait pas solder, mène à sa feuille par un bouton ;
 * 4. au-delà de quatre adhérents, le groupe en montre trois et replie les autres sous leur nombre ;
 * 5. le groupe donnait la somme sans rien pour la recevoir : « Encaisser » règle d'un geste toutes les ventes livrées de
 *    l'adhérente, et elles seules, et le message dit la personne, le montant et le moyen ;
 * 6. une vente close compte dans la somme mais ne se règle plus : le bouton dit ce qu'il encaisse ;
 * 7. le geste est au producteur : ni le bureau, ni un moyen que le contrat refuse, ni la fiche d'une autre AMAP, ni
 *    une structure que son type laisse en lecture.
 *
 * Lancement : dev/test package=amap file=SaleSeveral
 */
class SaleSeveralTest extends SubscriptionFixtureTest {

	const PRICE = 10.0;

	/** Points 1 à 3. */
	public function testSeveralSalesOfACustomerAreSummed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, self::PRICE);

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$first = $this->nth($cDistribution, 0);
		$second = $this->nth($cDistribution, 1);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution, [$first['id']]);

		$this->deliverAll($eContract, $first);

		$this->assertEquals([], $this->several($eContract), 'une seule vente livrée se dit plusieurs');

		$this->deliverAll($eContract, $second);

		// La troisième vente est créée le matin de sa distribution, et pas encore livrée.
		$this->createSales($eContract, $this->nth($cDistribution, 2), '08:00:00');

		$mode = $this->mode($eContract);

		$this->assertEquals([FALSE, FALSE, TRUE], array_column($mode['groups'], 'quiet'), 'témoin : la distribution à venir n\'est pas dans le tableau');
		$this->assertEquals([['Agathe', 2, 2 * self::PRICE]], $this->several($eContract), 'les ventes livrées de l\'adhérente ne sont pas réunies, ou un autre l\'est');

		$screen = $this->tabText($eContract);

		$this->assertTrue(str_contains($screen, 'Plusieurs ventes à régler'), 'le groupe manque à l\'écran');
		$this->assertTrue(str_contains($screen, '2 ventes livrées 20,00 €'), 'l\'écran ne dit pas combien de ventes ni leur somme');

		$rows = array_merge(...array_column($mode['groups'], 'rows'));
		$delivered = array_values(array_filter($rows, fn(array $row) => $row['eSale']->notEmpty() and $row['eSubscription']['customer']['firstName'] === 'Agathe'));

		$this->assertEquals([[FALSE, TRUE], [FALSE, TRUE]], array_map(fn(array $row) => [$row['pay'], $row['paySheet']], array_slice($delivered, 0, 2)), 'une vente sans état de règlement n\'a pas la feuille pour geste');

		$document = $this->saleTable($eContract);
		$sheet = '[href$="/feuille"]';

		$this->assertEquals(
			[3, 2, 0],
			[$document->querySelectorAll('.amap-payment-remise-title '.$sheet.':not(.btn)')->length, $document->querySelectorAll('.amap-payment-remise-title '.$sheet.'.btn')->length, $document->querySelectorAll('.util-table-row '.$sheet)->length],
			'la feuille ne s\'ouvre pas une fois par date, de son jour et de son bouton, ou chaque rang la redit'
		);

		$this->assertDiffer(0, $document->querySelectorAll('.util-table-row')->length, 'témoin : aucun rang de vente');
		$this->assertEquals($document->querySelectorAll('.util-table-row')->length, $document->querySelectorAll('.util-table-row-open .util-table-row-menu')->length, 'un rang de vente n\'ouvre pas son menu');
		$this->assertEquals(0, $document->querySelectorAll('.util-table-stack-action > a.btn')->length, 'un bouton posé à même la cellule couvre le rang');

		$this->pay($first, 'Agathe');

		$this->assertEquals([], $this->several($eContract), 'une vente réglée compte encore');
		$this->assertFalse(str_contains($this->tabText($eContract), 'Plusieurs ventes à régler'), 'le groupe reste sans adhérent');

	}

	/** Point 4. */
	/** Point 2 : la vente d'Agathe est passée livrée à la main, celle de Basile ne l'est que le lendemain. */
	public function testTheUndeliveredSaleOfTheDayIsNotCounted(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, self::PRICE);

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$today = $this->nth($cDistribution, 1);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);

		$this->deliverAll($eContract, $this->nth($cDistribution, 0));
		$this->createSales($eContract, $today, '18:00:00');

		$this->assertEquals([], $this->several($eContract), 'témoin : une vente livrée et une à venir se disent déjà deux ventes livrées');

		$this->updatePreparationStatus($this->sale($today, 'Agathe'), \selling\Sale::DELIVERED);

		$this->assertEquals([['Agathe', 2, 2 * self::PRICE]], $this->several($eContract), 'la vente de Basile, pas encore livrée, compte dans ses ventes livrées');

	}

	public function testALongListFoldsItsLastCustomers(): void {

		$texts = [];

		foreach([4, 5] as $count) {

			$several = [];

			for($position = 1; $position <= $count; $position++) {

				$eCustomer = new \selling\Customer(['id' => $position, 'type' => \selling\Customer::PRIVATE, 'firstName' => 'Zz'.$position, 'lastName' => 'Repli', 'name' => 'Zz'.$position.' Repli', 'user' => new \user\User()]);

				$several[] = [
					'eCustomer' => $eCustomer,
					'eSubscription' => new Subscription(['id' => $position, 'customer' => $eCustomer, 'customerProducer' => $eCustomer, 'status' => Subscription::SIGNED, 'contract' => new Contract(['id' => 1, 'name' => 'zzRepli', 'producer' => new Producer(['id' => 1])])]),
					'sales' => 2,
					'amount' => 20.0,
					'pay' => FALSE
				];

				$eCustomer['cSaleSent'] = new \Collection();

			}

			$method = new \ReflectionMethod(SubscriptionPaymentUi::class, 'getSaleSeveral');
			$texts[$count] = $method->invoke(new SubscriptionPaymentUi(), new \structure\Structure(['id' => 1]), new Producer(['id' => 1, 'producer' => new \structure\Structure(['id' => 1])]), $several);

		}

		$count = fn(string $html) => [substr_count($html, 'class="util-table-row '), substr_count($html, 'util-table-row util-table-row-open amap-payment-remise-fold')];

		$this->assertEquals([4, 0], $count($texts[4]), 'quatre adhérents se replient');
		$this->assertEquals([5, 2], $count($texts[5]), 'cinq adhérents ne se replient pas après le troisième');
		$this->assertTrue(str_contains($this->flatten($texts[5]), '2 autres adhérents'), 'le repli ne dit pas combien il en cache');

	}

	/** Point 5. */
	public function testCollectingSettlesEveryDeliveredSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $first, $second, $eCustomer] = $this->severalScene();

		// La vente du matin, pas encore livrée : elle n'est pas de ce geste.
		$third = $this->nth($this->cDistributionScene, 2);
		$this->createSales($eContract, $third, '08:00:00');

		$this->assertEquals([['Encaisser', ['Chèque', 'Espèces']]], $this->buttons($eContract), 'le rang n\'offre pas d\'encaisser, ou pas par les moyens du contrat');

		$action = $this->executePageAction('amap/subscriptionPayment:doPaySales', $this->postPay($eContract, $eCustomer));

		$this->assertEquals(\ReloadAction::class, $action::class, 'l\'onglet ne se recharge pas');
		$this->assertEquals('Agathe ZZTEST G2 a réglé 20,00 € (espèces).', $this->flatten(AlertUi::getSuccess('SubscriptionDistribution::paid', $this->options($action))), 'le message ne dit pas la personne, le montant et le moyen');

		$this->assertEquals([
			[\selling\Sale::PAID, self::PRICE],
			[\selling\Sale::PAID, self::PRICE]
		], [$this->settled($first, 'Agathe'), $this->settled($second, 'Agathe')], 'une vente livrée n\'est pas réglée de son montant');

		$this->assertEquals(0.0, $this->settled($third, 'Agathe')[1], 'la vente à livrer est réglée avec les autres');
		$this->assertEquals(0.0, $this->settled($first, 'Basile')[1], 'la vente d\'un autre adhérent est réglée');
		$this->assertEquals([], $this->several($eContract), 'le groupe garde l\'adhérente qui a tout réglé');

		$this->assertEquals([\FailAction::class, 'SubscriptionDistribution::pay.empty'], $this->executePage('amap/subscriptionPayment:doPaySales', $this->postPay($eContract, $eCustomer)), 'un second geste, depuis une page restée ouverte, encaisse de nouveau');

	}

	/** Point 6. */
	public function testAClosedSaleIsLeftOutOfTheAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $first, $second, $eCustomer] = $this->severalScene();

		\selling\Sale::model()->update($this->sale($first, 'Agathe'), ['closed' => TRUE]);

		$this->assertEquals([['Agathe', 2, 2 * self::PRICE]], $this->several($eContract), 'témoin : la vente close compte dans la somme');
		$this->assertEquals([['Encaisser 10,00 €', ['Chèque', 'Espèces']]], $this->buttons($eContract), 'le bouton laisse croire qu\'il encaisse la vente close');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doPaySales', $this->postPay($eContract, $eCustomer)));
		$this->assertEquals([0.0, self::PRICE], [$this->settled($first, 'Agathe')[1], $this->settled($second, 'Agathe')[1]], 'la vente close est réglée, ou l\'autre ne l\'est pas');

	}

	/** Point 7. */
	public function testTheGestureBelongsToTheProducer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $first, , $eCustomer] = $this->severalScene();

		$post = $this->postPay($eContract, $eCustomer);

		$eMethodTransfer = \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), \payment\MethodLib::TRANSFER);

		$this->assertEquals([\FailAction::class, 'Payment::method.contract'], $this->executePage('amap/subscriptionPayment:doPaySales', ['method' => $eMethodTransfer['id']] + $post), 'un moyen que le contrat n\'accepte pas règle les ventes');

		$eCustomerElsewhere = $this->customer($this->getStructure($this->structureSecond), 'Zoé');

		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/subscriptionPayment:doPaySales', ['customer' => $eCustomerElsewhere['id']] + $post)[0], 'la fiche d\'une autre structure est lue');

		$eStructureProducer = $this->getStructure($this->structureFirst);
		$producerType = \structure\Structure::model()->whereId($eStructureProducer)->getValue('producerType');

		\structure\Structure::model()->update($eStructureProducer, ['producerType' => \structure\Structure::SCHOOL]);
		$this->forgetSeed();

		$this->assertEquals([\NotExpectedAction::class, 'acceptPaySales'], $this->executePage('amap/subscriptionPayment:doPaySales', $post), 'une structure en lecture encaisse des ventes');

		\structure\Structure::model()->update($eStructureProducer, ['producerType' => $producerType]);
		$this->forgetSeed();

		$this->connect(self::USER);

		$this->assertEquals(\NotAllowedAction::class, $this->executePage('amap/subscriptionPayment:doPaySales', $post)[0], 'le bureau encaisse depuis l\'onglet du producteur');

		$this->assertEquals(0.0, $this->settled($first, 'Agathe')[1], 'un refus a réglé une vente');

	}

	private \Collection $cDistributionScene;

	/**
	 * Agathe a deux ventes livrées à régler, Basile une seule, d'un contrat réglé à chaque distribution en espèces ou
	 * par chèque.
	 *
	 * @return array{Contract, Distribution, Distribution, \selling\Customer} le contrat, les deux distributions livrées,
	 *   et la fiche d'Agathe chez le producteur
	 */
	private function severalScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $this->cDistributionScene] = $this->scene(4, self::PRICE);

		$this->tune($eContract, ['paymentMode' => Contract::SALE, 'paymentMethods' => [$this->methodCash(), \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), \payment\MethodLib::CHECK)['id']]]);

		$first = $this->nth($this->cDistributionScene, 0);
		$second = $this->nth($this->cDistributionScene, 1);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $this->cDistributionScene);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $this->cDistributionScene, [$first['id']]);

		$this->deliverAll($eContract, $first);
		$this->deliverAll($eContract, $second);

		return [$eContract, $first, $second, SubscriptionLib::getById($eSubscription['id'])['customerProducer']];

	}

	private function postPay(Contract $eContract, \selling\Customer $eCustomer): array {
		return ['id' => $this->producer($eContract)['id'], 'customer' => $eCustomer['id'], 'method' => $this->methodCash()];
	}

	/** Les options du message que le rechargement affiche. */
	private function options(\ReloadAction $action): array {
		return new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action);
	}

	private function saleTable(Contract $eContract): \Dom\Element {

		$this->connect($this->userProducer);

		return \Dom\HTMLDocument::createFromString($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements?mode=sale'), LIBXML_NOERROR)
			->querySelector('.amap-payment-sale');

	}

	/** @return list<array{string, list<string>}> chaque bouton du groupe, et les moyens de son menu */
	private function buttons(Contract $eContract): array {

		$this->connect($this->userProducer);

		$document = \Dom\HTMLDocument::createFromString($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements?mode=sale'), LIBXML_NOERROR);

		$buttons = [];

		foreach($document->querySelectorAll('.amap-payment-sale .dropdown-list:has([data-ajax="/amap/subscriptionPayment:doPaySales"])') as $menu) {

			$methods = [];

			foreach($menu->querySelectorAll('[data-ajax="/amap/subscriptionPayment:doPaySales"]') as $method) {
				$methods[] = $this->flatten($method->textContent);
			}

			$buttons[] = [$this->flatten($menu->previousElementSibling->textContent), $methods];

		}

		return $buttons;

	}

	private function sale(Distribution $eDistribution, string $firstName): \selling\Sale {
		return $this->sales($eDistribution)->find(fn(\selling\Sale $eSale) => \selling\CustomerLib::getById($eSale['customer']['id'])['firstName'] === $firstName)->first();
	}

	/** @return array{?string, float} l'état de règlement de la vente de cet adhérent, et ce qu'elle a reçu */
	private function settled(Distribution $eDistribution, string $firstName): array {

		$eSale = $this->sale($eDistribution, $firstName);

		$cPayment = \payment\PaymentTransactionLib::getAll($eSale, index: 'id')->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::PAID);

		return [$eSale['paymentStatus'], $cPayment->empty() ? 0.0 : $cPayment->sum('amountIncludingVat')];

	}

	/** Les ventes de cette distribution, créées comme la tâche de nuit puis livrées le jour même. */
	private function deliverAll(Contract $eContract, Distribution $eDistribution): void {

		$this->createSales($eContract, $eDistribution, '18:00:00');

		foreach($this->sales($eDistribution) as $eSale) {
			$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);
		}

	}

	private function createSales(Contract $eContract, Distribution $eDistribution, string $time): void {

		$this->setClock($this->getDeliveryDate($eDistribution).' '.$time);
		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

	}

	private function sales(Distribution $eDistribution): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDistribution['shopDate'])
			->getCollection();

	}

	/** La vente de cet adhérent à cette distribution, réglée en espèces. */
	private function pay(Distribution $eDistribution, string $firstName): void {

		$eSale = $this->sales($eDistribution)->find(fn(\selling\Sale $eSale) => \selling\CustomerLib::getById($eSale['customer']['id'])['firstName'] === $firstName)->first();

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($eSale['id']), new \Collection([
			new \payment\Payment([
				'method' => \payment\MethodLib::getById($this->methodCash()),
				'amountIncludingVat' => self::PRICE,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date()
			])
		]));

	}

	private function mode(Contract $eContract): array {

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		return SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['sale'];

	}

	/** @return list<array{string, int, float}> le prénom, le nombre de ventes et la somme */
	private function several(Contract $eContract): array {
		return array_map(fn(array $row) => [$row['eSubscription']['customer']['firstName'], $row['sales'], $row['amount']], $this->mode($eContract)['several']);
	}

	private function tabText(Contract $eContract): string {

		$this->connect($this->userProducer);

		return $this->flatten($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements?mode=sale'));

	}

}
