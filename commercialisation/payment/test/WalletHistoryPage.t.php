<?php
namespace payment;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'historique de la cagnotte se pagine, sur la fiche client comme sur la page du client.
 *
 * `WalletLib::getByCustomer()` ne lisait que les vingt dernières lignes, sans pagination : les plus
 * anciennes n'apparaissaient nulle part (production, /client/20956, le 2026-12-10). La lecture compte
 * désormais toutes les lignes, et les deux historiques posent la pagination au-delà de `NUMBER`.
 *
 * Les lignes s'écrivent par `WalletLib` et se lisent par `getByCustomer()`, comme les deux pages les
 * lisent : le total qui décide de la pagination est celui de la lecture. Le test lit l'adresse des
 * liens de page, qui décide de la page et de l'onglet rouverts, puis ouvre les deux pages à cette adresse.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=WalletHistoryPage
 */
class WalletHistoryPageTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new WalletModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// La transaction annulée n'efface pas la configuration gardée en mémoire
		\selling\ConfigurationLib::forgetAll();

	}

	public function testEveryLineIsCounted(): void {

		$eCustomer = $this->getCustomerWithLines(WalletLib::NUMBER + 1);

		$cWallet = WalletLib::getByCustomer($eCustomer);

		$this->assertEquals(WalletLib::NUMBER, $cWallet->count(), 'la première page est pleine');
		$this->assertEquals(WalletLib::NUMBER + 1, $cWallet->getFound(), 'la lecture compte aussi la ligne de la page suivante');
		$this->assertEquals([Wallet::INITIAL], WalletLib::getByCustomer($eCustomer, 1)->getColumn('source'), 'la page suivante porte la ligne la plus ancienne, l\'ouverture de la cagnotte');

	}

	public function testTheCustomerHistoryIsPaginated(): void {

		$eCustomer = $this->getCustomerWithLines(WalletLib::NUMBER);

		$h = new WalletUi()->getHistory($eCustomer, WalletLib::getByCustomer($eCustomer), 0);

		$this->assertFalse(str_contains($h, 'walletPage='), 'une page pleine ne mène à aucune autre');

		$this->createCredit($eCustomer);

		$h = new WalletUi()->getHistory($eCustomer, WalletLib::getByCustomer($eCustomer), 0);

		$this->assertTrue(str_contains($h, '/client/'.$eCustomer['id'].'?tab=wallet&amp;walletPage=1'), 'une ligne de plus que la page mène à la page suivante, sur l\'onglet Cagnotte');

	}

	public function testThePublicHistoryIsPaginated(): void {

		$eCustomer = $this->getCustomerWithLines(WalletLib::NUMBER);

		$h = new WalletUi()->getPublicHistory(WalletLib::getByCustomer($eCustomer), 0);

		$this->assertFalse(str_contains($h, 'page='), 'une page pleine ne mène le client à aucune autre');

		$this->createCredit($eCustomer);

		$h = new WalletUi()->getPublicHistory(WalletLib::getByCustomer($eCustomer), 0);

		$this->assertTrue(str_contains($h, 'page=1'), 'la page du client mène aussi à la page suivante');

	}

	public function testTheNextPageIsServed(): void {

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletPublic', TRUE);

		$eCustomer = $this->getCustomerWithLines(WalletLib::NUMBER + 1);

		$this->assertEquals([Wallet::INITIAL], $this->getSourcesServed('selling/customer', '/client/{id}', $this->getAdmin(), ['id' => (string)$eCustomer['id'], 'tab' => 'wallet', 'walletPage' => '1']), 'la fiche du client sert la ligne la plus ancienne');
		$this->assertEquals([Wallet::INITIAL], $this->getSourcesServed('payment/wallet', '/cagnotte/{id}', $this->getUser(), ['id' => (string)$eCustomer['id'], 'page' => '1']), 'la page du client la sert aussi');

	}

	/** Les lignes que la page donne à lire, par leur source. */
	private function getSourcesServed(string $request, string $name, \user\User $eUser, array $input): array {

		$thrown = $this->replayPage($request, $name, 'GET', $eUser, $input);

		if($thrown instanceof \ViewAction === FALSE) {
			$this->assertFail($name.' : '.$this->describeThrown($thrown));
			return [];
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->cWallet->getColumn('source');

	}

	/** Le client du décor, dont la cagnotte porte `$number` lignes : celle qui l'ouvre, puis des crédits. */
	private function getCustomerWithLines(int $number): \selling\Customer {

		$eCustomer = $this->getCustomer();

		WalletLib::enable($eCustomer, 0.0);

		for($line = 2; $line <= $number; $line++) {
			$this->createCredit($eCustomer);
		}

		// Relu : la lecture de l'historique se décide sur les dernières lignes que porte la fiche
		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	private function createCredit(\selling\Customer $eCustomer): void {

		// Sans `build()`, qui vérifierait le montant et le libellé du formulaire de crédit : seul compte ici le nombre de lignes
		WalletLib::create(new Wallet([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'source' => Wallet::IN_MANUAL,
			'amount' => 1.0
		]));

	}

}
?>
