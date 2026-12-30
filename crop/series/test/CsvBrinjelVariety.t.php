<?php
namespace series;

/**
 * L'import d'un plan Brinjel passe-t-il ses variétés ?
 *
 * Signalé le 15/09/2026 : l'import « bloque au niveau des variétés ». Deux causes, toutes deux
 * invisibles à l'analyse, qui annonçait « Vos données sont prêtes à être importées » puis
 * refusait la série entière à l'écriture.
 *
 * - Brinjel donne une longueur par variété, que la conversion ramène à un pourcentage de la
 *   série. Arrondi par défaut, un mètre sur deux cents tombait à 0 %, et `SliceLib::prepare()`
 *   lève `sequence\Crop::variety.partZero`. Une même variété sur plusieurs lignes ne cumulait
 *   pas non plus ses longueurs : seule la première comptait.
 * - Un nom de variété de plus de 50 caractères, que `Variety::build()` refuse
 *   (`sequence\Crop::variety.createName`).
 *
 * Signalé de nouveau le 16/09/2026 : une culture sans aucune variété recevait la variété
 * partagée « inconnue » sous la forme d'un élément là où l'écriture attend une valeur de champ
 * (`sequence\Crop::variety.notExists`).
 *
 * Signalé le 09/10/2026 : « Division by zero » à la conversion. Une longueur décimale de moins
 * d'un mètre (`0.5`, `0,5`, `0.0`) passait le test de chaîne non vide, puis la troncature
 * entière la ramenait à zéro : une série dont toutes les variétés étaient dans ce cas avait une
 * longueur totale nulle, par laquelle le calcul des parts divisait.
 *
 * Le plateau de semis (`container_name`) s'écrit aussi : un plateau inconnu de la structure retenait le fichier jusqu'à sa
 * création, puis l'import ne l'écrivait pas (2026-12-26).
 *
 * Une série sur planches est refusée sans largeur de planche par défaut (`Series::bedWidth.required`) :
 * chaque test pose la sienne, dans la transaction qui annule aussi les séries et les variétés que
 * l'import écrit.
 *
 * Lancement : dev/test package=series file=CsvBrinjelVariety
 */
class CsvBrinjelVarietyTest extends \dev\TransactionTest {

	/** La structure du décor qui possède l'espèce utilisée ci-dessous. */
	private const STRUCTURE = \structure\FixtureLib::F1;
	private const SPECIES = 'Carotte';
	private const BED_WIDTH = 75;

	private \user\User $eUserInitial;

	/** La configuration est mémoïsée pour le processus : le rollback ne la remet pas en état. */
	private ?int $bedWidthInitial;

	protected function getTransactionModel(): \ModuleModel {
		return Series::model();
	}

	// Les espèces vivent dans la base de la structure : elle se connecte avant la transaction, dans
	// laquelle une migration ne jouerait pas.
	public function init(): void {

		\structure\StructureLib::connectDatabase(\structure\StructureLib::getById(self::STRUCTURE), migrate: TRUE);

	}

	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		$eConfiguration = $this->getStructure()->conf(\map\Configuration::class);

		$this->bedWidthInitial = $eConfiguration['defaultBedWidth'];

		$eConfiguration['defaultBedWidth'] = self::BED_WIDTH;

		// Sans build() : la largeur est une constante du test, prise dans les bornes du schéma, et
		// aucun formulaire n'est éprouvé ici.
		\map\ConfigurationLib::update($eConfiguration, ['defaultBedWidth']);

	}

	public function tearDown(): void {

		parent::tearDown();

		$this->getStructure()->conf(\map\Configuration::class)['defaultBedWidth'] = $this->bedWidthInitial;

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\Cache::redis()->delete('import-cultivations-'.self::STRUCTURE);

	}

	private function getStructure(): \structure\Structure {

		return \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

	}

	/**
	 * Un export Brinjel d'une seule série : une ligne par planche, `[variété, longueur]`.
	 */
	private function getCsv(array $beds): array {

		$season = date('Y');

		$csv = [
			['crop', 'variety', 'length', 'rows', 'spacing_plants', 'planting_type', 'in_greenhouse', 'unit', 'sowing_date', 'planting_date', 'first_harvest_date', 'last_harvest_date', 'finished']
		];

		foreach($beds as [$variety, $length]) {
			$csv[] = [self::SPECIES, $variety, (string)$length, '4', '5', 'direct_seeded', 'false', 'kg', $season.'-03-10', '', $season.'-06-10', $season.'-07-10', 'false'];
		}

		return $csv;

	}

	/** L'export d'une série semée en pépinière dans le plateau `$container`, sous le nom de série `$name`. */
	private function getImportContainer(string $container, string $name): array {

		$csv = $this->getCsv([['', 160]]);
		$csv[0][] = 'container_name';
		$csv[1][] = $container;
		$csv[1][array_search('planting_type', $csv[0])] = 'transplant_raised';
		$csv[1][array_search('planting_date', $csv[0])] = date('Y').'-04-20';

		$import = array_values(CsvLib::convertFromBrinjel($csv));
		$import[0]['series']['name'] = $name;

		return $import;

	}

	/** Un plateau créé comme par sa page. */
	private function createTray(\structure\Structure $eStructure, string $name): \work\Tool {

		$eTool = \work\ToolLib::getNewTool($eStructure, 'tray');

		$fw = new \FailWatch();

		$eTool->build(\work\ToolLib::getPropertiesCreate(), [
			'name' => $name,
			'action' => $eTool['action']['id'],
			'routineName' => 'tray',
			'routineValue' => ['value' => '104'],
		], new \PropertyList('create'));

		\work\ToolLib::create($eTool);

		$this->assertEquals([], array_column($fw->get(), 1), 'le plateau « '.$name.' » se crée');

		return $eTool;

	}

	/** Le matériel de chaque intervention écrite pour la série `$name`, par étape. */
	private function getToolsWritten(\structure\Structure $eStructure, string $name): array {

		$eSeries = Series::model()
			->select(['id'])
			->whereStructure($eStructure)
			->whereName($name)
			->get();

		$cTask = Task::model()
			->select(['action' => ['fqn'], 'tools'])
			->whereSeries($eSeries)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$tools = [];

		foreach($cTask as $eTask) {
			$tools[$eTask['action']['fqn']][] = $eTask['tools'];
		}

		return $tools;

	}

	private function getParts(array $import): array {

		$varieties = array_values($import)[0]['cultivations'][0]['varieties'];

		return array_combine(array_column($varieties, 'variety'), array_column($varieties, 'part'));

	}

	private function connectAdmin(\structure\Structure $eStructure): void {

		$eMember = \structure\Member::model()
			->select(['user', 'role' => ['admin']])
			->whereStructure($eStructure)
			->whereStatus(\structure\Member::IN)
			->getCollection()
			->find(fn($eMember) => $eMember['role']->notEmpty() and $eMember['role']['admin'])
			->first();

		\user\ConnectionLib::setOnline(\user\UserLib::getById($eMember['user'], \user\User::getSelection()));

	}

	private function analyze(array $import): array {

		\Cache::redis()->set('import-cultivations-'.self::STRUCTURE, array_values($import));

		return CsvLib::getCultivations($this->getStructure());

	}

	public function testSmallVarietyKeepsAPart(): void {

		$parts = $this->getParts(CsvLib::convertFromBrinjel($this->getCsv([
			['Nantaise', 160],
			['Touchon', 39],
			['Jaune du Doubs', 1],
		])));

		$this->assertEquals(['Nantaise' => 80, 'Touchon' => 19, 'Jaune du Doubs' => 1], $parts, 'un mètre sur deux cents garde 1 %, le reste va à la plus grande part');

	}

	public function testRepeatedVarietyAddsItsLengths(): void {

		$parts = $this->getParts(CsvLib::convertFromBrinjel($this->getCsv([
			['Nantaise', 50],
			['Touchon', 25],
			['Touchon', 25],
		])));

		$this->assertEquals(['Nantaise' => 50, 'Touchon' => 50], $parts, 'une variété sur deux planches cumule ses deux longueurs');

	}

	public function testSubMeterLengthsKeepAPart(): void {

		$parts = $this->getParts(CsvLib::convertFromBrinjel($this->getCsv([
			['Nantaise', '0.0'],
			['Touchon', '0,5'],
		])));

		$this->assertEquals(['Nantaise' => 50, 'Touchon' => 50], $parts, "des longueurs de moins d'un mètre comptent un mètre, comme une longueur absente");

	}

	public function testDecimalLengthIsRounded(): void {

		$parts = $this->getParts(CsvLib::convertFromBrinjel($this->getCsv([
			['Nantaise', '74,6'],
			['Touchon', '24.6'],
		])));

		$this->assertEquals(['Nantaise' => 75, 'Touchon' => 25], $parts, 'une longueur décimale se lit avec sa virgule et s\'arrondit');

	}

	public function testAnalysisRefusesZeroPart(): void {

		$import = CsvLib::convertFromBrinjel($this->getCsv([['Nantaise', 99], ['Touchon', 1]]));
		$import = array_values($import);
		$import[0]['cultivations'][0]['varieties'][0]['part'] = 100;
		$import[0]['cultivations'][0]['varieties'][1]['part'] = 0;

		$result = $this->analyze($import);

		$this->assertTrue(in_array('varietyPartZero', $result['import'][0]['cultivations'][0]['errors']), "une part nulle est signalée à l'analyse : ".implode(', ', $result['import'][0]['cultivations'][0]['errors']));

	}

	public function testAnalysisRefusesLongVarietyName(): void {

		$name = str_repeat('Touchon ', 7);

		$result = $this->analyze(CsvLib::convertFromBrinjel($this->getCsv([['Nantaise', 50], [$name, 50]])));

		$this->assertTrue(in_array('varietyName', $result['import'][0]['cultivations'][0]['errors']), "un nom trop long est signalé à l'analyse : ".implode(', ', $result['import'][0]['cultivations'][0]['errors']));
		$this->assertFalse(in_array($name, $result['infoGlobal']['varieties']), "il n'est plus annoncé comme une variété à créer");

	}

	/**
	 * La taille d'un plateau absent de la ferme s'affiche en nombre de trous à l'analyse (`CsvUi::getImportCultivations()`) :
	 * un texte n'en est pas une.
	 */
	public function testAContainerSizeInWordsIsNotANumberOfCells(): void {

		foreach(['104' => 104, 'plaque 72' => NULL, '' => NULL] as $size => $expected) {

			$csv = $this->getCsv([['Nantaise', 50]]);
			$csv[0][] = 'container_name';
			$csv[0][] = 'container_size';
			$csv[1][] = 'zzPlaque du test';
			$csv[1][] = (string)$size;

			$this->assertEquals($expected, array_values(CsvLib::convertFromBrinjel($csv))[0]['cultivations'][0]['young_plants_tray_size'], 'une taille écrite « '.$size.' »');

		}

	}

	public function testAnalysisRefusesADensityWithASpacing(): void {

		foreach(['block_spacing_rows', 'block_spacing_plants', NULL] as $spacing) {

			$line = ['season' => date('Y'), 'series_name' => 'zzPlan', 'place' => 'open-field', 'use' => 'block', 'species' => self::SPECIES, 'harvest_unit' => 'kg', 'block_area' => '20', 'block_density' => '8'];

			if($spacing !== NULL) {
				$line[$spacing] = '30';
			}

			$errors = $this->analyze(CsvLib::convertFromOtf([array_keys($line), array_values($line)]))['import'][0]['cultivations'][0]['errors'];

			$this->assertEquals($spacing !== NULL, in_array('blockSpacing', $errors), 'une densité avec '.($spacing ?? 'rien d\'autre').' : '.implode(', ', $errors));

		}

	}

	/** Un export Brinjel n'a pas de saison, la sienne est l'année où commence sa récolte : la fin seule peut s'en éloigner. */
	public function testAnalysisRefusesAHarvestFarFromItsSeason(): void {

		$season = (int)date('Y');

		foreach([($season + 1).'-07-10' => FALSE, ($season + 3).'-07-10' => TRUE, '9999-12-31' => TRUE] as $date => $refused) {

			$csv = $this->getCsv([['Nantaise', 50]]);
			$csv[1][array_search('last_harvest_date', $csv[0])] = $date;

			$errors = $this->analyze(CsvLib::convertFromBrinjel($csv))['import'][0]['cultivations'][0]['errors'];

			$this->assertEquals($refused, in_array('harvestDateSeason', $errors), 'une récolte jusqu\'au '.$date.' : '.implode(', ', $errors));

		}

	}

	/**
	 * Le chemin du produit jusqu'à l'écriture : l'analyse passe, l'import crée la série et ses
	 * variétés neuves, la plus petite comprise.
	 */
	public function testImportCreatesSmallVariety(): void {

		$eStructure = $this->getStructure();

		$this->connectAdmin($eStructure);

		$suffix = uniqid();
		$name = 'Petite variété '.$suffix;

		$import = CsvLib::convertFromBrinjel($this->getCsv([
			['Nantaise '.$suffix, 160],
			['Touchon '.$suffix, 39],
			['Jaune '.$suffix, 1],
		]));
		$import = array_values($import);
		$import[0]['series']['name'] = $name;

		$result = $this->analyze($import);

		$this->assertEquals(0, $result['errorsCount'], "l'analyse ne trouve rien à redire");

		$fw = new \FailWatch();

		CsvLib::importCultivations($eStructure, $result['import']);

		$this->assertTrue($fw->ok(), "l'import passe : ".$fw->getLast());

		$this->assertEquals(1, \plant\Variety::model()
			->whereStructure($eStructure)
			->whereName('Jaune '.$suffix)
			->count(), "la variété d'un mètre est créée");

	}

	/** Une variété neuve porte les mots de son nom, comme celle d'un écran. */
	public function testImportGivesTheWordsOfTheName(): void {

		$eStructure = $this->getStructure();

		$this->connectAdmin($eStructure);

		$ePlant = \plant\Plant::model()
			->select(['id', 'reference' => ['tagsAccepted']])
			->whereStructure($eStructure)
			->whereName(self::SPECIES)
			->get();

		$ePlantTag = \reference\PlantTag::model()
			->select(['id'])
			->whereFqn('rouge')
			->get();

		if($this->assertDecorPresent($ePlant->notEmpty() and $ePlant['reference']->notEmpty() and $ePlantTag->notEmpty(), 'la carotte du décor vient du référentiel, qui a le mot « rouge »') === FALSE) {
			return;
		}

		\reference\Plant::model()->whereId($ePlant['reference'])->update(['tagsAccepted' => [$ePlantTag['id']]]);

		// Un nombre à deux chiffres ne dit rien de la variété : il rend le nom unique
		$name = 'Rouge '.random_int(1000000, 9999999);

		$import = array_values(CsvLib::convertFromBrinjel($this->getCsv([[$name, 160]])));
		$import[0]['series']['name'] = $name;

		$result = $this->analyze($import);

		$this->assertEquals(0, $result['errorsCount'], "l'analyse ne trouve rien à redire");

		CsvLib::importCultivations($eStructure, $result['import']);

		$this->assertEquals([[$ePlantTag['id']]], \plant\Variety::model()
			->select(['id', 'tags'])
			->whereStructure($eStructure)
			->whereName($name)
			->getCollection()
			->getColumn('tags'), 'la variété créée et ses mots');

	}

	/**
	 * Brinjel laisse la colonne `variety` vide quand la planche n'en porte aucune : l'import pose
	 * alors la variété partagée « inconnue ».
	 */
	public function testImportWithoutVarietyUsesUnknown(): void {

		$eStructure = $this->getStructure();

		$this->connectAdmin($eStructure);

		$name = 'Sans variété '.uniqid();

		$import = CsvLib::convertFromBrinjel($this->getCsv([['', 160]]));
		$import = array_values($import);
		$import[0]['series']['name'] = $name;

		$result = $this->analyze($import);

		$this->assertEquals(0, $result['errorsCount'], "l'analyse ne trouve rien à redire");

		$fw = new \FailWatch();

		CsvLib::importCultivations($eStructure, $result['import']);

		$this->assertTrue($fw->ok(), "l'import passe : ".$fw->getLast());

		$eSeries = Series::model()
			->select(['id'])
			->whereStructure($eStructure)
			->whereName($name)
			->get();

		$this->assertTrue($eSeries->notEmpty(), 'la série est écrite');

		$eSlice = Slice::model()
			->select(['variety'])
			->whereSeries($eSeries)
			->get();

		$this->assertTrue($eSlice->notEmpty(), 'la culture porte une variété');
		$this->assertEquals(\plant\PlantSetting::VARIETY_UNKNOWN, $eSlice['variety']['id'], 'et cette variété est la variété inconnue');

	}

	/** Le plateau du fichier est écrit sur le semis en pépinière, et sur lui seul. */
	public function testImportWritesTheContainer(): void {

		$eStructure = $this->getStructure();

		$this->connectAdmin($eStructure);

		$suffix = uniqid();
		$eTool = $this->createTray($eStructure, 'zzPlaque '.$suffix);

		$result = $this->analyze($this->getImportContainer('zzPlaque '.$suffix, 'Au plateau '.$suffix));

		$this->assertEquals(0, $result['errorsCount'], "l'analyse ne trouve rien à redire");

		$fw = new \FailWatch();

		CsvLib::importCultivations($eStructure, $result['import']);

		$this->assertEquals([], array_column($fw->get(), 1), "l'import passe");
		$this->assertEquals([ACTION_SEMIS_PEPINIERE => [[$eTool['id']]], ACTION_PLANTATION => [[]]], $this->getToolsWritten($eStructure, 'Au plateau '.$suffix));

	}

	/**
	 * Un plateau supprimé après avoir servi reste en base. Le fichier qui le nomme attend un plateau, comme pour un nom
	 * inconnu, et la personne peut le recréer sous le même nom : c'est lui qui s'écrit.
	 */
	public function testADeletedContainerIsCreatedAgain(): void {

		$eStructure = $this->getStructure();

		$this->connectAdmin($eStructure);

		$suffix = uniqid();
		$name = 'zzPlaque '.$suffix;
		$eToolDeleted = $this->createTray($eStructure, $name);

		CsvLib::importCultivations($eStructure, $this->analyze($this->getImportContainer($name, 'Avant '.$suffix))['import']);

		\work\ToolLib::delete($eToolDeleted);

		$this->assertEquals(\work\Tool::DELETED, \work\Tool::model()->select('status')->whereId($eToolDeleted['id'])->get()['status'] ?? NULL, 'un plateau qui a servi reste en base, supprimé');

		$import = $this->getImportContainer($name, 'Après '.$suffix);

		$this->assertEquals([$name], $this->analyze($import)['errorsGlobal']['tools'], "l'analyse demande le plateau supprimé");

		$eTool = $this->createTray($eStructure, $name);
		$result = $this->analyze($import);

		$this->assertEquals(0, $result['errorsCount'], "l'analyse ne trouve plus rien à redire");

		CsvLib::importCultivations($eStructure, $result['import']);

		$this->assertEquals([ACTION_SEMIS_PEPINIERE => [[$eTool['id']]], ACTION_PLANTATION => [[]]], $this->getToolsWritten($eStructure, 'Après '.$suffix), 'le plateau recréé');

	}

}
?>
