<?php
namespace payment;

require_once __DIR__.'/PartnerProviderFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un lien de paiement ne se propose que sur une vente ou une facture qui a un reste dû. Le menu d'une fiche et la page
 * qui ouvre le panneau lisent la même garde (`acceptDisplayPaymentLink()`), et l'envoi du formulaire la sienne
 * (`acceptPaymentLink()`).
 *
 * Sans reste dû, le panneau s'ouvrait et chaque montant saisi était ensuite refusé :
 * - l'avoir d'une vente et sa facture d'avoir, dont le prix est négatif ;
 * - une vente et une facture payées au-delà de leur prix ;
 * - une vente sans article, qui n'a pas de prix.
 *
 * Une vente en brouillon n'en reçoit pas non plus, même avec un reste dû : seule la vente d'une place de formation en reçoit
 * un dans cet état (`DateEnrollmentPaymentTest::testDraftUntilPaid()`).
 *
 * Chaque pièce refusée laisse encore son règlement se changer (`acceptTerminalPayment()`) : le refus vient donc du reste
 * dû. Les témoins sont une vente et une facture ordinaires, et une vente payée en partie, qui ouvrent le panneau.
 *
 * Décor : des ventes de Ferme des Quatre Saisons (`FixtureLib::F1`), posées par le test, et la structure reliée au
 * prestataire des tests (`PartnerProviderFixture`), sans lequel aucun lien ne se propose. L'avoir se crée comme par le
 * panneau de l'avoir. Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=LinkNothingOwed
 */
class LinkNothingOwedTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new PaymentModel();
	}

	public function setUp(): void {

		parent::setUp();

		PartnerProviderFixture::install(Link::SUMUP);
		PartnerProviderFixture::link($this->eStructure);
		PartnerLib::clearCache();

	}

	public function tearDown(): void {

		parent::tearDown();

		PartnerLib::clearCache();

		$this->assertEquals([], PartnerProviderFixture::getRefused(), 'le test n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');
		PartnerProviderFixture::uninstall();

	}

	public function testSaleCreditNote(): void {

		$eSale = $this->createSaleOwed();

		$this->assertOffered($eSale, 'la vente');
		$this->assertRefused($this->createCreditNote($eSale), 'l\'avoir de la vente');

	}

	public function testInvoiceCreditNote(): void {

		$eSale = $this->createSaleOwed();
		$eSaleCredit = $this->createCreditNote($eSale);

		$this->assertOffered($this->createInvoice($eSale), 'la facture');

		$eInvoiceCredit = $this->createInvoice($eSaleCredit);

		if($this->assertDecorPresent($eInvoiceCredit->isCreditNote(), 'une facture d\'avoir') === FALSE) {
			return;
		}

		$this->assertRefused($eInvoiceCredit, 'la facture d\'avoir');

	}

	public function testSaleOverpaid(): void {

		$eSale = $this->createSaleOwed();

		$this->pay($eSale, 1.0);
		$this->assertOffered($this->reload($eSale), 'la vente de 3 € payée 1 €');

		$this->pay($eSale, 4.0);

		$eSale = $this->reload($eSale);

		if($this->assertDecorPresent($eSale['paymentStatus'] === \selling\Sale::OVERPAID, 'une vente de 3 € payée 5 €') === FALSE) {
			return;
		}

		$this->assertRefused($eSale, 'la vente payée au-delà de son prix');

	}

	public function testInvoiceOverpaid(): void {

		$eInvoice = $this->createInvoice($this->createSaleOwed());

		$this->pay($eInvoice, 1.0);
		$this->assertOffered($this->reload($eInvoice), 'la facture de 3 € payée 1 €');

		$this->pay($eInvoice, 4.0);

		$eInvoice = $this->reload($eInvoice);

		if($this->assertDecorPresent($eInvoice['paymentStatus'] === \selling\Invoice::OVERPAID, 'une facture de 3 € payée 5 €') === FALSE) {
			return;
		}

		$this->assertRefused($eInvoice, 'la facture payée au-delà de son prix');

	}

	public function testSaleWithoutItem(): void {

		$eSale = $this->createSale($this->getCustomer());

		if($this->assertDecorPresent($eSale['priceIncludingVat'] === NULL, 'une vente sans prix') === FALSE) {
			return;
		}

		$this->assertRefused($this->reload($eSale), 'la vente sans article');

		$this->createItem($eSale);
		$this->assertOffered($this->reload($eSale), 'la même vente avec un article');

	}

	public function testSaleDraft(): void {

		$eSale = $this->createSaleOwed();
		$this->assertOffered($eSale, 'la vente');

		$eSale['preparationStatus'] = \selling\Sale::DRAFT;
		\selling\SaleLib::update($eSale, ['preparationStatus']);

		$eSale = $this->reload($eSale);

		if($this->assertDecorPresent($eSale['preparationStatus'] === \selling\Sale::DRAFT and PaymentTransactionLib::getOwedByElement($eSale) > 0.0, 'la même vente en brouillon, qui a un reste dû') === FALSE) {
			return;
		}

		$this->assertFalse($eSale->acceptDisplayPaymentLink(), 'le menu ne propose pas de lien sur un brouillon');

		$links = $this->countLinks($eSale);

		$thrown = $this->replayCreate($eSale);
		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::sale.source'), 'l\'envoi du formulaire est refusé sur un brouillon, reçu '.$this->describeThrown($thrown));
		$this->assertEquals($links, $this->countLinks($eSale), 'aucun lien ne s\'ajoute');
		$this->assertFalse($eSale->acceptPaymentLink(), 'le brouillon n\'accepte pas de lien');

	}

	private function assertOffered(\selling\Sale|\selling\Invoice $eElement, string $case): void {

		$this->assertTrue($eElement->acceptDisplayPaymentLink(), 'témoin : le menu de '.$case.' propose un lien');

		$links = $this->countLinks($eElement);

		$thrown = $this->replayPanel($eElement);
		$this->assertTrue($thrown instanceof \ViewAction, 'témoin : le panneau s\'ouvre sur '.$case.', reçu '.$this->describeThrown($thrown));

		$thrown = $this->replayCreate($eElement);
		$this->assertTrue($thrown instanceof \RedirectAction, 'témoin : le lien se crée sur '.$case.', reçu '.$this->describeThrown($thrown));
		$this->assertEquals($links + 1, $this->countLinks($eElement), 'témoin : le lien de '.$case.' est écrit');

	}

	private function assertRefused(\selling\Sale|\selling\Invoice $eElement, string $case): void {

		if($this->assertDecorPresent($eElement->acceptTerminalPayment(), $case.', dont le règlement se change encore') === FALSE) {
			return;
		}

		$this->assertFalse($eElement->acceptDisplayPaymentLink(), 'le menu ne propose pas de lien sur '.$case);

		$thrown = $this->replayPanel($eElement);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'le panneau ne s\'ouvre pas sur '.$case.', reçu '.$this->describeThrown($thrown));

		$source = $this->getSource($eElement);
		$links = $this->countLinks($eElement);

		$thrown = $this->replayCreate($eElement);
		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::'.$source.'.source'), 'l\'envoi du formulaire est refusé pour '.$case.', reçu '.$this->describeThrown($thrown));
		$this->assertEquals($links, $this->countLinks($eElement), 'aucun lien ne s\'ajoute sur '.$case);

	}

	private function getSource(\selling\Sale|\selling\Invoice $eElement): string {
		return ($eElement instanceof \selling\Invoice) ? Link::INVOICE : Link::SALE;
	}

	private function replayPanel(\selling\Sale|\selling\Invoice $eElement): \Throwable {
		return $this->replayPage('payment/link', 'create', 'GET', $this->getAdmin(), [$this->getSource($eElement) => (string)$eElement['id']]);
	}

	/** Le formulaire du lien, tel que le panneau le poste (`LinkUi::create()`), pour 1 €. */
	private function replayCreate(\selling\Sale|\selling\Invoice $eElement): \Throwable {

		$source = $this->getSource($eElement);

		return $this->replayPage('payment/link', 'doCreate', 'POST', $this->getAdmin(), [
			'source' => $source,
			$source => (string)$eElement['id'],
			'partner' => Link::SUMUP,
			'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
			'amountIncludingVat' => '1',
		]);

	}

	private function countLinks(\selling\Sale|\selling\Invoice $eElement): int {

		return ($eElement instanceof \selling\Invoice) ?
			Link::model()->whereInvoice($eElement)->count() :
			Link::model()->whereSale($eElement)->count();

	}

	/** La pièce relue, avec le mode de règlement que les écrans d'une vente lisent avant de proposer le lien. */
	private function reload(\selling\Sale|\selling\Invoice $eElement): \selling\Sale|\selling\Invoice {

		if($eElement instanceof \selling\Invoice) {
			return \selling\InvoiceLib::getById($eElement['id']);
		}

		$eSale = \selling\SaleLib::getById($eElement['id']);
		\pass\PaymentLib::fillPaymentMode(new \Collection([$eSale]));

		return $eSale;

	}

	/** Une vente livrée de 3 €, que rien ne règle encore. */
	private function createSaleOwed(): \selling\Sale {

		$eSale = $this->createSale($this->getCustomer());
		$this->createItem($eSale);

		return $this->reload($eSale);

	}

	/** L'avoir de toute la vente, comme le panneau de l'avoir le poste. */
	private function createCreditNote(\selling\Sale $eSale): \selling\Sale {

		$eSaleOrigin = \selling\SaleLib::getById($eSale['id']);
		$eSaleOrigin['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSaleOrigin);

		$eItem = $eSaleOrigin['cItem']->first();

		$input = [
			'deliveredAt' => $eSaleOrigin['deliveredAt'],
			'preparationStatus' => \selling\Sale::DELIVERED,
		];

		foreach([
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSaleOrigin, $input);
		\selling\SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'décor : l\'avoir s\'écrit, '.json_encode($fw->get()));

		$eSaleCredit = $this->reload($eSaleCredit);

		$this->assertDecorPresent($eSaleCredit['priceIncludingVat'] === -3.0, 'un avoir de 3 €');

		return $eSaleCredit;

	}

	/** Une facture émise de la vente, sans son PDF (forme de `pass\PassFixtureTest::setGenerated()`). */
	private function createInvoice(\selling\Sale $eSale): \selling\Invoice {

		$eInvoice = \selling\InvoiceLib::getNew($this->eStructure, \selling\Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'date' => $eSale['deliveredAt'],
		]);

		\selling\InvoiceLib::create($eInvoice);

		// Sans InvoiceLib::generate(), dont le rendu demande le moteur de PDF
		\selling\Invoice::model()->update($eInvoice, ['status' => \selling\Invoice::GENERATED]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	private function pay(\selling\Sale|\selling\Invoice $eElement, float $amount): void {

		// Sans build() : `prepare()` jugerait un règlement saisi, le test pose un règlement payé
		PaymentTransactionLib::createForTransaction($this->reload($eElement), new Payment([
			'method' => MethodLib::getByFqn($this->eStructure, MethodLib::CASH),
			'status' => Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]));

	}

}
?>
