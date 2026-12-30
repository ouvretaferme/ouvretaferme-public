<?php
namespace bank;

require_once __DIR__.'/StatementReadFixture.t.php';

/**
 * Le dépôt d'un relevé PDF interrompu par une erreur ne laisse pas son fichier sur le disque : l'annulation retire la
 * ligne `media`, et plus rien ne retrouverait le fichier. L'erreur vient ici de l'écriture de l'import, une fois le
 * fichier écrit.
 *
 * Lancement : dev/test package=bank file=StatementImportInterrupted
 */
class StatementImportInterruptedTest extends StatementReadFixtureTest {

	/** Le fichier que l'import citait quand l'erreur est survenue, et sa présence sur le disque à cet instant. */
	public static ?string $path = NULL;
	public static bool $isWritten = FALSE;

	public function testFileIsRemoved(): void {

		$filepath = $this->writePdf(self::getPdf(1));

		$model = new \ReflectionProperty(ImportElement::class, 'model');
		$modelInitial = Import::model();

		$model->setValue(NULL, new class() extends ImportModel {

			public function insert(&$value): int {

				StatementImportInterruptedTest::$path = \storage\DriverLib::directory().'/'.new \media\BankStatementUi()->getBasenameByHash($value['hash']);
				StatementImportInterruptedTest::$isWritten = is_file(StatementImportInterruptedTest::$path);

				throw new \Exception('Écriture du décor interrompue');

			}

		});

		$message = NULL;

		try {
			ImportLib::importStatement($this->eStructure, $this->getBankAccount(), $filepath, 'releve-interrompu.pdf');
		} catch(\Exception $exception) {
			$message = $exception->getMessage();
		} finally {
			$model->setValue(NULL, $modelInitial);
		}

		$this->assertEquals('Écriture du décor interrompue', $message, 'l\'erreur remonte');
		$this->assertTrue(self::$isWritten, 'le fichier était sur le disque quand elle est survenue');
		$this->assertFalse(is_file(self::$path), 'il n\'y est plus');
		$this->assertFalse(Import::model()->inTransaction(), 'aucune transaction ne reste ouverte');

	}

}
?>
