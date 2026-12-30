<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les paramètres de la cagnotte d'une structure (`selling/configuration:doUpdateWallet`), par leur page : les onze
 * valeurs s'écrivent et se relisent en base, l'activation automatique ne tient que si le solde négatif est autorisé, et
 * une valeur refusée n'écrit aucune des autres.
 *
 * Lancement : dev/test package=selling file=ConfigurationWallet
 */
class ConfigurationWalletTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	/** Ce que les cas trouvent en base, chaque valeur différente de celle que POSTED envoie. */
	const STORED = [
		'walletPublic' => FALSE,
		'walletShopNegative' => FALSE,
		'walletShopPaymentStatus' => Configuration::NOT_PAID,
		'walletOnline' => FALSE,
		'walletOnlineMin' => 10,
		'walletOnlineMax' => 1000,
		'walletOnlineDefault' => 100,
		'walletHasAccounts' => FALSE,
		'walletCustomerAccountNumber' => NULL,
		'walletGiftVoucherAccountNumber' => NULL,
		'walletShopAutoCreate' => FALSE,
	];

	const POSTED = [
		'walletPublic' => '1',
		'walletShopNegative' => '1',
		'walletShopPaymentStatus' => Configuration::PAID,
		'walletOnline' => '1',
		'walletOnlineMin' => '20',
		'walletOnlineMax' => '300',
		'walletOnlineDefault' => '50',
		'walletHasAccounts' => '1',
		'walletCustomerAccountNumber' => '4191',
		'walletGiftVoucherAccountNumber' => '6238',
		'walletShopAutoCreate' => '1',
	];

	protected function getTransactionModel(): \ModuleModel {
		return Configuration::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->store(self::STORED);

	}

	public function tearDown(): void {

		parent::tearDown();

		// Propriété de processus : la transaction ne l'annule pas
		ConfigurationLib::forgetAll();

	}

	public function testPageWritesTheElevenValues(): void {

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$walletOther = $this->getWallet($eStructureOther);

		$this->assertEquals([], array_diff($this->getFieldsShown(), array_keys(self::POSTED)), 'le cas envoie tout ce que le formulaire de la page poste');
		$this->assertEquals([], array_diff(array_keys(self::POSTED), $this->getFieldsShown()), 'et rien de plus');

		$this->assertWritten($this->post(self::POSTED));

		$this->assertEquals([
			'walletPublic' => TRUE,
			'walletShopNegative' => TRUE,
			'walletShopPaymentStatus' => Configuration::PAID,
			'walletOnline' => TRUE,
			'walletOnlineMin' => 20,
			'walletOnlineMax' => 300,
			'walletOnlineDefault' => 50,
			'walletHasAccounts' => TRUE,
			'walletCustomerAccountNumber' => '4191',
			'walletGiftVoucherAccountNumber' => '6238',
			'walletShopAutoCreate' => TRUE,
		], $this->getWallet($this->eStructure), 'les onze valeurs envoyées se relisent en base');

		$this->assertEquals($walletOther, $this->getWallet($eStructureOther), 'une autre structure garde les siennes');

	}

	/** Une cagnotte activée d'office pendant l'achat part de zéro : sans solde négatif, elle ne paierait rien. */
	public function testAutoCreateNeedsTheNegativeBalance(): void {

		$this->store(['walletShopNegative' => TRUE, 'walletShopAutoCreate' => TRUE]);

		$this->assertWritten($this->post(['walletShopNegative' => '0', 'walletShopAutoCreate' => '1'] + self::POSTED));

		$wallet = $this->getWallet($this->eStructure);

		$this->assertFalse($wallet['walletShopNegative'], 'le solde négatif est refusé');
		$this->assertFalse($wallet['walletShopAutoCreate'], 'l\'activation automatique tombe avec lui, bien que l\'envoi la demande');
		$this->assertTrue($wallet['walletPublic'], 'témoin : les autres valeurs du même envoi sont écrites');

		$this->assertWritten($this->post(['walletShopNegative' => '1', 'walletShopAutoCreate' => '0'] + self::POSTED));

		$wallet = $this->getWallet($this->eStructure);

		$this->assertTrue($wallet['walletShopNegative'], 'le solde négatif est autorisé');
		$this->assertFalse($wallet['walletShopAutoCreate'], 'et l\'activation automatique reste un choix : refusée, elle ne revient pas avec lui');

	}

	public function testRefusedValueWritesNothing(): void {

		foreach([
			'un maximum sous le minimum' => [['walletOnlineMin' => '50', 'walletOnlineMax' => '49'], 'walletOnlineMax.consistency'],
			'un montant proposé sous le minimum' => [['walletOnlineDefault' => '19'], 'walletOnlineDefault.consistency'],
			'un montant proposé au-dessus du maximum' => [['walletOnlineDefault' => '301'], 'walletOnlineDefault.consistency'],
			'un compte de cagnotte hors de la classe 41' => [['walletCustomerAccountNumber' => '4011'], 'walletCustomerAccountNumber.class'],
			'un compte de cadeau hors de la classe 6' => [['walletGiftVoucherAccountNumber' => '7071'], 'walletGiftVoucherAccountNumber.class'],
		] as $label => [$values, $fail]) {

			$thrown = $this->post($values + self::POSTED);

			$this->assertEquals(['Configuration::'.$fail], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), $label.' est refusé');
			$this->assertEquals(self::STORED, $this->getWallet($this->eStructure), $label.' : aucune des autres valeurs n\'est écrite');

		}

		$this->assertWritten($this->post(['walletOnlineMin' => '50', 'walletOnlineMax' => '50', 'walletOnlineDefault' => '50'] + self::POSTED));

		$wallet = $this->getWallet($this->eStructure);

		$this->assertEquals([50, 50, 50], [$wallet['walletOnlineMin'], $wallet['walletOnlineDefault'], $wallet['walletOnlineMax']], 'témoin : trois montants égaux passent, les bornes sont comprises');

	}

	private function post(array $values): \Throwable {
		return $this->replayPage('selling/configuration', 'doUpdateWallet', 'POST', $this->getAdmin(), ['id' => (string)$this->getConfiguration($this->eStructure)['id']] + $values);
	}

	private function assertWritten(\Throwable $thrown): void {
		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre ('.$this->describeThrown($thrown).')');
	}

	/** Les paramètres de la cagnotte que poste le formulaire de la page, un compte par le champ de sa liste de recherche. */
	private function getFieldsShown(): array {

		$admin = $this->getAdmin();
		$thrown = $this->replayPage('selling/configuration', 'updateWallet', 'GET', $admin, ['id' => (string)$this->eStructure['id']]);

		if($thrown instanceof \ViewAction === FALSE) {
			$this->assertFail('le formulaire s\'ouvre ('.$this->describeThrown($thrown).')');
			return [];
		}

		$eConfiguration = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->eConfiguration;

		// Le rejeu a rendu la main à la personne d'avant : le formulaire se rend pour celle qui l'ouvre
		\user\ConnectionLib::setOnline($admin);

		preg_match_all('/<(?:input|select)[^>]*\s(?:name|data-autocomplete-field)="(wallet\w+)"/', new ConfigurationUi()->updateWallet($eConfiguration), $matches);

		return array_unique($matches[1]);

	}

	/**
	 * L'état de départ, en base. Sans build() : il jugerait les bornes et les comptes, que le cas éprouve ensuite par la
	 * page et que ces valeurs respectent.
	 */
	private function store(array $values): void {

		Configuration::model()
			->whereStructure($this->eStructure)
			->update($values);

		ConfigurationLib::forgetAll();

	}

	/** Relue en base et non par `ConfigurationLib::getByStructure()`, qui rend l'élément de la première lecture. */
	private function getConfiguration(\structure\Structure $eStructure): Configuration {

		return Configuration::model()
			->select(Configuration::getSelection())
			->whereStructure($eStructure)
			->get();

	}

	private function getWallet(\structure\Structure $eStructure): array {
		return $this->getConfiguration($eStructure)->extracts(array_keys(self::STORED));
	}

}
?>
