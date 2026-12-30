<?php
namespace pass;

require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Ce que les panneaux « Nouvelle offre » et « Modifier l'offre » disent de la recharge par carte de la cagnotte
 * (`OfferLib::fillWalletOnline()`) : elle demande que la structure l'ait ouverte et qu'un prestataire l'encaisse, comme
 * la recharge du client (`\selling\Customer::acceptPublicWalletOnline()`). Ouverte sans prestataire, le panneau dit
 * qu'il en manque un. Le rendu est lu pour cette seule annonce, que la donnée ne prouve pas.
 *
 * Le prestataire est celui des tests (`\payment\PartnerProviderFixture`), qui n'appelle personne.
 *
 * Lancement : dev/test package=pass file=OfferWalletOnline
 */
class OfferWalletOnlineTest extends PassFixtureTest {

	private bool $walletOnline;

	public function setUp(): void {

		parent::setUp();

		$this->setContracts();

		$this->walletOnline = $this->eStructure->conf(\selling\Configuration::class)['walletOnline'];

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();

		// La transaction du test n'efface pas la mémoïsation de la configuration : la valeur d'origine se réécrit
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletOnline', $this->walletOnline);

		parent::tearDown();

	}

	public function testOpenWithoutPartner(): void {

		$this->assertPanels(TRUE, ['walletOnline' => FALSE, 'walletPartnerMissing' => TRUE], 'ouverte sans prestataire');

	}

	public function testOpenWithPartner(): void {

		\payment\PartnerProviderFixture::link($this->eStructure);

		$this->assertPanels(TRUE, ['walletOnline' => TRUE, 'walletPartnerMissing' => FALSE], 'ouverte, un prestataire encaisse');

	}

	public function testClosed(): void {

		\payment\PartnerProviderFixture::link($this->eStructure);

		$this->assertPanels(FALSE, ['walletOnline' => FALSE, 'walletPartnerMissing' => FALSE], 'fermée, le prestataire ne compte pas');

	}

	private function assertPanels(bool $walletOnline, array $expected, string $message): void {

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletOnline', $walletOnline);

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'paymentMode' => Offer::WALLET]);

		foreach([
			'create' => ['structure' => (string)$this->eStructure['id']],
			'update' => ['id' => (string)$eOffer['id']],
		] as $action => $input) {

			$e = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/offer', $action, 'GET', $input)))->e;

			$this->assertEquals($expected, ['walletOnline' => $e['walletOnline'], 'walletPartnerMissing' => $e['walletPartnerMissing']], $action.', '.$message);

			$html = ($action === 'create') ? $this->renderView('pass/offer', $action, $input)[1] : $this->renderPanel('pass/offer', $action, $input);

			$this->assertEquals($expected['walletOnline'], str_contains($html, s("Vos clients rechargent leur cagnotte par carte.")), $action.', '.$message.' : l\'écran n\'annonce la recharge que si le client peut la faire');
			$this->assertEquals($expected['walletPartnerMissing'], str_contains($html, s("La recharge par carte n'est pas possible, aucun prestataire de paiement ne peut l'encaisser.")), $action.', '.$message.' : l\'écran dit le prestataire manquant');
			$this->assertEquals($walletOnline === FALSE, str_contains($html, s("Vos clients rechargent leur cagnotte au retrait, la recharge par carte n'est pas ouverte.")), $action.', '.$message.' : l\'écran dit la recharge fermée');

		}

	}

}
?>
