<?php
namespace bank;

/**
 * Le service bancaire vu de bank, sur une installation qui n'en déclare aucun : la copie publique du
 * logiciel. Les lectures rendent le vide, l'import lève, aucun compte ne peut être connecté, un accès
 * échu n'est pas signalé au menu, et les gestes sur une connexion n'ont pas d'adresse.
 *
 * L'absence de service se pose par réflexion sur le registre de AggregatorLib et de AggregatorUi : sur
 * ce poste, un package le remplit.
 *
 * Lancement : dev/test package=bank file=Aggregator
 */
class AggregatorTest extends \account\AccountingTest {

	/** La page des opérations relance un compte une fois par jour, et chaque compte de chaque structure pour lui. */
	public function testRetryIsReservedOnce(): void {

		// Des identifiants qu'aucune structure ne porte : la clé de Redis est celle du décor seul
		$eStructure = new \structure\Structure(['id' => 4000000000 + random_int(1, 1000000)]);
		$eStructureOther = new \structure\Structure(['id' => $eStructure['id'] + 1000000]);
		$eBankAccount = new BankAccount(['id' => 1]);
		$eBankAccountOther = new BankAccount(['id' => 2]);

		try {

			$this->assertTrue(AggregatorLib::reserveRetry($eStructure, $eBankAccount), 'la première relance part');
			$this->assertFalse(AggregatorLib::reserveRetry($eStructure, $eBankAccount), 'la suivante attend');

			$this->assertTrue(AggregatorLib::reserveRetry($eStructure, $eBankAccountOther), 'un autre compte a la sienne');
			$this->assertTrue(AggregatorLib::reserveRetry($eStructureOther, $eBankAccount), 'le même numéro de compte dans une autre structure aussi');

		} finally {
			\Cache::redis()->delete(AggregatorLib::getRetryKey($eStructure, $eBankAccount));
			\Cache::redis()->delete(AggregatorLib::getRetryKey($eStructure, $eBankAccountOther));
			\Cache::redis()->delete(AggregatorLib::getRetryKey($eStructureOther, $eBankAccount));
		}

	}

	public function setUp(): void {

		parent::setUp();

		new \ReflectionProperty(AggregatorLib::class, 'aggregator')->setValue(NULL, []);
		new \ReflectionProperty(AggregatorUi::class, 'aggregator')->setValue(NULL, []);

	}

	public function tearDown(): void {

		new \ReflectionProperty(AggregatorLib::class, 'aggregator')->setValue(NULL, NULL);
		new \ReflectionProperty(AggregatorUi::class, 'aggregator')->setValue(NULL, NULL);

		parent::tearDown();

	}

	public function testWithoutAggregator(): void {

		$this->assertFalse(AggregatorLib::exists(), 'aucun service');
		$this->assertEquals([], AggregatorLib::getAspspNames('FR'), 'aucune banque reliée');
		$this->assertFalse(BankAccountLib::acceptConnection(), 'aucun compte ne peut être connecté');

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		\structure\FeatureLib::forget($eStructure);
		$eStructure->conf(\structure\Feature::class)['hasEnableBanking'] = TRUE;

		$eBankAccount = BankFixtureTest::createBankAccount();
		$eBankAccount['enableBankingAccountId'] = 'compte-'.uniqid();
		$eBankAccount['enableBankingAccessValidUntil'] = date('Y-m-d H:i:s', \Clock::shift('1 day ago'));
		// Le décor pose un accès échu, qu'aucun formulaire ne saisit : build() n'a rien à vérifier ici
		BankAccount::model()->update($eBankAccount, $eBankAccount->extracts(['enableBankingAccountId', 'enableBankingAccessValidUntil']));

		try {
			$this->assertFalse(BankAccountLib::hasEnableBankingAccessToRenew($eStructure), 'un accès échu n\'est pas signalé, faute de geste pour le renouveler');
		} finally {
			\structure\FeatureLib::forget($eStructure);
		}
		$this->assertEquals(NULL, AggregatorUi::url($this->eStructure, AggregatorUi::REFRESH), 'aucune adresse d\'actualisation');
		$this->assertEquals(NULL, AggregatorUi::url($this->eStructure, AggregatorUi::RECONNECT), 'aucune adresse de reconnexion');

		try {
			AggregatorLib::importForAccount($this->eStructure, new BankAccount(), automatic: TRUE);
			$this->assertTrue(FALSE, 'l\'import lève sans service');
		} catch(AggregatorMissingException $e) {
			$this->assertEquals(500, $e->getCode(), 'l\'import lève sans service, sous un code autre que 400');
		}

	}

}
?>
