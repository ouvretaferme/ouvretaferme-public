<?php
namespace series;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'import d'un plan de culture depuis un fichier, joué par ses trois pages : le fichier envoyé, l'aperçu, puis la
 * confirmation qui écrit les séries. Le réglage de la structure est posé par le test : saisons 2025 à 2027, planches de
 * 80 cm, allées de 40 cm.
 *
 * Cas joués : le rendement au mètre d'un fichier Brinjel ramené au mètre carré, avec et sans allée ; une variété dans
 * deux colonnes de la même ligne, refusée à l'aperçu ; deux graphies d'une variété sur deux lignes d'un fichier Brinjel,
 * réunies ; une espèce vide, nommée sur sa ligne et non dans la liste des espèces manquantes ; le mode d'implantation
 * d'un fichier Brinjel qui n'en dit pas, lu sur ses dates ; le plateau de semis d'un fichier, écrit sur le semis en
 * pépinière ; le plateau d'une ligne sans espèce, cherché dans la structure ; la marque d'une espèce et d'un nom de série
 * absents ; un petit rendement au mètre, qui ne s'écrit pas 0 ; deux graphies d'une espèce dans une série, refusées à
 * l'aperçu ; une date illisible, montrée telle quelle, sans autre erreur que son format et sans décider de la saison d'un
 * fichier Brinjel ; les booléens d'un fichier Brinjel, en minuscules ou en majuscules, en anglais ou en français ; les décimales de l'aperçu ;
 * le rendement des planches d'une même série d'un fichier Brinjel, en moyenne pondérée par leur longueur, sans les planches
 * sans rendement ; un rendement négatif parmi ces planches, gardé et refusé à la confirmation ; les dates jj/mm/aaaa des deux formats, jour d'abord, et la date qui n'existe pas, refusée telle qu'écrite.
 *
 * Isolation : le décor est dans une transaction par méthode, le fichier en attente se vide en setUp() et tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=series file=CsvImportPlan
 */
class CsvImportPlanTest extends SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	const SPECIES = 'Épinard du test d\'import';

	private int $seriesLast;

	public function setUp(): void {

		parent::setUp();

		CsvLib::reset($this->eStructure);

		$this->setConfiguration(['seasonFirst' => 2025, 'seasonLast' => 2027, 'defaultBedWidth' => 80, 'defaultAlleyWidth' => 40]);

		$this->seriesLast = (int)Series::model()->getValue(new \Sql('MAX(id)', 'int'));

	}

	public function tearDown(): void {

		CsvLib::reset($this->eStructure);

		parent::tearDown();

		\map\ConfigurationLib::forget($this->eStructure);

	}

	private function setConfiguration(array $values): void {
		\map\ConfigurationLib::updateProperties($this->eStructure, $values);
	}

	private function createSpecies(): \plant\Plant {

		$ePlant = new \plant\Plant([
			'name' => self::SPECIES,
			'structure' => $this->eStructure,
			'cycle' => \plant\Plant::ANNUAL,
		]);

		\plant\PlantLib::create($ePlant);

		return $ePlant;

	}

	/** Une ligne au format de Ouvretaferme, un semis direct sur planches, la clé `varieties` donnant les couples variété et part. */
	private function getCsv(array $values = []): string {

		$line = $values + [
			'season' => '2026',
			'series_name' => 'Série importée',
			'mode' => 'open-field',
			'use' => 'bed',
			'species' => self::SPECIES,
			'planting_type' => 'sowing',
			'sowing_date' => '2026-03-02',
			'harvest_unit' => 'kg',
		];

		$varieties = $line['varieties'] ?? [];
		unset($line['varieties']);

		$head = array_merge(array_keys($line), ...array_fill(0, count($varieties), ['variety_name', 'variety_part']));
		$row = array_merge(array_values($line), ...$varieties);

		return implode(';', $head)."\r\n".implode(';', $row)."\r\n";

	}

	/** Plusieurs lignes au format de Ouvretaferme, qui donnent toutes les mêmes colonnes. */
	private function getCsvLines(array ...$lines): string {

		$csv = '';

		foreach($lines as $position => $values) {

			$line = $this->getCsv($values);

			$csv .= ($position === 0) ? $line : substr($line, strpos($line, "\r\n") + 2);

		}

		return $csv;

	}

	/** Une ligne au format de Brinjel, une planche de 45 m en semis direct. Les colonnes restent dans le même ordre quelles que soient les valeurs données. */
	private function getBrinjel(array $values = []): string {

		$line = array_replace([
			'crop' => self::SPECIES,
			'variety' => '',
			'length' => '45',
			'planting_type' => 'direct_seeded',
			'in_greenhouse' => 'false',
			'unit' => 'kg',
			'sowing_date' => '2026-03-02',
			'first_harvest_date' => '2026-06-03',
			'last_harvest_date' => '2026-06-23',
		], $values);

		return implode(',', array_keys($line))."\n".implode(',', $line)."\n";

	}

	/** Plusieurs planches au format de Brinjel, qui donnent toutes les mêmes colonnes. */
	private function getBrinjelLines(array ...$lines): string {

		$csv = '';

		foreach($lines as $position => $values) {

			$line = $this->getBrinjel($values);

			$csv .= ($position === 0) ? $line : substr($line, strpos($line, "\n") + 1);

		}

		return $csv;

	}

	private function createTray(): \work\Tool {

		$eTool = new \work\Tool([
			'structure' => $this->eStructure,
			'name' => 'Plaque du test d\'import',
			'action' => $this->getAction(ACTION_SEMIS_PEPINIERE),
			'routineName' => 'tray',
			'routineValue' => ['value' => 104],
		]);

		// Sans build() : un décor de test, le plateau tel que le formulaire du matériel l'enregistre
		\work\Tool::model()->insert($eTool);

		return $eTool;

	}

	private function replay(string $name, string $method = 'POST'): \Throwable {
		return $this->replayPage('series/csv', $name, $method, \user\UserLib::getByEmail(self::EMAIL_ADMIN), ['id' => $this->eStructure['id']]);
	}

	private function getUrl(\Throwable $thrown): string {

		if($thrown instanceof \RedirectAction === FALSE) {
			return $this->describeThrown($thrown);
		}

		return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown);

	}

	private function getPageUrl(): string {
		return '/series/csv:importCultivations?id='.$this->eStructure['id'];
	}

	private function confirm(): string {
		return $this->getUrl($this->replay('doCreateCultivations'));
	}

	/** Le fichier envoyé, puis l'aperçu que la page prépare. */
	private function preview(string $csv): array {

		\Upload::simulate('csv', $csv, 'plan.csv');

		$this->assertEquals($this->getPageUrl(), $this->getUrl($this->replay('doImportCultivations')), 'le fichier est reçu');

		$thrown = $this->replay('importCultivations', 'GET');

		if($this->assertTrue($thrown instanceof \ViewAction, 'l\'aperçu s\'affiche, lu : '.$this->describeThrown($thrown)) === FALSE) {
			return ['import' => [], 'errorsCount' => -1, 'errorsGlobal' => [], 'infoGlobal' => []];
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->data;

	}

	private function assertImported(string $csv): void {

		$data = $this->preview($csv);

		$this->assertEquals([0, 0], [$data['errorsCount'], $this->countSeries()], 'l\'aperçu n\'annonce aucune erreur et n\'écrit rien');
		$this->assertEquals($this->getPageUrl().'&created', $this->confirm(), 'la confirmation annonce les séries ajoutées');

	}

	/** Les erreurs de chaque ligne de l'aperçu. */
	private function getLineErrors(array $data): array {

		$errors = [];

		foreach($data['import'] as ['cultivations' => $cultivations]) {
			foreach($cultivations as $cultivation) {
				$errors[] = array_values($cultivation['errors']);
			}
		}

		return $errors;

	}

	/** L'écran de l'aperçu, réduit au texte : le titre de chaque série, et les cellules de chaque culture. */
	private function readScreen(array $data): array {

		$cAction = \work\ActionLib::getByStructure($this->eStructure, fqn: [ACTION_SEMIS_DIRECT, ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION, ACTION_RECOLTE], index: 'fqn');

		// Un retour à la ligne ou un élément de liste sépare deux valeurs, que le texte d'une cellule collerait
		$h = str_replace(['<br/>', '</li>'], ["\n", "\n</li>"], new CsvUi()->getImportFile($this->eStructure, $data, $cAction));

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$h.'</body>', LIBXML_NOERROR);
		$getText = fn(\Dom\Element $node) => trim(preg_replace('/[ \x{A0}\x{202F}]+/u', ' ', $node->textContent));

		$screen = ['titles' => array_map($getText, iterator_to_array($document->querySelectorAll('tbody > tr > th'))), 'cells' => []];

		foreach($document->querySelectorAll('tbody > tr') as $row) {

			$cells = array_map($getText, iterator_to_array($row->querySelectorAll('td')));

			// Le titre d'une série et les erreurs d'une ligne tiennent dans une seule cellule
			if(count($cells) > 1) {
				$screen['cells'][] = array_combine(['vignette', 'species', 'mode', 'season', 'seedling', 'sowing', 'planting', 'harvest', 'spacing'], $cells);
			}

		}

		return $screen;

	}

	private function getSeriesImported(): \Collection {

		return Series::model()
			->select(['id', 'name', 'mode', 'status', 'areaTarget', 'lengthTarget'])
			->whereStructure($this->eStructure)
			->whereId('>', $this->seriesLast)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function countSeries(): int {
		return $this->getSeriesImported()->count();
	}

	/** La seule culture de la seule série importée. */
	private function getCultivationImported(): Cultivation {

		$cSeries = $this->getSeriesImported();

		if($this->assertEquals(1, $cSeries->count(), 'une série importée') === FALSE) {
			return new Cultivation();
		}

		$cCultivation = Cultivation::model()
			->select(['id', 'seedling', 'yieldExpected'])
			->whereSeries($cSeries->first())
			->getCollection();

		return $this->assertEquals(1, $cCultivation->count(), 'avec une culture') ? $cCultivation->first() : new Cultivation();

	}

	/** La longueur et le rendement au mètre carré de chaque série importée, qui n'a qu'une culture. */
	private function getYields(): array {

		$yields = [];

		foreach($this->getSeriesImported() as $eSeries) {

			$yields[] = [
				$eSeries['lengthTarget'],
				Cultivation::model()
					->select(['yieldExpected'])
					->whereSeries($eSeries)
					->get()['yieldExpected']
			];

			$this->seriesLast = $eSeries['id'];

		}

		return $yields;

	}

	/** Les interventions d'une culture, chacune avec sa semaine prévue et son matériel. */
	private function getTasks(Cultivation $eCultivation): array {

		$tasks = [];

		foreach(Task::model()
			->select(['action' => ['fqn'], 'plannedWeek', 'tools'])
			->whereCultivation($eCultivation)
			->sort(['plannedWeek' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection() as $eTask) {
			$tasks[] = [$eTask['action']['fqn'], $eTask['plannedWeek'], $eTask['tools']];
		}

		return $tasks;

	}

	/** 45 m à 4 kg par mètre donnent 180 kg sur 45 × 1,2 = 54 m² de planches et d'allées, soit 3,33 kg / m². */
	public function testBrinjelYieldPerMeterBecomesYieldPerSquareMeter(): void {

		$this->createSpecies();

		$csv = "crop,variety,length,planting_type,in_greenhouse,unit,sowing_date,first_harvest_date,last_harvest_date,yield_per_bed_meter\n".
			self::SPECIES.",,45,direct_seeded,false,kg,2026-03-02,2026-06-03,2026-06-23,4\n";

		$this->assertImported($csv);

		$this->assertEquals(54, $this->getSeriesImported()->first()['areaTarget'] ?? NULL, 'la surface de la série, allées comprises');
		$this->assertEquals(3.33, $this->getCultivationImported()['yieldExpected'] ?? NULL, 'le rendement au mètre carré');

		// Sans allée, un mètre de planche de 80 cm couvre 0,8 m² : 4 kg / m font 5 kg / m²
		$this->seriesLast = $this->getSeriesImported()->first()['id'];
		$this->setConfiguration(['defaultAlleyWidth' => NULL]);

		$this->assertImported($csv);
		$this->assertEquals(5.0, $this->getCultivationImported()['yieldExpected'] ?? NULL, 'le rendement au mètre carré, sans allée');

	}

	/** La même variété dans deux colonnes ne s'écrit pas en base : refusée à l'aperçu, elle n'arrête pas l'import au milieu du plan. */
	public function testSameVarietyTwiceIsRefusedInThePreview(): void {

		$ePlant = $this->createSpecies();

		$eVariety = new \plant\Variety(['structure' => $this->eStructure, 'plant' => $ePlant, 'name' => 'Géant d\'hiver']);
		\plant\VarietyLib::create($eVariety);

		$cases = [
			'une variété à créer, deux fois' => [['Matador', '50'], ['Matador', '50']],
			'une variété à créer, sous deux graphies' => [['Matador', '50'], ['matador', '50']],
			'une variété de la structure, sous deux graphies' => [['Géant d\'hiver', '50'], ['géant d\'hiver', '50']],
		];

		foreach($cases as $case => $varieties) {

			$data = $this->preview($this->getCsv(['varieties' => $varieties]));

			$this->assertEquals([['varietyDuplicate']], $this->getLineErrors($data), $case.' : la ligne est refusée pour cette raison seule');
			$this->assertEquals([$this->getPageUrl(), 0], [$this->confirm(), $this->countSeries()], $case.' : rien n\'est importé');

		}

		$this->assertImported($this->getCsv(['varieties' => [['Matador', '50'], ['Géant d\'hiver', '50']]]));
		$this->assertEquals(1, $this->countSeries(), 'deux variétés différentes entrent');

	}

	/** Un fichier Brinjel donne une ligne par planche : deux graphies de la même variété y font une seule part, et pas un refus. */
	public function testBrinjelSpellingsOfOneVarietyAreOnePart(): void {

		$this->createSpecies();

		$head = "crop,variety,length,planting_type,in_greenhouse,unit,sowing_date,first_harvest_date,last_harvest_date\n";
		$getRow = fn(string $variety, int $length) => self::SPECIES.",".$variety.",".$length.",direct_seeded,false,kg,2026-03-02,2026-06-03,2026-06-23\n";

		$this->assertImported($head.$getRow('Matador', 30).$getRow('matador', 15).$getRow('Géant d\'hiver', 15));

		$this->assertEquals(60, $this->getSeriesImported()->first()['lengthTarget'] ?? NULL, 'la série porte les trois planches');

		$parts = [];

		foreach(Slice::model()
			->select(['variety' => ['name'], 'partPercent'])
			->whereCultivation($this->getCultivationImported())
			->getCollection() as $eSlice) {
			$parts[$eSlice['variety']['name']] = $eSlice['partPercent'];
		}

		ksort($parts);

		$this->assertEquals(['Géant d\'hiver' => 25.0, 'Matador' => 75.0], $parts, 'les deux graphies comptent ensemble');

	}

	/** Une espèce vide est l'erreur de sa ligne, et pas une espèce que la structure n'aurait pas. */
	public function testEmptySpeciesIsNamedOnItsLine(): void {

		$this->createSpecies();

		$warnings = [];
		set_error_handler(function(int $errno, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$data = $this->preview($this->getCsv(['species' => '']));
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'l\'analyse lit la ligne sans avertissement');
		$this->assertEquals([['speciesEmpty']], $this->getLineErrors($data), 'la ligne dit que l\'espèce n\'est pas indiquée');
		$this->assertEquals([], $data['errorsGlobal']['species'] ?? NULL, 'aucune espèce n\'est dite manquante');
		$this->assertEquals([$this->getPageUrl(), 0], [$this->confirm(), $this->countSeries()], 'rien n\'est importé');

		$data = $this->preview(
			"crop,variety,length,planting_type,in_greenhouse,unit,sowing_date,first_harvest_date,last_harvest_date\n".
			",,45,direct_seeded,false,kg,2026-03-02,2026-06-03,2026-06-23\n"
		);

		$this->assertEquals([['speciesEmpty']], $this->getLineErrors($data), 'Brinjel : la ligne dit que l\'espèce n\'est pas indiquée');
		$this->assertEquals([], $data['errorsGlobal']['species'] ?? NULL, 'Brinjel : aucune espèce n\'est dite manquante');

	}

	/** Brinjel sans mode d'implantation : un semis suivi d'une plantation est un plant autoproduit, une plantation seule un plant acheté. */
	public function testBrinjelWithoutPlantingTypeReadsTheDates(): void {

		$this->createSpecies();

		$head = "crop,variety,length,planting_type,in_greenhouse,unit,sowing_date,planting_date,first_harvest_date,last_harvest_date\n";

		$this->assertImported($head.self::SPECIES.",,30,,false,kg,2026-03-02,2026-04-13,2026-06-03,2026-06-23\n");

		$eCultivation = $this->getCultivationImported();

		$this->assertEquals(Cultivation::YOUNG_PLANT, $eCultivation['seedling'] ?? NULL, 'semis et plantation : un plant autoproduit');
		$this->assertEquals([[ACTION_SEMIS_PEPINIERE, '2026-W10', []], [ACTION_PLANTATION, '2026-W16', []]], $this->getTasks($eCultivation), 'semé en pépinière, puis planté');

		$this->seriesLast = $this->getSeriesImported()->first()['id'];

		$this->assertImported($head.self::SPECIES.",,30,,false,kg,,2026-04-13,2026-06-03,2026-06-23\n");

		$eCultivation = $this->getCultivationImported();

		$this->assertEquals(Cultivation::YOUNG_PLANT_BOUGHT, $eCultivation['seedling'] ?? NULL, 'plantation seule : un plant acheté');
		$this->assertEquals([[ACTION_PLANTATION, '2026-W16', []]], $this->getTasks($eCultivation), 'planté, sans semis');

	}

	/** L'aperçu montre le plateau du fichier : il est sur le semis en pépinière, et pas sur la plantation. */
	public function testTrayIsOnTheNurserySowing(): void {

		$this->createSpecies();

		$eTool = $this->createTray();

		$this->assertImported($this->getCsv(['planting_type' => 'young-plant', 'young_plants_tray' => 'Plaque du test d\'import', 'planting_date' => '2026-04-13']));

		$this->assertEquals(
			[[ACTION_SEMIS_PEPINIERE, '2026-W10', [$eTool['id']]], [ACTION_PLANTATION, '2026-W16', []]],
			$this->getTasks($this->getCultivationImported()),
			'le plateau sur le semis en pépinière seulement'
		);

	}

	/** Un plateau se cherche sans l'espèce : l'aperçu s'affiche, et le plateau y est connu ou manquant comme sur toute autre ligne. */
	public function testTrayOfALineWithoutSpeciesIsSearched(): void {

		$eTool = $this->createTray();

		$files = [
			'Ouvretaferme' => fn(string $tray) => $this->getCsv(['species' => '', 'planting_type' => 'young-plant', 'young_plants_tray' => $tray, 'planting_date' => '2026-04-13']),
			'Brinjel' => fn(string $tray) => $this->getBrinjel(['crop' => '', 'planting_type' => 'transplant_raised', 'container_name' => $tray, 'planting_date' => '2026-04-13']),
		];

		foreach($files as $format => $getFile) {

			$data = $this->preview($getFile('Plaque inconnue du test'));

			$this->assertEquals([['speciesEmpty']], $this->getLineErrors($data), $format.', plateau inconnu : la ligne dit que l\'espèce n\'est pas indiquée');
			$this->assertEquals(['Plaque inconnue du test'], $data['errorsGlobal']['tools'] ?? NULL, $format.' : le plateau inconnu est dit manquant');
			$this->assertEquals(['Plaque inconnue du test'], array_column($this->readScreen($data)['cells'], 'spacing'), $format.' : l\'écran montre le nom du fichier');

			$data = $this->preview($getFile('plaque du test d\'import'));

			$this->assertEquals([['speciesEmpty']], $this->getLineErrors($data), $format.', plateau connu : la ligne dit que l\'espèce n\'est pas indiquée');
			$this->assertEquals([], $data['errorsGlobal']['tools'] ?? NULL, $format.' : le plateau de la structure n\'est pas dit manquant');
			$this->assertEquals([$eTool['name']], array_column($this->readScreen($data)['cells'], 'spacing'), $format.' : l\'écran montre le plateau de la structure');

		}

	}

	/** Sans espèce, la cellule et le nom de la série portent la marque d'une valeur absente. */
	public function testMissingSpeciesIsMarkedOnTheScreen(): void {

		$this->createSpecies();

		$known = ['series_id' => '1', 'series_name' => ''];
		$empty = ['species' => ''] + $known;

		$screen = $this->readScreen($this->preview($this->getCsvLines(['species' => self::SPECIES] + $known, $empty)));

		$this->assertEquals(['Série '.self::SPECIES], $screen['titles'], 'la série porte le nom de la seule espèce donnée');
		$this->assertEquals([self::SPECIES, '—'], array_column($screen['cells'], 'species'), 'la ligne sans espèce porte la marque');

		$screen = $this->readScreen($this->preview($this->getCsv($empty)));

		$this->assertEquals([['Série —'], ['—']], [$screen['titles'], array_column($screen['cells'], 'species')], 'aucune espèce dans la série');

		$screen = $this->readScreen($this->preview($this->getBrinjel(['crop' => ''])));

		$this->assertEquals([['Série — / 45 mL'], ['—']], [$screen['titles'], array_column($screen['cells'], 'species')], 'Brinjel sans espèce');

		$screen = $this->readScreen($this->preview($this->getCsv(['species' => 'Espèce inconnue du test'] + $known)));

		$this->assertEquals([['Série Espèce inconnue du test'], ['Espèce inconnue du test']], [$screen['titles'], array_column($screen['cells'], 'species')], 'une espèce inconnue garde son nom');

	}

	/** 0,05 kg par mètre de planche de 80 cm et d'allée de 40 cm font 0,0417 kg / m², écrits 0,04. */
	public function testBrinjelSmallYieldIsNotWrittenZero(): void {

		$this->createSpecies();

		foreach(['0.05' => 0.04, '0.01' => 0.01, '0.33' => 0.28] as $yield => $expected) {

			$this->assertImported($this->getBrinjel(['yield_per_bed_meter' => $yield]));
			$this->assertEquals($expected, $this->getCultivationImported()['yieldExpected'] ?? NULL, $yield.' kg par mètre, au mètre carré');

			$this->seriesLast = $this->getSeriesImported()->first()['id'];

		}

	}

	/** Deux graphies d'une espèce sont la même espèce : refusées à l'aperçu dans une série, elles n'arrêtent pas la confirmation. */
	public function testSpeciesSpellingsInOneSeriesAreRefusedInThePreview(): void {

		$this->createSpecies();

		$cases = [
			'la casse diffère' => 'épinard du test d\'import',
			'l\'accent diffère' => 'Epinard du test d\'import',
		];

		foreach($cases as $case => $spelling) {

			$data = $this->preview($this->getCsvLines(['series_id' => '1', 'species' => self::SPECIES], ['series_id' => '1', 'species' => $spelling]));

			$this->assertEquals([['speciesDuplicate'], ['speciesDuplicate']], $this->getLineErrors($data), $case.' : les deux lignes sont refusées');
			$this->assertEquals([$this->getPageUrl(), 0], [$this->confirm(), $this->countSeries()], $case.' : rien n\'est importé');

		}

		$this->assertImported($this->getCsvLines(['series_id' => '1', 'species' => self::SPECIES], ['series_id' => '2', 'species' => 'épinard du test d\'import']));
		$this->assertEquals(2, $this->countSeries(), 'la même espèce dans deux séries entre');

	}

	/** Une date illisible se montre telle quelle, et n'a que l'erreur de son format : elle ne se compare à aucune autre. */
	public function testUnreadableDateIsShownAsWritten(): void {

		$this->createSpecies();

		$cases = [
			['31/06/2026', '31/04/2026', ['firstHarvestDateFormat', 'lastHarvestDateFormat'], '31/06/2026 → 31/04/2026'],
			['juin', 'juin', ['firstHarvestDateFormat', 'lastHarvestDateFormat'], 'juin'],
			['juin', '2026-07-03', ['firstHarvestDateFormat'], 'juin → 03/07/2026'],
			['', '2026-07-03', ['harvestDateNull'], '? → 03/07/2026'],
			['2026-07-03', '2026-06-25', ['harvestDateConsistency'], '03/07/2026 → 25/06/2026'],
		];

		foreach($cases as [$first, $last, $errors, $harvest]) {

			$data = $this->preview($this->getCsv(['first_harvest_date' => $first, 'last_harvest_date' => $last]));

			$this->assertEquals([$errors], $this->getLineErrors($data), 'les erreurs d\'une récolte du « '.$first.' » au « '.$last.' »');
			$this->assertEquals([$harvest."\nUnité de récolte kg"], array_column($this->readScreen($data)['cells'], 'harvest'), 'la récolte affichée');

		}

		$data = $this->preview($this->getCsv(['sowing_date' => 'mars']));

		$this->assertEquals([['sowingDateFormat']], $this->getLineErrors($data), 'un semis direct illisible');
		$this->assertEquals(['mars'], array_column($this->readScreen($data)['cells'], 'sowing'), 'le semis direct affiché');

		$data = $this->preview($this->getCsv(['planting_type' => 'young-plant', 'sowing_date' => 'mars', 'planting_date' => '31/04/2026']));
		$cells = $this->readScreen($data)['cells'];

		$this->assertEquals([['sowingDateFormat', 'plantingDateFormat']], $this->getLineErrors($data), 'un plant aux dates illisibles');
		$this->assertEquals([['mars'], ['31/04/2026']], [array_column($cells, 'sowing'), array_column($cells, 'planting')], 'le semis en pépinière et la plantation affichés');

	}

	/** La valeur illisible vient du fichier : elle se lit, elle ne s'interprète pas. */
	public function testUnreadableDateIsEscaped(): void {

		$this->createSpecies();

		$screen = $this->readScreen($this->preview($this->getCsv(['sowing_date' => '<b>x</b>'])));

		$this->assertEquals(['<b>x</b>'], array_column($screen['cells'], 'sowing'), 'les balises du fichier sont du texte');

	}

	/** Brinjel ne donne pas la saison : elle se lit sur la première date lisible, récolte, plantation puis semis. */
	public function testBrinjelSeasonIgnoresAnUnreadableDate(): void {

		$this->createSpecies();
		$this->setClock('2026-03-01 10:00:00');

		$cases = [
			'un semis illisible seul, l\'année en cours' => [['sowing_date' => '15 mars 2026', 'first_harvest_date' => '', 'last_harvest_date' => ''], 2026, ['sowingDateFormat']],
			'une récolte illisible, le semis' => [['sowing_date' => '2025-03-02', 'first_harvest_date' => 'juin', 'last_harvest_date' => 'juillet'], 2025, ['firstHarvestDateFormat', 'lastHarvestDateFormat']],
			'une récolte lisible, avant le semis' => [['sowing_date' => '2025-10-01', 'first_harvest_date' => '2026-04-03', 'last_harvest_date' => '2026-04-23'], 2026, []],
			'une plantation l\'année après le semis, sans récolte' => [['planting_type' => 'transplant_raised', 'sowing_date' => '2025-10-01', 'planting_date' => '2026-03-15', 'first_harvest_date' => '', 'last_harvest_date' => ''], 2026, []],
		];

		foreach($cases as $case => [$values, $season, $errors]) {

			$data = $this->preview($this->getBrinjel($values));

			$this->assertEquals([(string)$season], array_column($this->readScreen($data)['cells'], 'season'), $case.' : la saison');
			$this->assertEquals([], $data['errorsGlobal']['seasons'] ?? NULL, $case.' : aucune saison n\'est dite inconnue');
			$this->assertEquals([$errors], $this->getLineErrors($data), $case.' : les erreurs de la ligne');

		}

	}

	/** `true`, `TRUE` et `VRAI` mettent la culture sous abri et clôturent sa série, chaque colonne pour elle-même. */
	public function testBrinjelReadsTheBooleansOfASpreadsheet(): void {

		$this->createSpecies();

		$cases = [
			['true', 'true', Series::GREENHOUSE, Series::CLOSED],
			['TRUE', 'TRUE', Series::GREENHOUSE, Series::CLOSED],
			['VRAI', 'VRAI', Series::GREENHOUSE, Series::CLOSED],
			['false', 'false', Series::OPEN_FIELD, Series::OPEN],
			['FAUX', 'FAUX', Series::OPEN_FIELD, Series::OPEN],
			['', '', Series::OPEN_FIELD, Series::OPEN],
			['VRAI', 'FAUX', Series::GREENHOUSE, Series::OPEN],
			['FAUX', 'VRAI', Series::OPEN_FIELD, Series::CLOSED],
		];

		foreach($cases as [$greenhouse, $finished, $mode, $status]) {

			$this->assertImported($this->getBrinjel(['in_greenhouse' => $greenhouse, 'finished' => $finished]));

			$cSeries = $this->getSeriesImported();

			$this->assertEquals([[$mode, $status]], array_values($cSeries->makeArray(fn(Series $eSeries) => [$eSeries['mode'], $eSeries['status']])), 'le mode et l\'état d\'une série, in_greenhouse « '.$greenhouse.' » et finished « '.$finished.' »');

			$this->seriesLast = $cSeries->first()['id'];

		}

	}

	/** Les nombres de l'aperçu s'écrivent à la virgule, et un nombre rond sans décimale. */
	public function testNumbersOfThePreviewAreWrittenWithAComma(): void {

		$this->createSpecies();

		$block = ['use' => 'block', 'block_area' => '1200'];

		$cases = [
			'surface, espacements' => [
				$this->getCsv($block + ['block_spacing_rows' => '37,5', 'block_spacing_plants' => '12,5', 'yield_expected_area' => '3,5']),
				'Attendu 3,5 kg / m²', "37,5 cm entre rangs\n12,5 cm sur le rang"
			],
			'surface, densité' => [$this->getCsv($block + ['block_density' => '12,5']), 'Unité de récolte kg', '12,5 / m²'],
			'planches, densité' => [$this->getCsv(['bed_density' => '12,5']), 'Unité de récolte kg', '12,5 / m²'],
			'Brinjel' => [$this->getBrinjel(['spacing_plants' => '12.5', 'yield_per_bed_meter' => '0.05']), "03/06/2026 → 23/06/2026\nAttendu 0,05 kg / mL", '12,5 cm sur le rang'],
			'Brinjel, nombres ronds' => [$this->getBrinjel(['spacing_plants' => '30', 'yield_per_bed_meter' => '4']), "03/06/2026 → 23/06/2026\nAttendu 4 kg / mL", '30 cm sur le rang'],
		];

		foreach($cases as $case => [$csv, $harvest, $spacing]) {

			$cells = $this->readScreen($this->preview($csv))['cells'];

			$this->assertEquals([[$harvest], [$spacing]], [array_column($cells, 'harvest'), array_column($cells, 'spacing')], $case);

		}

	}

	/** 30 m à 4 kg par mètre et 15 m à 2 font 150 kg sur 45 m, soit 3,33 kg / mL et 2,78 kg / m². */
	public function testBrinjelYieldOfBedsIsAveragedByLength(): void {

		$this->createSpecies();

		$long = ['length' => '30', 'yield_per_bed_meter' => '4'];
		$short = ['length' => '15', 'yield_per_bed_meter' => '2'];

		foreach(['la longue puis la courte' => [$long, $short], 'la courte puis la longue' => [$short, $long]] as $case => $lines) {

			$csv = $this->getBrinjelLines(...$lines);

			$this->assertEquals(["03/06/2026 → 23/06/2026\nAttendu 3,33 kg / mL"], array_column($this->readScreen($this->preview($csv))['cells'], 'harvest'), $case.' : le rendement de l\'aperçu');

			$this->assertImported($csv);
			$this->assertEquals([[45, 2.78]], $this->getYields(), $case.' : la longueur et le rendement de la série');

		}

	}

	/** Une planche sans rendement n'entre pas dans la moyenne, ni par sa valeur ni par sa longueur. */
	public function testBrinjelBedWithoutYieldIsLeftOutOfTheAverage(): void {

		$this->createSpecies();

		$known = ['length' => '30', 'yield_per_bed_meter' => '4'];

		$cases = [
			'un rendement vide en second' => [$known, ['length' => '15', 'yield_per_bed_meter' => '']],
			'un rendement vide en premier' => [['length' => '15', 'yield_per_bed_meter' => ''], $known],
			'un rendement nul en second' => [$known, ['length' => '15', 'yield_per_bed_meter' => '0']],
			'un rendement nul en premier' => [['length' => '15', 'yield_per_bed_meter' => '0'], $known],
		];

		foreach($cases as $case => $lines) {

			$csv = $this->getBrinjelLines(...$lines);

			$this->assertEquals(["03/06/2026 → 23/06/2026\nAttendu 4 kg / mL"], array_column($this->readScreen($this->preview($csv))['cells'], 'harvest'), $case.' : le rendement de l\'aperçu');

			$this->assertImported($csv);
			$this->assertEquals([[45, 3.33]], $this->getYields(), $case.' : la longueur et le rendement de la série');

		}

		$csv = $this->getBrinjelLines(['length' => '30', 'yield_per_bed_meter' => ''], ['length' => '15', 'yield_per_bed_meter' => '0']);

		$this->assertEquals(["03/06/2026 → 23/06/2026\nUnité de récolte kg"], array_column($this->readScreen($this->preview($csv))['cells'], 'harvest'), 'aucun rendement : l\'aperçu n\'en annonce pas');

		$this->assertImported($csv);
		$this->assertEquals([[45, NULL]], $this->getYields(), 'aucun rendement écrit');

	}

	/** Un rendement négatif n'est pas moyenné : la série le garde, et la confirmation la refuse comme une planche seule. */
	public function testBrinjelNegativeYieldIsKeptAndRefused(): void {

		$this->createSpecies();

		$getBed = fn(string $length, string $yield) => ['length' => $length, 'yield_per_bed_meter' => $yield];

		$cases = [
			'la planche négative en premier' => [[$getBed('15', '-2'), $getBed('30', '4')], '-2'],
			'la planche négative en second' => [[$getBed('30', '4'), $getBed('15', '-2')], '-2'],
			'la planche négative la plus longue' => [[$getBed('30', '4'), $getBed('60', '-2')], '-2'],
			'deux négatives, la plus basse en second' => [[$getBed('15', '-1'), $getBed('15', '-3'), $getBed('30', '4')], '-3'],
			'deux négatives, la plus basse en premier' => [[$getBed('15', '-3'), $getBed('15', '-1'), $getBed('30', '4')], '-3'],
		];

		foreach($cases as $case => [$lines, $yield]) {

			$data = $this->preview($this->getBrinjelLines(...$lines));

			$this->assertEquals(["03/06/2026 → 23/06/2026\nAttendu ".$yield." kg / mL"], array_column($this->readScreen($data)['cells'], 'harvest'), $case.' : le rendement de l\'aperçu');

			$thrown = $this->replay('doCreateCultivations');

			$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Cultivation::yieldExpected.check'), $case.' : le rendement est refusé, lu : '.$this->describeThrown($thrown));
			$this->assertEquals(0, $this->countSeries(), $case.' : aucune série écrite');

		}

	}

	/** Deux variétés gardent leurs parts, et leur série la moyenne des deux planches. */
	public function testBrinjelYieldIsAveragedAcrossVarieties(): void {

		$this->createSpecies();

		$this->assertImported($this->getBrinjelLines(
			['variety' => 'Matador', 'length' => '30', 'yield_per_bed_meter' => '4'],
			['variety' => 'Géant d\'hiver', 'length' => '15', 'yield_per_bed_meter' => '2']
		));

		$parts = [];

		foreach(Slice::model()
			->select(['variety' => ['name'], 'partPercent'])
			->whereCultivation($this->getCultivationImported())
			->getCollection() as $eSlice) {
			$parts[$eSlice['variety']['name']] = $eSlice['partPercent'];
		}

		ksort($parts);

		$this->assertEquals(['Géant d\'hiver' => 33.0, 'Matador' => 67.0], $parts, 'les parts des variétés');
		$this->assertEquals([[45, 2.78]], $this->getYields(), 'la longueur et le rendement de la série');

	}

	/** Deux séries d'un fichier, leurs planches mêlées : 30 m à 4 et 15 m à 2 d'un côté, 20 m à 6 et 20 m à 8 de l'autre. */
	public function testBrinjelEachSeriesKeepsItsOwnAverage(): void {

		$this->createSpecies();

		$second = ['sowing_date' => '2026-03-09', 'length' => '20'];

		$csv = $this->getBrinjelLines(
			['length' => '30', 'yield_per_bed_meter' => '4'],
			$second + ['yield_per_bed_meter' => '6'],
			['length' => '15', 'yield_per_bed_meter' => '2'],
			$second + ['yield_per_bed_meter' => '8']
		);

		$this->assertEquals(
			["03/06/2026 → 23/06/2026\nAttendu 3,33 kg / mL", "03/06/2026 → 23/06/2026\nAttendu 7 kg / mL"],
			array_column($this->readScreen($this->preview($csv))['cells'], 'harvest'),
			'les rendements de l\'aperçu'
		);

		$this->assertImported($csv);
		$this->assertEquals([[45, 2.78], [40, 5.83]], $this->getYields(), 'la longueur et le rendement de chaque série');

	}

	/** Les quatre dates en jj/mm/aaaa : la semaine du semis, celle de la plantation et les semaines de récolte écrites. */
	public function testFrenchDatesAreImported(): void {

		$this->createSpecies();

		$fields = ['sowing_date', 'planting_date', 'first_harvest_date', 'last_harvest_date'];

		$cases = [
			'barres obliques' => ['02/03/2026', '13/04/2026', '03/06/2026', '23/06/2026'],
			'points' => ['02.03.2026', '13.04.2026', '03.06.2026', '23.06.2026'],
			'tirets' => ['02-03-2026', '13-04-2026', '03-06-2026', '23-06-2026'],
			'sans zéro de tête' => ['2/3/2026', '13/4/2026', '3/6/2026', '23/6/2026'],
		];

		foreach($cases as $case => $dates) {

			$values = array_combine($fields, $dates);

			$files = [
				'Ouvretaferme' => $this->getCsv(['planting_type' => 'young-plant'] + $values),
				'Brinjel' => $this->getBrinjel(['planting_type' => 'transplant_raised'] + $values),
			];

			foreach($files as $format => $csv) {

				$this->assertImported($csv);

				$eCultivation = $this->getCultivationImported();

				$this->assertEquals([[ACTION_SEMIS_PEPINIERE, '2026-W10', []], [ACTION_PLANTATION, '2026-W16', []]], $this->getTasks($eCultivation), $format.', '.$case.' : les semaines du semis et de la plantation');

				$this->assertEquals(
					['2026-W23', '2026-W24', '2026-W25', '2026-W26'],
					$eCultivation->empty() ? NULL : Cultivation::model()->select(['harvestWeeksExpected'])->whereId($eCultivation['id'])->get()['harvestWeeksExpected'],
					$format.', '.$case.' : les semaines de récolte'
				);

				$this->seriesLast = $this->getSeriesImported()->first()['id'] ?? $this->seriesLast;

			}

		}

	}

	/** Le 03/04/2026 est le 3 avril, semaine 14, et pas le 4 mars. */
	public function testFrenchDateIsReadDayFirst(): void {

		$this->createSpecies();

		$this->assertImported($this->getCsv(['sowing_date' => '03/04/2026']));

		$this->assertEquals([[ACTION_SEMIS_DIRECT, '2026-W14', []]], $this->getTasks($this->getCultivationImported()), 'semé en avril');

	}

	/** Chacune des quatre dates, dans les deux formats : refusée sur sa ligne, et montrée comme le fichier l'écrit. */
	public function testMissingFrenchDateIsRefusedAsWritten(): void {

		$this->createSpecies();

		$valid = ['sowing_date' => '2026-03-02', 'planting_date' => '2026-04-13', 'first_harvest_date' => '2026-06-03', 'last_harvest_date' => '2026-06-23'];

		$cases = [
			'sowing_date' => ['sowingDateFormat', 'sowing', '31/02/2026'],
			'planting_date' => ['plantingDateFormat', 'planting', '31/02/2026'],
			'first_harvest_date' => ['firstHarvestDateFormat', 'harvest', "31/02/2026 → 23/06/2026\nUnité de récolte kg"],
			'last_harvest_date' => ['lastHarvestDateFormat', 'harvest', "03/06/2026 → 31/02/2026\nUnité de récolte kg"],
		];

		foreach($cases as $field => [$error, $cell, $shown]) {

			$values = [$field => '31/02/2026'] + $valid;

			$files = [
				'Ouvretaferme' => $this->getCsv(['planting_type' => 'young-plant'] + $values),
				'Brinjel' => $this->getBrinjel(['planting_type' => 'transplant_raised'] + $values),
			];

			foreach($files as $format => $csv) {

				$data = $this->preview($csv);

				$this->assertEquals([[$error]], $this->getLineErrors($data), $format.', '.$field.' : la ligne est refusée pour cette date seule');
				$this->assertEquals([$shown], array_column($this->readScreen($data)['cells'], $cell), $format.', '.$field.' : la date affichée');
				$this->assertEquals([$this->getPageUrl(), 0], [$this->confirm(), $this->countSeries()], $format.', '.$field.' : rien n\'est importé');

			}

		}

	}

}
?>
