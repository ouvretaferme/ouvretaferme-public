<?php
namespace financialYear;

/**
 * Un fichier déjà déposé sur un exercice ne s'y redépose pas (ImportLib::isDuplicate()), tant que
 * l'import qui le porte n'est ni annulé ni refusé.
 *
 * Le contrôle ne comparait qu'aux imports terminés. Deux dépôts du même fichier faits avant que la
 * file ait traité le premier passaient donc tous les deux, comme un second dépôt pendant que le
 * premier attendait une correction de l'utilisateur, et chacun écrivait ses lignes. Un import annulé
 * doit rester redéposable : la reprise d'un double import (importFec step=duplicate) et celle d'une
 * structure le 30/09/2026 annulent l'import fautif avant de redéposer son fichier.
 *
 * Mesuré le 30/09/2026 sur la copie de prod (625 bases) : aucun exercice ne porte deux imports non
 * annulés du même fichier. Le double import relevé le 04/08 précède le contrôle lui-même.
 *
 * Lancement : dev/test package=financialYear file=ImportDuplicate
 */
class ImportDuplicateTest extends \account\AccountingTest {

	const CONTENT = "JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit\nACH|Achats|1|20260310|60100000|Achats|||F1|20260310|zzDuplicateAi|10,00|0,00";

	public function testStatuses(): void {

		$eFinancialYear = FinancialYearLib::getCurrentOpenFinancialYear();

		$expected = [
			Import::CREATED => TRUE,
			Import::WAITING => TRUE,
			Import::IN_PROGRESS => TRUE,
			Import::FEEDBACK_REQUESTED => TRUE,
			Import::FEEDBACK_TO_TREAT => TRUE,
			Import::DONE => TRUE,
			Import::CANCELLED => FALSE,
			Import::REFUSED_INTERNAL => FALSE,
			Import::WITHDRAWN => FALSE,
		];

		$this->assertEquals(array_keys($expected), Import::model()->getPropertyEnum('status'), 'chaque statut d\'import est tranché ici');

		foreach($expected as $status => $isDuplicate) {

			$this->assertFalse(ImportLib::isDuplicate($eFinancialYear, self::CONTENT.$status), $status.' : aucun import ne porte encore le fichier');

			$this->insertImport($eFinancialYear, self::CONTENT.$status, $status);

			$this->assertEquals($isDuplicate, ImportLib::isDuplicate($eFinancialYear, self::CONTENT.$status), $status);

		}

	}

	public function testOtherFinancialYear(): void {

		$eFinancialYear = FinancialYearLib::getCurrentOpenFinancialYear();

		$this->insertImport($eFinancialYear, self::CONTENT, Import::WAITING);

		$eFinancialYearOther = new FinancialYear(['id' => $eFinancialYear['id'] + 100000]);

		$this->assertTrue(ImportLib::isDuplicate($eFinancialYear, self::CONTENT), 'même exercice');
		$this->assertFalse(ImportLib::isDuplicate($eFinancialYearOther, self::CONTENT), 'un autre exercice accepte le même fichier');
		$this->assertFalse(ImportLib::isDuplicate($eFinancialYear, self::CONTENT."\nACH|Achats|2|20260311|60100000|Achats|||F2|20260311|zzDuplicateAi|5,00|0,00"), 'un fichier qui diffère d\'une ligne');

	}

	/** Deux envois simultanés ont tous deux passé read() : le second relit le doublon sous le verrou. */
	public function testSimultaneousDeposit(): void {

		$eFinancialYear = FinancialYearLib::getCurrentOpenFinancialYear();
		$imports = [];

		foreach([1, 2] as $position) {
			$imports[$position] = new Import([
				'financialYear' => $eFinancialYear,
				'filename' => 'zzDuplicateAi.txt',
				'status' => Import::FEEDBACK_REQUESTED,
				'financialYearStatus' => NULL,
				'content' => self::CONTENT,
				'rules' => [],
				'warningOpening' => FALSE,
				'warningResume' => FALSE,
				'createdBy' => new \user\User(['id' => 1]),
			]);
		}

		$first = [];
		$queries = \Database::capture(function() use($imports, &$first) {
			$first = ImportLib::deposit($this->eStructure, $imports[1]);
		});

		$this->assertEquals([], $first, 'le premier est créé');
		$this->assertTrue($this->findLock($queries, $this->eStructure) !== NULL, 'sous le verrou de la structure');
		$this->assertTrue(ImportLib::deposit($this->eStructure, $imports[2]) !== [], 'le second est refusé');
		$this->assertEquals(1, Import::model()->whereFilename('zzDuplicateAi.txt')->count(), 'un seul import');

	}

	/** L'historique compte les lignes d'un import sans relire son fichier, sauf pour un import d'avant ce compte. */
	public function testHistoryDoesNotReadTheFile(): void {

		$eFinancialYear = FinancialYearLib::getCurrentOpenFinancialYear();

		$this->insertImport($eFinancialYear, self::CONTENT, Import::DONE);
		$this->insertImport($eFinancialYear, self::CONTENT."\n", Import::DONE, ['lignes' => 7]);
		$this->insertImport($eFinancialYear, self::CONTENT."\n\n", Import::DONE, ['lancement' => ['lignes' => 9, 'lot' => []]]);

		$cImport = ImportLib::getImports()->find(fn(Import $eImport) => $eImport['filename'] === 'zzDuplicateAi.txt');

		$lines = $cImport->getColumn('lines');
		sort($lines);

		$this->assertEquals([1, 7, 9], $lines, 'le compte du dépôt ou du lancement, sinon celui du fichier');
		$this->assertFalse($cImport->contains(fn(Import $eImport) => $eImport->offsetExists('content')), 'aucun fichier n\'est chargé dans la liste');

	}

	/** Les imports d'avant ce compte se comptent en une requête, quel que soit leur nombre. */
	public function testHistoryCountsOldImportsAtOnce(): void {

		$eFinancialYear = FinancialYearLib::getCurrentOpenFinancialYear();
		$header = explode("\n", self::CONTENT)[0];
		$line = explode("\n", self::CONTENT)[1];

		$contents = [
			'une ligne' => [$header."\n".$line, 1],
			'fins de ligne Windows' => [$header."\r\n".$line."\r\n".$line."\r\n", 2],
			'fins de ligne Mac' => [$header."\r".$line."\r".$line."\r".$line, 3],
			'lignes blanches au milieu et à la fin' => [$header."\n".$line."\n\n \t\n\x0B\0\n\n".$line."\n\t\t\n \n", 2],
			'première ligne vide' => ["\n".$header."\n".$line, 2],
			'en-tête seul' => [$header."\n", 0],
			'fichier vide' => ['', 0],
			'accents' => [$header."\n".str_replace('Achats', 'Été € 🌱', $line)."\n".$line, 2],
		];

		$count = function(): int {
			return count(\Database::capture(fn() => ImportLib::getImports()));
		};

		$this->insertImport($eFinancialYear, $contents['une ligne'][0], Import::DONE, filename: 'une ligne');
		$one = $count();

		foreach(array_slice($contents, 1) as $label => [$content]) {
			$this->insertImport($eFinancialYear, $content, Import::DONE, filename: $label);
		}

		$this->assertEquals($one, $count(), 'autant de requêtes pour un import que pour '.count($contents));

		$lines = [];

		foreach(ImportLib::getImports() as $eImport) {
			if(isset($contents[$eImport['filename']])) {
				$lines[$eImport['filename']] = $eImport['lines'];
			}
		}

		ksort($lines);
		ksort($contents);

		$this->assertEquals(array_map(fn(array $case) => $case[1], $contents), $lines, 'le nombre de lignes de chaque fichier');

		foreach($contents as $label => [$content, $expected]) {
			$this->assertEquals($expected, ImportLib::countLines($content), $label.' : le même compte à la lecture du fichier');
		}

	}

	private function insertImport(FinancialYear $eFinancialYear, string $content, string $status, array $rules = [], string $filename = 'zzDuplicateAi.txt'): void {

		// Sans build() : ImportLib::create() lit un fichier déposé et en contrôle le contenu, ce que ce
		// test n'éprouve pas ; il pose l'import dans l'état où la file ou l'utilisateur l'a laissé.
		$eImport = new Import([
			'financialYear' => $eFinancialYear,
			'filename' => $filename,
			'status' => $status,
			'financialYearStatus' => NULL,
			'content' => $content,
			'rules' => $rules,
			'warningOpening' => FALSE,
			'warningResume' => FALSE,
			'createdBy' => new \user\User(['id' => 1]),
		]);

		Import::model()->insert($eImport);

	}

}
?>
