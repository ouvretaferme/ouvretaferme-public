<?php
namespace migration;

/**
 * `HistoryLib::getConstatHere()` rend le serveur de `LIME_ENV` et ses seules lignes : une ligne de la
 * production, qu'une copie de la base emporte en dev, ne sort pas sous le nom d'un autre serveur. Un constat
 * remplace une déclaration ou le constat d'un autre texte, jamais celui du même texte.
 *
 * Lancement : dev/test package=migration file=History
 */
class HistoryTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return History::model();
	}

	public function testTheConstatHereGivesOnlyTheRowsOfThisServer(): void {

		$name = '2099-01-01-zz-constat-ici';

		HistoryLib::writeConstat('production', $name, 1, History::PLAYED, str_repeat('b', 40));
		HistoryLib::writeConstat('dev', $name, 2, History::PLAYED, str_repeat('a', 40));

		$constat = HistoryLib::getConstatHere();

		$this->assertEquals('dev', $constat['server']);

		$rows = array_values(array_filter($constat['rows'], fn(array $row) => $row['name'] === $name));

		$this->assertEquals([[2, str_repeat('a', 40)]], array_map(fn(array $row) => [$row['step'], $row['blob']], $rows), 'la ligne de la production ne sort pas en dev');

	}

	/**
	 * Un constat remplace une déclaration, quel que soit son texte, et le constat d'un autre texte du fichier, que
	 * Mycelium ne compte plus : 773aed77eb corrigeait 2026-11-29-nature-des-tiers, et ses étapes constatées sous
	 * l'ancien texte restaient sans ligne qui compte. Le constat du même texte ne se remplace jamais.
	 */
	public function testAConstatReplacesOnlyADeclarationOrAnotherText(): void {

		$name = '2099-01-01-zz-constat-texte';
		[$old, $new] = [str_repeat('a', 40), str_repeat('b', 40)];

		$this->assertEquals(HistoryLib::CONSTAT_NEW, HistoryLib::writeConstat('dev', $name, 1, History::PLAYED, $old));
		$this->assertEquals(HistoryLib::CONSTAT_OVER_TEXT, HistoryLib::writeConstat('dev', $name, 1, History::ALREADY_PLAYED, $new), 'le texte corrigé');
		$this->assertEquals(NULL, HistoryLib::writeConstat('dev', $name, 1, History::PLAYED, $new), 'le même texte');

		HistoryLib::writeDeclaration('dev', $name, 2, $new, 'terminal', 'operateur');
		$this->assertEquals(HistoryLib::CONSTAT_OVER_DECLARATION, HistoryLib::writeConstat('dev', $name, 2, History::ALREADY_PLAYED, $new), 'la déclaration du même texte');

		HistoryLib::writeDeclaration('dev', $name, 3, $old, 'ordre', NULL);
		$this->assertEquals(HistoryLib::CONSTAT_OVER_DECLARATION, HistoryLib::writeConstat('dev', $name, 3, History::ALREADY_PLAYED, $new), 'la déclaration d\'un autre texte');

		// Une ligne d'avant l'empreinte, que le jeu n'écrit plus : posée en direct
		$eHistory = new History(['server' => History::DEV, 'name' => $name, 'step' => 4, 'state' => History::PLAYED, 'blob' => NULL]);
		History::model()->insert($eHistory);
		$this->assertEquals(HistoryLib::CONSTAT_OVER_TEXT, HistoryLib::writeConstat('dev', $name, 4, History::SKIPPED, $new), 'une ligne sans empreinte');

		$cHistory = History::model()
			->select(['step', 'state', 'blob', 'way', 'account'])
			->whereServer(History::DEV)
			->whereName($name)
			->sort(['step' => SORT_ASC])
			->getCollection();

		$this->assertEquals([
			[1, History::ALREADY_PLAYED, $new, NULL, NULL],
			[2, History::ALREADY_PLAYED, $new, NULL, NULL],
			[3, History::ALREADY_PLAYED, $new, NULL, NULL],
			[4, History::SKIPPED, $new, NULL, NULL],
		], $cHistory->makeArray(fn(History $eHistory) => [$eHistory['step'], $eHistory['state'], $eHistory['blob'], $eHistory['way'], $eHistory['account']]));

	}

	/**
	 * Une étape déclarée faite puis corrigée se redéclare : la ligne de l'ancien texte ne compte plus chez Mycelium, et elle
	 * bloquait la déclaration du nouveau. Une déclaration du même texte et un constat ne se remplacent pas.
	 */
	public function testADeclarationReplacesTheOneOfAnotherText(): void {

		$name = '2099-01-01-zz-declaration-texte';
		[$old, $new] = [str_repeat('a', 40), str_repeat('b', 40)];

		$this->assertTrue(HistoryLib::writeDeclaration('dev', $name, 1, $old, 'terminal', 'premier'));
		$this->assertTrue(HistoryLib::writeDeclaration('dev', $name, 1, $new, 'terminal', 'second'), 'le texte corrigé');
		$this->assertFalse(HistoryLib::writeDeclaration('dev', $name, 1, $new, 'terminal', 'troisieme'), 'le même texte');

		// Une déclaration d'avant l'empreinte, que rien n'écrit plus : posée en direct
		$eHistory = new History(['server' => History::DEV, 'name' => $name, 'step' => 2, 'state' => History::DECLARED, 'blob' => NULL]);
		History::model()->insert($eHistory);
		$this->assertTrue(HistoryLib::writeDeclaration('dev', $name, 2, $new, 'ordre', NULL), 'une déclaration sans empreinte');

		HistoryLib::writeDeclaration('dev', $name, 3, $new, 'terminal', 'premier');
		HistoryLib::denyDeclaration('dev', $name, 3);
		$this->assertTrue(HistoryLib::writeDeclaration('dev', $name, 3, $new, 'terminal', 'second'), 'une déclaration démentie, sous le même texte');

		HistoryLib::writeConstat('dev', $name, 4, History::PLAYED, $old);
		$this->assertFalse(HistoryLib::writeDeclaration('dev', $name, 4, $new, 'terminal', 'second'), 'un constat, même d\'un autre texte');

		$cHistory = History::model()
			->select(['step', 'state', 'blob', 'account'])
			->whereServer(History::DEV)
			->whereName($name)
			->sort(['step' => SORT_ASC])
			->getCollection();

		$this->assertEquals([
			[1, History::DECLARED, $new, 'second'],
			[2, History::DECLARED, $new, NULL],
			[3, History::DECLARED, $new, 'second'],
			[4, History::PLAYED, $old, NULL],
		], $cHistory->makeArray(fn(History $eHistory) => [$eHistory['step'], $eHistory['state'], $eHistory['blob'], $eHistory['account']]));

	}

}
?>
