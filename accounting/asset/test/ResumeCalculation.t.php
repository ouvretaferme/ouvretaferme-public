<?php
namespace asset;

/**
 * Le cumul repris calculé à la création d'une fiche déjà amortie ailleurs.
 *
 * AmortizationLib::resume() répond à une question précise : qu'avait amorti ce bien avant d'entrer
 * dans le logiciel ? Il sommait pour cela les périodes du plan antérieures à la date de reprise —
 * mais le plan d'une fiche reprise n'en émet AUCUNE, par construction. La somme portait donc sur un
 * ensemble vide et le cumul valait toujours zéro, si bien que le bien se ré-amortissait en entier.
 *
 * Le plan se rejoue désormais comme si la fiche n'était pas reprise.
 *
 * Lancement : dev/test package=asset file=ResumeCalculation
 */
class ResumeCalculationTest extends AssetFixtureTest {

	private function eAssetCreated(string $startDate, int $duration, float $value, ?string $resumeDate, array $values = []): Asset {

		$e = new Asset($values + [
			'accountNumber' => '215', 'accountLabel' => '21540000',
			'description' => 'TEST reprise',
			'value' => $value, 'residualValue' => 0.0,
			'acquisitionDate' => $startDate, 'startDate' => $startDate, 'acquisitionVat' => TRUE,
			'economicMode' => Asset::LINEAR, 'economicDuration' => $duration,
			'fiscalMode' => Asset::LINEAR, 'fiscalDuration' => $duration,
			'isExcess' => FALSE, 'isGrant' => FALSE,
			'excessAmortization' => 0.0, 'excessRecovery' => 0.0,
			'resumeDate' => $resumeDate,
			'economicAmortization' => 0.0,
			'createdBy' => $this->getUser(),
		]);

		self::beforeClosing(\financialYear\FinancialYearLib::getByDate($startDate), fn() => AssetLib::create($e));

		return AssetLib::getById($e['id']);

	}

	/**
	 * 1 200 € sur 60 mois depuis le 01/01/2022, repris au 01/01/2026 : le bien a quatre ans de
	 * service à cette date, soit 4 × 240 = 960 € déjà amortis. Avant correction : 0.
	 */
	public function testResumeSumsWhatWasAmortizedBefore(): void {

		$eAsset = $this->eAssetCreated('2022-01-01', 60, 1200.0, '2026-01-01');

		$this->assertEquals(960.0, (float)$eAsset['economicAmortization'], 'quatre annuités courues avant la reprise');

	}

	/**
	 * Le plan qui suit repart de ce cumul : il ne reste qu'une annuité, et la fiche se solde.
	 */
	public function testPlanAfterResumeCarriesTheRemainder(): void {

		$eAsset = AssetLib::getById($this->eAssetCreated('2022-01-01', 60, 1200.0, '2026-01-01')['id']);

		$table = AmortizationLib::computeTable($eAsset);

		$this->assertEquals(1, count($table), 'une seule annuité reste à courir');
		$this->assertEquals(240.0, $table[0]['amortizationValue'], '');
		$this->assertEquals(0.0, round($table[0]['endValue'], 2), 'et le plan se solde');

	}

	/**
	 * Une fiche reprise APRÈS la fin de son plan a tout amorti : le cumul vaut sa base entière, et
	 * plus rien ne reste à courir. C'est le cas qui, non calculé, laissait un reliquat au bilan.
	 */
	public function testResumeAfterPlanEndTakesTheWholeBase(): void {

		$eAsset = $this->eAssetCreated('2020-01-01', 36, 900.0, '2026-01-01');

		$this->assertEquals(900.0, (float)$eAsset['economicAmortization'], 'le bien était soldé bien avant la reprise');

	}

	/**
	 * Sans date de reprise, resume() ne touche à rien : une fiche née dans le logiciel s'amortit
	 * depuis l'origine et n'a aucun cumul antérieur.
	 */
	public function testNoResumeDateLeavesTheAmountAlone(): void {

		$eAsset = $this->eAssetCreated('2024-01-01', 60, 1200.0, NULL);

		$this->assertEquals(0.0, (float)$eAsset['economicAmortization'], 'aucun cumul antérieur');

	}

	/**
	 * Un cumul déclaré est celui du dernier bilan : le plan en donnait 960, et l'écrivait à sa place. Le reste du plan
	 * part du montant déclaré : la dernière annuité s'arrête à la base, et ce qui manque se dote l'année d'après.
	 */
	public function testDeclaredAmountIsKept(): void {

		foreach([[960.0, [240.0]], [1000.0, [200.0]], [900.0, [240.0, 60.0]]] as [$declared, $amortizations]) {

			$eAsset = $this->eAssetCreated('2022-01-01', 60, 1200.0, '2026-01-01', ['economicAmortization' => $declared]);
			$table = AmortizationLib::computeTable($eAsset);

			$this->assertEquals($declared, (float)$eAsset['economicAmortization'], $declared.' déclarés, gardés');
			$this->assertEquals($amortizations, array_column($table, 'amortizationValue'), $declared.' déclarés, ce qui reste à doter');
			$this->assertEquals(0.0, round(end($table)['endValue'], 2), $declared.' déclarés, le plan se solde');

		}

	}

	/**
	 * Avec un cumul déclaré, aucun dérogatoire ne se calcule à côté de lui : la fiche garde celui qu'elle porte. Sans
	 * cumul, le plan propose les deux.
	 *
	 * 1 200 € depuis le 01/01/2024, repris au 01/01/2026, amortis sur 60 mois au comptable et 36 au fiscal : 2 × 240 au
	 * 28, et 2 × 160 d'écart au 145.
	 */
	public function testNoExcessIsComputedBesideADeclaredAmount(): void {

		$getAmounts = function(array $values): array {
			$eAsset = $this->eAssetCreated('2024-01-01', 60, 1200.0, '2026-01-01', $values + ['fiscalDuration' => 36]);
			return [(float)$eAsset['economicAmortization'], (float)$eAsset['excessAmortization'], (float)$eAsset['excessRecovery']];
		};

		$this->assertEquals([480.0, 320.0, 0.0], $getAmounts([]), 'sans cumul, les deux montants du plan');
		$this->assertEquals([500.0, 0.0, 0.0], $getAmounts(['economicAmortization' => 500.0]), 'un cumul seul, aucun dérogatoire calculé');
		$this->assertEquals([500.0, 150.0, 0.0], $getAmounts(['economicAmortization' => 500.0, 'excessAmortization' => 150.0]), 'les deux montants du bilan, gardés');

	}

}
?>
