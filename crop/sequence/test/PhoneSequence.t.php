<?php
namespace sequence;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La fiche d'un itinéraire au téléphone : les séries créées et les dates des interventions, et les champs qui les saisissent.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome. Les éléments sont
 * écrits à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=sequence file=PhoneSequence
 */
class PhoneSequenceTest extends \Test {

	use \main\PhoneFixture;

	private const int USER = 910647;

	private \structure\Structure $eStructure;
	private \user\User $eUserInitial;
	private ?array $cMemberOnlineInitial;

	public function setUp(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();

		$this->eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER, 'producerType' => NULL]);

		\structure\Structure::setConnected($this->eStructure);

		// Les séries d'un itinéraire ne se montrent qu'à un administrateur
		\user\ConnectionLib::setOnline(new \user\User(['id' => self::USER]));

		self::getMemberCache()->setValue(NULL, [self::USER => new \Collection([
			$this->eStructure['id'] => new \structure\Member([
				'structure' => $this->eStructure,
				'visitedAt' => \Clock::datetime(),
				'role' => new \structure\Role(['admin' => TRUE]),
			]),
		])] + ($this->cMemberOnlineInitial ?? []));

	}

	/** Le compte et ses adhésions restent d'un cas à l'autre dans le processus. */
	public function tearDown(): void {

		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::resetConnected();

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

	/** La saison coiffe ses séries et ne se répète sur aucune. */
	public function testTheSeasonIsSaidOnce(): void {

		$this->assertEquals([
			'Saison 2027',
			'Tomate de printemps ? m²',
			'Saison 2026',
			'Tomate du nord 1 300 m² [To] 65,5 kg',
			'Tomate du sud 800 m²',
		], $this->getLines($this->renderSeries([
			2027 => [$this->createSeries(3, 'Tomate de printemps', NULL, [1 => []])],
			2026 => [$this->createSeries(1, 'Tomate du nord', 1300, [1 => ['kg' => 65.5]]), $this->createSeries(2, 'Tomate du sud', 800, [1 => []])],
		], [1, 2])), 'deux saisons');

		$this->assertEquals([
			'Saison 2026',
			'Tomate du nord ? m²',
			'Tomate du sud ? m²',
		], $this->getLines($this->renderSeries([
			2026 => [$this->createSeries(1, 'Tomate du nord', NULL, [1 => []]), $this->createSeries(2, 'Tomate du sud', NULL, [1 => []])],
		], [1])), 'une seule saison');

	}

	/** Le téléphone ne garde aucun intitulé de colonne : le titre, la saison et le rang sont tout ce qu'il écrit. */
	public function testThePhoneDropsTheColumnHeads(): void {

		$html = $this->renderSeries([2026 => [$this->createSeries(1, 'Tomate du nord', 1300, [1 => ['kg' => 840]])]], [1]);
		$heads = ['Saison', 'Série', 'Surface', 'Récolte', 'Rendement'];

		$this->assertEquals($heads, array_values(array_intersect($this->getTexts($this->getServedDocument($html)), $heads)), 'le bureau');
		$this->assertEquals(['Séries créées', 'Saison 2026', 'Tomate du nord', '1 300 m²', '840 kg', '0,6 kg / m²'], $this->getTexts($this->getPhoneDocument($html)), 'le téléphone');

	}

	/** Les quantités d'une culture récoltée en plusieurs unités se suivent, et la vignette dit de quelle culture. */
	public function testEachHarvestNamesItsCrop(): void {

		$this->assertEquals([
			'Saison 2026',
			'Tomate et basilic 1 300 m² [To] 840 kg, 1 250 p. [Ba] 310 kg',
			'Basilic seul 1 300 m² [Ba] 12 bte',
		], $this->getLines($this->renderSeries([
			2026 => [
				$this->createSeries(1, 'Tomate et basilic', 1300, [1 => ['kg' => 840, 'unit' => 1250], 2 => ['kg' => 310]]),
				$this->createSeries(2, 'Basilic seul', 1300, [2 => ['bunch' => 12]]),
			],
		], [1, 2])));

	}

	/** Une seule culture n'a pas besoin de vignette et dit son rendement, à la suite de sa récolte. */
	public function testASingleCropSaysItsYield(): void {

		$this->assertEquals([
			'Saison 2026',
			'Tomate du nord 1 000 m² 840 kg, 1 250 p. 0,8 kg / m², 1,3 p. / m²',
			'Tomate sans surface ? m² 65,5 kg',
		], $this->getLines($this->renderSeries([
			2026 => [
				$this->createSeries(1, 'Tomate du nord', 1000, [1 => ['kg' => 840, 'unit' => 1250]]),
				$this->createSeries(2, 'Tomate sans surface', NULL, [1 => ['kg' => 65.5]]),
			],
		], [1])));

	}

	/** Le nom et le chevron d'un rang ouvrent sa série, sa récolte ouvre celles de sa culture. */
	public function testEachRowOpensItsSeries(): void {

		$document = $this->getPhoneDocument($this->renderSeries([
			2026 => [$this->createSeries(1, 'Tomate du nord', 1300, [1 => ['kg' => 840]]), $this->createSeries(2, 'Tomate du sud', 800, [1 => ['kg' => 310]])],
		], [1]));

		$structure = $this->eStructure['id'];

		$this->assertEquals([
			['Tomate du nord /ferme/'.$structure.'/serie/1', '/ferme/'.$structure.'/serie/1', '840 kg /series/cultivation:harvest?structure='.$structure.'&id=11'],
			['Tomate du sud /ferme/'.$structure.'/serie/2', '/ferme/'.$structure.'/serie/2', '310 kg /series/cultivation:harvest?structure='.$structure.'&id=21'],
		], array_map(
			fn(\Dom\Element $row) => array_map(fn(\Dom\Element $link) => trim($this->getPhoneText($link).' '.$link->getAttribute('href')), iterator_to_array($row->querySelectorAll('a[href]'))),
			iterator_to_array($document->querySelectorAll('.sequence-series-body > .util-table-row-open'))
		));

	}

	/** Le bureau garde la saison de chaque série dans sa colonne, et les unités d'une récolte l'une sous l'autre. */
	public function testTheDesktopKeepsItsColumns(): void {

		$document = $this->getServedDocument($this->renderSeries([
			2026 => [$this->createSeries(1, 'Tomate du nord', 1000, [1 => ['kg' => 840, 'unit' => 1250]]), $this->createSeries(2, 'Tomate du sud', 800, [1 => []])],
		], [1]));

		foreach($document->querySelectorAll('.util-table-stack-card-only') as $node) {
			$node->remove();
		}

		foreach($document->querySelectorAll('br') as $node) {
			$node->replaceWith('/');
		}

		$this->assertEquals([
			['Tomate du nord', '2026', '1 000 m²', '840 kg/1 250 p.', '0,8 kg / m²/1,3 p. / m²/'],
			['Tomate du sud', '2026', '800 m²', '', '/'],
		], array_map(
			fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)),
			iterator_to_array($document->querySelectorAll('.sequence-series-body > *'))
		));

	}

	/** Seule une semaine à cheval sur deux mois passe sur deux lignes : l'axe a la place des autres. */
	public function testOnlyAWeekOverTwoMonthsIsCut(): void {

		$eSequence = new Sequence(['id' => 1, 'structure' => $this->eStructure, 'cycle' => Sequence::ANNUAL, 'cCrop' => $this->getCrops([1])]);

		$weeks = [];

		foreach([1, 9, 35, 39] as $week) {
			$weeks[$week] = [['field' => 'only', 'flow' => $this->createFlow($eSequence, $week), 'endless' => FALSE]];
		}

		$document = $this->getPhoneDocument(new FlowUi()->getTimeline($eSequence, [0 => [0 => $weeks]], FALSE, 2026));

		foreach($document->querySelectorAll('.flow-timeline-axis-days br') as $node) {
			$node->replaceWith('/');
		}

		$this->assertEquals([
			's1' => '29 déc - /4 janv',
			's9' => '23 fév - /1 mars',
			's35' => '24 - 30 août',
			's39' => '21 - 27 sept',
		], array_column(array_map(
			fn(\Dom\Element $days) => [$this->getPhoneText($days->previousElementSibling), $this->getPhoneText($days)],
			iterator_to_array($document->querySelectorAll('.flow-timeline-axis-days'))
		), 1, 0));

	}

	/** Une semaine et son année ne partagent la ligne qu'au bureau : au téléphone, l'année a son libellé, qui mène à son champ. */
	public function testTheYearOfAWeekHasItsLabel(): void {

		foreach(['Only', 'Start', 'Stop'] as $suffix) {

			$html = $this->renderWeekField(Sequence::ANNUAL, $suffix);

			$document = $this->getPhoneDocument($html);
			$year = $document->querySelector('select[name="year'.$suffix.'"]')?->getAttribute('id') ?? '';

			$this->assertTrue($year !== '', 'témoin : le champ year'.$suffix.' est servi');
			$this->assertEquals([[$year, 'Année']], $this->getLabels($document), 'au téléphone, year'.$suffix);
			$this->assertEquals([], $this->getLabels($this->getDesktopDocument($html)), 'au bureau, year'.$suffix);

		}

		$this->assertEquals([], $this->getLabels($this->getPhoneDocument($this->renderWeekField(Sequence::PERENNIAL, 'Only'))), 'un itinéraire pérenne n\'a pas d\'année à saisir');

	}

	/** Chaque libellé du document, avec le champ où il mène. */
	private function getLabels(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Element $label) => [$label->getAttribute('for'), $this->getPhoneText($label)],
			iterator_to_array($document->querySelectorAll('label'))
		);

	}

	private function renderWeekField(string $cycle, string $suffix): string {

		$eFlow = new Flow([
			'structure' => $this->eStructure,
			'sequence' => new Sequence(['id' => 1, 'structure' => $this->eStructure, 'cycle' => $cycle]),
			'week'.$suffix => 40,
			'year'.$suffix => 0,
		]);

		return new FlowUi()->getWeekField(new \util\FormUi(), $eFlow, fn(string $name) => $name.$suffix);

	}

	/** Chaque texte que le document écrit, dans son ordre. */
	private function getTexts(\Dom\HTMLDocument $document): array {

		return array_map(
			fn(\Dom\Text $text) => trim(preg_replace('/\s+/u', ' ', $text->data)),
			iterator_to_array(new \Dom\XPath($document)->query('//text()[normalize-space()]'))
		);

	}

	/**
	 * Le texte de chaque titre et de chaque rang de la liste, dans leur ordre, une vignette entre crochets et une coupure
	 * de ligne en barre. Celle qui finit une cellule ne sépare rien, elle ne s'écrit pas.
	 */
	private function getLines(string $html): array {

		$document = $this->getPhoneDocument($html);

		foreach($document->querySelectorAll('.media-circle-view') as $vignette) {
			$vignette->replaceWith('['.$this->getPhoneText($vignette).'] ');
		}

		foreach($document->querySelectorAll('br') as $node) {
			if($node->nextSibling !== NULL) {
				$node->replaceWith('/');
			}
		}

		return array_map(
			fn(\Dom\Element $line) => ($line->childElementCount === 0) ?
				$this->getPhoneText($line) :
				implode(' ', array_filter(array_map($this->getPhoneText(...), iterator_to_array($line->children)), fn(string $text) => $text !== '')),
			iterator_to_array($document->querySelectorAll('.sequence-series-body > *'))
		);

	}

	private function renderSeries(array $series, array $crops): string {

		$eSequence = new Sequence(['id' => 1, 'structure' => $this->eStructure, 'cCrop' => $this->getCrops($crops)]);

		return new SequenceUi()->getSeries($eSequence, new \Collection(array_map(fn(array $list) => new \Collection($list), $series))->setDepth(2));

	}

	private function getCrops(array $crops): \Collection {

		return new \Collection(array_combine($crops, array_map(fn(int $id) => new Crop(['id' => $id, 'plant' => $this->getPlant($id)]), $crops)));

	}

	private function getPlant(int $id): \plant\Plant {
		return new \plant\Plant(['id' => $id, 'name' => [1 => 'Tomate', 2 => 'Basilic'][$id], 'fqn' => NULL, 'vignette' => NULL]);
	}

	/** Une série dont chaque culture `$harvests` porte ses quantités par unité. */
	private function createSeries(int $id, string $name, ?int $area, array $harvests): \series\Series {

		$ccCultivation = new \Collection()->setDepth(2);

		foreach($harvests as $plant => $harvestedByUnit) {

			$ccCultivation[$plant] = new \Collection([
				new \series\Cultivation([
					'id' => $id * 10 + $plant,
					'structure' => $this->eStructure,
					'harvestedByUnit' => $harvestedByUnit ?: NULL,
					'yieldByUnit' => $harvestedByUnit ?: NULL,
					'mainUnit' => array_key_first($harvestedByUnit),
				]),
			]);

		}

		return new \series\Series([
			'id' => $id,
			'name' => $name,
			'mode' => \series\Series::OPEN_FIELD,
			'structure' => $this->eStructure,
			'area' => $area,
			'ccCultivation' => $ccCultivation,
		]);

	}

	private function createFlow(Sequence $eSequence, int $week): Flow {

		return new Flow([
			'id' => $week,
			'structure' => $this->eStructure,
			'sequence' => $eSequence,
			'crop' => new Crop(['id' => 1]),
			'action' => new \work\Action(['id' => 1, 'fqn' => NULL, 'name' => 'Désherbage', 'short' => NULL, 'color' => '#aa0000']),
			'weekOnly' => $week,
			'frequency' => NULL,
			'description' => NULL,
			'toolsUses' => [],
			'toolsTaken' => [],
			'toolsDepartures' => [],
			'cTool?' => fn() => new \Collection(),
			'cProduct?' => fn() => new \Collection(),
			'cMethod?' => fn() => new \Collection(),
		]);

	}

}
?>
