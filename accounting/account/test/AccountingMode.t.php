<?php
namespace account;

/**
 * `eachAccountingMode()` joue la comptabilité puis le livre des recettes, et fait échouer le scénario pendant lequel
 * l'assujettissement à la TVA est lu : onze façons de le lire, et la règle de TVA d'une écriture. Ce que l'aide ne voit
 * pas est dit dans son docblock. Le scénario qui ne le lit pas passe. L'assujettissement se lit de nouveau après l'appel.
 *
 * Décor : F1, assujettie, avec un exercice ouvert ; F5, une autre structure.
 *
 * Lancement : dev/test package=account file=AccountingMode
 */
class AccountingModeTest extends AccountingTest {

	/** Les échecs d'un scénario joué par getModeFailures(), gardés ici au lieu de faire rougir le cas. NULL hors de lui. */
	private ?array $modeFailures = NULL;

	public function testAScenarioThatReadsTheVatLiabilityFails(): void {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();
		$eAccount = new Account(['id' => 1, 'class' => '701']);

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $this->eStructure->conf()['hasVat'] === TRUE, 'F1 assujettie avec un exercice ouvert') === FALSE) {
			return;
		}

		$date = $eFinancialYear['startDate'];

		foreach([
			'par conf()' => fn() => $this->eStructure->conf()['hasVat'],
			'avec une valeur de repli' => fn() => $this->eStructure->conf()['hasVat'] ?? NULL,
			'par une structure relue' => fn() => \structure\StructureLib::getById($this->eStructure['id'])->hasVat(),
			'après un forget()' => function() {
				\structure\ConfigurationLib::forget($this->eStructure);
				$this->eStructure->conf()['hasVat'];
			},
			'par readByStructure()' => fn() => \structure\ConfigurationLib::readByStructure($this->eStructure)['hasVat'],
			'par une liste de structures' => function() {
				\structure\ConfigurationLib::memorizeByStructures(new \Collection([$this->eStructure]));
				$this->eStructure->conf()['hasVat'];
			},
			'par le modèle' => fn() => \structure\Configuration::model()->whereStructure($this->eStructure)->getValue('hasVat'),
			'à une date' => fn() => \structure\ConfigurationLib::getHasVatByDate($this->eStructure, $date),
			'pour un exercice' => fn() => \financialYear\FinancialYearLib::getHasVatByFinancialYear($this->eStructure, $eFinancialYear),
			'après applyRegime()' => function(string $accountingMode) use($eFinancialYear) {
				$this->applyRegime(clone $eFinancialYear, $accountingMode, FALSE);
				$this->eStructure->conf()['hasVat'];
			},
			'd\'une autre structure' => fn() => new \structure\Structure(['id' => \structure\FixtureLib::F5])->conf()['hasVat'],
		] as $name => $scenario) {

			$failures = $this->getModeFailures($scenario);

			$this->assertEquals(2, count($failures), $name.' : un échec dans chaque tenue');

			foreach($failures as [$readers, $message]) {
				$this->assertEquals(1, count($readers), $name.' : une seule ligne nommée');
				$this->assertTrue($this->isHere($readers[0] ?? '') or str_starts_with($readers[0] ?? '', 'accounting/financialYear/lib/FinancialYear.l.php:'), $name.' : la ligne qui a lu, '.($readers[0] ?? 'aucune'));
				$this->assertTrue(str_contains($message, 'eachRegime()'), $name.' : le message renvoie aux quatre régimes');
			}

		}

		// Le produit, sur le chemin d'une vente importée ou saisie
		$failures = $this->getModeFailures(fn() => AccountLib::getVatRule($this->eStructure, $eAccount, $eFinancialYear, $date));

		$this->assertEquals(2, count($failures), 'la règle de TVA d\'une écriture lit l\'assujettissement dans chaque tenue');
		$this->assertTrue(str_starts_with($failures[0][0][0] ?? '', 'accounting/account/lib/Account.l.php:'), 'la ligne du produit est nommée : '.($failures[0][0][0] ?? 'aucune'));

	}

	/** Un historique répondrait à la place du réglage : posé avant l'appel, il est retiré, écrit pendant le scénario, il fait échouer. */
	public function testTheHistoryDoesNotHideARead(): void {

		$write = function(): void {

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => FALSE],
				'effectiveAt' => '2020-01-01',
			]);

			// Hors build() : aucun formulaire ne pose cette ligne, que `ConfigurationHistoryLib` écrit au changement d'un réglage
			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		};

		$read = fn() => \structure\ConfigurationLib::getHasVatByDate($this->eStructure, '2026-01-01');

		$write();
		$this->assertFalse($read(), 'l\'historique répond à la place du réglage de F1, assujettie');

		$failures = $this->getModeFailures($read);

		$this->assertEquals([TRUE, TRUE], array_map(fn(array $failure) => $this->isHere($failure[0][0] ?? ''), $failures), 'posé avant : la ligne qui lit à une date est nommée dans chaque tenue');

		$failures = $this->getModeFailures(function() use($write, $read) {
			$write();
			$read();
		});

		$this->assertEquals([
			['structure\ConfigurationHistory, écrit pendant le scénario'],
			['structure\ConfigurationHistory, écrit pendant le scénario'],
		], array_column($failures, 0), 'écrit pendant : la lecture lui échappe, l\'écriture est dite dans chaque tenue');

	}

	public function testAScenarioThatDoesNotReadItPasses(): void {

		$vatChargeability = $this->eStructure->conf()['vatChargeability'];
		$played = [];

		$failures = $this->getModeFailures(function(string $accountingMode) use(&$played) {
			$played[] = [$accountingMode, $this->eStructure->conf()['vatChargeability'], \structure\ConfigurationLib::getVatChargeabilityByDate($this->eStructure, '2026-01-01')];
		});

		$this->assertEquals([], $failures, 'l\'exigibilité se lit, l\'assujettissement non');
		$this->assertEquals([
			[\financialYear\FinancialYear::ACCOUNTING, $vatChargeability, $vatChargeability],
			[\financialYear\FinancialYear::CASH_RECEIPTS, $vatChargeability, $vatChargeability],
		], $played, 'la comptabilité, puis le livre des recettes, une fois chacun');

	}

	/** La suite du cas lit l'assujettissement comme avant l'appel, même quand le scénario s'est arrêté sur une erreur. */
	public function testTheVatLiabilityIsReadAgainAfterwards(): void {

		$hasVat = $this->eStructure->conf()['hasVat'];

		$check = function(string $when) use($hasVat): void {

			$this->assertEquals(\structure\Configuration::class, $this->eStructure->conf()::class, $when.' : le réglage est un élément ordinaire');
			$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], $when.' : l\'assujettissement de F1 n\'a pas changé');

		};

		$this->eachAccountingMode(fn() => $this->eStructure->conf()['vatChargeability']);

		$check('après un scénario joué');

		$thrown = NULL;

		try {
			$this->eachAccountingMode(function() {
				$this->eStructure->conf()['vatChargeability'];
				throw new \Exception('arrêt du scénario');
			});
		} catch(\Exception $e) {
			$thrown = $e->getMessage();
		}

		$this->assertEquals('arrêt du scénario', $thrown, 'l\'erreur du scénario remonte');

		$check('après un scénario interrompu');

	}

	private function isHere(string $reader): bool {
		return str_starts_with($reader, substr(__FILE__, strlen(LIME_DIRECTORY) + 1).':');
	}

	/** Les échecs qu'`eachAccountingMode()` ajoute au scénario, chacun par les lecteurs relevés et le message. */
	private function getModeFailures(\Closure $scenario): array {

		$this->modeFailures = [];

		try {
			$this->eachAccountingMode($scenario);
			return $this->modeFailures;
		} finally {
			$this->modeFailures = NULL;
		}

	}

	protected function assert(bool $valid, $compareTo, bool $equality, $value, ?string $message): bool {

		if($this->modeFailures === NULL) {
			return parent::assert($valid, $compareTo, $equality, $value, $message);
		}

		if($valid === FALSE) {
			$this->modeFailures[] = [$value, $message];
		}

		return $valid;

	}

}
?>
