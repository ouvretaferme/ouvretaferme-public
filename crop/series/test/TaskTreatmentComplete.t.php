<?php
namespace series;

/**
 * Un traitement ne passe à fait qu'avec son produit de traitement, sa dose et sa surface traitée (lot phyto-fait-complet,
 * écarts 3, 5 et 8 du registre phytosanitaire) : le prédicat `Task::getDoneMissing()`, l'étape `treatmentIncomplete` de `done`, le
 * retrait de `TaskLib::updateDoneCollection()`, jour posté ou non, et l'occurrence d'une répétition, qui naît à faire.
 *
 * L'horloge est figée au mercredi 4 novembre 2026, semaine 2026-W45.
 *
 * Isolation : une transaction par méthode, ouverte et annulée par TransactionTest.
 *
 * Lancement : dev/test package=series file=TaskTreatmentComplete
 */
class TaskTreatmentCompleteTest extends \dev\TransactionTest {

	private const TODAY = '2026-11-04';
	private const WEEK_PAST = '2026-W43';
	private const DAY_PAST = '2026-10-21';

	protected function getTransactionModel(): \ModuleModel {
		return Task::model();
	}

	/**
	 * Les interventions vivent dans la base de leur structure : le test prend la première structure à cultures qui a une
	 * base et une intervention à faire d'une série placée, sans temps. La structure 7 reste hors des écritures, même
	 * annulées.
	 */
	public function init(): void {

		$cStructure = \structure\Feature::model()
			->select('structure')
			->whereStructure('!=', 7)
			->whereHasCultivations(TRUE)
			->sort(['structure' => SORT_ASC])
			->getColumn('structure');

		foreach($cStructure as $eStructure) {

			if(\data\SchemaLib::hasDatabase(\structure\StructureSetting::getDatabaseName($eStructure)) === FALSE) {
				continue;
			}

			\structure\StructureLib::connectDatabase($eStructure, migrate: FALSE);

			if($this->getTodoModel()->exists()) {
				return;
			}

		}

	}

	private function getTodoModel(): TaskModel {

		return Task::model()
			->whereStatus(Task::TODO)
			->whereTimesheetStart(NULL)
			->whereTimesheetStop(NULL)
			->whereSeries('IN', new SeriesModel()->select('id')->whereArea('!=', NULL)->getSql());

	}

	/**
	 * Une intervention à faire d'une série placée, devenue traitement complet : un produit de la structure et sa dose.
	 */
	private function getTreatment(): Task {

		$eTask = $this->getTodoModel()
			->select(['id', 'structure'])
			->sort(['id' => SORT_DESC])
			->get();

		if($this->assertDecorPresent($eTask->notEmpty(), 'une intervention à faire d\'une série placée hors de la structure 7, sans temps') === FALSE) {
			return new Task();
		}

		$eStructure = \structure\StructureLib::getById($eTask['structure']['id']);

		$eTool = \work\Tool::model()
			->select(['id'])
			->whereStructure($eStructure)
			->whereRoutineName('phyto')
			->sort(['id' => SORT_ASC])
			->get();

		if($eTool->empty()) {

			$eTool = \work\ToolLib::getNewTool($eStructure, 'phyto');
			$eTool->merge([
				'name' => 'Produit '.uniqid(),
				'routineValue' => ['amm' => NULL, 'dose' => 1.0, 'unit' => 'kg/ha', 'water' => NULL, 'functions' => NULL, 'formulation' => NULL, 'organic' => FALSE, 'readyToUse' => FALSE]
			]);

			\work\ToolLib::create($eTool);

		}

		// Décor : un traitement posé tel quel sur une intervention existante, que `build()` construirait autrement par le
		// formulaire ; c'est la coche qui est éprouvée ici, pas la saisie.
		Task::model()->update($eTask, [
			'action' => \work\ActionLib::getByStructure($eStructure, fqn: ACTION_TRAITEMENT),
			'category' => \work\CategoryLib::getByStructure($eStructure, fqn: CATEGORIE_CULTURE),
			'products' => [$eTool['id']],
			'treatment' => ['dose' => 1.0, 'unit' => 'kg/ha', 'water' => NULL, 'part' => NULL, 'area' => NULL],
			'plannedWeek' => self::WEEK_PAST,
			'plannedDate' => NULL,
		]);

		return Task::model()
			->select(Task::getSelection())
			->whereId($eTask['id'])
			->get();

	}

	private function read(Task $eTask): Task {

		return Task::model()
			->select(['status', 'doneWeek', 'doneDate'])
			->whereId($eTask['id'])
			->get();

	}

	/**
	 * Les fails levés par `$callback`, la `FailAction` d'un `$fw->validate()` attrapée.
	 */
	private function fails(\Closure $callback): array {

		$fw = new \FailWatch();

		try {
			$callback();
		} catch(\FailAction) {
		}

		return array_map(fn($fail) => $fail[1], $fw->get());

	}

	public function testGetDoneMissing(): void {

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		$eStructure = $eTask['structure'];
		$phyto = $eTask['products'][0];

		// Décor : un engrais créé tel quel, que le formulaire des matériels construirait sinon ; seule sa routine compte ici.
		$eToolFertilizer = \work\ToolLib::getNewTool($eStructure, 'fertilizer');
		$eToolFertilizer->merge([
			'name' => 'Engrais '.uniqid(),
			'routineValue' => ['n' => 6.0, 'p' => 8.0, 'k' => 15.0, 'mgo' => NULL]
		]);
		\work\ToolLib::create($eToolFertilizer);

		$missing = fn(string $fqn, array $products, ?array $treatment, Series $eSeries) => new Task([
			'structure' => $eStructure,
			'action' => new \work\Action(['fqn' => $fqn]),
			'products' => $products,
			'treatment' => $treatment,
			'series' => $eSeries,
		])->getDoneMissing();

		$dose = ['dose' => 2.0, 'unit' => 'kg/ha', 'water' => NULL, 'part' => NULL, 'area' => NULL];
		$eSeriesPlaced = new Series(['id' => 1, 'area' => 300]);
		$eSeriesUnplaced = new Series(['id' => 1, 'area' => NULL]);

		$this->assertEquals([], $missing(ACTION_TRAITEMENT, [$phyto], $dose, $eSeriesPlaced), 'complet');
		$this->assertEquals(['product', 'dose', 'area'], $missing(ACTION_TRAITEMENT, [], NULL, $eSeriesUnplaced), 'rien');
		$this->assertEquals(['product'], $missing(ACTION_TRAITEMENT, [$eToolFertilizer['id']], $dose, $eSeriesPlaced), 'un engrais seul');
		$this->assertEquals([], $missing(ACTION_TRAITEMENT, [$eToolFertilizer['id'], $phyto], $dose, $eSeriesPlaced), 'un engrais avec un produit de traitement');
		$this->assertEquals(['dose'], $missing(ACTION_TRAITEMENT, [$phyto], ['dose' => NULL, 'unit' => NULL, 'water' => 400, 'part' => 50.0, 'area' => NULL], $eSeriesPlaced), 'une bouillie n\'est pas une dose');
		$this->assertEquals(['area'], $missing(ACTION_TRAITEMENT, [$phyto], $dose, $eSeriesUnplaced), 'une série qui n\'a que sa surface prévue');
		$this->assertEquals(['area'], $missing(ACTION_TRAITEMENT, [$phyto], $dose, new Series()), 'hors série, sans surface');
		$this->assertEquals([], $missing(ACTION_TRAITEMENT, [$phyto], ['area' => 25.0] + $dose, new Series()), 'hors série, avec sa surface');
		$this->assertEquals([], $missing(ACTION_RECOLTE, [], NULL, $eSeriesUnplaced), 'une autre intervention');

	}

	/**
	 * L'étape `treatmentIncomplete` de `done`, au jour : ce qui manque se refuse, sur la série telle qu'elle est en base.
	 */
	public function testBuildDone(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		$build = function(array $input, array $values = []) use($eTask): array {

			$eTaskBuilt = new Task($values + [
				'structure' => $eTask['structure'],
				'category' => $eTask['category'],
				'status' => Task::DONE,
				'series' => $eTask['series'],
				'season' => NULL,
			]);

			return $this->fails(fn() => $eTaskBuilt->build(['action', 'products', 'treatment', 'done'], $input + [
				'action' => $eTask['action']['id'],
				'done' => ['date' => self::DAY_PAST],
			]));

		};

		$product = $eTask['products'][0];
		$dose = ['dose' => '1', 'unit' => 'kg/ha', 'water' => ''];

		$this->assertEquals([], $build(['products' => $product, 'treatment' => $dose]), 'complet');
		$this->assertEquals(['Task::done.treatmentIncomplete'], $build(['products' => '', 'treatment' => $dose]), 'sans produit');
		$this->assertEquals(['Task::done.treatmentIncomplete'], $build(['products' => $product, 'treatment' => ['dose' => '', 'unit' => 'kg/ha', 'water' => '400']]), 'sans dose');

		$this->assertEquals(['Task::done.treatmentIncomplete'], $build(['products' => $product, 'treatment' => $dose], ['series' => new Series()]), 'hors série, sans surface');
		$this->assertEquals([], $build(['products' => $product, 'treatment' => ['area' => '25'] + $dose], ['series' => new Series()]), 'hors série, avec sa surface');

		// Décor : la série dépouillée de sa surface telle quelle, état d'une série que l'assolement n'a pas encore placée.
		Series::model()->update($eTask['series'], ['area' => NULL]);
		$this->assertEquals(['Task::done.treatmentIncomplete'], $build(['products' => $product, 'treatment' => $dose]), 'la série lue en base n\'est plus placée');

	}

	/**
	 * Le refus de l'étape `treatmentIncomplete` vise chaque rangée qui manque, et non le jour : il porte ce qui y manque,
	 * et si l'intervention est sur une série, dont la surface ne se saisit pas.
	 */
	public function testBuildDoneWrapper(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		$build = function(array $input, Series $eSeries) use($eTask): array {

			$eTaskBuilt = new Task([
				'structure' => $eTask['structure'],
				'category' => $eTask['category'],
				'status' => Task::DONE,
				'series' => $eSeries,
				'season' => NULL,
			]);

			$fw = new \FailWatch();

			$eTaskBuilt->build(['action', 'products', 'treatment', 'done'], $input + [
				'action' => $eTask['action']['id'],
				'done' => ['date' => self::DAY_PAST],
			]);

			return array_map(fn($fail) => [$fail[1], $fail[2], $fail[3]], $fw->get());

		};

		$product = $eTask['products'][0];
		$dose = ['dose' => '1', 'unit' => 'kg/ha', 'water' => ''];
		$doseEmpty = ['dose' => '', 'unit' => 'kg/ha', 'water' => ''];

		$this->assertEquals(
			[
				['Task::done.treatmentIncomplete', [['product'], FALSE], 'products'],
				['Task::done.treatmentIncomplete', [['dose', 'area'], FALSE], 'treatment'],
			],
			$build(['products' => '', 'treatment' => $doseEmpty], new Series()),
			'hors série, rien de saisi : sur le produit et sur le traitement'
		);

		$this->assertEquals(
			[['Task::done.treatmentIncomplete', [['dose'], TRUE], 'treatment']],
			$build(['products' => $product, 'treatment' => $doseEmpty], $eTask['series']),
			'sans dose : sur le traitement'
		);

		$this->assertEquals(
			[['Task::done.treatmentIncomplete', [['area'], FALSE], 'treatment']],
			$build(['products' => $product, 'treatment' => $dose], new Series()),
			'hors série, sans surface : sur le traitement'
		);

	}

	/**
	 * Un traitement déjà fait d'avant la règle garde ce qu'il était : sa retouche à la même semaine passe tant qu'elle ne
	 * lui fait rien perdre.
	 */
	public function testBuildDoneStored(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		// Décor : un ancien traitement fait sans produit ni dose, état que `build()` refuse désormais et que la base garde.
		Task::model()->update($eTask, ['status' => Task::DONE, 'doneWeek' => self::WEEK_PAST, 'doneDate' => self::DAY_PAST, 'products' => [], 'treatment' => NULL]);

		$build = function(array $input) use($eTask): array {

			$eTaskBuilt = new Task([
				'id' => $eTask['id'],
				'structure' => $eTask['structure'],
				'category' => $eTask['category'],
				'action' => $eTask['action'],
				'treatment' => NULL,
				'status' => Task::DONE,
				'series' => $eTask['series'],
				'season' => NULL,
			]);

			return $this->fails(fn() => $eTaskBuilt->build(['products', 'treatment', 'done'], $input));

		};

		$this->assertEquals([], $build(['products' => '', 'treatment' => ['dose' => '', 'unit' => '', 'water' => ''], 'done' => ['date' => self::DAY_PAST]]), 'le même jour, rien de perdu');
		$this->assertEquals([], $build(['products' => '', 'treatment' => ['dose' => '', 'unit' => '', 'water' => ''], 'done' => ['date' => '2026-10-22']]), 'un autre jour de la même semaine');
		$this->assertEquals(['Task::done.treatmentIncomplete', 'Task::done.treatmentIncomplete'], $build(['products' => '', 'treatment' => ['dose' => '', 'unit' => '', 'water' => ''], 'done' => ['date' => '2026-10-28']]), 'une autre semaine demande tout, sur le produit et sur le traitement');

		// Décor : le même traitement, son produit rendu, qui ne doit plus le perdre.
		Task::model()->update($eTask, ['products' => $eTask['products']]);
		$this->assertEquals(['Task::done.treatmentIncomplete'], $build(['products' => '', 'treatment' => ['dose' => '', 'unit' => '', 'water' => ''], 'done' => ['date' => self::DAY_PAST]]), 'le produit retiré');

	}

	public function testValidateDoneComplete(): void {

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		$c = new \Collection([$eTask['id'] => $eTask]);

		$this->assertEquals([], $this->fails(fn() => TaskLib::validateDoneComplete($c)), 'complet');

		// Décor : un engrais créé et posé tels quels, comme en portent des traitements enregistrés avant que `build()`
		// ne retienne que les produits de traitement.
		$eToolFertilizer = \work\ToolLib::getNewTool($eTask['structure'], 'fertilizer');
		$eToolFertilizer->merge([
			'name' => 'Engrais '.uniqid(),
			'routineValue' => ['n' => 6.0, 'p' => 8.0, 'k' => 15.0, 'mgo' => NULL]
		]);
		\work\ToolLib::create($eToolFertilizer);

		Task::model()->update($eTask, ['products' => [$eToolFertilizer['id']]]);
		$this->assertEquals(['Task::done.treatmentIncomplete'], $this->fails(fn() => TaskLib::validateDoneComplete($c)), 'un engrais seul');
		Task::model()->update($eTask, ['products' => $eTask['products']]);

		// Décor : la dose retirée telle quelle, pour éprouver le traitement qui n'en porte pas.
		Task::model()->update($eTask, ['treatment' => NULL]);

		$this->assertEquals([$eTask['id']], TaskLib::getDoneIncomplete($c)->getIds());
		$this->assertEquals(['Task::done.treatmentIncomplete'], $this->fails(fn() => TaskLib::validateDoneComplete($c)), 'seul');

		$eTaskOther = Task::model()
			->select(['id'])
			->whereStructure($eTask['structure'])
			->whereStatus(Task::TODO)
			->whereId('!=', $eTask['id'])
			->get();

		if($this->assertDecorPresent($eTaskOther->notEmpty(), 'une autre intervention à faire de la structure') === FALSE) {
			return;
		}

		$this->assertEquals(['Task::done.treatmentIncompleteSelection'], $this->fails(fn() => TaskLib::validateDoneComplete(new \Collection([$eTask['id'] => $eTask, $eTaskOther['id'] => $eTaskOther]))), 'dans une sélection');

	}

	/**
	 * Le rempart, jour posté ou non : la saisie, l'API et la coche datée passent un jour et ne contrôlent pas toutes le
	 * traitement avant.
	 */
	public function testUpdateDoneCollection(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		// Décor : le produit retiré tel quel, comme une écriture d'une autre voie survenue avant la coche.
		Task::model()->update($eTask, ['products' => []]);

		$this->assertTrue(TaskLib::updateDoneCollection(new \Collection([$eTask['id'] => $eTask]), self::WEEK_PAST, self::DAY_PAST)->empty(), 'au jour dit, rien n\'est coché');
		$this->assertEquals(Task::TODO, $this->read($eTask)['status']);

		Task::model()->update($eTask, ['products' => $eTask['products']]);

		$this->assertEquals([$eTask['id']], TaskLib::updateDoneCollection(new \Collection([$eTask['id'] => $eTask]), self::WEEK_PAST, self::DAY_PAST)->getIds(), 'complet, il l\'est');

	}

	/**
	 * Une répétition ne passe pas par `build()` : l'occurrence faite d'un traitement incomplet naît à faire, celle d'un
	 * traitement complet naît faite au jour de la répétition.
	 */
	public function testCreateFromRepeat(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment();
		if($eTask->empty()) {
			return;
		}

		$create = function(array $products) use($eTask): Task {

			$eRepeat = new Repeat([
				'structure' => $eTask['structure'],
				'season' => $eTask['season'],
				'cultivation' => $eTask['cultivation'],
				'series' => $eTask['series'],
				'plant' => $eTask['plant'],
				'variety' => new \plant\Variety(),
				'action' => $eTask['action'],
				'methods' => [],
				'tools' => [],
				'products' => $products,
				'category' => $eTask['category'],
				'description' => NULL,
				'timeExpected' => NULL,
				'harvestSize' => new \plant\Size(),
				'fertilizer' => NULL,
				'status' => Task::DONE,
				'precision' => Repeat::DAY,
				'start' => self::DAY_PAST,
			]);

			TaskLib::createFromRepeat($eRepeat, self::WEEK_PAST);

			return Task::model()
				->select(['status', 'doneWeek', 'doneDate', 'plannedWeek', 'plannedDate'])
				->whereSeries($eTask['series'])
				->whereAction($eTask['action'])
				->sort(['id' => SORT_DESC])
				->get();

		};

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get());

		try {
			$eTaskComplete = $create($eTask['products']);
			$eTaskIncomplete = $create([]);
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		$this->assertEquals([Task::DONE, self::WEEK_PAST, self::DAY_PAST], [$eTaskComplete['status'], $eTaskComplete['doneWeek'], $eTaskComplete['doneDate']], 'la dose vient du produit : complète, elle naît faite');

		$this->assertEquals([Task::TODO, NULL, NULL, self::WEEK_PAST, self::DAY_PAST], [$eTaskIncomplete['status'], $eTaskIncomplete['doneWeek'], $eTaskIncomplete['doneDate'], $eTaskIncomplete['plannedWeek'], $eTaskIncomplete['plannedDate']], 'sans produit, elle naît à faire');

	}

}
?>
