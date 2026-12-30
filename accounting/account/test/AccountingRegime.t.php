<?php
namespace account;

/**
 * Le régime qu'un test comptable pose par `applyRegime()` est celui que le produit lit ensuite, même quand il avait déjà
 * lu et mémorisé le précédent, et même quand un historique disait le contraire. Il s'arrête à la structure du cas et
 * laisse l'historique de l'exigibilité. Le cas suivant retrouve le régime du décor.
 *
 * Un scénario d'`eachRegime()` ou d'`eachSwitch()` qui l'écrit lui-même est lu pareil, et celui qui l'écrit trop tard,
 * après que le produit l'a lu, échoue.
 *
 * Décor : F1, assujettie et à l'engagement ; F5, non assujettie, que rien ici ne doit toucher.
 *
 * Lancement : dev/test package=account file=AccountingRegime
 */
class AccountingRegimeTest extends AccountingTest {

	public function testEachRegimeIsTheOneTheProductReads(): void {

		$eFinancialYear = $this->getOpenFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $this->readHasVat($eFinancialYear) === TRUE and $this->readOtherHasVat() === FALSE, 'F1 assujettie avec un exercice ouvert, F5 non assujettie') === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			$this->assertEquals($hasVat, $this->readHasVat($eFinancialYear), $regime.' : l\'assujettissement que lit le produit');
			$this->assertFalse($this->readOtherHasVat(), $regime.' : une autre structure garde le sien');

			foreach(['relu' => $this->getOpenFinancialYear(), 'reçu' => $eFinancialYear] as $origin => $eFinancialYearRead) {
				$this->assertEquals($isCashReceipts, $eFinancialYearRead->isCashReceipts(), $regime.' : la tenue de l\'exercice '.$origin);
				$this->assertEquals($isCashReceipts, $eFinancialYearRead->isCashAccounting(), $regime.' : la trésorerie au livre, l\'engagement sinon, sur l\'exercice '.$origin);
			}

		});

		$this->applyRegime($eFinancialYear, \financialYear\FinancialYear::ACCOUNTING, FALSE, \financialYear\FinancialYear::CASH);

		$this->assertFalse($this->getOpenFinancialYear()->isCashReceipts(), 'une comptabilité');
		$this->assertTrue($this->getOpenFinancialYear()->isCashAccounting(), 'tenue en trésorerie quand le cas la demande');

	}

	/** Un historique contraire répondrait à la place du réglage, à la date où le produit lit l'assujettissement. */
	public function testEachRegimePrevailsOverTheHistory(): void {

		$eFinancialYear = $this->getOpenFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty(), 'F1 avec un exercice ouvert') === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => ($hasVat === FALSE)],
				'effectiveAt' => $eFinancialYear['startDate'],
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

			$this->assertEquals($hasVat === FALSE, $this->readHasVat($eFinancialYear), $regime.' : l\'historique dit le contraire');

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			$this->assertEquals($hasVat, $this->readHasVat($eFinancialYear), $regime.' : l\'assujettissement demandé, malgré l\'historique');

		});

	}

	/** L'exigibilité n'est pas du régime : un cas qui a posé son historique avant `applyRegime()` le lit encore après. */
	public function testEachRegimeKeepsTheVatChargeabilityHistory(): void {

		$eFinancialYear = $this->getOpenFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty(), 'F1 avec un exercice ouvert') === FALSE) {
			return;
		}

		$vatChargeability = $this->readVatChargeability($eFinancialYear);
		$vatChargeabilityHistory = match($vatChargeability) {
			\structure\Configuration::CASH => \structure\Configuration::DEBIT,
			\structure\Configuration::DEBIT => \structure\Configuration::CASH,
		};

		$eConfigurationHistory = new \structure\ConfigurationHistory([
			'structure' => $this->eStructure,
			'field' => 'vatChargeability',
			'value' => ['vatChargeability' => $vatChargeabilityHistory],
			'effectiveAt' => $eFinancialYear['startDate'],
		]);

		\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $vatChargeability, $vatChargeabilityHistory) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			$this->assertEquals($vatChargeability, $this->eStructure->conf()['vatChargeability'], $regime.' : le réglage du jour dit le contraire de l\'historique');
			$this->assertEquals($vatChargeabilityHistory, $this->readVatChargeability($eFinancialYear), $regime.' : l\'exigibilité lue reste celle de l\'historique');

		});

	}

	/** Le rollback rend la base, pas ce que le produit a mémorisé : `tearDown()` l'oublie. */
	public function testTheNextCaseReadsTheDecor(): void {

		$eFinancialYear = $this->getOpenFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $this->readHasVat($eFinancialYear) === TRUE and $eFinancialYear->isCashReceipts() === FALSE, 'F1 assujettie, en comptabilité') === FALSE) {
			return;
		}

		$this->applyRegime($eFinancialYear, \financialYear\FinancialYear::CASH_RECEIPTS, FALSE);

		$this->assertFalse($this->readHasVat($eFinancialYear), 'le cas lit une non assujettie');
		$this->assertTrue($this->getOpenFinancialYear()->isCashReceipts(), 'au livre des recettes');

		$this->tearDown();
		$this->setUp();

		$this->assertTrue($this->readHasVat($eFinancialYear), 'le suivant retrouve l\'assujettie du décor');
		$this->assertFalse($this->getOpenFinancialYear()->isCashReceipts(), 'et sa comptabilité');

	}

	/** Chaque scénario laisse en mémoire l'assujettissement qu'il a lu : le suivant, qui écrit le sien sans applyRegime(), ne le lit pas. */
	public function testARegimeWrittenByTheScenarioIsTheOneTheProductReads(): void {

		$read = [];

		$scenario = function(string $mode, bool $hasVat) use(&$read) {

			$this->writeHasVat($hasVat);
			$read[] = [$hasVat, $this->eStructure->conf()['hasVat']];

		};

		$this->eachRegime($scenario);
		$this->eachSwitch($scenario);

		$this->assertEquals(array_merge(...array_fill(0, 4, [[TRUE, TRUE], [FALSE, FALSE]])), $read, 'l\'annoncé et le lu, dans les quatre régimes puis les quatre passages');

	}

	/**
	 * F1 est assujettie : le premier scénario lit et écrit la même valeur, les trois autres lisent celle du précédent avant
	 * d'écrire la leur, et le produit la garde.
	 */
	public function testARegimeReadBeforeItIsWrittenFails(): void {

		$late = function(string $mode, bool $hasVat) {
			$this->eStructure->conf()['hasVat'];
			$this->writeHasVat($hasVat);
		};

		foreach(['eachRegime', 'eachSwitch'] as $loop) {

			$this->writeHasVat(TRUE);

			$messages = $this->getFailureMessages($loop, $late);

			$this->assertEquals(3, count($messages), $loop.' : les trois scénarios qui changent l\'assujettissement');

			foreach([['false', 'true'], ['true', 'false'], ['false', 'true']] as $index => [$written, $read]) {
				$this->assertTrue(str_contains($messages[$index] ?? '', 'la base porte hasVat = '.$written.', le produit lit encore '.$read), $loop.' : '.($messages[$index] ?? 'aucun échec'));
				$this->assertTrue(str_contains($messages[$index] ?? '', 'applyRegime()'), $loop.' : le geste qui corrige');
			}

		}

	}

	/** Le produit lit ce que le scénario a posé, ou la base que personne n'a changée : rien n'est lu trop tôt. */
	public function testARegimeThatIsReadAsWrittenDoesNotFail(): void {

		$eFinancialYear = $this->getOpenFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $this->readHasVat($eFinancialYear) === TRUE, 'F1 assujettie avec un exercice ouvert') === FALSE) {
			return;
		}

		foreach([
			'en mémoire seulement' => fn(string $accountingMode, bool $hasVat) => $this->eStructure->conf()['hasVat'] = $hasVat,
			'sans rien écrire' => fn(string $accountingMode, bool $hasVat) => $this->eStructure->conf()['hasVat'],
			'sans le lire' => fn(string $accountingMode, bool $hasVat) => $this->writeHasVat($hasVat),
			'par applyRegime(), après une lecture' => function(string $accountingMode, bool $hasVat) use($eFinancialYear) {
				$this->eStructure->conf()['hasVat'];
				$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);
				$this->eStructure->conf()['hasVat'];
			},
		] as $name => $scenario) {
			$this->assertEquals([], $this->getFailureMessages('eachRegime', $scenario), $name);
		}

	}

	/** Comme après applyRegime() : le scénario a laissé une non assujettie en mémoire, `tearDown()` l'oublie. */
	public function testTheCaseAfterAScenarioReadsTheDecor(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {
			$this->writeHasVat($hasVat);
			$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], $accountingMode.' : ce que le scénario laisse en mémoire');
		});

		$this->tearDown();
		$this->setUp();

		$this->assertTrue($this->eStructure->conf()['hasVat'], 'le cas suivant retrouve l\'assujettie du décor');

	}

	/** Sans applyRegime() ni vider la mémoire : l'écriture directe que des tests font encore. */
	private function writeHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

	}

	/** Les échecs du scénario, joué dans la transaction de ce cas par un autre test : les siens compteraient ici. */
	private function getFailureMessages(string $loop, \Closure $scenario): array {

		$probe = new class($this->eStructure) extends AccountingTest {

			public array $messages = [];

			public function __construct(\structure\Structure $eStructure) {
				$this->eStructure = $eStructure;
			}

			protected function assert(bool $valid, $compareTo, bool $equality, $value, ?string $message): bool {

				if($valid === FALSE) {
					$this->messages[] = $message;
				}

				return $valid;

			}

			public function play(string $loop, \Closure $scenario): void {

				match($loop) {
					'eachRegime' => $this->eachRegime($scenario),
					'eachSwitch' => $this->eachSwitch($scenario),
				};

			}

		};

		$probe->play($loop, $scenario);

		return $probe->messages;

	}

	/** Un élément à soi : le produit garde le sien en mémoire, et modifier l'un ne doit pas passer pour avoir vidé l'autre. */
	private function getOpenFinancialYear(): \financialYear\FinancialYear {
		return clone \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
	}

	private function readHasVat(\financialYear\FinancialYear $eFinancialYear): ?bool {
		return \structure\ConfigurationLib::getConfigurationForDate($this->eStructure, 'hasVat', $eFinancialYear['startDate']);
	}

	private function readVatChargeability(\financialYear\FinancialYear $eFinancialYear): string {
		return \structure\ConfigurationLib::getVatChargeabilityByDate($this->eStructure, $eFinancialYear['startDate']);
	}

	private function readOtherHasVat(): ?bool {
		return \structure\ConfigurationLib::readByStructure(new \structure\Structure(['id' => \structure\FixtureLib::F5]))['hasVat'];
	}

}
?>
