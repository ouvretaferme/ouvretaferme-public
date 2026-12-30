<?php
namespace toolbox;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les cartes de la pluie et de l'eau à l'accueil des outils, au téléphone : une ligne par pluviomètre et par compteur dès
 * qu'il y en a deux, qui dit son année et son dernier relevé, et où se saisit le suivant. Qui consulte les lit sans saisie.
 *
 * Chaque saisie est postée comme la ligne la porte, champs cachés compris, et relue en base. Le geste qui la déplie et ce
 * que la page garde d'une saisie sont à `PhoneToolsEntry`. Le rendu à 360 px se juge dans Chrome.
 *
 * Isolation : une transaction par méthode, annulée par `TransactionTest`, sur F1 du décor, dont le rôle est celui qu'écrit
 * `connectAs()`. Le décor ne passe pas par `build()` : il veut exactement ces dates et ces valeurs, dont les refus sont
 * éprouvés par `Rain` et `WaterReading`, et des parcelles dont seul le nom se lit. L'heure est figée au 2 octobre 2026.
 *
 * Lancement : dev/test package=toolbox file=PhoneTools
 */
class PhoneToolsTest extends \dev\TransactionTest {

	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	private \structure\Structure $eStructure;
	private \user\User $eUserInitial;
	private array $cMemberOnlineInitial;

	protected function getTransactionModel(): \ModuleModel {
		return Rain::model();
	}

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();
		$this->eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		// Un DDL validerait la transaction du cas : la base se migre avant elle
		\structure\FixtureLib::connect($this->eStructure, migrate: TRUE);

	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-10-02 10:00:00');
		$this->connectAs(\structure\Role::FULL);

		// La structure ne porte que les pluviomètres et les compteurs du cas
		Gauge::model()->whereStructure($this->eStructure)->update(['status' => Gauge::INACTIVE]);
		WaterMeter::model()->whereStructure($this->eStructure)->update(['status' => WaterMeter::INACTIVE]);

	}

	/** Le cache des membres est une propriété de processus : la transaction ne l'annule pas. */
	public function finalize(): void {
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);
	}

	/** L'année, et non les trente derniers jours ; et la pluie postée depuis une ligne tombe dans son pluviomètre. */
	public function testAGaugeSaysItsYearAndTakesItsRain(): void {

		[$eGaugeFarm, $eGaugeZone, $eGaugeEmpty] = $this->createGauges();

		$rows = $this->getRows('rain:doCreate');

		$this->assertEquals([
			$eGaugeFarm['id'] => ['La ferme', '1 046,5 mm', '30 septembre', '12 mm en 30 jours'],
			$eGaugeZone['id'] => ['Parcelle zz Serre', '7 mm', '1er août', '0 mm en 30 jours'],
			$eGaugeEmpty['id'] => ['Parcelle zz Grand champ', '', 'pas encore de relevé', ''],
		], array_map(fn(array $row) => $row['values'], $rows), 'chaque ligne dit l\'année et le dernier relevé de son pluviomètre');

		$this->assertEquals([$eGaugeFarm['id'], $eGaugeZone['id'], $eGaugeEmpty['id']], array_map(fn(array $row) => (int)$row['input']['gauge'], array_values($rows)), 'et porte la saisie du sien');

		$this->replayPost('toolbox/rain:doCreate', ['rain' => '3.5'] + $rows[$eGaugeZone['id']]['input']);

		$this->assertEquals([0.0, 3.5, 0.0], array_map(fn(Gauge $eGauge) => (float)RainLib::getDay($eGauge, '2026-10-02'), [$eGaugeFarm, $eGaugeZone, $eGaugeEmpty]), 'la pluie du jour postée depuis la deuxième ligne n\'entre que dans son pluviomètre');

	}

	/** Ce que son compteur a consommé dans l'année, et non sa valeur ; et le relevé posté depuis une ligne tombe dans son compteur. */
	public function testAMeterSaysItsYearAndTakesItsReading(): void {

		[$eWaterMeterWell, $eWaterMeterNetwork, $eWaterMeterEmpty] = $this->createWaterMeters();

		$rows = $this->getRows('waterReading:doCreate');

		$this->assertEquals([
			$eWaterMeterWell['id'] => ['zz Forage', '1 240 m³', '1er septembre', ''],
			$eWaterMeterNetwork['id'] => ['zz Réseau', '16 m³', '30 septembre', ''],
			$eWaterMeterEmpty['id'] => ['zz Puits', '', 'pas encore de relevé', ''],
		], array_map(fn(array $row) => $row['values'], $rows), 'chaque ligne dit ce que son compteur a consommé dans l\'année et son dernier relevé');

		$this->replayPost('toolbox/waterReading:doCreate', ['value' => '320'] + $rows[$eWaterMeterNetwork['id']]['input']);

		$count = fn(WaterMeter $eWaterMeter) => WaterReading::model()->whereMeter($eWaterMeter)->whereDate('2026-10-02')->getColumn('value');

		$this->assertEquals([[], [320.0], []], [$count($eWaterMeterWell), $count($eWaterMeterNetwork), $count($eWaterMeterEmpty)], 'le relevé posté depuis la deuxième ligne n\'entre que dans son compteur');

	}

	/** Une ligne sans geste de saisie mène quand même quelque part : aux relevés du pluviomètre ou du compteur qu'elle nomme. */
	public function testWhoReadsGoesToTheReadings(): void {

		$gauges = $this->createGauges();
		$waterMeters = $this->createWaterMeters();

		$url = '/ferme/'.self::STRUCTURE.'/outils/';

		$expected = array_merge(
			array_map(fn(Gauge $eGauge) => $url.'pluviometrie?gauge='.$eGauge['id'], $gauges),
			array_map(fn(WaterMeter $eWaterMeter) => $url.'eau?meter='.$eWaterMeter['id'], $waterMeters)
		);

		$getLinks = fn(\Dom\HTMLDocument $document) => array_map(fn(\Dom\Element $row) => array_values(array_unique(array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a[href]'))))), iterator_to_array($document->querySelectorAll('.util-table-row')));

		$document = $this->getPhoneDocument($this->getList());

		$this->assertEquals(6, $document->querySelectorAll('.util-table-row form')->length, 'qui saisit a une saisie par ligne');
		$this->assertEquals(array_map(fn(string $href) => [$href], $expected), $getLinks($document), 'et y ouvre aussi les relevés');

		$this->connectAs(\structure\Role::DENIED);

		$html = $this->getList();

		$this->assertEquals(0, $this->getServedDocument($html)->querySelectorAll('.util-table-row form')->length, 'qui consulte n\'en a aucune');
		$this->assertEquals(array_map(fn(string $href) => [$href], $expected), $getLinks($this->getPhoneDocument($html)), 'et chaque ligne n\'ouvre que les siens');

	}

	private function getList(): string {
		return new ToolUi()->getList($this->eStructure, [], RainLib::getGauges($this->eStructure), new \Collection(), EquipmentLib::getSummary($this->eStructure), WaterReadingLib::getSummary($this->eStructure));
	}

	/**
	 * Les lignes dont la saisie s'envoie à `$action`, par l'identifiant de leur pluviomètre ou de leur compteur : ce que le
	 * téléphone montre, et ce que leur formulaire poste sans rien toucher.
	 */
	private function getRows(string $action): array {

		$rows = [];

		foreach($this->getPhoneDocument($this->getList())->querySelectorAll('.util-table-row:has(form[data-ajax-form$="'.$action.'"])') as $row) {

			$form = $row->querySelector('form');
			$foot = $form->nextElementSibling;
			$input = [];

			foreach($form->querySelectorAll('input[name]') as $field) {
				$input[$field->getAttribute('name')] = $field->getAttribute('value') ?? '';
			}

			$values = array_map($this->getPhoneText(...), array_filter(iterator_to_array($row->children), fn(\Dom\Element $cell) => $cell->querySelector('form') === NULL and $cell->localName !== 'button'));

			// Un pluviomètre et un compteur sans relevé n'ont pas de cellule pour l'année
			if(count($values) === 2) {
				array_splice($values, 1, 0, ['']);
			}

			parse_str(parse_url($row->querySelector('a[href]')->getAttribute('href'), PHP_URL_QUERY), $query);

			$rows[(int)reset($query)] = ['values' => [...array_values($values), $this->getPhoneText($foot->querySelector('span'))], 'input' => $input];

		}

		return $rows;

	}

	/** @return Gauge[] Dans l'ordre de `RainLib::getGauges()` : celui de toute la ferme, celui d'une parcelle, et celui d'une autre, sans relevé. */
	private function createGauges(): array {

		return [
			$this->createGauge(new \map\Zone(), ['2026-02-01' => 1034.5, '2026-09-30' => 12.0, '2025-12-31' => 40.0]),
			$this->createGauge($this->createZone('zz Serre'), ['2026-08-01' => 7.0]),
			$this->createGauge($this->createZone('zz Grand champ'), []),
		];

	}

	private function createZone(string $name): \map\Zone {

		$eZone = new \map\Zone(['structure' => $this->eStructure, 'name' => $name, 'area' => 10000, 'coordinates' => NULL, 'seasonFirst' => NULL, 'seasonLast' => NULL]);
		\map\ZoneLib::create($eZone);

		return $eZone;

	}

	private function createGauge(\map\Zone $eZone, array $rains): Gauge {

		$eGauge = new Gauge(['structure' => $this->eStructure, 'zone' => $eZone]);
		GaugeLib::create($eGauge);

		foreach($rains as $date => $rain) {
			RainLib::create(new Rain(['structure' => $this->eStructure, 'gauge' => $eGauge, 'date' => $date, 'rain' => $rain]));
		}

		return $eGauge;

	}

	/** @return WaterMeter[] Deux compteurs relevés et un troisième sans relevé. */
	private function createWaterMeters(): array {

		return [
			$this->createWaterMeter('zz Forage', ['2026-01-01' => 100.0, '2026-09-01' => 1340.0]),
			$this->createWaterMeter('zz Réseau', ['2026-01-01' => 300.0, '2026-09-30' => 316.0]),
			$this->createWaterMeter('zz Puits', []),
		];

	}

	private function createWaterMeter(string $name, array $values): WaterMeter {

		$eWaterMeter = new WaterMeter(['structure' => $this->eStructure, 'name' => $name, 'digits' => 6]);
		WaterMeterLib::create($eWaterMeter);

		foreach($values as $date => $value) {
			WaterReadingLib::create(new WaterReading(['structure' => $this->eStructure, 'meter' => $eWaterMeter, 'date' => $date, 'value' => $value]));
		}

		return $eWaterMeter;

	}

	/** Un membre posé dans le cache des membres, sans ligne en base : son rôle est celui que le cas demande. */
	private function connectAs(string $planning): void {

		$eUser = new \user\User(['id' => ($planning === \structure\Role::FULL) ? 930011 : 930012]);
		\user\ConnectionLib::setOnline($eUser);

		self::getMemberCache()->setValue(NULL, [$eUser['id'] => new \Collection([
			self::STRUCTURE => new \structure\Member([
				'structure' => self::STRUCTURE,
				'role' => new \structure\Role(['admin' => FALSE, 'planning' => $planning, 'productionObserve' => TRUE]),
			]),
		])] + $this->cMemberOnlineInitial);

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>
