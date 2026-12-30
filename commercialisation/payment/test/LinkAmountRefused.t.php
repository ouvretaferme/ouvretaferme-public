<?php
namespace payment;

require_once __DIR__.'/PartnerProviderFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le montant d'un lien de paiement, refusé par la route qui crée le lien (`payment/link:doCreate`) sous un nom qui a son
 * message, à côté du même envoi accepté avec un montant juste.
 *
 * - Vidé, le montant se refuse sous `Link::amountIncludingVat.required`. Avant, le cast le rendait NULL sur une colonne
 *   nullable, et l'étape `tooHigh`, qui le reçoit en `float`, arrêtait la page sur une TypeError.
 * - Plus grand que ce que la vente doit encore, même sous son prix, il se refuse sous `Link::amountIncludingVat.tooHigh`.
 * - Nul ou négatif, il se refuse sous `Link::amountIncludingVat.positive`, et non sous `tooHigh`, dont le message dirait
 *   qu'il dépasse le reste dû.
 *
 * Décor : une vente livrée de Ferme des Quatre Saisons (`FixtureLib::F1`), posée par le test, et la structure reliée au
 * prestataire des tests (`PartnerProviderFixture`), qui crée le lien sans appeler personne. L'envoi est celui du
 * formulaire du produit (`LinkUi::create()`), au nom du porteur du jeton de dev. Isolation : une transaction par
 * méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=LinkAmountRefused
 */
class LinkAmountRefusedTest extends \catalog\CatalogFixtureTest {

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

	public function testEmptyAmountIsRequired(): void {

		$eSale = $this->createSaleToPay();

		if($eSale->empty()) {
			return;
		}

		$thrown = $this->replayCreate($eSale, '');

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::amountIncludingVat.required'), 'le montant vidé est refusé sous son nom, reçu '.$this->describeThrown($thrown));
		$this->assertEquals(0, $this->countLinks($eSale), 'aucun lien n\'est créé');

		// Le témoin : le même envoi, avec un montant
		$thrown = $this->replayCreate($eSale, '1');

		$this->assertTrue($thrown instanceof \RedirectAction, 'le même envoi avec un montant crée le lien, reçu '.$this->describeThrown($thrown));
		$this->assertEquals(1, $this->countLinks($eSale), 'le lien est créé');

	}

	public function testZeroOrNegativeAmountIsRefused(): void {

		$eSale = $this->createSaleToPay();

		if($eSale->empty()) {
			return;
		}

		foreach(['0' => 'un montant nul', '-5' => 'un montant négatif'] as $amount => $case) {

			$thrown = $this->replayCreate($eSale, (string)$amount);

			$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::amountIncludingVat.positive'), $case.' est refusé sous son nom, reçu '.$this->describeThrown($thrown));
			$this->assertFalse($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::amountIncludingVat.tooHigh'), $case.' n\'est pas dit plus grand que le reste dû');
			$this->assertEquals(0, $this->countLinks($eSale), $case.' : aucun lien n\'est créé');

		}

	}

	/**
	 * La vente de 3 € a déjà reçu 1 € en espèces : 2,50 € tiennent sous son prix et dépassent ce qu'elle doit encore, et
	 * 2 € le soldent.
	 */
	public function testAmountAboveWhatIsOwedIsTooHigh(): void {

		$eSale = $this->createSale($this->getCustomer());
		$this->createItem($eSale);

		// Sans build() : `prepare()` jugerait un règlement saisi, le test pose un règlement payé
		PaymentTransactionLib::createForTransaction(\selling\SaleLib::getById($eSale['id']), new Payment([
			'method' => MethodLib::getByFqn($this->eStructure, MethodLib::CASH),
			'status' => Payment::PAID,
			'amountIncludingVat' => 1.0,
			'paidAt' => \Clock::date(),
		]));

		$eSale = $this->getSaleToPay($eSale);

		if($eSale->empty()) {
			return;
		}

		if($this->assertDecorPresent(
			[$eSale['priceIncludingVat'], PaymentTransactionLib::getOwedByElement($eSale)] === [3.0, 2.0],
			'une vente de 3 € qui doit encore 2 €'
		) === FALSE) {
			return;
		}

		$thrown = $this->replayCreate($eSale, '2.50');

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::amountIncludingVat.tooHigh'), '2,50 € sur une vente qui doit 2 € sont refusés sous leur nom, reçu '.$this->describeThrown($thrown));
		$this->assertEquals(0, $this->countLinks($eSale), 'aucun lien n\'est créé');

		// Le témoin : le reste dû entier
		$thrown = $this->replayCreate($eSale, '2');

		$this->assertTrue($thrown instanceof \RedirectAction, 'témoin : 2 € soldent la vente et créent le lien, reçu '.$this->describeThrown($thrown));
		$this->assertEquals(1, $this->countLinks($eSale), 'témoin : le lien est créé');

	}

	/** Le formulaire du lien, tel que le panneau le poste (`LinkUi::create()`), avec le montant saisi. */
	private function replayCreate(\selling\Sale $eSale, string $amount): \Throwable {

		return $this->replayPage('payment/link', 'doCreate', 'POST', $this->getAdmin(), [
			'source' => Link::SALE,
			'sale' => (string)$eSale['id'],
			'partner' => Link::SUMUP,
			'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
			'amountIncludingVat' => $amount,
		]);

	}

	private function countLinks(\selling\Sale $eSale): int {
		return Link::model()->whereSale($eSale)->count();
	}

	/** Une vente livrée de 3 €, que rien ne règle encore, qui accepte un lien de paiement, ou une vente vide. */
	private function createSaleToPay(): \selling\Sale {

		$eSale = $this->createSale($this->getCustomer());
		$this->createItem($eSale);

		return $this->getSaleToPay($eSale);

	}

	/** La vente relue, si elle accepte un lien de paiement, ou une vente vide. */
	private function getSaleToPay(\selling\Sale $eSale): \selling\Sale {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		// Comme les écrans d'une vente, qui lisent le mode de règlement des offres avant de proposer le lien
		\pass\PaymentLib::fillPaymentMode(new \Collection([$eSale]));

		if($this->assertDecorPresent($eSale->acceptPaymentLink(), 'une vente qui accepte un lien de paiement') === FALSE) {
			return new \selling\Sale();
		}

		return $eSale;

	}

}
?>
