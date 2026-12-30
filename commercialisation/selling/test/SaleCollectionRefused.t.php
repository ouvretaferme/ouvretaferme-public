<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La création d'une vente par client (`selling/sale:doCreateCollection`) dont le règlement est refusé : les ventes et
 * leur règlement s'écrivent ensemble ou pas du tout, et une caisse que la structure n'a pas n'en crée aucune.
 *
 * Lancement : dev/test package=selling file=SaleCollectionRefused
 */
class SaleCollectionRefusedTest extends \cash\RegisterFixtureTest {

	use \structure\PageReplayFixture;

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	/**
	 * Un règlement refusé est noté sans lever : la vente ne reste pas alors, et le formulaire renvoyé ne la compte pas
	 * deux fois. Le cahier de la carte en ligne en est le cas, son moyen ne se posant que par l'encaissement Stripe
	 * (`\payment\PaymentTransactionLib::prepare()`).
	 */
	public function testRefusedPaymentLeavesNoSale(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$eCustomer = $this->getCustomer();
		$eMethodOnline = \payment\MethodLib::getByFqn($this->getStructureFull(), \payment\MethodLib::ONLINE_CARD);

		if($this->assertDecorPresent($eMethodOnline->notEmpty(), 'la carte en ligne parmi les moyens de la structure') === FALSE) {
			return;
		}

		$this->assertTrue(str_starts_with($this->postCollection($eRegister, $eCustomer), 'RedirectAction'), 'le cahier du décor enregistre la vente et son règlement');
		$this->assertEquals(1, $this->countSales($eCustomer), 'la vente du témoin est créée');

		\cash\Register::model()->update($eRegister, ['paymentMethod' => $eMethodOnline]);

		$this->assertTrue(str_contains($this->postCollection($eRegister, $eCustomer), 'method.online'), 'le règlement est refusé');

		$this->assertEquals(1, $this->countSales($eCustomer), 'la vente refusée ne reste pas, celle du témoin reste');

	}

	/** Une caisse supprimée depuis l'ouverture du formulaire, ou qu'aucune base ne porte, refuse la création : la vente n'aurait pas son règlement. */
	public function testUnknownRegisterLeavesNoSale(): void {

		$this->setAdminOnline();

		$eCustomer = $this->getCustomer();
		$eRegister = new \cash\Register(['id' => (int)\cash\Register::model()->getValue(new \Sql('MAX(id)', 'int')) + 1000000]);

		$this->assertTrue(str_starts_with($this->postCollection($eRegister, $eCustomer), 'NotExistsAction'), 'la caisse inconnue est refusée');
		$this->assertEquals(0, $this->countSales($eCustomer), 'aucune vente n\'est créée sans son règlement');

	}

	/** Une ferme sans comptabilité n'a pas de caisse à lire : sa base ne porte pas la table. */
	public function testRegisterWithoutAccountingIsRefused(): void {

		$this->setAdminOnline();

		$eCustomer = $this->getCustomer();
		$eRegister = $this->createRegisterOpen();

		// La configuration mémoïsée est celle que la page relit
		$eFeature = $this->getStructureFull()->conf(\structure\Feature::class);
		$eFeature['hasAccounting'] = FALSE;

		try {
			$this->assertTrue(str_starts_with($this->postCollection($eRegister, $eCustomer), 'NotExistsAction'), 'la caisse d\'une ferme sans comptabilité est refusée');
		} finally {
			$eFeature['hasAccounting'] = TRUE;
		}

		$this->assertEquals(0, $this->countSales($eCustomer), 'aucune vente n\'est créée');

	}

	private function postCollection(\cash\Register $eRegister, Customer $eCustomer): string {

		return $this->describeThrown($this->replayPage('selling/sale', 'doCreateCollection', 'POST', \user\ConnectionLib::getOnline(), [
			'structure' => static::STRUCTURE,
			'customers' => [$eCustomer['id']],
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::DELIVERED,
			'register' => $eRegister['id'],
		]));

	}

	private function countSales(Customer $eCustomer): int {
		return Sale::model()->whereCustomer($eCustomer)->count();
	}

}
?>
