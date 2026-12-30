<?php
namespace toolbox;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le registre phytosanitaire au téléphone : ce que chaque traitement y garde, le menu que son rang ouvre, et le SIRET, qui
 * manque à la structure et se demande une seule fois.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), et la feuille du registre pour ce qu'elle seule peut
 * cacher. Le rendu à 360 px se juge dans Chrome. Les traitements et le membre sont écrits à la main : aucune base n'est
 * lue.
 *
 * Lancement : dev/test package=toolbox file=PhoneTreatment
 */
class PhoneTreatmentTest extends \Test {

	use \main\PhoneFixture;

	private const int YEAR = 2026;

	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;

	public function setUp(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();

		\structure\Structure::setConnected($this->getStructure());

	}

	// Les caches sont des propriétés de processus : un membre inventé suivrait les méthodes et les fichiers suivants
	public function tearDown(): void {

		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::resetConnected();

	}

	/**
	 * Un rang tient en deux rangées, la culture et le jour, puis ce qui a été appliqué. La dose et la bouillie, la
	 * description et le matériel se lisent au bureau, et au téléphone dans la fiche que le menu ouvre.
	 */
	public function testEachTreatmentTakesTwoRows(): void {

		foreach([\structure\Role::FULL => 'qui tient le planning', \structure\Role::DENIED => 'un observateur'] as $planning => $who) {

			$this->connectAs($planning);

			$html = $this->render([], FALSE);

			$this->assertEquals([
				[['Carottes de printemps', '12 mai'], ['Bouillie bordelaise · 1,5 kg · 6 000 m²'], []],
				[['Vigne', '3 mai'], ['Soufre mouillable · 320 g · 800 m²'], []],
			], array_map($this->readRow(...), $this->getRows($this->getPhoneDocument($html))), $who.' : la culture et le jour, puis le produit, la quantité et la surface');

			$served = $this->getRows($this->getServedDocument($html))[0];

			$this->assertEquals(['2,5 kg/ha · 300 L/ha', 'Avant la pluie annoncée', 'Pulvérisateur à dos'], array_map(fn(string $selector) => $this->getPhoneText($served->querySelector($selector)), [
				'.treatment-row-product > .util-annotation', '.treatment-row-culture > .text-break', '.treatment-row-tools',
			]), $who.' : le bureau garde la dose, la description et le matériel');

		}

		$css = file_get_contents(__DIR__.'/../static/css/treatment.css');

		preg_match_all('/([^{};]*)\{[^{}]*(?:display:\s*none|visibility:\s*hidden)[^{}]*\}/', $css, $hidden);
		$this->assertEquals(['#treatment-book:not(:has([name="batch[]"]:checked)) .treatment-month-title .batch-all-group'], array_map(trim(...), $hidden[1]), 'la feuille du registre ne cache que la case d\'un mois, tant que rien n\'est coché');
		$this->assertFalse(str_contains($css, 'ellipsis'), 'et ne coupe aucun nom de produit, à toute largeur');

	}

	/** Une troisième rangée ne vient que pour ce qui reste à compléter, et ce qui manque ne laisse ni tiret ni séparateur. */
	public function testAThirdRowOnlyAsksForWhatIsMissing(): void {

		$this->connectAs(\structure\Role::FULL);

		$cTask = $this->getTasks();
		$cTask[1]['eToolPhyto'] = new \work\Tool();
		$cTask[1]['treatment'] = NULL;
		$cTask[1]['quantity'] = NULL;

		$this->assertEquals([
			[['Carottes de printemps', '12 mai'], ['6 000 m²'], ['Produit']],
			[['Vigne', '3 mai'], ['Soufre mouillable · 320 g · 800 m²'], []],
		], array_map($this->readRow(...), $this->getRows($this->getPhoneDocument($this->render([], FALSE, $cTask)))), 'le carnet entier : un produit à choisir');

		$this->assertEquals([
			[['Carottes de printemps', '12 mai'], [''], ['Produit · Surface Compléter']],
			[['Vigne', '3 mai'], ['Soufre mouillable · 320 g · 800 m²'], ['Lieu Compléter']],
		], array_map($this->readRow(...), $this->getRows($this->getPhoneDocument($this->render([1 => ['product' => TRUE, 'area' => TRUE], 2 => ['place' => TRUE]], TRUE, $cTask)))), 'le carnet filtré : ce qui manque et son bouton');

		$this->connectAs(\structure\Role::DENIED);

		$this->assertEquals([[], []], array_column(array_map($this->readRow(...), $this->getRows($this->getPhoneDocument($this->render([], FALSE, $cTask)))), 2), 'un observateur n\'a rien à compléter');

	}

	/**
	 * Le mois porte son compte à côté de son nom, écrit en toutes lettres au bureau. L'appui long y coche une ligne, comme
	 * chez les clients et les factures, pour qui peut la compléter ou la supprimer.
	 */
	public function testAMonthIsAGroupOfTheList(): void {

		foreach([\structure\Role::FULL => TRUE, \structure\Role::DENIED => FALSE] as $planning => $isWritable) {

			$this->connectAs($planning);

			$html = $this->render([], FALSE);
			$month = $this->getPhoneDocument($html)->querySelector('.treatment-month');

			$this->assertEquals('Mai 2026 2', $this->getPhoneText($month->querySelector('.treatment-month-title')), 'au téléphone, le mois et son compte');
			$this->assertEquals('2 traitements', $this->getPhoneText($this->getServedDocument($html)->querySelector('.treatment-month-title .util-table-stack-table-only')), 'au bureau, le compte en toutes lettres');

			$this->assertEquals([$isWritable, $isWritable ? 2 : 0, $isWritable ? 1 : 0], [
				$month->hasAttribute('data-list-press'),
				$month->querySelectorAll('.treatment-row [name="batch[]"]')->length,
				$month->querySelectorAll('.treatment-month-title .batch-all-group')->length,
			], $isWritable ? 'l\'appui long, la case de chaque ligne et celle du mois' : 'un observateur ne sélectionne rien');

		}

	}

	/** Le rang ouvre le menu de sa roue, qui commence par la série et le produit, que leur nom ouvre au bureau. */
	public function testARowOpensItsMenu(): void {

		$this->connectAs(\structure\Role::FULL);

		$rows = $this->getRows($this->getPhoneDocument($this->render([], FALSE)));

		$this->assertEquals([
			['Voir la série', 'Voir le produit', 'Voir l\'intervention', 'Modifier l\'intervention'],
			['Voir le produit', 'Voir l\'intervention', 'Modifier l\'intervention'],
		], array_map($this->getMenu(...), $rows), 'chaque rang, son menu');

		$this->assertEquals([[TRUE, 1, 1], [TRUE, 1, 1]], array_map(fn(\Dom\Element $row) => [
			$row->classList->contains('util-table-row-open'),
			$row->querySelectorAll('.treatment-row-actions .dropdown-toggle')->length,
			$row->querySelectorAll('.treatment-row-actions .dropdown-toggle.util-table-row-menu')->length,
		], $rows), 'aucune roue sur un rang : le rang entier ouvre le menu');

		$items = $rows[0]->querySelectorAll('.dropdown-item');

		foreach(['.util-list-subject > a' => 'la série', '.treatment-row-product > a' => 'le produit'] as $selector => $page) {

			$name = $rows[0]->querySelector($selector);
			$item = $items[$page === 'la série' ? 0 : 1];

			$this->assertEquals($item->getAttribute('href'), $name->getAttribute('href'), $page.' : l\'entrée mène où mène le nom');
			$this->assertTrue($name->classList->contains('util-table-row-name'), $page.' : le nom n\'est plus un second geste au téléphone');
			$this->assertTrue($item->classList->contains('hide-md-up'), $page.' : le bureau ne reçoit pas l\'entrée, où le nom est un lien');

		}

		$this->connectAs(\structure\Role::DENIED);

		$this->assertEquals([
			['Voir la série', 'Voir le produit', 'Voir l\'intervention'],
			['Voir le produit', 'Voir l\'intervention'],
		], array_map($this->getMenu(...), $this->getRows($this->getPhoneDocument($this->render([], FALSE)))), 'un observateur ne modifie rien');

	}

	/** Un nom saisi avec une balise se lit comme il a été saisi, dans le rang et dans le titre du menu. */
	public function testATypedNameIsNeverMarkup(): void {

		$this->connectAs(\structure\Role::FULL);

		$cTask = $this->getTasks();
		$cTask[1]['series']['name'] = 'Carottes <b>du nord</b>';
		$cTask[1]['eToolPhyto']['name'] = 'Bouillie <b>bordelaise</b>';
		$cTask[2]['plant']['name'] = 'Vigne <b>en treille</b>';

		$rows = $this->getRows($this->getPhoneDocument($this->render([], FALSE, $cTask)));

		$this->assertEquals([
			[['Carottes <b>du nord</b>', '12 mai'], ['Bouillie <b>bordelaise</b> · 1,5 kg · 6 000 m²'], []],
			[['Vigne <b>en treille</b>', '3 mai'], ['Soufre mouillable · 320 g · 800 m²'], []],
		], array_map($this->readRow(...), $rows), 'le rang : la série, l\'espèce et le produit');

		$this->assertEquals(['Carottes <b>du nord</b> · 12 mai', 'Vigne <b>en treille</b> · 3 mai'], array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('.treatment-row-actions .dropdown-title')), $rows), 'le titre du menu : la série, ou l\'espèce sans série, et le jour');

	}

	/**
	 * Le SIRET manque à tous les traitements d'une structure qui ne l'a pas donné : la page le demande une fois, à côté du
	 * nombre de traitements à compléter, et chaque ligne ne dit que ce qui lui manque à elle.
	 */
	public function testTheSiretIsAskedOnce(): void {

		$this->connectAs(\structure\Role::FULL);

		$missing = [
			1 => ['siret' => TRUE, 'place' => TRUE],
			2 => ['siret' => TRUE],
		];

		$document = $this->getPhoneDocument($this->render($missing, TRUE));

		$this->assertEquals([
			['À compléter, 2 traitements', TreatmentUi::url($this->getStructure(), ['year' => self::YEAR])],
			['SIRET, À renseigner, Pour tous les traitements', '/structure/structure:updateLegal?id='.\structure\FixtureLib::F1],
		], $this->getTiles($document), 'le compte, puis le SIRET et la page où il se donne');

		$this->assertEquals(1, substr_count($document->body->textContent, 'SIRET'), 'le mot n\'est écrit qu\'une fois');

		$rows = iterator_to_array($document->querySelectorAll('.treatment-row'));

		$this->assertEquals(['Lieu Compléter', ''], array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('.treatment-buttons')), $rows), 'chaque ligne, ce qui manque à elle seule');
		$this->assertEquals([1, 0], array_map(fn(\Dom\Element $row) => $row->querySelectorAll('.treatment-buttons')->length, $rows), 'une ligne à qui ne manque que le SIRET ne garde pas un bloc vide');

		$this->assertEquals(['À compléter, 2 traitements', 'SIRET, À renseigner, Pour tous les traitements'], array_column($this->getTiles($this->getPhoneDocument($this->render($missing, FALSE))), 0), 'le carnet entier porte les deux tuiles');

		unset($missing[1]['siret'], $missing[2]);

		$this->assertEquals(['À compléter, 1 traitement'], array_column($this->getTiles($this->getPhoneDocument($this->render($missing, FALSE))), 0), 'une structure qui a donné son SIRET n\'a que le compte');

	}

	private function getRows(\Dom\HTMLDocument $document): array {
		return iterator_to_array($document->querySelectorAll('.treatment-row'));
	}

	/** Les rangées d'un rang : le nom et le jour, ce qui a été appliqué, puis ce qui se complète. */
	private function readRow(\Dom\Element $row): array {

		$read = fn(string $selector) => array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll($selector)));

		return [
			$read('.treatment-row-culture, .treatment-row-date'),
			$read('.treatment-row-application'),
			$read('.util-table-stack-answer'),
		];

	}

	private function getMenu(\Dom\Element $row): array {
		return array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.treatment-row-actions .dropdown-item')));
	}

	private function getTiles(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $tile) => [
			implode(', ', array_map($this->getPhoneText(...), iterator_to_array($tile->children))),
			$tile->getAttribute('href'),
		], iterator_to_array($document->querySelectorAll('.util-figures > *')));

	}

	/** Le carnet, entier ou filtré sur « À compléter ». `$missing` donne par traitement ce que `TreatmentLib` lui trouve. */
	private function render(array $missing, bool $isFiltered, ?\Collection $cTask = NULL): string {

		$cTask ??= $this->getTasks();

		foreach($cTask as $eTask) {
			$eTask['exportMissing'] = $missing[$eTask['id']] ?? [];
		}

		return new TreatmentUi()->getBook(
			$this->getStructure(),
			self::YEAR,
			new \Search(['plant' => new \plant\Plant(), 'tool' => new \work\Tool(), 'without' => FALSE, 'missing' => $isFiltered]),
			['2026-05' => $cTask],
			($missing === []) ? NULL : ['siret' => in_array(TRUE, array_column($missing, 'siret'), TRUE), 'count' => count($missing)]
		);

	}

	private function getTasks(): \Collection {

		$cTask = new \Collection([
			1 => $this->getTask(1, '2026-05-12', 6000, 1.5, new \work\Tool(['id' => 11, 'name' => 'Bouillie bordelaise', 'routineValue' => ['readyToUse' => FALSE]]), ['dose' => 2.5, 'water' => 300], new \series\Series([
				'id' => 21, 'name' => 'Carottes de printemps', 'mode' => \series\Series::OPEN_FIELD, 'structure' => $this->getStructure(), 'cccPlace' => new \Collection(), 'use' => \series\Series::BED,
			])),
			2 => $this->getTask(2, '2026-05-03', 800, 0.32, new \work\Tool(['id' => 12, 'name' => 'Soufre mouillable', 'routineValue' => ['readyToUse' => FALSE]]), ['dose' => 4.0], new \series\Series()),
		]);

		$cTask[1]['description'] = 'Avant la pluie annoncée';
		$cTask[1]['cTool'] = new \Collection([new \work\Tool(['id' => 13, 'name' => 'Pulvérisateur à dos', 'vignette' => NULL, 'routineName' => NULL])]);

		return $cTask;

	}

	private function getTask(int $id, string $doneDate, int $area, float $quantity, \work\Tool $eTool, array $treatment, \series\Series $eSeries): \series\Task {

		return new \series\Task([
			'id' => $id,
			'structure' => $this->getStructure(),
			'series' => $eSeries,
			'plant' => new \plant\Plant(['id' => 31, 'name' => 'Vigne', 'fqn' => 'vigne']),
			'description' => NULL,
			'cTool' => new \Collection(),
			'eToolPhyto' => $eTool,
			'treatment' => $treatment,
			'unit' => 'kg/ha',
			'quantity' => $quantity,
			'area' => $area,
			'areaPartial' => FALSE,
			'areaPlanned' => FALSE,
			'doneDate' => $doneDate,
			'doneWeek' => '2026-W19',
		]);

	}

	private function getStructure(): \structure\Structure {
		return new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]);
	}

	private function connectAs(string $planning): void {

		$eUser = new \user\User(['id' => PHP_INT_MAX]);
		\user\ConnectionLib::setOnline($eUser);

		self::getMemberCache()->setValue(NULL, [$eUser['id'] => new \Collection([
			\structure\FixtureLib::F1 => new \structure\Member([
				'structure' => \structure\FixtureLib::F1,
				'role' => new \structure\Role(['admin' => FALSE, 'planning' => $planning, 'productionObserve' => TRUE]),
			]),
		])] + $this->cMemberOnlineInitial);

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>
