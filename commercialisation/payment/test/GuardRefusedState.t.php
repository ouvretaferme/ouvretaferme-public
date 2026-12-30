<?php
namespace payment;

require_once __DIR__.'/PartnerProviderFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Trois gardes d'état du paiement, chacune jouée par sa route sur un élément qu'elle refuse, à côté d'un témoin qu'elle
 * laisse passer : une régression qui en affaiblit une fait rougir ce fichier.
 *
 * - `Link::acceptSend()` : un lien déjà envoyé au client ne se renvoie pas (`payment/link:doSend`).
 * - `Link::acceptDelete()` : un lien échu ne se supprime pas (`payment/link:doDelete`).
 * - `Method::acceptWrite()` : le mode de règlement d'une ferme école ne se modifie pas (`payment/method:doUpdate`),
 *   même par qui l'administre.
 *
 * Le refus attendu est celui de l'état (`NotExpectedAction`) : celui du droit dirait qu'une autre garde a refusé.
 *
 * Décor : Ferme des Quatre Saisons (`FixtureLib::F1`), au nom du porteur du jeton de dev, qui l'administre ; une vente
 * livrée et ses liens, posés par le test, et la structure reliée au prestataire des tests (`PartnerProviderFixture`).
 * Le client de la vente n'a pas d'adresse : le renvoi d'un lien s'arrête alors sur `Link::noCustomerEmail`, après la
 * garde, sans qu'aucun e-mail parte. Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=GuardRefusedState
 */
class GuardRefusedStateTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	private array $producerTypesInitial = [];

	protected function getTransactionModel(): \ModuleModel {
		return new PaymentModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->producerTypesInitial = new \ReflectionProperty(\structure\Structure::class, 'producerType')->getValue();

		PartnerProviderFixture::install(Link::SUMUP);
		PartnerProviderFixture::link($this->eStructure);
		PartnerLib::clearCache();

	}

	public function tearDown(): void {

		$this->setProducerType(\structure\Structure::REAL, $this->producerTypesInitial);

		parent::tearDown();

		PartnerLib::clearCache();

		$this->assertEquals([], PartnerProviderFixture::getRefused(), 'le test n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');
		PartnerProviderFixture::uninstall();

	}

	public function testSentLinkIsNotSentAgain(): void {

		$sentAt = date('Y-m-d H:i:s', \Clock::shift('now - 1 day'));

		$eLinkSent = $this->createLink(Link::ACTIVE, ['sentToClientAt' => $sentAt]);

		$thrown = $this->replayPage('payment/link', 'doSend', 'POST', $this->getAdmin(), ['id' => (string)$eLinkSent['id']]);

		$this->assertTrue($thrown instanceof \NotExpectedAction, 'un lien déjà envoyé ne se renvoie pas, reçu '.$this->describeThrown($thrown));
		$this->assertEquals($sentAt, Link::model()->whereId($eLinkSent)->getValue('sentToClientAt'), 'la date d\'envoi ne change pas');

		// Le témoin : un lien jamais envoyé passe la garde, et s'arrête sur l'adresse que son client n'a pas
		$eLinkUnsent = $this->createLink(Link::ACTIVE);

		$thrown = $this->replayPage('payment/link', 'doSend', 'POST', $this->getAdmin(), ['id' => (string)$eLinkUnsent['id']]);

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Link::noCustomerEmail'), 'témoin : un lien jamais envoyé passe la garde, reçu '.$this->describeThrown($thrown));

	}

	public function testExpiredLinkIsNotDeleted(): void {

		$eLinkExpired = $this->createLink(Link::EXPIRED);

		$thrown = $this->replayPage('payment/link', 'doDelete', 'POST', $this->getAdmin(), ['id' => (string)$eLinkExpired['id']]);

		$this->assertTrue($thrown instanceof \NotExpectedAction, 'un lien échu ne se supprime pas, reçu '.$this->describeThrown($thrown));
		$this->assertEquals(Link::EXPIRED, Link::model()->whereId($eLinkExpired)->getValue('status'), 'le lien reste échu');

		// Le témoin : un lien actif se supprime
		$eLinkActive = $this->createLink(Link::ACTIVE);

		$thrown = $this->replayPage('payment/link', 'doDelete', 'POST', $this->getAdmin(), ['id' => (string)$eLinkActive['id']]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'témoin : un lien actif se supprime, reçu '.$this->describeThrown($thrown));

	}

	public function testMethodOfSchoolIsNotUpdated(): void {

		$eMethod = new Method([
			'structure' => $this->eStructure,
			'name' => 'Mode du test '.uniqid(),
			'customerType' => Method::ALL,
			'status' => Method::ACTIVE,
		]);

		// Sans build() : il ne jugerait que le nom et le type de client saisis, que le test pose lui-même
		MethodLib::create($eMethod);

		$this->openSchool();

		$this->assertDecorPresent($this->eStructure->canManageBy($this->getAdmin()), 'le porteur du jeton administre F1');

		$thrown = $this->replayMethodUpdate($eMethod, 'Renommé sur l\'école');

		$this->assertTrue($thrown instanceof \NotExpectedAction, 'le mode de règlement d\'une ferme école ne se modifie pas, reçu '.$this->describeThrown($thrown));
		$this->assertEquals($eMethod['name'], Method::model()->whereId($eMethod)->getValue('name'), 'le nom ne change pas');

		// Le témoin : hors d'une école, le même envoi renomme le mode
		$this->closeSchool();

		$thrown = $this->replayMethodUpdate($eMethod, 'Renommé hors école');

		$this->assertTrue($thrown instanceof \ReloadAction, 'témoin : hors d\'une école, le mode se modifie, reçu '.$this->describeThrown($thrown));
		$this->assertEquals('Renommé hors école', Method::model()->whereId($eMethod)->getValue('name'), 'témoin : le nom est écrit');

	}

	private function replayMethodUpdate(Method $eMethod, string $name): \Throwable {

		return $this->replayPage('payment/method', 'doUpdate', 'POST', $this->getAdmin(), [
			'id' => (string)$eMethod['id'],
			'name' => $name,
			'customerType' => Method::ALL,
			'status' => Method::ACTIVE,
		]);

	}

	/** Un lien d'une vente livrée de 3 €, dont le client n'a pas d'adresse. */
	private function createLink(string $status, array $properties = []): Link {

		$eCustomer = $this->getCustomer();

		// Sans build() : il jugerait une adresse saisie, et le test retire celle que pose le décor
		\selling\Customer::model()->update($eCustomer, ['email' => NULL, 'invoiceEmail' => NULL]);

		$eSale = $this->createSale($eCustomer);
		$this->createItem($eSale);

		$eLink = new Link($properties + [
			'source' => Link::SALE,
			'sale' => $eSale,
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'partner' => Link::SUMUP,
			'amountIncludingVat' => 3.0,
			'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
			'status' => $status,
		]);

		// Sans build() ni `LinkLib::create()`, qui ne crée qu'un lien actif jamais envoyé : le test pose l'état que la garde juge
		Link::model()->insert($eLink);

		return $eLink;

	}

	/** Le type s'écrit en base, dans la transaction : la page rejouée relit la structure. */
	private function openSchool(): void {

		// Sans build() : le test pose le type d'école, sans saisie à juger, dans sa transaction
		\structure\Structure::model()
			->whereId($this->eStructure)
			->update(['producerType' => \structure\Structure::SCHOOL]);

		$this->setProducerType(\structure\Structure::SCHOOL, []);

	}

	private function closeSchool(): void {

		// Sans build(), comme openSchool()
		\structure\Structure::model()
			->whereId($this->eStructure)
			->update(['producerType' => \structure\Structure::REAL]);

		$this->setProducerType(\structure\Structure::REAL, []);

	}

	private function setProducerType(string $producerType, array $producerTypes): void {

		new \ReflectionProperty(\structure\Structure::class, 'producerType')->setValue(NULL, $producerTypes);
		$this->eStructure['producerType'] = $producerType;

	}

}
?>
