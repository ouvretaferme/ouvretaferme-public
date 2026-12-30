<?php
namespace language;

/**
 * Un fichier de traduction mal formé s'arrête sur la ligne en cause, que la commande d'import imprime.
 *
 * Lancement : dev/test package=language file=Csv
 */
class CsvTest extends \Test {

	public function testALineWithTheWrongNumberOfColumnsIsNamed(): void {

		$this->assertRefused(
			[['1-user', 'Bonjour', 'Hello'], ['2-user', 'Au revoir']],
			CsvLib::WRONG_COLUMN_NUMBER,
			'Wrong number of columns on line 1 in file en_US.csv'
		);

	}

	public function testALineWithoutAKeyIsNamed(): void {

		$this->assertRefused(
			[['user', 'Bonjour', 'Hello']],
			CsvLib::LINE_CORRUPTED,
			'First column is corrupted on line 0 in file en_US.csv'
		);

	}

	private function assertRefused(array $lines, int $code, string $message): void {

		try {
			new CsvLib(new \ReflectionPackage('user', \Package::getApp('user')))->buildMessages($lines, 'en_US', 'en_US.csv');
			$this->assertFail('le fichier mal formé est accepté');
		} catch(\Exception $e) {
			$this->assertEquals([$code, $message], [$e->getCode(), $e->getMessage()], 'le refus ne nomme pas la ligne en cause');
		}

	}

}
?>
