<?php
namespace pass;

require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Un lien de paiement sur la vente d'une souscription, créé par `\payment\LinkLib::create()` à partir de la vente telle
 * que `\selling\SaleLib::getById()` la lit, sans le mode de règlement de son offre : c'est le repli d'un débit refusé
 * (`PaymentLib::fallBackCard()`). `create()` lit lui-même ce mode pour juger la vente :
 * - la souscription d'une offre réglée en échéances reçoit son lien ;
 * - celle d'une offre réglée par la cagnotte n'en reçoit pas, sans rien demander au prestataire.
 * Le lien se crée aussi où la carte des échéances ne s'enregistre pas (`PassSetting::$cardStructures`).
 *
 * Le prestataire des liens est celui des tests (`payment\PartnerProviderFixture`), posé sous la valeur Stripe.
 *
 * Lancement : dev/test package=pass file=LinkCreateSubscription
 */
class LinkCreateSubscriptionTest extends PassFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	public function setUp(): void {

		parent::setUp();

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'le test n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();

		parent::tearDown();

	}

	public function testSubscriptionSaleReceivesLink(): void {

		PassSetting::$cardStructures = [];

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$eLink = $this->createLink($ePass);

		$this->assertTrue($eLink->notEmpty(), 'le lien de la souscription se crée');

		$eLinkRead = \payment\Link::model()
			->select(['sale', 'status', 'amountIncludingVat'])
			->whereId($eLink['id'])
			->get();

		$this->assertEquals([TRUE, \payment\Link::ACTIVE, 10.0], [$eLinkRead['sale']->is($ePass['sale']), $eLinkRead['status'], (float)$eLinkRead['amountIncludingVat']], 'un lien actif sur la vente de la souscription, au montant demandé');

	}

	public function testWalletSubscriptionIsRefused(): void {

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'paymentMode' => Offer::WALLET]);
		$ePass = $this->runOpen(fn() => $this->subscribe($eOffer, ['startAt' => NULL]));

		$this->assertEquals(Offer::WALLET, OfferLib::getById($eOffer['id'])['paymentMode'], 'décor : une offre réglée par la cagnotte');

		$eLink = $this->createLink($ePass);

		$this->assertTrue($eLink->empty(), 'la souscription réglée par la cagnotte ne reçoit pas de lien');
		$this->assertEquals(0, \payment\Link::model()->whereSale($ePass['sale'])->count(), 'aucun lien n\'est écrit');

	}

	// Le lien de la vente de la souscription, lue comme `fallBackCard()` la lit, ou un lien vide quand `create()` refuse
	private function createLink(Pass $ePass): \payment\Link {

		$eLink = new \payment\Link([
			'source' => \payment\Link::SALE,
			'partner' => \payment\Link::STRIPE,
			'sale' => \selling\SaleLib::getById($ePass['sale']['id']),
			'amountIncludingVat' => 10.0,
			'validUntil' => date('Y-m-d', \Clock::shift('NOW + 5 DAYS')),
		]);

		try {
			\payment\LinkLib::create($eLink);
		} catch(\Exception $exception) {

			// Le refus attendu est celui d'une garde d'état (`Element::validate()`), pas une propriété que la vente ne porte pas
			$this->assertTrue($exception instanceof \NotExpectedAction, 'refus de la garde, reçu '.get_class($exception).' : '.$exception->getMessage());

			return new \payment\Link();

		}

		return $eLink;

	}

}
?>
