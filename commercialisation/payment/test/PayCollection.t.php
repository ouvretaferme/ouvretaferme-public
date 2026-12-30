<?php
namespace payment;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le geste groupé « Payé » des listes de ventes et de factures demande la date de paiement.
 *
 * Il datait jusqu'ici chaque règlement du jour du geste (`PaymentTransactionLib::updatePaid()`). Une
 * structure a ainsi marqué payées le 19/07/2026, en une fois, des ventes livrées en 2025 : leurs
 * espèces sont entrées dans son cahier de caisse en 2026, puis dans l'exercice 2026, alors que ces
 * ventes étaient déjà comptées en 2025. Le geste ouvre désormais un panneau qui demande la date
 * (demandé le 22/11/2026, puis pour les factures le même jour), et ne porte que sur des pièces d'un même
 * mois. Les routes des ventes et des factures portent ces refus : elles se jouent ici, et ce qu'elles écrivent se relit.
 * Le panneau annonce ce que le geste note : le net d'une facture dont un acompte est déjà réglé, et non son prix.
 * Le refus d'une seule pièce, une carte en ligne que Stripe n'a pas encaissée, laisse régler les autres.
 *
 * Lancement : dev/test package=payment file=PayCollection
 */
class PayCollectionTest extends \dev\ApiTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new PaymentModel();
	}

	public function init(): void {

		parent::init();

		// `SaleLib::create()` et `CustomerLib::create()` signent leurs lignes de l'utilisateur connecté.
		\user\ConnectionLib::setOnline($this->getAdmin());

	}

	public function tearDown(): void {

		parent::tearDown();

		MethodLib::deleteCache($this->eStructure);

	}

	public function testTheChosenDateIsThePaymentDate(): void {

		$paidAt = date('Y-m-d', strtotime(\Clock::date().' -40 days'));

		$eSale = $this->createSale();

		PaymentTransactionLib::updatePaid(\selling\SaleLib::getById($eSale['id']), [], $paidAt);

		$ePayment = Payment::model()
			->select('status', 'paidAt', 'amountIncludingVat')
			->whereSale($eSale)
			->get();

		$this->assertEquals(Payment::PAID, $ePayment['status'], 'le règlement est payé');
		$this->assertEquals($paidAt, $ePayment['paidAt'], 'le règlement est daté du jour choisi, et non du jour du geste');
		$this->assertEquals(12.0, $ePayment['amountIncludingVat'], 'il règle tout le prix');
		$this->assertEquals($paidAt, \selling\SaleLib::getById($eSale['id'])['paidAt'], 'la vente aussi');

	}

	public function testWithoutDateTheGestureStaysOfTheDay(): void {

		$eSale = $this->createSale();

		PaymentTransactionLib::updatePaid(\selling\SaleLib::getById($eSale['id']));

		$this->assertEquals(\Clock::date(), \selling\SaleLib::getById($eSale['id'])['paidAt'], 'les autres appelants gardent le jour du geste');

	}

	public function testSalesOfSeveralMonthsAreCounted(): void {

		$this->assertEquals(1, PaymentPageLib::getPayCollectionMonths($this->sales(['2026-11-19', '2026-11-02', '2026-11-30'])), 'trois jours d\'un même mois en font un');
		$this->assertEquals(2, PaymentPageLib::getPayCollectionMonths($this->sales(['2026-10-31', '2026-11-01'])), 'deux jours qui se suivent sur deux mois en font deux');
		$this->assertEquals(2, PaymentPageLib::getPayCollectionMonths($this->sales(['2025-11-15', '2026-11-15'])), 'le même mois de deux années en fait deux');

	}

	public function testThePanelOffersTheSaleDayOnlyWhenItIsShared(): void {

		$this->setClock('2026-11-18 10:00:00');

		$this->assertEquals(['2026-11-15', '2026-11-18'], $this->getDaysOffered(['2026-11-15', '2026-11-15']), 'des ventes d\'un même jour passé proposent ce jour, avec aujourd\'hui');
		$this->assertEquals(['2026-11-18'], $this->getDaysOffered(['2026-11-15', '2026-11-14']), 'des ventes de deux jours n\'en proposent aucun');
		$this->assertEquals(['2026-11-18'], $this->getDaysOffered(['2026-11-21']), 'une vente à venir ne propose pas son jour, qui serait dans le futur');

	}

	public function testTheSalesRouteRefusesSeveralMonthsAndAFutureDate(): void {

		$this->assertPayCollection('selling/sale', new \Collection([$this->createSale(), $this->createSale()]), 'deliveredAt', 'payment\Payment::payCollectionMonthsSale');

	}

	public function testTheInvoicesRouteRefusesSeveralMonthsAndAFutureDate(): void {

		$this->assertPayCollection('selling/invoice', new \Collection([$this->createInvoice(), $this->createInvoice()]), 'date', 'payment\Payment::payCollectionMonthsInvoice');

	}

	/**
	 * Une pièce refusée n'arrête pas les autres : la carte en ligne, que seul Stripe dit payée, attend toujours, et la
	 * vente envoyée après elle est réglée.
	 */
	public function testARefusedSaleDoesNotStopTheOthers(): void {

		$eSaleOnline = $this->createSale();
		$eSale = $this->createSale();

		$eMethodOnline = MethodLib::getByFqn($this->eStructure, MethodLib::ONLINE_CARD);
		$this->assertDecorPresent($eMethodOnline->notEmpty(), 'le mode carte en ligne de la structure');

		// Écriture directe : `Payment::method.online` refuse à la saisie la carte en ligne, que l'encaissement Stripe pose
		Payment::model()
			->whereSale($eSaleOnline)
			->update(['method' => $eMethodOnline]);

		$ids = [(string)$eSaleOnline['id'], (string)$eSale['id']];

		$this->assertEquals(['payment\Payment::method.online'], $this->getRouteRefusals('selling/sale', 'doUpdatePaymentStatusCollection', 'POST', ['ids' => $ids, 'paidAt' => \Clock::date()]), 'la carte en ligne se refuse, seule');
		$this->assertEquals([[Payment::NOT_PAID, NULL, NULL], [Payment::PAID, \Clock::date(), 12.0]], $this->getPayments(new \Collection([$eSaleOnline, $eSale])), 'elle attend toujours, et l\'autre vente est réglée');

	}

	/**
	 * Une facture de 12 € dont 5 € d'acompte sont réglés : le panneau de sa route annonce 7 €, au total comme sur sa ligne,
	 * et l'envoi note ces 7 €, qui la disent payée.
	 */
	public function testAnInvoiceAfterADepositIsPaidForItsNet(): void {

		$eInvoice = $this->createInvoice(deposit: 5.0);
		$ids = [(string)$eInvoice['id']];

		$thrown = $this->replayPage('selling/invoice', 'updatePaymentStatusCollection', 'GET', $this->getAdmin(), ['ids' => $ids]);

		if($this->assertDecorPresent($thrown instanceof \ViewAction, 'le panneau s\'ouvre : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		preg_match_all('/\d+,\d{2}/', PaymentTransactionUi::updatePaymentStatusCollection($data->c)->body, $matches);

		$this->assertEquals(['7,00', '7,00'], $matches[0], 'le total et la ligne disent le net');

		$this->assertEquals([], $this->getRouteRefusals('selling/invoice', 'doUpdatePaymentStatusCollection', 'POST', ['ids' => $ids, 'paidAt' => \Clock::date()]), 'l\'envoi est accepté');
		$this->assertEquals([[Payment::PAID, \Clock::date(), 7.0]], $this->getPayments(new \Collection([$eInvoice])), 'le règlement noté est de ce net');
		$this->assertEquals(\selling\Invoice::PAID, \selling\InvoiceLib::getById($eInvoice['id'])['paymentStatus'], 'et la facture est payée');

	}

	public function testInvoicesAreCountedByTheirDateAndPostedToTheirPage(): void {

		$cInvoice = new \Collection([
			1 => new \selling\Invoice(['id' => 1, 'date' => '2026-10-31', 'number' => 'FA1', 'profile' => \selling\Invoice::FINAL, 'priceIncludingVat' => 10.0, 'netPriceIncludingVat' => 10.0, 'cPayment' => new \Collection()]),
			2 => new \selling\Invoice(['id' => 2, 'date' => '2026-11-01', 'number' => 'FA2', 'profile' => \selling\Invoice::FINAL, 'priceIncludingVat' => 10.0, 'netPriceIncludingVat' => 10.0, 'cPayment' => new \Collection()]),
		]);

		$this->assertEquals(2, PaymentPageLib::getPayCollectionMonths($cInvoice), 'deux factures de deux mois en font deux, lues à leur date');

		$html = PaymentTransactionUi::updatePaymentStatusCollection($cInvoice)->body;

		$this->assertTrue(str_contains($html, 'data-ajax-form="/selling/invoice:doUpdatePaymentStatusCollection"'), 'le panneau des factures poste vers la page des factures');

	}

	/**
	 * Le panneau et son envoi, joués par leurs routes sur deux pièces de 12 € à payer : refusés tant que la seconde est du
	 * mois d'avant, l'envoi refusé encore sans date ou à une date à venir, puis accepté à la veille, sans que rien ne s'écrive
	 * avant.
	 */
	private function assertPayCollection(string $page, \Collection $cElement, string $property, string $refusal): void {

		$today = \Clock::date();
		$tomorrow = date('Y-m-d', strtotime($today.' +1 day'));
		$yesterday = date('Y-m-d', strtotime($today.' -1 day'));
		$monthBefore = date('Y-m-d', strtotime(substr($today, 0, 7).'-01 -1 day'));

		$eElementLast = $cElement->last();

		$ids = array_map(strval(...), $cElement->getIds());
		$waiting = [[Payment::NOT_PAID, NULL, NULL], [Payment::NOT_PAID, NULL, NULL]];

		// Écriture directe : seule compte ici la date de la pièce, sans ce que sa modification par le produit entraine
		$eElementLast->model()->update($eElementLast, [$property => $monthBefore]);

		$this->assertEquals([$refusal], $this->getRouteRefusals($page, 'updatePaymentStatusCollection', 'GET', ['ids' => $ids]), 'deux mois : le panneau se refuse');
		$this->assertEquals([$refusal], $this->getRouteRefusals($page, 'doUpdatePaymentStatusCollection', 'POST', ['ids' => $ids, 'paidAt' => $today]), 'deux mois : l\'envoi se refuse');
		$this->assertEquals($waiting, $this->getPayments($cElement), 'deux mois : aucun règlement ne s\'écrit');

		$eElementLast->model()->update($eElementLast, [$property => $today]);

		$this->assertEquals([], $this->getRouteRefusals($page, 'updatePaymentStatusCollection', 'GET', ['ids' => $ids]), 'un seul mois : le panneau s\'ouvre');
		$this->assertEquals(['payment\Payment::paidAt.future'], $this->getRouteRefusals($page, 'doUpdatePaymentStatusCollection', 'POST', ['ids' => $ids, 'paidAt' => $tomorrow]), 'une date à venir se refuse');
		$this->assertEquals(['payment\Payment::paidAt.empty'], $this->getRouteRefusals($page, 'doUpdatePaymentStatusCollection', 'POST', ['ids' => $ids, 'paidAt' => '']), 'une date vide se refuse');
		$this->assertEquals($waiting, $this->getPayments($cElement), 'une date refusée n\'écrit aucun règlement');

		$this->assertEquals([], $this->getRouteRefusals($page, 'doUpdatePaymentStatusCollection', 'POST', ['ids' => $ids, 'paidAt' => $yesterday]), 'un seul mois, à une date passée : l\'envoi est accepté');
		$this->assertEquals([[Payment::PAID, $yesterday, 12.0], [Payment::PAID, $yesterday, 12.0]], $this->getPayments($cElement), 'les deux pièces sont réglées à la date envoyée, et non au jour du geste');

	}

	/** Les noms des refus d'une route, vide quand elle rend le panneau ou la liste. */
	private function getRouteRefusals(string $page, string $action, string $method, array $input): array {

		$thrown = $this->replayPage($page, $action, $method, $this->getAdmin(), $input);

		if($thrown instanceof \FailAction) {
			return array_map(fn(array $fail) => $fail[0].'\\'.$fail[1], $thrown->getFailWatch()->get());
		}

		$expected = match($method) {
			'GET' => \ViewAction::class,
			'POST' => \ReloadAction::class,
		};

		return ($thrown instanceof $expected) ? [] : [$this->describeThrown($thrown)];

	}

	/** Le règlement de chaque pièce, relu en base : son statut, sa date et son montant. */
	private function getPayments(\Collection $cElement): array {

		$payments = [];

		foreach($cElement as $eElement) {

			$ePayment = Payment::model()
				->select(['status', 'paidAt', 'amountIncludingVat'])
				->whereSale($eElement, if: $eElement instanceof \selling\Sale)
				->whereInvoice($eElement, if: $eElement instanceof \selling\Invoice)
				->get();

			$payments[] = [$ePayment['status'], $ePayment['paidAt'], $ePayment['amountIncludingVat']];

		}

		return $payments;

	}

	/** Les jours que les boutons du panneau posent dans la date de paiement, dans l'ordre du calendrier. */
	private function getDaysOffered(array $dates): array {

		$html = PaymentTransactionUi::updatePaymentStatusCollection($this->sales($dates))->body;

		preg_match_all('/Payment\.setPaidAt\(this, "([^"]+)"\)/', html_entity_decode($html), $matches);

		sort($matches[1]);

		return $matches[1];

	}

	private function sales(array $dates): \Collection {

		$cSale = new \Collection();

		foreach($dates as $position => $date) {
			$cSale[$position + 1] = new \selling\Sale(['id' => $position + 1, 'deliveredAt' => $date, 'document' => $position + 1, 'profile' => \selling\Sale::SALE, 'preparationStatus' => \selling\Sale::DELIVERED, 'compositionEndAt' => NULL, 'priceExcludingVat' => 10.0, 'priceIncludingVat' => 10.0, 'cPayment' => new \Collection()]);
		}

		return $cSale;

	}

	private function createCustomer(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => \structure\StructureLib::getById($this->eStructure['id']),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'name' => 'Client du décor de paiement groupé '.uniqid(),
			'firstName' => 'Décor',
			'lastName' => 'Paiement groupé',
			'email' => 'pay-collection-ai-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	/** Une facture du décor de 12 € en espèces, sans vente, au règlement non payé, `$deposit` déjà réglé par acompte. */
	private function createInvoice(?float $deposit = NULL): \selling\Invoice {

		$eInvoice = new \selling\Invoice([
			'customer' => $this->createCustomer(),
			'structure' => $this->eStructure,
			'profile' => \selling\Invoice::FINAL,
			'invoicing' => new \invoicing\Invoicing(),
			'sales' => [],
			'taxes' => \selling\Invoice::INCLUDING,
			'hasVat' => TRUE,
			'vatByRate' => [],
			'vat' => 2.0,
			'priceExcludingVat' => 10.0,
			'priceIncludingVat' => 12.0,
			'netPriceIncludingVat' => round(12.0 - ($deposit ?? 0.0), 2),
			'paymentDepositAmount' => $deposit,
			'date' => \Clock::date(),
			'status' => \selling\Invoice::GENERATED,
			'number' => 'pay-collection-ai-'.uniqid(),
		]);

		// Insertion directe : `InvoiceLib::create()` numérote la facture et la génère depuis ses ventes, ce que le geste
		// groupé ne lit pas ; seuls sa date, son état et son prix comptent ici
		\selling\Invoice::model()->insert($eInvoice);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		PaymentTransactionLib::createForTransaction($eInvoice, $this->getPaymentWaiting());

		$this->assertEquals(\selling\Sale::NOT_PAID, \selling\InvoiceLib::getById($eInvoice['id'])['paymentStatus'], 'la facture du décor attend son paiement');

		return $eInvoice;

	}

	/** Le règlement en espèces que l'on attend, sans montant ni date. */
	private function getPaymentWaiting(): Payment {

		return new Payment([
			'method' => MethodLib::getByFqn($this->eStructure, MethodLib::CASH),
			'status' => Payment::NOT_PAID,
			'amountIncludingVat' => NULL,
			'paidAt' => NULL,
		]);

	}

	/** Une vente du décor de 12 € en espèces, portée par une seule prestation, au règlement non payé. */
	private function createSale(): \selling\Sale {

		$eSale = new \selling\Sale([
			'structure' => $this->eStructure,
			'profile' => \selling\Sale::SALE,
			'customer' => $this->createCustomer(),
			'type' => \selling\Customer::PRIVATE,
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::DRAFT,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		\selling\SaleLib::create($eSale);

		$fw = new \FailWatch();

		$cItem = \selling\ItemLib::buildFromInput($eSale, [
			'product' => [''], 'nature' => [\selling\Item::SERVICE], 'organic' => [\product\Product::NO], 'qualities' => [[]],
			'name' => ['Prestation'], 'packaging' => [''], 'locked' => [\selling\Item::PRICE], 'unit' => [''],
			'unitPrice' => [12.0], 'unitPriceDiscount' => [''], 'number' => [1], 'price' => [''], 'vatRate' => [20.0],
		], TRUE);

		$this->assertTrue($fw->ok(), 'la prestation du décor se construit : '.json_encode($fw->get()));

		\selling\ItemLib::createCollection($eSale, $cItem);

		PaymentTransactionLib::createForTransaction(\selling\SaleLib::getById($eSale['id']), $this->getPaymentWaiting());

		$this->assertEquals(\selling\Sale::NOT_PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], 'la vente du décor attend son paiement');

		return $eSale;

	}

}
?>
