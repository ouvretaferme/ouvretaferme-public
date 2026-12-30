<?php
namespace dev;

/**
 * `Collection::sort()` range les textes comme un dictionnaire, et à l'octet sous `binary: TRUE`. Une propriété se lit à
 * travers deux éléments imbriqués.
 *
 * Lancement : dev/test package=dev file=CollectionSort
 */
class CollectionSortTest extends \Test {

	/**
	 * Une propriété lue à travers deux éléments imbriqués, comme la date de livraison d'une ligne
	 * (`['distribution' => ['shopDate' => ['deliveryDate']]]`).
	 */
	public function testSortReadsAPropertyTwoElementsDown(): void {

		$cUser = $this->users(['2026-10-22', '2026-10-08', '2026-10-15']);

		$cUser->sort(['parent' => ['parent' => ['name']]]);

		$this->assertEquals(['2026-10-08', '2026-10-15', '2026-10-22'], $this->names($cUser), 'le tri ne descend pas à deux niveaux');

	}

	public function testSortReadsADirectionTwoElementsDown(): void {

		$cUser = $this->users(['2026-10-08', '2026-10-22', '2026-10-15']);

		$cUser->sort(['parent' => ['parent' => ['name' => SORT_DESC]]]);

		$this->assertEquals(['2026-10-22', '2026-10-15', '2026-10-08'], $this->names($cUser), 'le tri descendant ne descend pas à deux niveaux');

	}

	/**
	 * Témoins : un seul niveau, sous ses deux écritures, ne change pas.
	 */
	public function testSortOneElementDownIsUnchanged(): void {

		$cUser = new \Collection();

		foreach(['Chloé', 'Alice', 'Bruno'] as $id => $name) {
			$cUser[$id] = new \user\User(['id' => $id, 'parent' => new \user\User(['name' => $name])]);
		}

		$cUser->sort(['parent' => ['name']]);
		$this->assertEquals(['Alice', 'Bruno', 'Chloé'], array_values($cUser->makeArray(fn($eUser) => $eUser['parent']['name'])), 'le tri à un niveau a changé');

		$cUser->sort(['parent' => ['name' => SORT_DESC]]);
		$this->assertEquals(['Chloé', 'Bruno', 'Alice'], array_values($cUser->makeArray(fn($eUser) => $eUser['parent']['name'])), 'le tri descendant à un niveau a changé');

	}

	/**
	 * À l'octet, Zucchini passerait avant ail, et les lettres accentuées après toutes les autres.
	 */
	public function testTextIsSortedAsInADictionary(): void {

		$this->assertEquals(
			['ail', 'Ail', 'Carotte', 'épinard', 'Épinard', 'œuf', 'Oseille', 'Zucchini'],
			$this->sortNames(['Zucchini', 'œuf', 'Épinard', 'Ail', 'Carotte', 'ail', 'Oseille', 'épinard']),
			'les noms ne se rangent pas comme dans un dictionnaire'
		);

	}

	public function testDescendingTextIsTheExactMirror(): void {

		$this->assertEquals(
			['Zucchini', 'Oseille', 'œuf', 'Épinard', 'épinard', 'Carotte', 'Ail', 'ail'],
			$this->sortNames(['Carotte', 'ail', 'Zucchini', 'œuf', 'Épinard', 'Ail', 'Oseille', 'épinard'], ['name' => SORT_DESC]),
			'le tri descendant n\'est pas le miroir du tri montant'
		);

	}

	/**
	 * Un nom absent passe devant un nom vide, que le dictionnaire tient pour son égal.
	 */
	public function testMissingTextComesFirst(): void {

		$this->assertEquals([NULL, ''], $this->sortNames(['', NULL]), 'un nom absent ne passe pas devant un nom vide');
		$this->assertEquals(['', NULL], $this->sortNames([NULL, ''], ['name' => SORT_DESC]), 'un nom absent ne finit pas le tri descendant');
		$this->assertEquals([NULL, '', 'Ail'], $this->sortNames(['Ail', '', NULL]), 'un nom absent ou vide ne vient pas en tête');

	}

	/**
	 * Le dictionnaire tient pour égaux un accent composé et décomposé, ou 01 et 1 quand il lit les nombres : la clé
	 * suivante les départage.
	 */
	public function testEqualTextsReadTheNextKey(): void {

		$this->assertEquals([1, 2], $this->sortIds([2 => "Ble\u{301}", 1 => "Bl\u{E9}"]), 'deux noms égaux au dictionnaire ignorent la clé suivante');
		$this->assertEquals([1, 2], $this->sortIds([2 => 'Planche 01', 1 => 'Planche 1'], natural: TRUE), 'deux nombres égaux ignorent la clé suivante');

	}

	public function testBinaryKeepsTheByteOrder(): void {

		$this->assertEquals(
			['Ail', 'Carotte', 'Oseille', 'Zucchini', 'ail', 'Épinard', 'épinard', 'œuf'],
			$this->sortNames(['Zucchini', 'œuf', 'épinard', 'Ail', 'Carotte', 'ail', 'Oseille', 'Épinard'], binary: TRUE),
			'`binary: TRUE` ne range pas à l\'octet'
		);

	}

	public function testNumbersAreReadOnlyWithNatural(): void {

		$names = ['Planche 2', 'Planche 10', 'planche 1'];

		$this->assertEquals(['planche 1', 'Planche 10', 'Planche 2'], $this->sortNames($names), 'le tri sans option lit les nombres');
		$this->assertEquals(['planche 1', 'Planche 2', 'Planche 10'], $this->sortNames($names, natural: TRUE), '`natural: TRUE` ne lit pas les nombres');

	}

	/**
	 * La liste des aides attendues d'une région range ainsi ses départements et ses numéros : 2 avant 10, 2A avant 21.
	 */
	public function testBinaryNaturalReadsNumbersWithoutTheDictionary(): void {

		$this->assertEquals(
			['2', '2A', '10', '21', 'zone 1', 'Zone 2', 'Écart'],
			$this->sortNames(['Écart', '21', 'Zone 2', '10', '2A', 'zone 1', '2'], binary: TRUE, natural: TRUE),
			'`binary: TRUE, natural: TRUE` a changé d\'ordre'
		);

	}

	/**
	 * Une application qui n'a pas posé sa langue trie dans l'ordre de la langue par défaut, sans avertissement.
	 */
	public function testTextIsSortedWithoutALanguage(): void {

		$lang = \L::getLang();
		new \ReflectionProperty(\L::class, 'currentLang')->setValue(NULL, NULL);

		$warnings = [];
		set_error_handler(function(int $errno, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			// En tchèque, « Chou » passe après « Épinard » : l'ordre est bien celui du français
			$names = $this->sortNames(['Zucchini', 'Épinard', 'Cumin', 'Chou', 'ail']);
		} finally {
			restore_error_handler();
			\L::setLang($lang);
		}

		$this->assertEquals(['ail', 'Chou', 'Cumin', 'Épinard', 'Zucchini'], $names, 'sans langue, les noms ne se rangent pas comme dans un dictionnaire français');
		$this->assertEquals([], $warnings, 'sans langue, le tri lève : '.implode(', ', $warnings));

	}

	private function sortNames(array $names, array|string $properties = 'name', bool $binary = FALSE, bool $natural = FALSE): array {

		$cUser = new \Collection();

		foreach($names as $name) {
			$cUser->append(new \user\User(['name' => $name]));
		}

		$cUser->sort($properties, $binary, $natural);

		return array_values($cUser->makeArray(fn(\user\User $eUser) => $eUser['name']));

	}

	private function sortIds(array $names, bool $natural = FALSE): array {

		$cUser = new \Collection();

		foreach($names as $id => $name) {
			$cUser->append(new \user\User(['id' => $id, 'name' => $name]));
		}

		return $cUser->sort(['name', 'id'], natural: $natural)->getIds();

	}

	private function users(array $names): \Collection {

		$cUser = new \Collection();

		foreach($names as $id => $name) {
			$cUser[$id] = new \user\User([
				'id' => $id,
				'parent' => new \user\User([
					'parent' => new \user\User(['name' => $name])
				])
			]);
		}

		return $cUser;

	}

	private function names(\Collection $cUser): array {
		return array_values($cUser->makeArray(fn(\user\User $eUser) => $eUser['parent']['parent']['name']));
	}

}
?>
