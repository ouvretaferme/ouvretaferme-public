<?php
namespace main;

/**
 * La garde de `LocalArchiveLib::empty()`, qui supprime toutes les bases de structure et vide la base commune : elle
 * n'accepte que le dump public, la démonstration et les structures du décor, et refuse toute autre structure.
 *
 * La garde s'éprouve sur des listes d'identifiants, jamais par `empty()` : sur une base qui ne contiendrait que le
 * dump, le test viderait la base qu'il lit.
 *
 * Lancement : dev/test package=main file=LocalArchiveDump
 */
class LocalArchiveDumpTest extends \Test {

	public function testAcceptsDumpOnly() {

		$dump = array_merge([\structure\Structure::DEMO], \structure\StructureSetting::FIXTURE_STRUCTURES);

		LocalArchiveLib::checkDump($dump);
		LocalArchiveLib::checkDump(array_map(strval(...), $dump));
		LocalArchiveLib::checkDump([\structure\Structure::DEMO]);

		$this->assertTrue(TRUE, 'le dump seul passe, identifiants lus en chaînes compris, et un dump sans une partie du décor aussi');

	}

	public function testRefusesStructureOutsideDump() {

		$dump = array_merge([\structure\Structure::DEMO], \structure\StructureSetting::FIXTURE_STRUCTURES);
		$outside = max($dump) + 1;

		$this->assertRefused([...$dump, $outside], 'une structure de plus que le dump');
		$this->assertRefused([\structure\Structure::DEMO, $outside], 'la démonstration et une structure étrangère');
		$this->assertRefused(\structure\StructureSetting::FIXTURE_STRUCTURES, 'le décor sans la démonstration');
		$this->assertRefused([], 'une base sans structure');

	}

	private function assertRefused(array $structureIds, string $case): void {

		try {
			LocalArchiveLib::checkDump($structureIds);
			$refused = FALSE;
		} catch(\Exception) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'refusé : '.$case);

	}

}
?>
