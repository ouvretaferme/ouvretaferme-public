<?php
namespace thirdParty;

/**
 * Les écritures de ThirdPartyLib qui jugent une garde ou réécrivent une liste partent de la ligne relue sous
 * verrou, pas du tiers que la page a lu à son ouverture.
 *
 * Chaque cas lit le tiers comme la page, valide ensuite une écriture d'une autre requête, puis passe au Lib le
 * tiers lu en premier : c'est la fenêtre où deux requêtes simultanées jugeaient la même garde, ou réécrivaient
 * la même liste d'adresses en perdant celle de l'autre.
 *
 * Lancement : dev/test package=thirdParty file=ThirdPartyLock
 */
class ThirdPartyLockTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const SIREN = '123456789';

	private \structure\Structure $eStructureConnected;

	public function setUp(): void {

		parent::setUp();

		// acceptDelete() lit sur la structure connectée la facturation électronique, que la sélection
		// d'AccountingTest ne charge pas
		$this->eStructureConnected = \structure\Structure::getConnected();

		\structure\Structure::setConnected(\structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId($this->eStructure['id'])
			->get());

		// Sans plateforme, l'annuaire n'est pas consulté et l'adresse au bon format est gardée
		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, []);

	}

	public function tearDown(): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, NULL);

		\structure\Structure::setConnected($this->eStructureConnected);

		parent::tearDown();

	}

	private function createThirdParty(array $electronicAddresses = []): ThirdParty {

		$eThirdParty = new ThirdParty([
			'name' => 'Tiers du décor '.uniqid(),
			'siren' => self::SIREN,
			'country' => $this->eStructure['legalCountry'],
			'electronicAddresses' => $electronicAddresses,
		]);

		// Sans build() : il ne vérifierait que le nom, le SIREN et le pays, que le test pose lui-même.
		ThirdPartyLib::create($eThirdParty);

		return ThirdPartyLib::getById($eThirdParty['id']);

	}

	/** Une adresse au format du SIREN du décor, qu'aucune facture ni aucun client ne porte. */
	private static function getAddress(): string {
		return \invoicing\InvoicingSetting::FR_SCHEME_ID.':'.self::SIREN.'_'.strtoupper(uniqid());
	}

	/** L'écriture d'une autre requête, validée entre la lecture de la page et l'appel au Lib. */
	private function setAddressesConcurrently(ThirdParty $eThirdParty, array $electronicAddresses): void {

		sort($electronicAddresses);

		ThirdParty::model()->update(new ThirdParty(['id' => $eThirdParty['id']]), ['electronicAddresses' => $electronicAddresses]);

	}

	private function getAddresses(ThirdParty $eThirdParty): array {
		return ThirdPartyLib::getById($eThirdParty['id'])['electronicAddresses'];
	}

	public function testDeleteRefusedWhenAnOperationNamesItAfterTheGuard(): void {

		$eThirdParty = $this->createThirdParty();

		$this->assertTrue($eThirdParty->acceptDelete(), 'la page juge le tiers supprimable');

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		$eOperation = new \journal\Operation([
			'financialYear' => $eFinancialYear,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN),
			'account' => \account\AccountLib::askByClass('401'),
			'accountNumber' => '401',
			'accountLabel' => \account\AccountLabelLib::pad('401'),
			'thirdParty' => $eThirdParty,
			'date' => $eFinancialYear['startDate'],
			'description' => 'Ligne du décor',
			'amount' => 10.0,
			'type' => \journal\Operation::CREDIT,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
		]);
		$eOperation['occurredAt'] = $eOperation['date'];

		// Sans OperationLib : seule compte une ligne qui nomme le tiers, posée par une autre requête.
		\journal\Operation::model()->insert($eOperation);

		$fw = new \FailWatch();

		ThirdPartyLib::delete($eThirdParty);

		$this->assertEquals('thirdParty\\ThirdParty::deleteUsed', $fw->getLast(), 'la suppression rejuge la garde sous verrou');
		$this->assertTrue(ThirdParty::model()->whereId($eThirdParty)->exists(), 'et le tiers reste');

	}

	public function testDeleteAllowedWhenNothingNamesIt(): void {

		$eThirdParty = $this->createThirdParty();

		$fw = new \FailWatch();

		ThirdPartyLib::delete($eThirdParty);

		$this->assertTrue($fw->ok(), 'aucun refus');
		$this->assertFalse(ThirdParty::model()->whereId($eThirdParty)->exists(), 'le tiers est supprimé');

	}

	public function testDeleteTwiceStopsTheSecondRequest(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyTwice = clone $eThirdParty;

		ThirdPartyLib::delete($eThirdParty);

		try {
			ThirdPartyLib::delete($eThirdPartyTwice);
			$this->assertTrue(FALSE, 'le second envoi est arrêté');
		} catch(\NotExistsAction) {
			$this->assertTrue(TRUE, 'le second envoi trouve le tiers déjà supprimé');
		}

	}

	public function testAddAddressKeepsTheOneAddedMeanwhile(): void {

		$eThirdParty = $this->createThirdParty();

		$addressConcurrent = self::getAddress();
		$this->setAddressesConcurrently($eThirdParty, [$addressConcurrent]);

		$address = self::getAddress();

		$fw = new \FailWatch();

		ThirdPartyLib::addElectronicAddress($eThirdParty, $address);

		$this->assertTrue($fw->ok(), 'aucun refus');

		$expected = [$addressConcurrent, $address];
		sort($expected);

		$this->assertEquals($expected, $this->getAddresses($eThirdParty), 'l\'adresse ajoutée par l\'autre requête reste');

	}

	public function testDeleteAddressKeepsTheOneAddedMeanwhile(): void {

		$addressDeleted = self::getAddress();
		$eThirdParty = $this->createThirdParty([$addressDeleted]);

		$addressConcurrent = self::getAddress();
		$this->setAddressesConcurrently($eThirdParty, [$addressDeleted, $addressConcurrent]);

		$fw = new \FailWatch();

		ThirdPartyLib::deleteElectronicAddress($eThirdParty, $addressDeleted);

		$this->assertTrue($fw->ok(), 'aucun refus');
		$this->assertEquals([$addressConcurrent], $this->getAddresses($eThirdParty), 'seule l\'adresse retirée part');

	}

	public function testDeleteAddressAlreadyRemovedMeanwhile(): void {

		$addressDeleted = self::getAddress();
		$addressKept = self::getAddress();
		$eThirdParty = $this->createThirdParty([$addressDeleted, $addressKept]);

		$this->setAddressesConcurrently($eThirdParty, [$addressKept]);

		ThirdPartyLib::deleteElectronicAddress($eThirdParty, $addressDeleted);

		$this->assertEquals([$addressKept], $this->getAddresses($eThirdParty), 'rien ne change');

	}

	public function testLearnRoleCountsFromTheRow(): void {

		$eThirdParty = $this->createThirdParty();

		ThirdPartyLib::learnRoleFromOperation(new ThirdParty(['id' => $eThirdParty['id']]), '607');
		ThirdPartyLib::learnRoleFromOperation(new ThirdParty(['id' => $eThirdParty['id']]), '607');

		$this->assertEquals(['supplier' => 2], ThirdPartyLib::getById($eThirdParty['id'])['roles'], 'les deux écritures comptent');

	}

}
?>
