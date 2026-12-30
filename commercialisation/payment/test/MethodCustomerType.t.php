<?php
namespace payment;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un mode de règlement se réserve aux particuliers, aux professionnels, ou se propose aux deux (chantier caisse, lot
 * R20). Une vente sans client compte pour un particulier, et la caisse vend toujours comme à un particulier. Une structure
 * neuve reçoit l'effet de commerce réservé aux professionnels, ce qu'elle peut changer ensuite, et la cagnotte réservée
 * aux particuliers, ce qu'elle ne peut pas modifier.
 *
 * Le refus ne joue que sur un mode qui change : des règlements par effet de commerce ont été enregistrés pour des
 * particuliers avant la réserve, et ils restent modifiables.
 *
 * Les clients, les ventes et le règlement hérité se sèment dans F1, structure du décor, dans la transaction de chaque
 * méthode, comme le réglage de la caisse que pose testMarketDefaultIgnoresAProMethod(). Aucun règlement d'un cas
 * n'est écrit : `prepare()` rend une collection que seul `replaceCollection()` enregistrerait.
 *
 * Lancement : dev/test package=payment file=MethodCustomerType
 */
class MethodCustomerTypeTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;
	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return Payment::model();
	}

	public function testAcceptCustomerType(): void {

		$eCustomerPrivate = new \selling\Customer(['id' => 1, 'type' => \selling\Customer::PRIVATE]);
		$eCustomerPro = new \selling\Customer(['id' => 2, 'type' => \selling\Customer::PRO]);
		$eCustomerNone = new \selling\Customer();

		$cases = [
			Method::ALL => [TRUE, TRUE, TRUE],
			Method::PRIVATE => [TRUE, FALSE, TRUE],
			Method::PRO => [FALSE, TRUE, FALSE],
		];

		foreach($cases as $customerType => [$private, $pro, $none]) {

			$eMethod = new Method(['customerType' => $customerType]);

			$this->assertEquals($private, $eMethod->acceptCustomerType($eCustomerPrivate), $customerType.' pour un particulier');
			$this->assertEquals($pro, $eMethod->acceptCustomerType($eCustomerPro), $customerType.' pour un professionnel');
			$this->assertEquals($none, $eMethod->acceptCustomerType($eCustomerNone), $customerType.' sans client, compté pour un particulier');

		}

	}

	/**
	 * La migration du 2026-10-30 a réservé Effet de commerce aux professionnels, ligne modèle comprise. Une structure
	 * peut ensuite l'ouvrir aux particuliers (`Method::acceptCustomerTypeUpdate()` ne fige que la cagnotte) : seule la
	 * ligne modèle reste garantie.
	 */
	public function testBillExchangeTemplateIsPro(): void {

		$eMethodTemplate = MethodLib::getTemplates()->find(fn(Method $e) => $e['fqn'] === MethodLib::BILL_EXCHANGE, limit: 1, default: new Method());

		if($this->assertDecorPresent($eMethodTemplate->notEmpty(), 'la ligne modèle de l\'effet de commerce') === FALSE) {
			return;
		}

		$this->assertEquals(Method::PRO, $eMethodTemplate['customerType'], 'la ligne modèle est réservée aux professionnels');

	}

	/** Une structure neuve reçoit chaque mode du référentiel avec le type de client de sa ligne modèle. */
	public function testNewStructureKeepsTheReservedTypes(): void {

		$eStructureNew = new \structure\Structure([
			'type' => \structure\Structure::PRODUCER,
			'name' => 'zzTest modes réservés',
			'legalEmail' => 'modes.reserves@example.org',
			'legalCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build(), qui jugerait la saisie du formulaire de création, ni StructureLib::create(), dont le CREATE DATABASE
		// validerait la transaction : seule compte ici une structure qui n'a encore aucun mode
		\structure\Structure::model()->insert($eStructureNew);

		MethodLib::duplicateForStructure($eStructureNew);

		$this->assertEquals(
			[MethodLib::BILL_EXCHANGE => Method::PRO, MethodLib::CASH => Method::ALL, MethodLib::WALLET => Method::PRIVATE],
			Method::model()
				->select(['fqn', 'customerType'])
				->whereStructure($eStructureNew)
				->whereFqn('IN', [MethodLib::BILL_EXCHANGE, MethodLib::CASH, MethodLib::WALLET])
				->sort(['fqn' => SORT_ASC])
				->getCollection()
				->getColumn('customerType', 'fqn'),
			'l\'effet de commerce est réservé aux professionnels, la cagnotte aux particuliers, et les espèces ouvertes aux deux'
		);

	}

	/** La migration du 2026-10-31 a réservé la cagnotte aux particuliers partout, ligne modèle comprise. */
	public function testWalletIsPrivateEverywhere(): void {

		$this->assertEquals(0, Method::model()
			->whereFqn(MethodLib::WALLET)
			->whereCustomerType('!=', Method::PRIVATE)
			->count(), 'aucune cagnotte ouverte aux professionnels');

		$this->assertEquals(Method::PRIVATE, MethodLib::getByFqn(\structure\StructureLib::getById(\structure\FixtureLib::F1), MethodLib::WALLET)['customerType'] ?? NULL, 'témoin : la structure du décor a une cagnotte, réservée aux particuliers');

		$eMethodTemplate = MethodLib::getTemplates()->find(fn(Method $e) => $e['fqn'] === MethodLib::WALLET, limit: 1, default: new Method());

		if($this->assertDecorPresent($eMethodTemplate->notEmpty(), 'la ligne modèle de la cagnotte') === FALSE) {
			return;
		}

		$this->assertEquals(Method::PRIVATE, $eMethodTemplate['customerType'], 'la ligne modèle est réservée aux particuliers');

	}

	/** Le type de client de la cagnotte ne se modifie pas, celui des autres modes si. */
	public function testWalletCustomerTypeIsNotUpdatable(): void {

		$getProperties = MethodLib::getPropertiesUpdate();

		// La structure et le prestataire, que lisent la garde de l'état (`Method::acceptStatusUpdate()`) et le nom d'une carte
		$this->assertFalse(in_array('customerType', $getProperties(new Method(['fqn' => MethodLib::WALLET, 'structure' => new \structure\Structure(), 'cardProvider' => NULL]))), 'la cagnotte');
		$this->assertTrue(in_array('customerType', $getProperties(new Method(['fqn' => MethodLib::CASH, 'structure' => new \structure\Structure(), 'cardProvider' => NULL]))), 'les espèces');
		$this->assertTrue(in_array('customerType', $getProperties(new Method(['fqn' => MethodLib::BILL_EXCHANGE, 'structure' => new \structure\Structure(), 'cardProvider' => NULL]))), 'l\'effet de commerce');

	}

	/** La caisse ne propose jamais un mode réservé aux professionnels, même à un client nommé, ni son appareil. */
	public function testMarketNeverOffersAProMethod(): void {

		$eSale = $this->getSale(\selling\Customer::PRO);

		if($this->assertBillExchangeReserved($eSale['structure']) === FALSE) {
			return;
		}

		foreach([
			'sans client' => MethodLib::getForMarket($eSale['structure'], new \selling\Customer()),
			'avec un client professionnel' => MethodLib::getForMarket($eSale['structure'], $eSale['customer']),
			'sur l\'écran de l\'appareil' => MethodLib::getForMarketScreen($eSale['structure']),
		] as $case => $cMethod) {

			$methods = $cMethod->getColumn('fqn');

			$this->assertFalse(in_array(MethodLib::BILL_EXCHANGE, $methods, TRUE), 'l\'effet de commerce n\'est pas proposé '.$case);
			$this->assertTrue(in_array(MethodLib::CASH, $methods, TRUE), 'témoin : les espèces sont proposées '.$case);

		}

	}

	/** Un mode par défaut de la caisse posé sur l'effet de commerce avant la réserve se lit comme vide. */
	public function testMarketDefaultIgnoresAProMethod(): void {

		$eSale = $this->getSale(\selling\Customer::PRO);

		$eStructure = $eSale['structure'];

		$eMethodBill = MethodLib::getByFqn($eStructure, MethodLib::BILL_EXCHANGE);
		$eMethodCash = MethodLib::getByFqn($eStructure, MethodLib::CASH);

		if($this->assertDecorPresent($eMethodBill->notEmpty() and $eMethodCash->notEmpty(), 'l\'effet de commerce et les espèces de la structure') === FALSE) {
			return;
		}

		// Le réglage se pose comme avant la réserve, ce que `build()` refuserait désormais : c'est l'état hérité qu'on éprouve
		\selling\ConfigurationLib::updateProperty($eStructure, 'marketSalePaymentMethod', new Method(['id' => $eMethodBill['id']]));

		$this->assertTrue(MethodLib::getMarketDefault($eStructure)->empty(), 'l\'effet de commerce posé par défaut se lit comme vide');

		\selling\ConfigurationLib::updateProperty($eStructure, 'marketSalePaymentMethod', new Method(['id' => $eMethodCash['id']]));

		$this->assertTrue(MethodLib::getMarketDefault($eStructure)->is($eMethodCash), 'témoin : les espèces posées par défaut se lisent');

	}

	/** Ailleurs, un mode n'est proposé qu'au type de client à qui il est réservé. */
	public function testManualPaymentFollowsTheCustomerType(): void {

		foreach([\selling\Customer::PRIVATE => FALSE, \selling\Customer::PRO => TRUE] as $type => $offered) {

			$eSale = $this->getSale($type);

			if($this->assertBillExchangeReserved($eSale['structure']) === FALSE) {
				return;
			}

			$methods = MethodLib::getForManualPayment($eSale['structure'], $eSale['customer'])->getColumn('fqn');

			$this->assertEquals($offered, in_array(MethodLib::BILL_EXCHANGE, $methods, TRUE), 'effet de commerce pour un client '.$type);
			$this->assertTrue(in_array(MethodLib::CASH, $methods, TRUE), 'espèces pour un client '.$type);

		}

	}

	/** Un nouveau règlement par effet de commerce est refusé à un particulier, et passe pour un professionnel. */
	public function testNewPaymentIsRefusedForTheWrongCustomer(): void {

		foreach([\selling\Customer::PRIVATE => TRUE, \selling\Customer::PRO => FALSE] as $type => $refused) {

			$eSale = $this->getSale($type);

			if($this->assertBillExchangeReserved($eSale['structure']) === FALSE) {
				return;
			}

			$eMethod = MethodLib::getByFqn($eSale['structure'], MethodLib::BILL_EXCHANGE);

			[$fails, $methods] = $this->prepare($eSale, [''], [$eMethod['id']]);

			$this->assertEquals($refused ? ['Payment::method.customerType'] : [], $fails, 'les refus pour un client '.$type);
			$this->assertEquals($refused ? [] : [$eMethod['id']], $methods, 'le règlement par effet de commerce d\'un client '.$type);

		}

	}

	/** Un règlement enregistré avant la réserve garde son mode quand on modifie la vente. */
	public function testExistingPaymentKeepsItsMethod(): void {

		$eSale = $this->getSale(\selling\Customer::PRIVATE);

		if($this->assertBillExchangeReserved($eSale['structure']) === FALSE) {
			return;
		}

		$eMethod = MethodLib::getByFqn($eSale['structure'], MethodLib::BILL_EXCHANGE);

		$ids = $this->createPayment($eSale, $eMethod);

		[$fails, $methods] = $this->prepare($eSale, $ids, [$eMethod['id']]);

		$this->assertEquals([], $fails, 'le mode déjà posé passe');
		$this->assertEquals([$eMethod['id']], $methods, 'le règlement garde l\'effet de commerce');

	}

	/** Le règlement enregistré par un autre mode ne prend pas l'effet de commerce : c'est le mode posé qui se garde, pas la ligne. */
	public function testExistingPaymentDoesNotTakeAProMethod(): void {

		$eSale = $this->getSale(\selling\Customer::PRIVATE);

		if($this->assertBillExchangeReserved($eSale['structure']) === FALSE) {
			return;
		}

		$eMethodCash = MethodLib::getByFqn($eSale['structure'], MethodLib::CASH);

		if($this->assertDecorPresent($eMethodCash->notEmpty(), 'les espèces de la structure') === FALSE) {
			return;
		}

		$ids = $this->createPayment($eSale, $eMethodCash);

		$this->assertEquals([[], [$eMethodCash['id']]], $this->prepare($eSale, $ids, [$eMethodCash['id']]), 'témoin : le règlement renvoyé avec son mode passe');

		$this->assertEquals([['Payment::method.customerType'], []], $this->prepare($eSale, $ids, [MethodLib::getByFqn($eSale['structure'], MethodLib::BILL_EXCHANGE)['id']]), 'le règlement en espèces d\'un particulier ne devient pas un effet de commerce');

	}

	/** Le geste groupé de la liste des ventes suit la règle du panneau, et une sélection refusée n'écrit rien. */
	public function testBatchFollowsTheCustomerType(): void {

		$eSalePrivate = $this->getSale(\selling\Customer::PRIVATE);
		$eSalePro = $this->getSale(\selling\Customer::PRO);

		if($this->assertBillExchangeReserved($eSalePro['structure']) === FALSE) {
			return;
		}

		$eMethodExchange = MethodLib::getByFqn($eSalePro['structure'], MethodLib::BILL_EXCHANGE);
		$eMethodCash = MethodLib::getByFqn($eSalePro['structure'], MethodLib::CASH);

		$announce = fn(Method $eMethod, \selling\Sale ...$sales) => $this->replayPage('selling/sale', 'doUpdatePaymentNotPaidCollection', 'POST', \user\UserLib::getByEmail('decor.f1.admin@example.org'), [
			'ids' => array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales),
			'paymentMethod' => $eMethod['id'],
		]);

		$announced = fn(): array => [
			PaymentTransactionLib::getAll($eSalePrivate)->first()['method']['id'],
			PaymentTransactionLib::getAll($eSalePro)->first()['method']['id'],
		];

		$this->assertTrue($announce($eMethodCash, $eSalePrivate, $eSalePro) instanceof \ReloadAction, 'témoin : les espèces vont aux deux clients');
		$this->assertEquals([$eMethodCash['id'], $eMethodCash['id']], $announced(), 'les espèces ne sont pas annoncées');

		$action = $announce($eMethodExchange, $eSalePro, $eSalePrivate);

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Payment::method.customerTypeBatch'), 'l\'effet de commerce est annoncé à un particulier');
		$this->assertEquals([$eMethodCash['id'], $eMethodCash['id']], $announced(), 'le refus a changé un des deux règlements');
		$this->assertTrue(str_contains((AlertUi::getError('Payment::method.customerTypeBatch', [$eMethodExchange]))(), 'qu\'aux professionnels'), 'le message ne dit pas à qui le mode est réservé');

		$this->assertTrue($announce($eMethodExchange, $eSalePro) instanceof \ReloadAction, 'l\'effet de commerce est refusé à un professionnel');
		$this->assertEquals([$eMethodCash['id'], $eMethodExchange['id']], $announced(), 'l\'effet de commerce n\'est pas annoncé au professionnel');

	}

	/**
	 * La cagnotte choisie pour plusieurs ventes va à celle dont le client en a une, et le refus nomme l'autre : sans lui,
	 * l'écran annoncerait les deux ventes modifiées.
	 */
	public function testBatchNamesTheSaleWithoutWallet(): void {

		$eSaleWith = $this->getSale(\selling\Customer::PRIVATE);
		$eSaleWithout = $this->getSale(\selling\Customer::PRIVATE);

		$eMethodWallet = MethodLib::getByFqn($eSaleWith['structure'], MethodLib::WALLET);
		$eMethodCash = MethodLib::getByFqn($eSaleWith['structure'], MethodLib::CASH);

		if($this->assertDecorPresent($eMethodWallet->notEmpty() and $eMethodWallet['status'] === Method::ACTIVE, 'la cagnotte de la structure est active') === FALSE) {
			return;
		}

		$this->inStructure($eSaleWith['structure'], fn() => WalletLib::enable($eSaleWith['customer'], 0));

		$announce = fn(Method $eMethod, \selling\Sale ...$sales) => $this->replayPage('selling/sale', 'doUpdatePaymentNotPaidCollection', 'POST', \user\UserLib::getByEmail('decor.f1.admin@example.org'), [
			'ids' => array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales),
			'paymentMethod' => $eMethod['id'],
		]);

		$announced = fn(): array => [
			PaymentTransactionLib::getAll($eSaleWith)->first()['method']['id'],
			PaymentTransactionLib::getAll($eSaleWithout)->first()['method']['id'],
		];

		$this->assertTrue($announce($eMethodCash, $eSaleWith, $eSaleWithout) instanceof \ReloadAction, 'témoin : les espèces vont aux deux ventes');

		$action = $announce($eMethodWallet, $eSaleWithout, $eSaleWith);

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('Payment::method.walletMissing'), 'la vente dont le client n\'a pas de cagnotte est sautée sans le dire');
		$this->assertEquals([$eMethodWallet['id'], $eMethodCash['id']], $announced(), 'la cagnotte va à la seule vente dont le client en a une');
		$this->assertTrue($action instanceof \FailAction and str_contains(json_encode($action->getFailWatch()->format(), JSON_UNESCAPED_UNICODE), 'n°'.$eSaleWithout['document']), 'le refus ne nomme pas la vente sautée');

		$this->assertTrue($announce($eMethodWallet, $eSaleWith) instanceof \ReloadAction, 'témoin : la cagnotte seule va à la vente dont le client en a une');

	}

	/** L'effet de commerce de la structure du décor est actif et réservé aux professionnels, sans quoi aucun cas n'a de sens. */
	private function assertBillExchangeReserved(\structure\Structure $eStructure): bool {

		$eMethod = MethodLib::getByFqn($eStructure, MethodLib::BILL_EXCHANGE);

		return $this->assertDecorPresent(
			$eMethod->notEmpty() and $eMethod['status'] === Method::ACTIVE and $eMethod['customerType'] === Method::PRO,
			'l\'effet de commerce de la structure, actif et réservé aux professionnels'
		);

	}

	/**
	 * Un règlement de 1 € déjà enregistré sur la vente, et son identifiant tel que le panneau le poste.
	 */
	private function createPayment(\selling\Sale $eSale, Method $eMethod): array {

		// Sans `build()`, qui refuse désormais l'effet de commerce à un particulier (`Payment::method.customerType`) :
		// c'est le règlement enregistré avant la réserve qu'on éprouve
		$this->inStructure($eSale['structure'], fn() => PaymentTransactionLib::createForTransaction($eSale, new Payment([
			'method' => $eMethod,
			'status' => Payment::NOT_PAID,
			'amountIncludingVat' => 1.0,
		])));

		$ids = array_map(strval(...), PaymentTransactionLib::getAll($eSale)->getIds());

		$this->assertEquals(1, count($ids), 'le règlement du décor est enregistré');

		return $ids;

	}

	/**
	 * Les refus de l'enregistrement du panneau, par leur nom, et les modes des règlements qu'il rend.
	 */
	private function prepare(\selling\Sale $eSale, array $ids, array $methods): array {

		$fw = new \FailWatch();
		$cPayment = new \Collection();

		// prepare() conclut le build() de chaque règlement par `$fw->validate()`, qui lève sur un refus
		try {
			$cPayment = PaymentTransactionLib::prepare(\selling\SaleLib::getById($eSale['id']), $this->getInput($eSale, [...$ids, ''], $methods));
		} catch(\FailAction) {
		}

		return [array_column($fw->get(), 1), $cPayment->makeArray(fn(Payment $ePayment) => $ePayment['method']['id'])];

	}

	/**
	 * Une vente ouverte de F1 à un client neuf du type `$type`, dans la transaction de la méthode.
	 */
	private function getSale(string $type): \selling\Sale {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		return $this->inStructure($eStructure, function() use($eStructure, $type) {

			$identity = match($type) {
				\selling\Customer::PRIVATE => [
					'destination' => \selling\Customer::INDIVIDUAL,
					'firstName' => 'Réserve',
					'lastName' => 'Particulier',
					'name' => NULL,
					'commercialName' => NULL,
					'legalName' => NULL,
				],
				\selling\Customer::PRO => [
					'destination' => NULL,
					'firstName' => NULL,
					'lastName' => NULL,
					'name' => 'Réserve professionnel',
					'commercialName' => 'Réserve professionnel',
					'legalName' => 'Réserve professionnel',
				],
			};

			$eCustomer = new \selling\Customer([
				'structure' => $eStructure,
				'type' => $type,
				'user' => new \user\User(),
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			] + $identity);

			// Sans build() : il aurait vérifié les noms et les pays postés par le formulaire, que le décor fixe lui-même
			\selling\CustomerLib::create($eCustomer);

			$eSale = new \selling\Sale([
				'structure' => $eStructure,
				'profile' => \selling\Sale::SALE,
				'customer' => $eCustomer,
				'type' => $eCustomer['type'],
				'taxes' => \selling\Sale::INCLUDING,
				'preparationStatus' => \selling\Sale::CONFIRMED,
				'deliveredAt' => \Clock::date(),
				'shop' => new \shop\Shop(),
				'shopDate' => new \shop\Date(),
				'shopPoint' => new \shop\Point(),
				'discountPercent' => 0,
				'discountValue' => 0,
			]);

			// Sans build(), comme `PaymentPrepareTest::createPaymentZero()` : une vente du jour, sans article
			\selling\SaleLib::fillVat($eSale);
			\selling\SaleLib::create($eSale);

			return \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereId($eSale)
				->get();

		});

	}

	/** Le formulaire des règlements tel que le panneau le poste : un règlement par position, plus la ligne vide du gabarit. */
	private function getInput(\selling\Sale $eSale, array $ids, array $methods): array {

		$count = count($methods);

		return [
			'id' => $eSale['id'],
			'payment' => $ids,
			'method' => $methods,
			'status' => array_fill(0, $count, Payment::NOT_PAID),
			'amountIncludingVat' => array_fill(0, $count, 1.0),
			'paidAt' => array_fill(0, $count, ''),
		];

	}

}
?>
