<?php
namespace asset;

/**
 * Les montants du tableau d'un cabinet font foi à l'écriture de ses fiches (CabinetImportLib::import()). Le cumul du
 * plan les remplaçait. L'écart entre les deux reste compté et dit, une date ou une durée mal lue s'y voit. Un 0 écrit
 * au tableau est un montant, seule une colonne absente prend le plan.
 *
 * Lancement : dev/test package=asset file=CabinetImportResumed
 */
class CabinetImportResumedTest extends \account\AccountingTest {

	/** 12 000 € sur 60 mois, en service trois ans avant l'exercice ouvert : le plan a amorti 7 200 €. */
	private function import(array $values): array {

		[$counts, $lines, $description] = $this->write($values);

		$this->assertEquals(1, $counts['created'], 'la fiche est créée : '.$lines);

		$eAsset = Asset::model()
			->select('economicAmortization', 'excessAmortization', 'excessRecovery')
			->whereDescription($description)
			->get();

		return [(float)$eAsset['economicAmortization'], round($eAsset['excessAmortization'] - $eAsset['excessRecovery'], 2), $counts['divergent'], $lines];

	}

	private function write(array $values): array {

		$eFinancialYear = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear();

		$this->eStructure['eFinancialYear'] = $eFinancialYear;
		\structure\Structure::setConnected($this->eStructure);

		$date = ((int)substr($eFinancialYear['startDate'], 0, 4) - 3).'-01-01';
		$description = 'TEST cabinet repris '.uniqid();
		$lines = [];

		$counts = CabinetImportLib::import($this->eStructure, [$values + [
			'account' => '21540000',
			'accountLabel' => 'Matériel',
			'description' => $description,
			'value' => 12000.0,
			'date' => $date,
			'startDate' => $date,
			'economicMode' => 'linear',
			'fiscalMode' => 'linear',
			'economicDuration' => 60,
			'fiscalDuration' => 60,
			'resumeDate' => $eFinancialYear['startDate'],
		]], AssetFixtureTest::getUserByStructure($this->eStructure), TRUE, function(string $line) use(&$lines) {
			$lines[] = $line;
		});

		return [$counts, implode("\n", $lines), $description];

	}

	/** Un dégressif acquis le jour de la reprise n'a rien amorti : la ligne est refusée, et le dit. */
	public function testAPlanNotStartedIsRefused(): void {

		$date = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear()['startDate'];

		[$counts, $lines, $description] = $this->write(['economicMode' => 'degressive', 'fiscalMode' => 'degressive', 'date' => $date, 'startDate' => $date, 'economicEnd' => 12000.0]);

		$this->assertEquals([0, 1], [$counts['created'], $counts['refused']], 'la ligne est refusée : '.$lines);
		$this->assertTrue(str_contains($lines, 'Asset::economicAmortization.unstarted'), 'le refus est nommé : '.$lines);
		$this->assertEquals(0, Asset::model()->whereDescription($description)->count(), 'aucune fiche créée');

	}

	public function testTheAmountsOfTheTableAreKept(): void {

		[$economicAmortization, , $divergent, $lines] = $this->import(['economicEnd' => 6500.0]);

		$this->assertEquals([6500.0, 1], [$economicAmortization, $divergent], 'le cumul du tableau, et son écart compté');
		$this->assertTrue(str_contains($lines, '7 200,00') and str_contains($lines, '6 500,00') and str_contains($lines, '700,00'), 'le plan, le tableau et l\'écart sont dits : '.$lines);

		[$economicAmortization, , $divergent] = $this->import(['economicEnd' => 7200.0]);

		$this->assertEquals([7200.0, 0], [$economicAmortization, $divergent], 'le tableau et le plan sont d\'accord');

		[$economicAmortization, , $divergent] = $this->import(['economicEnd' => 8000.0]);

		$this->assertEquals([8000.0, 1], [$economicAmortization, $divergent], 'plus que le plan, et son écart compté');

		[$economicAmortization, , $divergent, $lines] = $this->import(['economicEnd' => 0.0]);

		$this->assertEquals([0.0, 1], [$economicAmortization, $divergent], 'un 0 écrit au tableau, et son écart compté');
		$this->assertTrue(str_contains($lines, '7 200,00 d\'après le plan contre 0,00 au tableau'), 'le plan et le 0 du tableau sont dits : '.$lines);

	}

	/** Le tableau n'a pas de colonne pour le cumul : la fiche prend les montants du plan, et le compte rendu le dit. */
	public function testAnAbsentColumnTakesThePlan(): void {

		[$economicAmortization, , $divergent, $lines] = $this->import([]);

		$this->assertEquals([7200.0, 0], [$economicAmortization, $divergent], 'le cumul du plan, sans écart à compter');
		$this->assertTrue(str_contains($lines, 'cumul 7 200,00 d\'après le plan, absent du tableau'), 'l\'absence est dite : '.$lines);

		[$economicAmortization, $excess, , $lines] = $this->import(['fiscalDuration' => 48]);

		$this->assertTrue($economicAmortization === 7200.0 and $excess > 0.0, 'les deux montants du plan : '.$economicAmortization.' et '.$excess);
		$this->assertTrue(str_contains($lines, ', absent du tableau') and str_contains($lines, 'dérogatoire repris 0,00') === FALSE, 'le dérogatoire du plan est dit : '.$lines);

		[$economicAmortization, $excess] = $this->import(['fiscalDuration' => 48, 'excessEnd' => 162.18]);

		$this->assertEquals([7200.0, 162.18], [$economicAmortization, $excess], 'le cumul du plan et le dérogatoire du tableau');

	}

	/** Un bien acquis dans l'exercice n'est pas repris, et un terrain ne s'amortit pas : ni cumul ni dérogatoire à signaler. */
	public function testAnAssetWithoutHistoryHasNothingToReport(): void {

		[$economicAmortization, , $divergent, $lines] = $this->import(['account' => '21110000', 'accountLabel' => 'Terrain', 'economicMode' => 'without', 'fiscalMode' => 'without', 'economicDuration' => NULL, 'fiscalDuration' => NULL]);

		$this->assertEquals([0.0, 0], [$economicAmortization, $divergent], 'aucun cumul sur un terrain');
		$this->assertFalse(str_contains($lines, 'tableau'), 'rien à signaler sur un terrain : '.$lines);

		foreach([[], ['economicEnd' => 0.0]] as $values) {

			$date = \financialYear\FinancialYearLib::getCurrentOpenFinancialYear()['startDate'];

			[$economicAmortization, $excess, $divergent, $lines] = $this->import($values + ['date' => $date, 'startDate' => $date, 'resumeDate' => NULL, 'fiscalDuration' => 48]);

			$this->assertEquals([0.0, 0.0, 0], [$economicAmortization, $excess, $divergent], 'aucun montant repris');
			$this->assertFalse(str_contains($lines, 'tableau') or str_contains($lines, 'dérogatoire'), 'rien à signaler : '.$lines);

		}

	}

	/** Le solde du 145 est celui du tableau. Quand il ne le donne pas, la fiche n'en porte pas et le compte rendu le dit. */
	public function testTheExcessIsTheOneOfTheTable(): void {

		[$economicAmortization, $excess, , $lines] = $this->import(['economicEnd' => 6500.0, 'fiscalDuration' => 48, 'excessEnd' => 162.18]);

		$this->assertEquals([6500.0, 162.18], [$economicAmortization, $excess], 'les deux montants du tableau');
		$this->assertTrue(str_contains($lines, 'dérogatoire repris 162,18') and str_contains($lines, 'absent') === FALSE, 'le dérogatoire est dit : '.$lines);

		[$economicAmortization, $excess, , $lines] = $this->import(['economicEnd' => 6500.0, 'fiscalDuration' => 48]);

		$this->assertEquals([6500.0, 0.0], [$economicAmortization, $excess], 'aucun dérogatoire calculé à côté du tableau');
		$this->assertTrue(str_contains($lines, 'dérogatoire repris 0,00, absent du tableau'), 'l\'absence est dite : '.$lines);

		[$economicAmortization, $excess, , $lines] = $this->import(['economicEnd' => 0.0, 'fiscalDuration' => 48]);

		$this->assertEquals([0.0, 0.0], [$economicAmortization, $excess], 'aucun dérogatoire calculé à côté d\'un 0 du tableau');
		$this->assertTrue(str_contains($lines, 'dérogatoire repris 0,00, absent du tableau'), 'l\'absence est dite à côté d\'un 0 : '.$lines);
		$this->assertTrue(str_contains($lines, ', OTF recalculait ') and str_contains($lines, 'OTF recalculait 0,00') === FALSE and str_contains(substr($lines, strpos($lines, 'OTF recalculait')), ', écart -'), 'l\'écart au plan est dit : '.$lines);

		[$economicAmortization, $excess, , $lines] = $this->import(['fiscalDuration' => 48, 'excessEnd' => 0.0]);

		$this->assertEquals([7200.0, 0.0], [$economicAmortization, $excess], 'un 0 écrit au tableau pour le dérogatoire');
		$this->assertTrue(str_contains($lines, 'dérogatoire repris 0,00, OTF recalculait'), 'il est dit, sans absence : '.$lines);

		// Un fiscal linéaire plus long ne dote jamais le 145 : le solde du tableau s'écrit quand même, et se dit
		[$economicAmortization, $excess, , $lines] = $this->import(['economicEnd' => 6500.0, 'fiscalDuration' => 84, 'excessEnd' => 100.0]);

		$this->assertEquals([6500.0, 100.0], [$economicAmortization, $excess], 'le dérogatoire du tableau sur un fiscal plus long');
		$this->assertTrue(str_contains($lines, 'dérogatoire repris 100,00, OTF recalculait 0,00, écart 100,00'), 'le dérogatoire écrit est dit : '.$lines);

	}

}
?>
