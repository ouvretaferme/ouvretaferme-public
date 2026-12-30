<?php
namespace toolbox;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les relevés de pluie, d'eau et de matériel au téléphone : un rang ouvre la correction de son relevé ou le menu de ses
 * gestes, et garde ce que le bureau montre sans redire ce que tous les rangs partagent.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sous le planning puis sous l'observateur, qui lit les mêmes
 * valeurs et n'a aucun geste. Le rendu à 360 px et les gestes se jugent dans Chrome.
 *
 * Isolation : une transaction par méthode, annulée par `TransactionTest`, sur F1 du décor, dont le rôle est celui qu'écrit
 * `connectAs()`. Aucun décor ne passe par `build()` : il veut exactement ces dates et ces valeurs, dont les refus sont éprouvés
 * par `Rain`, `WaterReading` et `Maintenance`. L'heure est figée au 2 octobre 2026.
 *
 * Lancement : dev/test package=toolbox file=PhoneReading
 */
class PhoneReadingTest extends \dev\TransactionTest {

	use \main\PhoneFixture;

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

	}

	/** Le cache des membres est une propriété de processus : la transaction ne l'annule pas. */
	public function finalize(): void {
		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);
	}

	/** Deux jours, deux quantités : la correction d'un relevé posée sur le rang de l'autre se lit dans la différence. */
	public function testARainReadingOpensItsCorrection(): void {

		$eGauge = $this->createGauge(['2026-09-28' => 4.5, '2026-09-30' => 12.0]);

		$render = fn() => new RainUi()->getOne($this->eStructure, $this->getGauge($eGauge));
		$ids = $this->getRainIds($eGauge);

		$getRows = fn(\Dom\HTMLDocument $document) => array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.rain-row-day')),
			str_contains($this->getPhoneText($row), '12 mm') ? '12 mm' : (str_contains($this->getPhoneText($row), '4,5 mm') ? '4,5 mm' : ''),
			$this->getAddresses($row),
		], iterator_to_array($document->querySelectorAll('.rain-row')));

		$url = fn(string $date) => '/toolbox/rain:update?structure='.self::STRUCTURE.'&id='.$ids[$date];

		$this->assertEquals([
			['30 septembre', '12 mm', [$url('2026-09-30')]],
			['28 septembre', '4,5 mm', [$url('2026-09-28')]],
		], $getRows($this->getPhoneDocument($render())), 'chaque rang garde son jour et ses mm, et n\'ouvre que la correction de ce jour');

		$this->connectAs(\structure\Role::DENIED);

		$this->assertEquals([
			['30 septembre', '12 mm', []],
			['28 septembre', '4,5 mm', []],
		], $getRows($this->getServedDocument($render())), 'l\'observateur lit les mêmes relevés, et aucun rang ne lui propose une correction');

	}

	/**
	 * La page et la carte de l'accueil demandent toutes les deux le pavé numérique, sans refuser une quantité négative : elle
	 * diminue un jour antérieur à l'année précédente, qui n'a plus de rang à toucher.
	 */
	public function testTheQuickEntryAsksForTheNumericPadAndStillRemovesRain(): void {

		$eGauge = $this->getGauge($this->createGauge(['2024-02-12' => 2.5, '2026-09-30' => 12.0]));

		$card = new ToolUi()->getList($this->eStructure, [], new \Collection([$eGauge]), new \Collection(), EquipmentLib::getSummary($this->eStructure), WaterReadingLib::getSummary($this->eStructure));

		foreach(['la page' => new RainUi()->getOne($this->eStructure, $eGauge), 'la carte de l\'accueil' => $card] as $place => $html) {

			$input = $this->getPhoneDocument($html)->querySelector('form#rain-quick-'.$eGauge['id'].' input[name="rain"]');

			if($this->assertDecorPresent($input !== NULL, 'la saisie de '.$place) === FALSE) {
				continue;
			}

			$this->assertEquals('decimal', $input->getAttribute('inputmode'), $place.' demande le pavé numérique');
			$this->assertTrue($input->getAttribute('min') === NULL or (float)$input->getAttribute('min') < 0, $place.' laisse saisir une quantité négative');

		}

		RainLib::create(new Rain(['structure' => $this->eStructure, 'gauge' => $eGauge, 'date' => '2024-02-12', 'rain' => -1.0]));

		$this->assertEquals(1.5, RainLib::getDay($eGauge, '2024-02-12'), 'la quantité négative diminue un jour qui n\'est plus dans la liste');

	}

	/**
	 * Le premier relevé n'a pas de consommation, et le dernier compte plus que ce que son compteur mesure : ses deux
	 * corrections restent sur son rang, à côté de la sienne.
	 */
	public function testAWaterReadingOpensItsCorrection(): void {

		$eWaterMeter = $this->createWaterMeter('zz Forage', 4, ['2026-08-01' => 100.0, '2026-09-01' => 1000.0, '2026-10-01' => 50.0]);

		$render = fn() => new WaterReadingUi()->getOne($this->eStructure, WaterReadingLib::getMeters($this->eStructure)[$eWaterMeter['id']]);
		$ids = $this->getWaterReadingIds($eWaterMeter);

		$url = fn(string $date) => '/toolbox/waterReading:update?structure='.self::STRUCTURE.'&id='.$ids[$date];

		$this->assertEquals([
			['1er octobre', '+ 9 050 m³ Écart de plus de 5 000 m³', '50 m³', [
				$url('2026-10-01'),
				'/toolbox/waterMeter:change?structure='.self::STRUCTURE.'&id='.$eWaterMeter['id'].'&reading='.$ids['2026-10-01'],
				$url('2026-10-01'),
			]],
			['1er septembre', '+ 900 m³', '1 000 m³', [$url('2026-09-01')]],
			['1er août', '', '100 m³', [$url('2026-08-01')]],
		], $this->getWaterRows($this->getPhoneDocument($render())), 'chaque rang garde ce qui a été consommé et ce que le compteur affichait, et ouvre sa correction');

		$this->connectAs(\structure\Role::DENIED);

		$this->assertEquals([
			['1er octobre', '+ 9 050 m³', '50 m³ · tour du compteur', []],
			['1er septembre', '+ 900 m³', '1 000 m³', []],
			['1er août', '', '100 m³', []],
		], $this->getWaterRows($this->getPhoneDocument($render())), 'l\'observateur lit les mêmes valeurs, et l\'écart, que seul signale qui peut le corriger, compté comme un tour');
		$this->assertEquals([], $this->getAddresses($this->getServedDocument($render())->querySelector('.water-rows')), 'et aucun rang ne lui propose un geste, à aucune largeur');

	}

	/** Un compteur qui fait le tour, puis un compteur remplacé : le rang dit l'un et l'autre avec ce que le compteur affichait. */
	public function testAWaterReadingSaysWhatHappenedToItsMeter(): void {

		$eWaterMeter = $this->createWaterMeter('zz Forage', 5, ['2026-06-01' => 99900.0, '2026-07-01' => 35.0]);

		WaterReadingLib::createChange(new WaterReading(['structure' => $this->eStructure, 'meter' => $eWaterMeter, 'date' => '2026-08-01', 'changedValue' => 180.0, 'value' => 12.0]));
		WaterReadingLib::create(new WaterReading(['structure' => $this->eStructure, 'meter' => $eWaterMeter, 'date' => '2026-09-01', 'value' => 52.0]));

		$document = $this->getPhoneDocument(new WaterReadingUi()->getOne($this->eStructure, WaterReadingLib::getMeters($this->eStructure)[$eWaterMeter['id']]));

		$this->assertEquals([
			['1er septembre', '+ 40 m³', '52 m³'],
			['1er août', '+ 145 m³', 'ancien compteur à 180 m³ nouveau compteur à 12 m³'],
			['1er juillet', '+ 135 m³', '35 m³ · tour du compteur'],
			['1er juin', '', '99 900 m³'],
		], array_map(fn(array $row) => array_slice($row, 0, 3), $this->getWaterRows($document)));

	}

	/**
	 * Un nom de cinquante caractères, un compteur au quart de l'eau et un compteur jamais relevé. La saisie du total ne tient
	 * pas au téléphone : elle se fait dans l'onglet que le rang ouvre.
	 */
	public function testAMeterKeepsItsConsumptionAndOpensItsTab(): void {

		$name = 'zz Forage du haut, près de la station de pompage 2';

		$eWaterMeter = $this->createWaterMeter($name, 5, ['2026-02-01' => 100.0, '2026-09-01' => 1300.0]);
		$eWaterMeterShare = $this->createWaterMeter('zz Réseau', 5, ['2026-02-01' => 10.0, '2026-10-01' => 410.0]);
		$eWaterMeterEmpty = $this->createWaterMeter('zz Puits', 5, []);

		$render = fn() => new WaterReadingUi()->getSeveral($this->eStructure, WaterReadingLib::getSummary($this->eStructure), new WaterMeter());

		$expected = [
			[$name, '1 200 m³', 'le 1er septembre', '75 %', [WaterReadingUi::urlMeter($this->eStructure, $eWaterMeter)]],
			['zz Réseau', '400 m³', 'le 1er octobre', '25 %', [WaterReadingUi::urlMeter($this->eStructure, $eWaterMeterShare)]],
			['zz Puits', '', 'pas encore de relevé', '', [WaterReadingUi::urlMeter($this->eStructure, $eWaterMeterEmpty)]],
		];

		$getRows = fn(\Dom\HTMLDocument $document) => array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.util-list-subject')),
			$this->getPhoneText($row->querySelector('.util-table-stack-action-text')),
			$this->getPhoneText($row->querySelector('.color-muted')),
			$this->getPhoneText($row->querySelector('.util-list-state')),
			array_values(array_unique($this->getAddresses($row))),
		], iterator_to_array($document->querySelectorAll('.water-meters > .util-table-row')));

		$document = $this->getPhoneDocument($render());

		$this->assertEquals(['Compteur', '2026'], $this->getPhoneHead($document), 'la tête dit une fois l\'année que comptent tous les rangs');
		$this->assertEquals($expected, $getRows($document), 'le nom, les m³ de l\'année, le dernier relevé et la part, puis l\'onglet du compteur');

		$getEntries = fn(\Dom\HTMLDocument $document, WaterMeter $eWaterMeter) => array_map(
			fn(\Dom\Element $input) => $input->getAttribute('value'),
			iterator_to_array($document->querySelectorAll('.tab-panel[data-tab="water-meter-'.$eWaterMeter['id'].'"] form input[name="meter"]'))
		);

		$this->assertEquals([(string)$eWaterMeterShare['id']], $getEntries($document, $eWaterMeterShare), 'l\'onglet d\'un compteur porte sa saisie');
		$this->assertEquals([(string)$eWaterMeterEmpty['id']], $getEntries($document, $eWaterMeterEmpty), 'celui d\'un compteur jamais relevé aussi');

		$this->connectAs(\structure\Role::DENIED);

		$document = $this->getPhoneDocument($render());

		$this->assertEquals($expected, $getRows($document), 'l\'observateur lit les mêmes rangs');
		$this->assertEquals([], $getEntries($this->getServedDocument($render()), $eWaterMeterShare), 'sans saisie dans l\'onglet');

	}

	/**
	 * Un entretien par échéance possible : au compteur ou à la date, lointaine, proche ou dépassée, aux deux, et un retard
	 * ignoré. « Fait » n'est sur le rang que pour un entretien proche ou en retard, et le menu le porte pour tous.
	 */
	public function testAMaintenanceSaysItsDueOnceAndOpensItsGestures(): void {

		$eEquipment = $this->createEquipment(Equipment::HOURS, ['2026-09-01' => 1000]);

		$cMaintenance = new \Collection([
			$this->createMaintenance($eEquipment, 'zz Vidange', ['plannedValue' => 1200]),
			$this->createMaintenance($eEquipment, 'zz Contrôle', ['plannedDate' => '2027-03-15']),
			$this->createMaintenance($eEquipment, 'zz Courroie', ['plannedValue' => 1030, 'everyValue' => 250]),
			$this->createMaintenance($eEquipment, 'zz Graissage', ['plannedValue' => 760, 'everyValue' => 50]),
			$this->createMaintenance($eEquipment, 'zz Filtre', ['plannedDate' => '2026-09-15', 'everyMonths' => 6]),
			$this->createMaintenance($eEquipment, 'zz Transmission', ['plannedValue' => 1040, 'plannedDate' => '2027-06-01', 'everyValue' => 500, 'everyMonths' => 12]),
			$this->createMaintenance($eEquipment, 'zz Rotules', ['plannedDate' => '2027-10-01', 'everyMonths' => 12, 'ignoredDate' => '2026-10-01']),
		]);

		$eEquipmentRead = EquipmentLib::getByStructure($this->eStructure)[$eEquipment['id']];

		$expected = [
			'zz Vidange' => ['dans 200 h', 'une seule fois'],
			'zz Contrôle' => ['mars 2027', 'une seule fois'],
			'zz Courroie' => ['dans 30 h Bientôt', 'toutes les 250 h'],
			'zz Graissage' => ['depuis 240 h En retard', 'toutes les 50 h'],
			'zz Filtre' => ['15 septembre En retard', 'tous les 6 mois'],
			'zz Transmission' => ['dans 40 h Bientôt', 'au plus tard le 1er juin 2027'],
			'zz Rotules' => ['octobre 2027', 'chaque année · échéance ignorée le 1er octobre'],
		];

		$document = $this->getPhoneDocument(new MaintenanceUi()->getList($eEquipmentRead, write: TRUE));

		$this->assertEquals($expected, $this->getMaintenanceRows($document), 'l\'échéance, son état, puis ce qui l\'explique');

		foreach($cMaintenance as $eMaintenance) {

			$name = $eMaintenance['name'];
			$row = $this->getMaintenanceRow($document, $name);
			$done = '/toolbox/maintenanceDone:create?structure='.self::STRUCTURE.'&maintenance='.$eMaintenance['id'];

			$this->assertEquals(
				[$done, '/toolbox/maintenance:update?structure='.self::STRUCTURE.'&id='.$eMaintenance['id']],
				array_slice($this->getAddresses($row->querySelector('.util-table-row-menu')?->nextElementSibling), 0, 2),
				$name.' : le menu s\'ouvre sur « Fait », puis sur la modification'
			);

			// `util-table-stack-answer` est l'étage qui garde un bouton au-dessus du lien du rang : sans lui, le toucher ouvre le menu
			$this->assertEquals(
				in_array($name, ['zz Courroie', 'zz Graissage', 'zz Filtre', 'zz Transmission']) ? [$done] : [],
				$this->getAddresses($row->querySelector('.util-table-stack-answer')),
				$name.' : « Fait » répond sur le rang d\'un entretien proche ou en retard, et de lui seul'
			);

		}

		$html = new MaintenanceUi()->getList($eEquipmentRead, write: FALSE);

		$this->assertEquals($expected, $this->getMaintenanceRows($this->getPhoneDocument($html)), 'l\'observateur lit les mêmes rangs');
		$this->assertEquals([], $this->getAddresses($this->getServedDocument($html)->querySelector('.maintenance-rows')), 'sans aucun geste, à aucune largeur');

	}

	/** L'historique du même écran dit la dernière fois ; quand sa page affichée s'arrête avant elle, le rang la garde. */
	public function testAMaintenanceKeepsItsLastTimeOutsideTheHistoryShown(): void {

		$getRhythm = function(int $readings): string {

			$values = [];

			for($day = 1; $day <= $readings; $day++) {
				$values['2026-09-'.str_pad((string)$day, 2, '0', STR_PAD_LEFT)] = 1000 + $day;
			}

			$eEquipment = $this->createEquipment(Equipment::HOURS, $values);
			$eMaintenance = $this->createMaintenance($eEquipment, 'zz Vidange', ['plannedDate' => '2026-08-20', 'everyMonths' => 12]);
			$this->createMaintenanceDone($eEquipment, 'zz Vidange', '2026-08-15', 80.0, NULL, $eMaintenance);

			$eEquipmentRead = EquipmentLib::getByStructure($this->eStructure)[$eEquipment['id']];

			return $this->getMaintenanceRows($this->getPhoneDocument(new MaintenanceUi()->getList($eEquipmentRead, write: TRUE)))['zz Vidange'][1];

		};

		$this->assertEquals('chaque année', $getRhythm(ToolboxSetting::MAINTENANCE_HISTORY_PER_PAGE - 1), 'l\'entretien est la dernière ligne de la page affichée');
		$this->assertEquals('chaque année · dernière fois le 15 août', $getRhythm(ToolboxSetting::MAINTENANCE_HISTORY_PER_PAGE), 'l\'entretien est la première ligne de la page suivante');

	}

	/**
	 * Un relevé ne dit que son jour et sa valeur, un entretien fait garde son nom, sa note, son coût et la dernière valeur du
	 * compteur à son jour, et chacun ouvre ses propres gestes : un entretien passé pour un relevé se lit dans l'adresse.
	 */
	public function testTheHistoryTellsAReadingFromAMaintenance(): void {

		$eEquipment = $this->createEquipment(Equipment::HOURS, ['2026-08-01' => 900, '2026-09-01' => 1000]);
		$eMaintenanceDone = $this->createMaintenanceDone($eEquipment, 'zz Joint de pompe', '2026-09-15', 80.0, 'zz À surveiller', new Maintenance());

		$eEquipmentRead = EquipmentLib::getByStructure($this->eStructure)[$eEquipment['id']];
		$ids = $eEquipmentRead['cEquipmentReading']->makeArray(fn(EquipmentReading $e, &$key) => ($key = $e['date']) ? $e['id'] : NULL);

		$update = fn(string $page, int $id) => ['/toolbox/'.$page.':update?structure='.self::STRUCTURE.'&id='.$id];

		$html = fn(bool $write) => new MaintenanceDoneUi()->getHistory($eEquipmentRead, $write);

		$this->assertEquals([
			['15/09/2026', 'zz Joint de pompe · 80 € zz À surveiller', '1 000 h', $update('maintenanceDone', $eMaintenanceDone['id'])],
			['01/09/2026', '1 000 h', $update('equipmentReading', $ids['2026-09-01'])],
			['01/08/2026', '900 h', $update('equipmentReading', $ids['2026-08-01'])],
		], $this->getHistoryRows($this->getPhoneDocument($html(TRUE))), 'le jour, l\'entretien s\'il y en a un avec son coût et sa note, le compteur, puis la correction du rang');

		$this->assertEquals([
			['15/09/2026', 'zz Joint de pompe · 80 € zz À surveiller', '1 000 h', []],
			['01/09/2026', '1 000 h', []],
			['01/08/2026', '900 h', []],
		], $this->getHistoryRows($this->getPhoneDocument($html(FALSE))), 'l\'observateur lit les mêmes rangs');
		$this->assertEquals([], $this->getAddresses($this->getServedDocument($html(FALSE))->querySelector('.maintenance-history')), 'sans aucun geste, à aucune largeur');

	}

	/** Sans compteur, un rang n'a que son jour, son entretien et son coût. */
	public function testTheHistoryWithoutMeterKeepsItsCost(): void {

		$eEquipment = $this->createEquipment(NULL, []);
		$eMaintenanceDone = $this->createMaintenanceDone($eEquipment, 'zz Joint de pompe', '2026-09-15', 22.5, NULL, new Maintenance());

		$eEquipmentRead = EquipmentLib::getByStructure($this->eStructure)[$eEquipment['id']];

		$this->assertEquals([
			['15/09/2026', 'zz Joint de pompe', '22,50 €', ['/toolbox/maintenanceDone:update?structure='.self::STRUCTURE.'&id='.$eMaintenanceDone['id']]],
		], $this->getHistoryRows($this->getPhoneDocument(new MaintenanceDoneUi()->getHistory($eEquipmentRead, write: TRUE))));

	}

	/**
	 * Un jour remplacé, un jour ajouté, une ligne à zéro et deux lignes écartées. « Après l'import » est ce qui sera écrit : un
	 * doublon garde la quantité de la ligne retenue plus haut.
	 */
	public function testTheImportPreviewSaysWhatWillBeWritten(): void {

		$eGauge = $this->createGauge(['2026-09-28' => 26.0]);

		\Upload::simulate('csv', implode("\n", [
			'date,quantity',
			'2026-09-28,5.3',
			'2026-09-29,4.2',
			'2026-09-30,0',
			'2026-09-29,1',
			'2026-10-01,trois',
		]), 'test.csv');

		try {

			$uploaded = RainLib::uploadImport($eGauge);

			if($this->assertDecorPresent($uploaded, 'le fichier des relevés') === FALSE) {
				return;
			}

			$document = $this->getPhoneDocument(new GaugeUi()->import($this->getGauge($eGauge), RainLib::getImport($eGauge))->body);

		} finally {
			RainLib::resetImport($eGauge);
			unset($_FILES['csv']);
		}

		$this->assertEquals(['Dans le fichier', 'Déjà noté', 'Après l\'import'], $this->getPhoneHead($document), 'la tête nomme une fois les trois quantités');
		$this->assertEquals(1, $document->querySelectorAll('thead.thead-sticky')->length, 'la tête reste à l\'écran pendant le défilement, sans quoi une ligne montre trois quantités sans nom');

		$rows = array_map(fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('td'))), iterator_to_array($document->querySelectorAll('tbody > tr')));

		$this->assertEquals([
			['28/09/2026', '5,3 mm', '26 mm', '5,3 mm'],
			['29/09/2026', '4,2 mm', '—', '4,2 mm'],
			['30/09/2026', '0 mm', '—', '—'],
			['29/09/2026', '1 mm', '—', '4,2 mm'],
			['Ce jour figure déjà plus haut dans le fichier.'],
			['01/10/2026', 'trois', '—', '—'],
			['Indiquez la pluie tombée, en mm.'],
		], $rows, 'chaque ligne garde son jour et ses trois quantités, et une ligne écartée dit pourquoi');

	}

	/** Les adresses que propose un élément, dans leur ordre : ses liens, et ses boutons qui ouvrent un panneau. */
	private function getAddresses(?\Dom\Element $element): array {
		return ($element === NULL) ? [] : array_map(fn(\Dom\Element $link) => $link->getAttribute('href') ?? $link->getAttribute('data-ajax'), iterator_to_array($element->querySelectorAll('a[href], a[data-ajax]')));
	}

	/** Le jour d'un relevé d'eau, ce qui a été consommé et l'écart signalé, ce que le compteur affichait, puis ses corrections. */
	private function getWaterRows(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('.rain-row-day')),
			implode(' ', array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('.water-row-consumption > span')))),
			$this->getPhoneText($row->querySelector('.water-row-value')),
			$this->getAddresses($row),
		], iterator_to_array($document->querySelectorAll('.water-rows > .rain-row')));

	}

	/** Par nom d'entretien : son échéance et son état, puis la phrase sous son nom. */
	private function getMaintenanceRows(\Dom\HTMLDocument $document): array {

		$rows = [];

		foreach($document->querySelectorAll('.maintenance-rows > .maintenance-row') as $row) {
			$rows[$this->getPhoneText($row->querySelector('.maintenance-row-name'))] = [
				$this->getPhoneText($row->querySelector('.maintenance-row-next')),
				$this->getPhoneText($row->querySelector('.maintenance-row-rhythm')),
			];
		}

		return $rows;

	}

	private function getMaintenanceRow(\Dom\HTMLDocument $document, string $name): ?\Dom\Element {
		return array_find(iterator_to_array($document->querySelectorAll('.maintenance-rows > .maintenance-row')), fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('.maintenance-row-name')) === $name);
	}

	/** Le texte de chaque cellule d'un rang de l'historique, puis les corrections que son menu propose. */
	private function getHistoryRows(\Dom\HTMLDocument $document): array {

		$rows = [];

		foreach($document->querySelectorAll('.maintenance-history > .util-table-row') as $row) {

			$updates = array_values(array_filter($this->getAddresses($row->querySelector('.util-table-row-menu')?->nextElementSibling), fn(string $url) => str_contains($url, ':update')));

			$row->querySelector('.util-table-row-menu')?->parentElement->remove();
			$row->querySelector('.util-annotation')?->before(' ');

			$rows[] = [...array_map($this->getPhoneText(...), iterator_to_array($row->children)), $updates];

		}

		return $rows;

	}

	private function createGauge(array $rains): Gauge {

		$eGauge = new Gauge(['structure' => $this->eStructure, 'zone' => new \map\Zone()]);
		GaugeLib::create($eGauge);

		foreach($rains as $date => $rain) {
			RainLib::create(new Rain(['structure' => $this->eStructure, 'gauge' => $eGauge, 'date' => $date, 'rain' => $rain]));
		}

		return $eGauge;

	}

	private function getGauge(Gauge $eGauge): Gauge {
		return RainLib::getGauges($this->eStructure)->find(fn(Gauge $e) => $e->is($eGauge))->first();
	}

	private function getRainIds(Gauge $eGauge): array {

		return Rain::model()
			->select(['id', 'date'])
			->whereGauge($eGauge)
			->getCollection()
			->makeArray(fn(Rain $eRain, &$key) => ($key = $eRain['date']) ? $eRain['id'] : NULL);

	}

	private function createWaterMeter(string $name, int $digits, array $values): WaterMeter {

		$eWaterMeter = new WaterMeter(['structure' => $this->eStructure, 'name' => $name, 'digits' => $digits]);
		WaterMeterLib::create($eWaterMeter);

		foreach($values as $date => $value) {
			WaterReadingLib::create(new WaterReading(['structure' => $this->eStructure, 'meter' => $eWaterMeter, 'date' => $date, 'value' => $value]));
		}

		return $eWaterMeter;

	}

	private function getWaterReadingIds(WaterMeter $eWaterMeter): array {

		return WaterReading::model()
			->select(['id', 'date'])
			->whereMeter($eWaterMeter)
			->getCollection()
			->makeArray(fn(WaterReading $eWaterReading, &$key) => ($key = $eWaterReading['date']) ? $eWaterReading['id'] : NULL);

	}

	private function createEquipment(?string $meter, array $values): Equipment {

		$eTool = \work\ToolLib::getNewTool($this->eStructure, NULL);
		$eTool['name'] = 'zz Tracteur '.uniqid();
		\work\ToolLib::create($eTool);

		$eEquipment = new Equipment(['structure' => $this->eStructure, 'tool' => $eTool, 'meter' => $meter, 'eToolNew' => new \work\Tool()]);
		EquipmentLib::follow($eEquipment, new EquipmentReading());

		foreach($values as $date => $value) {
			EquipmentReadingLib::create(new EquipmentReading(['structure' => $this->eStructure, 'equipment' => $eEquipment, 'date' => $date, 'value' => $value]));
		}

		return $eEquipment;

	}

	/** « Une seule fois » et sans échéance, sauf ce que `$values` en dit. */
	private function createMaintenance(Equipment $eEquipment, string $name, array $values): Maintenance {

		$eMaintenance = new Maintenance($values + [
			'structure' => $this->eStructure,
			'equipment' => $eEquipment,
			'name' => $name,
			'everyValue' => NULL,
			'everyMonths' => NULL,
			'plannedDate' => NULL,
			'plannedValue' => NULL,
		]);

		MaintenanceLib::create($eMaintenance);

		return $eMaintenance;

	}

	/** Un entretien noté sans relevé du compteur, `$eMaintenance` vide pour celui qui n'a pas été planifié. */
	private function createMaintenanceDone(Equipment $eEquipment, string $name, string $date, float $cost, ?string $comment, Maintenance $eMaintenance): MaintenanceDone {

		$eMaintenanceDone = new MaintenanceDone([
			'structure' => $this->eStructure,
			'equipment' => $eEquipment,
			'maintenance' => $eMaintenance,
			'name' => $name,
			'date' => $date,
			'cost' => $cost,
			'comment' => $comment,
		]);

		MaintenanceDoneLib::create($eMaintenanceDone);

		return $eMaintenanceDone;

	}

	/** Un membre écrit pour le cas : le planning entier ou l'observation seule, sans le rôle d'administrateur, qui ouvre tout. */
	private function connectAs(string $planning): void {

		$eUser = new \user\User(['id' => ($planning === \structure\Role::FULL) ? 930001 : 930002]);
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
