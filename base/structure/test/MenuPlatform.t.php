<?php
namespace structure;

/**
 * La facturation électronique n'est proposée qu'avec une plateforme agréée : sans elle, ses entrées, ses cartes et ses
 * boutons mèneraient à `/<id>`, qu'aucune route ne sert.
 *
 * La plateforme est posée en mémoire, absente ou réduite à l'adresse de ses écrans. Tout se lit pour l'administrateur de
 * F1, aucune écriture en base.
 *
 * Lancement : dev/test package=structure file=MenuPlatform
 */
class MenuPlatformTest extends \Test {

	const ADMIN = 'decor.f1.admin@example.org';

	const URL = '/plateforme-du-test';

	private \user\User $eUserInitial;

	public function init(): void {
		$this->eUserInitial = \user\ConnectionLib::getOnline();
	}

	public function tearDown(): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, NULL);
		new \ReflectionProperty(\invoicing\PlatformUi::class, 'platform')->setValue(NULL, NULL);

	}

	public function finalize(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		MemberLib::clearCache();

	}

	private function setPlatform(array $platform): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, $platform);
		new \ReflectionProperty(\invoicing\PlatformUi::class, 'platform')->setValue(NULL, $platform);

	}

	private function setAddress(): void {
		$this->setPlatform(['url' => fn(Structure $eStructure, string $page) => self::URL.$page]);
	}

	/** F1, lue et ouverte par son administrateur. */
	private function getStructure(): Structure {

		$eUser = \user\UserLib::getByEmail(self::ADMIN);
		$this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::ADMIN);

		\user\ConnectionLib::setOnline($eUser);
		MemberLib::clearCache();

		$eStructure = StructureLib::getById(FixtureLib::F1);
		FixtureLib::connect($eStructure, migrate: TRUE);

		return $eStructure;

	}

	/** Les adresses des deux entrées qui mènent à la plateforme, et le témoin de chaque menu lu. */
	private function getEntries(): array {

		$eStructure = $this->getStructure();

		$entries = [];

		foreach(new MenuUi()->getOpenEntries($eStructure) as $entry) {
			$entries[$entry['tab'].($entry['name'] === NULL ? '' : '/'.$entry['name'])] = $entry['url'];
		}

		$this->assertTrue(array_key_exists('bank', $entries) and array_key_exists('feature/settings-accounting', $entries), 'témoin : les menus de la Gestion et des paramètres sont lus');

		return array_intersect_key($entries, ['invoicing' => TRUE, 'feature/settings-invoicing' => TRUE]);

	}

	public function testNoEntryWithoutPlatform(): void {

		$this->setPlatform([]);

		$this->assertEquals([], $this->getEntries(), 'sans plateforme, aucune entrée de facturation électronique');

	}

	public function testBothEntriesLeadToThePlatform(): void {

		$this->setAddress();

		$this->assertEquals(['invoicing' => self::URL.':onboarding', 'feature/settings-invoicing' => self::URL], $this->getEntries(), 'avec une plateforme, les deux entrées mènent à ses écrans');

	}

	public function testStartCatalog(): void {

		$eStructure = $this->getStructure();

		foreach([FALSE, TRUE] as $platform) {

			$platform ? $this->setAddress() : $this->setPlatform([]);

			$features = array_column(new StructureUi()->getStartedFeatures($eStructure), 'url', 'name');

			$this->assertTrue(array_key_exists('website', $features), 'témoin : le catalogue est lu');
			$this->assertEquals($platform ? self::URL.':onboarding' : NULL, $features['pdp'] ?? NULL, 'la carte du catalogue suit la plateforme');
			$this->assertEquals($platform, $eStructure->getStartedFeaturesOpenable()['pdp'], 'l\'invitation de l\'accueil suit la même règle que sa carte');

		}

	}

	public function testHomeDoor(): void {

		$eStructure = $this->getStructure();

		$this->setPlatform([]);
		$this->assertEquals([], array_column(StructureUi::getOtherDoors($eStructure), 'url'), 'sans plateforme, aucune porte');

		$this->setAddress();
		$this->assertEquals([self::URL.':onboarding'], array_column(StructureUi::getOtherDoors($eStructure), 'url'), 'avec elle, la porte y mène');

	}

	public function testAccountingStartCard(): void {

		$eStructure = $this->getStructure();

		foreach([FALSE, TRUE] as $platform) {

			$platform ? $this->setAddress() : $this->setPlatform([]);

			$h = new \company\OnboardingUi()->getStart($eStructure, '');

			$this->assertTrue(str_contains($h, 'href="'.StructureUi::urlBankOperations($eStructure).'"'), 'témoin : les cartes sont rendues');
			$this->assertEquals($platform, str_contains($h, s("Passez à la facturation électronique")), 'la carte de la découverte suit la plateforme');

		}

	}

	/** L'accueil de la structure ne se range pas sous la facturation électronique, dont l'adresse manquante le désignait. */
	public function testHomeHasNoSection(): void {

		$eStructure = $this->getStructure();
		$path = parse_url(StructureUi::urlBase($eStructure), PHP_URL_PATH);

		$this->setPlatform([]);
		$this->assertEquals('accounting', new MenuUi()->findCategory($eStructure, $path)[0], 'sans plateforme');

		$this->setAddress();
		$this->assertEquals('invoicing', new MenuUi()->findCategory($eStructure, self::URL.':onboarding')[0], 'avec elle, sa page se range sous la facturation électronique');

	}

	public function testPromoCard(): void {

		$eStructure = $this->getStructure();

		$this->assertFalse($eStructure->conf(Feature::class)['hasPdp'], 'témoin : F1 n\'est raccordée à aucune plateforme');

		$this->setPlatform([]);
		$this->assertFalse(\invoicing\InvoicingLib::isPromoted($eStructure), 'sans plateforme, rien à proposer');

		$this->setAddress();
		$this->assertTrue(\invoicing\InvoicingLib::isPromoted($eStructure), 'avec elle, la carte se propose');

	}

	/** La fiche, la liste et la facturation du mois d'une facture à envoyer, chez qui n'a raccordé aucun compte. */
	public function testInvoice(): void {

		$eStructure = $this->getStructure();

		// Les états sont posés sur l'élément : une facture réelle qui les réunit demande un client, ses adresses et ses ventes
		$eInvoice = new class(['id' => 1, 'structure' => $eStructure, 'invoicing' => new \invoicing\Invoicing(), 'structureElectronicAddress' => NULL]) extends \selling\Invoice {

			public function canWrite(): bool { return TRUE; }
			public function isInvoicingWithoutDueDate(): bool { return FALSE; }
			public function acceptInvoicing(): bool { return TRUE; }
			public function isDepositRefused(): bool { return FALSE; }
			public function isCreditNote(): bool { return FALSE; }
			public function acceptDownloadInvoicing(): bool { return TRUE; }

		};

		$ui = new \selling\InvoiceUi();
		$href = new \ReflectionMethod($ui, 'getSendInvoicingHref');
		$monthly = new \ReflectionMethod($ui, 'getMonthlyElectronicInvoicing');

		$this->setPlatform([]);

		$this->assertEquals('', $ui->getInvoicing($eInvoice), 'la fiche n\'a pas de rangée');
		$this->assertEquals('', $ui->getSendInvoicingButton($eInvoice), 'ni la liste de bouton');
		$this->assertEquals(NULL, $href->invoke($ui, $eInvoice), 'ni de geste sur la carte');
		$this->assertEquals('', $monthly->invoke($ui, $eStructure, $eInvoice), 'ni la facturation du mois d\'encart');

		$this->setPlatform(['url' => fn(Structure $eStructure, string $page) => self::URL.$page, 'name' => fn() => 'Plateforme du test']);

		$this->assertTrue(str_contains($ui->getInvoicing($eInvoice), 'href="'.self::URL.'"'), 'la fiche mène aux réglages de la plateforme');
		$this->assertTrue(str_contains($ui->getSendInvoicingButton($eInvoice), 'href="'.self::URL.':onboarding"'), 'le bouton à son démarrage');
		$this->assertEquals(self::URL.':onboarding', $href->invoke($ui, $eInvoice), 'le geste de la carte aussi');
		$this->assertTrue(str_contains($monthly->invoke($ui, $eStructure, $eInvoice), 'href="'.self::URL.'"'), 'l\'encart mène aux réglages');

	}

}
?>
