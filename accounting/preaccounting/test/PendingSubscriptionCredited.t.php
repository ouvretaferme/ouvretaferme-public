<?php
namespace preaccounting;

/**
 * La page des régularisations d'un mois échu (`/@/import/ventes:regulariser`) se rend quand le mois porte la souscription
 * d'un abonnement livrée, non réglée et corrigée par un avoir, l'état que le vendeur lit ailleurs sous « Corrigé par un
 * avoir » (`\selling\SaleUi::getStatusBadge()`). La page est jouée le mois suivant, comme le vendeur l'ouvre, et sa vue
 * se rend sur ce qu'elle a préparé. Le décor fixe le jour en fin d'exercice : le mois échu est le précédent.
 *
 * Bug nommé : la page lit ses ventes par `ResumeLib::getUnpaidSales()`, qui ne charge pas `credited`. Elle n'affiche
 * aujourd'hui aucun état de vente ; le jour où une ligne affiche le badge de la vente, la page plante sur la souscription
 * (`expects(['credited'])`, `SaleUi::getPreparationStatusShown()`) et ce cas rougit.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=preaccounting file=PendingSubscriptionCredited
 */
class PendingSubscriptionCreditedTest extends FecFixtureTest {

	private \user\User $eUserInitial;

	/** La page mène à la vente si la personne connectée accède aux ventes. */
	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testPendingPageListsTheCorrectedSubscription(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		// La souscription d'un mois échu de l'exercice du décor, et la page ouverte le mois suivant
		$today = \Clock::date();
		$month = date('Y-m', strtotime(\Clock::month().'-01 - 1 MONTH'));

		$this->setClock($month.'-15 10:00:00');

		$eSale = $this->createPassSale(6, 2);
		$this->createCreditNote($eSale, 30.00);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertTrue($eSale->isPassSubscription() and $eSale['credited'] > 0.0 and $eSale->getCreditNoteRemaining() > 0.0, 'témoin : une souscription qu\'un avoir corrige en partie');

		$this->setClock($today.' 10:00:00');

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/ventes:regulariser', ['month' => $month], 'GET', $data), 'la page du mois échu s\'ouvre');

		if($this->assertTrue($data->cSale->offsetExists($eSale['id']) or $data->cSale->contains(fn(\selling\Sale $e) => $e->is($eSale)), 'la souscription non réglée attend sa régularisation') === FALSE) {
			return;
		}

		$h = new PreaccountingUi()->pending($data->eStructure, $data->summary, $data->month, $data->cPayment, $data->cSale, $data->cRegister, $data->cPaymentBySale);

		$this->assertTrue(str_contains($h, \selling\SaleUi::url($eSale).'"'), 'la page mène à la souscription');

	}

	/**
	 * L'avoir de `$amount` que la résiliation de l'abonnement écrit sur sa souscription (`\pass\PassLib::cancel()`), dont
	 * la souscription ne lit que le montant (`SaleLib::delegateCredited()`).
	 */
	private function createCreditNote(\selling\Sale $eSale, float $amount): void {

		$eSaleCredit = $this->createSaleWithItems([[$amount, 5.5]], ['deliveredAt' => $eSale['deliveredAt']], withPayment: FALSE);

		// Sans build() ni SaleLib::creditNote() : l'avoir d'une souscription naît de la résiliation, qui demande une
		// structure ouverte aux abonnements que le décor de la comptabilité n'a pas, et la souscription ne lit de lui que
		// son lien et son montant
		\selling\Sale::model()->update($eSaleCredit, [
			'duplicateOf' => $eSale,
			'priceIncludingVat' => -$eSaleCredit['priceIncludingVat'],
			'priceExcludingVat' => -$eSaleCredit['priceExcludingVat'],
		]);

	}

}
?>
