<?php
namespace pass;

/**
 * Réglée en entier depuis son panneau, une souscription d'abonnement n'est pas facturée, et le panneau de règlement de la
 * vente s'ouvre encore (`\selling\Sale::acceptUpdatePayment()`) : la réponse le recharge, comme pour une vente
 * ordinaire. Un panneau rendu seul (adresse directe, F5) se recharge comme une couche (`ajax.js`, `ajaxReload`), et sa
 * page serait refusée en « can not validate acceptUpdatePayment » si la vente ne l'acceptait plus.
 *
 * Lancement : dev/test package=pass file=PaymentPanel
 */
class PaymentPanelTest extends PassFixtureTest {

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		// `doUpdatePaymentCollection()` signe ses lignes de l'utilisateur connecté
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testPaidReloads(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer())['sale']['id']);

		$action = $this->post($eSale, 10.0);

		$this->assertTrue($action instanceof \FailAction, 'le règlement partiel est refusé');
		$this->assertTrue(\payment\PaymentTransactionLib::getAll($eSale)->empty(), 'et n\'est pas écrit');

		$action = $this->post($eSale, $eSale['priceIncludingVat']);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals([\selling\Sale::PAID, TRUE], [$eSale['paymentStatus'], $eSale['invoice']->empty()], 'réglée, la souscription n\'est pas facturée');
		$this->assertEquals([\ReloadAction::class, 'Sale::updatedPayment'], $this->describeAction($action), 'le panneau se recharge');

		$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);
		$this->assertTrue($eSale->acceptUpdatePayment(), 'et s\'ouvre encore sur la vente réglée');

	}

	/** Ouvert depuis une fenêtre de l'import en comptabilité, le règlement y ramène au lieu de recharger le panneau. */
	public function testPaidFromImportGoesBack(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer())['sale']['id']);

		$action = $this->post($eSale, $eSale['priceIncludingVat'], 'import');

		$this->assertTrue($action instanceof \BackAction, 'le règlement rend la main à la fenêtre');
		$this->assertEquals(\selling\Sale::PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], 'et la souscription est réglée');

	}

	/**
	 * Le panneau ouvert par-dessus une fenêtre de l'import poste l'origine de son lien, et son envoi tel quel rend la main à
	 * la fenêtre. Ouvert de la même façon sans origine, il n'en poste aucune et se recharge.
	 */
	public function testPanelPostsImportOrigin(): void {

		$pay = function(array $get): array {

			$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer())['sale']['id']);

			$input = $this->readPanelForm($this->renderPanel('selling/sale', 'updatePayment', ['id' => (string)$eSale['id']] + $get, 'ajax'));
			$action = $this->postSalePanel($this->payFirstLine($input, $eSale['priceIncludingVat']));

			return [$input['origin'], $action::class, \selling\SaleLib::getById($eSale['id'])['paymentStatus']];

		};

		$this->assertEquals(['import', \BackAction::class, \selling\Sale::PAID], $pay(['origin' => 'import']), 'depuis l\'import, la main revient à la fenêtre');
		$this->assertEquals(['', \ReloadAction::class, \selling\Sale::PAID], $pay([]), 'depuis la vente, le panneau se recharge');

	}

	/** Contrôle du contrôle : une vente ordinaire réglée garde son panneau, qui se recharge. */
	public function testOrdinaryReloads(): void {

		$eSale = $this->createSaleOrdinary();

		$this->assertTrue($this->post($eSale, $eSale['priceIncludingVat']) instanceof \ReloadAction, 'la vente ordinaire se recharge');

	}

	private function createSaleOrdinary(): \selling\Sale {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer())['sale']['id']);

		// Sans le Lib : `pass` ne se retire pas d'une souscription, et la garde de ce cas ne lit que lui
		\selling\Sale::model()->update($eSale, ['pass' => NULL]);

		return \selling\SaleLib::getById($eSale['id']);

	}

	// Le formulaire des règlements tel qu'il se poste, une ligne payée, joué par l'action de la page
	private function post(\selling\Sale $eSale, float $amount, string $origin = ''): \Action {

		$eMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first();

		$_POST = [
			'id' => $eSale['id'],
			// La seconde ligne vide sert de gabarit au navigateur
			'payment' => ['', ''],
			'method' => [$eMethod['id']],
			'status' => [\payment\Payment::PAID],
			'amountIncludingVat' => [$amount],
			'paidAt' => [\Clock::date()],
			'origin' => $origin,
		];

		$data = new \stdClass();
		$data->e = \selling\SaleLib::getById($eSale['id']);

		// La page lie l'action à sa propre classe, où `self` ne désigne plus PaymentPageLib
		try {
			\payment\PaymentPageLib::doUpdatePaymentCollection()->call(new class {}, $data);
		} catch(\Action $action) {
			return $action;
		} finally {
			$_POST = [];
		}

		throw new \Exception('No action');

	}

}
?>
