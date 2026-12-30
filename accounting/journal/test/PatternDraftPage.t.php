<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';

/**
 * La page d'une écriture prépare « Créer une trame » à l'ouverture. Une ligne sans numéro de compte n'entre dans aucune trame,
 * qui exige un compte du plan : la page s'ouvre, sans proposer le geste.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=PatternDraftPage
 */
class PatternDraftPageTest extends \account\AccountingTest {

	use JournalListFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Les lignes de chaque écriture, et la position de celle qui perd son numéro. */
	const SCENES = [
		'charge' => [[['607', 100.0], ['512', -100.0]], 0],
		'vente' => [[['701', -100.0], ['512', 100.0]], 0],
		'part privée' => [[['607', 60.0], ['108', 40.0], ['512', -100.0]], 1],
	];

	public function testALineWithoutAccountNumberOpensWithoutDraft(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			foreach(self::SCENES as $name => [$lines, $position]) {

				$case = $accountingMode.', '.($hasVat ? 'assujettie' : 'non assujettie').', '.$name;

				$ids = $this->getIds($this->createGroup($lines));

				foreach($ids as $id) {
					$this->assertEquals(NULL, $this->getRefusal($id, $case), $case.' : avec ses numéros, la trame se propose');
				}

				// Sans le Lib : la colonne l'admet, et aucun écran ne retire le numéro d'une ligne
				Operation::model()
					->whereId($ids[$position])
					->update(['accountNumber' => NULL]);

				foreach($ids as $id) {
					$this->assertEquals(PatternDraftLib::ACCOUNT_UNKNOWN, $this->getRefusal($id, $case), $case.' : sans numéro, elle ne se propose pas');
				}

			}

		});

	}

	private function getIds(string $hash): array {

		return Operation::model()
			->select('id')
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getColumn('id');

	}

	/** Le motif que la page retient. Sans motif, l'écran propose « Créer une trame ». */
	private function getRefusal(int $id, string $case): ?string {

		$thrown = $this->replayPage('journal/operation', '/journal/operation/', 'GET', $this->getUser(), [
			'id' => (string)$id,
			'financialYear' => (string)$this->eFinancialYear['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, $case.' : la page s\'ouvre ('.$this->describeThrown($thrown).')') === FALSE) {
			return NULL;
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->e['patternRefusal'];

	}

}
?>
