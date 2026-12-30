<?php
namespace series;

/**
 * Le jour d'un traitement fait (lot rp2-saisie du registre phytosanitaire) : le registre date chaque
 * application d'un produit, donc un traitement ne se fait pas à la semaine seule (`Task::acceptDoneWithoutDay()`),
 * et ne se fait pas sans produit (`TaskTreatmentCompleteTest`). Le formulaire le refuse au `build()` (étape `treatmentDay` de `done`),
 * les coches demandent le jour quand la semaine ne le donne pas (`TaskLib::getDoneDayMissing()`), et
 * `TaskLib::updateDoneCollection()` retire en dernier rempart un traitement resté sans jour. Les compléments
 * du registre (heures, délai de rentrée, stade BBCH) ne se gardent que sur un traitement.
 *
 * L'horloge est figée au mercredi 4 novembre 2026, semaine 2026-W45.
 *
 * Isolation : une transaction par méthode, ouverte et annulée par TransactionTest.
 *
 * Lancement : dev/test package=series file=TaskTreatmentDay
 */
class TaskTreatmentDayTest extends \dev\TransactionTest {

	private const TODAY = '2026-11-04';
	private const WEEK = '2026-W45';
	private const WEEK_PAST = '2026-W43';
	private const WEEK_PAST_LATER = '2026-W44';
	private const WEEK_NEXT = '2026-W47';

	protected function getTransactionModel(): \ModuleModel {
		return Task::model();
	}

	/**
	 * Les interventions vivent dans la base de leur structure : le test prend la première structure à cultures
	 * qui a une base et une intervention à faire d'une série sans temps, la dev n'ayant la base que d'une partie
	 * d'entre elles. La structure 7 reste hors des écritures, même annulées.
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

	/**
	 * Une série placée : sa surface est celle du traitement, sans laquelle il ne passe pas à fait.
	 */
	private function getTodoModel(): TaskModel {

		return Task::model()
			->whereStatus(Task::TODO)
			->whereTimesheetStart(NULL)
			->whereTimesheetStop(NULL)
			->whereSeries('IN', new SeriesModel()->select('id')->whereArea('!=', NULL)->getSql());

	}

	/**
	 * Une intervention à faire d'une série placée, devenue traitement avec un produit de la structure et sa dose,
	 * planifiée à `$plannedWeek` sans jour ni temps de travail : il ne lui manque que son jour.
	 */
	private function getTreatment(string $plannedWeek, ?string $plannedDate = NULL, bool $withProduct = TRUE): Task {

		$eTask = $this->getTodoModel()
			->select(['id', 'structure'])
			->sort(['id' => SORT_DESC])
			->get();

		if($this->assertDecorPresent($eTask->notEmpty(), 'une intervention à faire d\'une série hors de la structure 7, sans temps') === FALSE) {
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

		$eAction = \work\ActionLib::getByStructure($eStructure, fqn: ACTION_TRAITEMENT);
		$eCategory = \work\CategoryLib::getByStructure($eStructure, fqn: CATEGORIE_CULTURE);

		// Décor : un traitement posé tel quel sur une intervention existante, que `build()` construirait autrement par le
		// formulaire ; c'est la coche qui est éprouvée ici, pas la saisie.
		Task::model()->update($eTask, [
			'action' => $eAction,
			'category' => $eCategory,
			'products' => $withProduct ? [$eTool['id']] : [],
			'treatment' => $withProduct ? ['dose' => 1.0, 'unit' => 'kg/ha', 'water' => NULL, 'part' => NULL, 'area' => NULL] : NULL,
			'plannedWeek' => $plannedWeek,
			'plannedDate' => $plannedDate,
		]);

		return Task::model()
			->select(Task::getSelection())
			->whereId($eTask['id'])
			->get();

	}

	private function read(Task $eTask): Task {

		return Task::model()
			->select(['status', 'doneWeek', 'doneDate', 'time'])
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

	public function testAcceptDoneWithoutDay(): void {

		$accept = fn(string $fqn, array $products) => new Task(['action' => new \work\Action(['fqn' => $fqn]), 'products' => $products])->acceptDoneWithoutDay();

		$this->assertFalse($accept(ACTION_TRAITEMENT, [12]), 'un traitement avec un produit');
		$this->assertFalse($accept(ACTION_TRAITEMENT, []), 'un traitement sans produit');
		$this->assertTrue($accept(ACTION_RECOLTE, [12]), 'une autre intervention');

	}

	/**
	 * L'étape `treatmentDay` de `done` : une semaine seule se refuse à un traitement, un jour passe. Sans produit, il
	 * est refusé d'abord pour ce qui lui manque (`treatmentIncomplete`).
	 */
	public function testBuildDone(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK_PAST);
		if($eTask->empty()) {
			return;
		}
		$eTool = new \work\Tool(['id' => $eTask['products'][0]]);

		$build = function(array $properties, array $input, array $values = []) use($eTask): array {

			$eTaskBuilt = new Task([
				'structure' => $eTask['structure'],
				'category' => $eTask['category'],
				'status' => Task::DONE,
				'series' => $eTask['series'],
				'season' => NULL,
			] + $values);

			return $this->fails(fn() => $eTaskBuilt->build($properties, $input));

		};

		$treatment = ['dose' => '1', 'unit' => 'kg/ha', 'water' => ''];

		$this->assertEquals(['Task::done.treatmentDay'], $build(['action', 'products', 'treatment', 'done'], ['action' => $eTask['action']['id'], 'products' => $eTool['id'], 'treatment' => $treatment, 'done' => ['week' => self::WEEK_PAST]]), 'à la semaine, avec un produit');
		$this->assertEquals([], $build(['action', 'products', 'treatment', 'done'], ['action' => $eTask['action']['id'], 'products' => $eTool['id'], 'treatment' => $treatment, 'done' => ['date' => '2026-10-21']]), 'au jour');
		$this->assertEquals(['Task::done.treatmentIncomplete'], $build(['action', 'products', 'treatment', 'done'], ['action' => $eTask['action']['id'], 'products' => '', 'treatment' => $treatment, 'done' => ['week' => self::WEEK_PAST]]), 'sans produit');

		$eActionHarvest = \work\ActionLib::getByStructure($eTask['structure'], fqn: ACTION_RECOLTE);
		$this->assertEquals([], $build(['action', 'done'], ['action' => $eActionHarvest['id'], 'done' => ['week' => self::WEEK_PAST]]), 'une autre intervention');

		$this->assertEquals(['Task::done.treatmentDay'], $build(['done'], ['done' => ['week' => self::WEEK_PAST]], ['action' => $eTask['action'], 'products' => [$eTool['id']], 'treatment' => $eTask['treatment']]), 'sans `products` construit, la saisie rapide lit ceux de l\'intervention');

	}

	/**
	 * Un produit du catalogue n'entre dans `products` qu'à l'enregistrement : il compte déjà.
	 */
	public function testBuildDoneProductNew(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK_PAST);
		if($eTask->empty()) {
			return;
		}

		$ePhyto = \reference\Phyto::model()
			->select(\reference\Phyto::getSelection())
			->sort(['amm' => SORT_ASC])
			->get();

		$eTaskBuilt = new Task([
			'structure' => $eTask['structure'],
			'category' => $eTask['category'],
			'status' => Task::DONE,
			'series' => $eTask['series'],
			'season' => NULL,
		]);

		$fails = $this->fails(fn() => $eTaskBuilt->build(['action', 'products', 'treatment', 'done'], [
			'action' => $eTask['action']['id'],
			'products' => 'amm-'.$ePhyto['amm'],
			'treatment' => ['dose' => '2', 'unit' => 'kg/ha', 'water' => ''],
			'done' => ['week' => self::WEEK_PAST]
		]));

		$this->assertEquals([], $eTaskBuilt['products'], 'le produit n\'existe pas encore');
		$this->assertEquals(['Task::done.treatmentDay'], $fails, 'il n\'est pas incomplet, mais la semaine seule se refuse');

	}

	/**
	 * Un traitement déjà fait à la semaine sans jour, d'avant la règle : le formulaire de modification reposte sa semaine,
	 * qui ne demande pas le jour tant qu'elle ne change pas.
	 */
	public function testBuildDoneStored(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK_PAST);
		if($eTask->empty()) {
			return;
		}

		// Décor : un ancien traitement fait à la semaine seule, état que `build()` refuse désormais et que la base garde.
		Task::model()->update($eTask, ['status' => Task::DONE, 'doneWeek' => self::WEEK_PAST, 'doneDate' => NULL]);

		$build = function(string $week) use($eTask): array {

			$eTaskBuilt = new Task([
				'id' => $eTask['id'],
				'structure' => $eTask['structure'],
				'category' => $eTask['category'],
				'action' => $eTask['action'],
				'products' => $eTask['products'],
				'treatment' => $eTask['treatment'],
				'status' => Task::DONE,
				'series' => $eTask['series'],
				'season' => NULL,
			]);

			return $this->fails(fn() => $eTaskBuilt->build(['done'], ['done' => ['week' => $week]]));

		};

		$this->assertEquals([], $build(self::WEEK_PAST), 'la même semaine, sans jour');
		$this->assertEquals(['Task::done.treatmentDay'], $build('2026-W44'), 'une autre semaine demande le jour');

	}

	/**
	 * Les compléments : remis à NULL hors traitement, la fin après le début, comparée au début enregistré
	 * quand seule la fin est envoyée (écriture de l'API).
	 */
	public function testComplements(): void {

		$eTask = $this->getTreatment(self::WEEK_PAST);
		if($eTask->empty()) {
			return;
		}

		$eActionHarvest = \work\ActionLib::getByStructure($eTask['structure'], fqn: ACTION_RECOLTE);

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'category' => $eTask['category']]);
		$fails = $this->fails(fn() => $eTaskBuilt->build(['action', 'treatmentStart', 'treatmentStop', 'treatmentReentry', 'treatmentBbch'], ['action' => $eActionHarvest['id'], 'treatmentStart' => '08:30', 'treatmentStop' => '09:15', 'treatmentReentry' => '6', 'treatmentBbch' => '61']));
		$this->assertEquals([[], NULL, NULL, NULL, NULL], [$fails, $eTaskBuilt['treatmentStart'], $eTaskBuilt['treatmentStop'], $eTaskBuilt['treatmentReentry'], $eTaskBuilt['treatmentBbch']], 'une récolte ne garde rien');

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'category' => $eTask['category']]);
		$fails = $this->fails(fn() => $eTaskBuilt->build(['action', 'treatmentStart', 'treatmentStop', 'treatmentReentry', 'treatmentBbch'], ['action' => $eTask['action']['id'], 'treatmentStart' => '08:30', 'treatmentStop' => '09:15', 'treatmentReentry' => '6', 'treatmentBbch' => '61']));
		$this->assertEquals([[], '08:30', '09:15', 6, 61], [$fails, $eTaskBuilt['treatmentStart'], $eTaskBuilt['treatmentStop'], $eTaskBuilt['treatmentReentry'], $eTaskBuilt['treatmentBbch']], 'un traitement garde tout');

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'category' => $eTask['category']]);
		$this->assertEquals(['Task::treatmentStop.order'], $this->fails(fn() => $eTaskBuilt->build(['action', 'treatmentStart', 'treatmentStop'], ['action' => $eTask['action']['id'], 'treatmentStart' => '09:15', 'treatmentStop' => '08:30'])), 'la fin avant le début');

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'action' => $eTask['action'], 'treatmentStart' => '09:15:00']);
		$this->assertEquals(['Task::treatmentStop.order'], $this->fails(fn() => $eTaskBuilt->build(['treatmentStop'], ['treatmentStop' => '08:30'])), 'la fin seule, avant le début enregistré');
		$this->assertEquals(['Task::treatmentStop.order'], $this->fails(fn() => $eTaskBuilt->build(['treatmentStop'], ['treatmentStop' => '09:15'])), 'la fin seule, à l\'heure du début enregistré');

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'action' => $eTask['action'], 'treatmentStop' => '10:00:00']);
		$this->assertEquals(['Task::treatmentStart.order'], $this->fails(fn() => $eTaskBuilt->build(['treatmentStart'], ['treatmentStart' => '18:00'])), 'le début seul, après la fin enregistrée');
		$this->assertEquals([], $this->fails(fn() => $eTaskBuilt->build(['treatmentStart'], ['treatmentStart' => '08:00'])), 'le début seul, avant la fin enregistrée');
		$this->assertEquals(['Task::treatmentStart.order'], $this->fails(fn() => $eTaskBuilt->build(['treatmentStart'], ['treatmentStart' => '10:00'])), 'le début seul, à l\'heure de la fin enregistrée');

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'action' => $eTask['action'], 'treatmentStart' => NULL]);
		$this->assertEquals([], $this->fails(fn() => $eTaskBuilt->build(['treatmentStop'], ['treatmentStop' => '08:30'])), 'la fin seule, sans début');

		$eTaskBuilt = new Task(['structure' => $eTask['structure'], 'category' => $eTask['category']]);
		$this->assertEquals(['Task::treatmentBbch.check', 'Task::treatmentReentry.check'], $this->fails(fn() => $eTaskBuilt->build(['action', 'treatmentBbch', 'treatmentReentry'], ['action' => $eTask['action']['id'], 'treatmentBbch' => '100', 'treatmentReentry' => '0'])), 'les bornes du schéma');

	}

	/**
	 * Ce que la coche laisserait sans jour : une semaine passée sans jour planifié, pas un jour planifié dans
	 * la semaine, ni la semaine courante, ni un temps de travail de la semaine sur le point d'être écrit.
	 */
	public function testGetDoneDayMissing(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTaskWeek = $this->getTreatment(self::WEEK_PAST);
		if($eTaskWeek->empty()) {
			return;
		}

		$this->assertEquals([$eTaskWeek['id']], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST)->getIds(), 'semaine passée sans jour');
		$this->assertEquals([], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK)->getIds(), 'semaine courante : aujourd\'hui');
		$this->assertEquals([], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST, '2026-10-20')->getIds(), 'un temps de la semaine donne le jour');
		$this->assertEquals([$eTaskWeek['id']], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST, '2026-10-12')->getIds(), 'un temps d\'une semaine plus tôt ne le donne pas');

		// Décor des trois cas suivants : les colonnes que lit la déduction du jour, posées telles quelles. `build()` vérifierait
		// leurs formes pour un formulaire ; c'est leur lecture qui est éprouvée ici, et `timesheetStop` ne s'écrit que par le temps.
		Task::model()->update($eTaskWeek, ['plannedDate' => '2026-10-20']);
		$this->assertEquals([], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST)->getIds(), 'un jour planifié dans la semaine');

		// Un temps déjà posé plus tard, la semaine suivante, fait la semaine faite : la part de la semaine passée n'y change rien.
		Task::model()->update($eTaskWeek, ['plannedDate' => NULL, 'timesheetStop' => '2026-10-28']);
		$this->assertEquals([], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST, '2026-10-20')->getIds(), 'le temps le plus tard donne le jour');

		Task::model()->update($eTaskWeek, ['timesheetStop' => NULL, 'plannedWeek' => self::WEEK_PAST_LATER]);
		$this->assertEquals([$eTaskWeek['id']], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST, '2026-10-20')->getIds(), 'une semaine planifiée plus tard, sans jour, l\'emporte sur la part');

		$this->assertEquals(['Task::done.treatmentDay'], $this->fails(fn() => TaskLib::validateDoneDay(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK_PAST)));

		// Rien ne se fait dans le futur : prévu dans une semaine à venir, le traitement est fait aujourd'hui.
		Task::model()->update($eTaskWeek, ['plannedWeek' => self::WEEK_NEXT]);
		$this->assertEquals([], TaskLib::getDoneDayMissing(new \Collection([$eTaskWeek['id'] => $eTaskWeek]), self::WEEK)->getIds(), 'une semaine planifiée à venir : aujourd\'hui');

		$eTaskWithout = $this->getTreatment(self::WEEK_PAST, withProduct: FALSE);
		if($eTaskWithout->empty()) {
			return;
		}
		$this->assertEquals([$eTaskWithout['id']], TaskLib::getDoneDayMissing(new \Collection([$eTaskWithout['id'] => $eTaskWithout]), self::WEEK_PAST)->getIds(), 'sans produit aussi');

	}

	/**
	 * Le panneau « Traitement fait » ouvert par la coche dans une semaine (`\toolbox\TreatmentLib::fillComplete()`) :
	 * il porte toujours les jours de cette semaine, et le jour que la coche donnerait y est choisi d'avance
	 * (`TaskLib::getDoneDeduced()`). Sans jour déduit, il propose comme avant ; un jour déduit dans une semaine prévue
	 * plus tard ne se montre pas.
	 */
	public function testFillCompleteDeduced(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK);
		if($eTask->empty()) {
			return;
		}

		$eStructure = \structure\StructureLib::getById($eTask['structure']['id']);
		$eAction = $eTask['action'];

		$complete = function(string $week) use($eStructure, $eAction, $eTask): Task {

			$cTask = \toolbox\TreatmentLib::getTasksByIds($eStructure, $eAction, [$eTask['id']]);
			\toolbox\TreatmentLib::fillComplete($eStructure, $eAction, $cTask, $week);

			return $cTask->first();

		};

		$eTaskComplete = $complete(self::WEEK);
		$this->assertEquals(array_keys(\planning\TaskCreateLib::getDays(self::WEEK)), array_keys($eTaskComplete['days']), 'semaine courante : ses jours');
		$this->assertEquals(self::WEEK, $eTaskComplete['doneWeek']);
		$this->assertEquals(['date' => self::TODAY], $eTaskComplete['doneProposed'], 'sans jour prévu : aujourd\'hui');

		// Décor des cas suivants : les colonnes que lit la déduction du jour, posées telles quelles. `build()` vérifierait leurs
		// formes pour un formulaire ; c'est leur lecture qui est éprouvée ici, et `timesheetStop` ne s'écrit que par le temps.
		Task::model()->update($eTask, ['plannedDate' => '2026-11-03']);
		$this->assertEquals(['date' => '2026-11-03'], $complete(self::WEEK)['doneProposed'], 'le jour prévu');

		Task::model()->update($eTask, ['plannedDate' => '2026-11-06']);
		$this->assertEquals(['date' => self::TODAY], $complete(self::WEEK)['doneProposed'], 'un jour prévu à venir : aujourd\'hui');

		Task::model()->update($eTask, ['plannedDate' => NULL, 'timesheetStop' => '2026-11-02']);
		$this->assertEquals(['date' => '2026-11-02'], $complete(self::WEEK)['doneProposed'], 'la fin du temps');

		Task::model()->update($eTask, ['timesheetStop' => NULL, 'plannedWeek' => self::WEEK_PAST]);
		$eTaskComplete = $complete(self::WEEK_PAST);
		$this->assertEquals(array_keys(\planning\TaskCreateLib::getDays(self::WEEK_PAST)), array_keys($eTaskComplete['days']), 'semaine passée sans jour : ses jours');
		$this->assertEquals(self::WEEK_PAST, $eTaskComplete['doneWeek']);
		$this->assertTrue(($eTaskComplete['doneProposed']['date'] ?? NULL) !== self::TODAY, 'semaine passée : pas aujourd\'hui');

		Task::model()->update($eTask, ['plannedWeek' => self::WEEK_PAST_LATER, 'plannedDate' => '2026-10-28']);
		$this->assertEquals(NULL, $complete(self::WEEK_PAST)['days'], 'un jour prévu une semaine plus tard ne se montre pas');

		Task::model()->update($eTask, ['plannedWeek' => self::WEEK_NEXT, 'plannedDate' => '2026-11-18']);
		$this->assertEquals(['date' => self::TODAY], $complete(self::WEEK)['doneProposed'], 'un jour prévu dans une semaine à venir : aujourd\'hui');

	}

	/**
	 * Le « Fait ! » d'une sélection sans semaine postée : un traitement la refuse entière, même dans la semaine
	 * courante qui donnerait le jour, parce que ce jour-là, personne ne l'a choisi. Sans produit aussi.
	 */
	public function testValidateDoneSelection(): void {

		$eTask = $this->getTreatment(self::WEEK_PAST);

		if($eTask->empty()) {
			return;
		}

		$eTaskOther = Task::model()
			->select(['id'])
			->whereStructure($eTask['structure'])
			->whereStatus(Task::TODO)
			->whereId('!=', $eTask['id'])
			->whereAction('!=', $eTask['action'])
			->get();

		if($this->assertDecorPresent($eTaskOther->notEmpty(), 'une autre intervention à faire de la structure, hors traitement') === FALSE) {
			return;
		}

		$this->assertEquals(['Task::done.treatmentDaySelection'], $this->fails(fn() => TaskLib::validateDoneSelection(new \Collection([$eTask['id'] => $eTask, $eTaskOther['id'] => $eTaskOther]))), 'avec un traitement qui porte un produit');
		$this->assertEquals(['Task::done.treatmentDaySelection'], $this->fails(fn() => TaskLib::validateDoneSelection(new \Collection([$eTask['id'] => $eTask]))), 'même seul');
		$this->assertEquals(Task::TODO, $this->read($eTask)['status'], 'rien n\'est écrit');

		// Même dispense que le décor : le produit retiré tel quel, pour éprouver le traitement qui n'en porte pas.
		Task::model()->update($eTask, ['products' => []]);
		$this->assertEquals(['Task::done.treatmentDaySelection'], $this->fails(fn() => TaskLib::validateDoneSelection(new \Collection([$eTask['id'] => $eTask, $eTaskOther['id'] => $eTaskOther]))), 'sans produit aussi');

	}

	/**
	 * Le rempart : un traitement resté sans jour n'est pas coché, les autres du lot le sont.
	 */
	public function testUpdateDoneCollection(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK_PAST);
		if($eTask->empty()) {
			return;
		}

		$cTaskDone = TaskLib::updateDoneCollection(new \Collection([$eTask['id'] => $eTask]), self::WEEK_PAST);

		$this->assertTrue($cTaskDone->empty(), 'rien n\'est coché');
		$this->assertEquals(Task::TODO, $this->read($eTask)['status'], 'le traitement reste à faire');

		$cTaskDone = TaskLib::updateDoneCollection(new \Collection([$eTask['id'] => $eTask]), self::WEEK_PAST, '2026-10-21');

		$eTaskRead = $this->read($eTask);
		$this->assertEquals([$eTask['id']], $cTaskDone->getIds());
		$this->assertEquals([Task::DONE, self::WEEK_PAST, '2026-10-21'], [$eTaskRead['status'], $eTaskRead['doneWeek'], $eTaskRead['doneDate']], 'au jour dit');

	}

	/**
	 * Le registre ne porte jamais un jour à venir (arbitrage du 20/12) : un traitement complet prévu vendredi et coché
	 * mercredi sans jour posté, comme le font la Semaine et le fil d'une série, est noté appliqué aujourd'hui. Prévu la
	 * semaine suivante avec son jour, il l'est aussi (`TaskLib::getDoneSql()`).
	 */
	public function testUpdateDonePlannedLater(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK, '2026-11-06');
		if($eTask->empty()) {
			return;
		}

		$cTaskDone = TaskLib::updateDoneCollection(new \Collection([$eTask['id'] => $eTask]), self::WEEK);

		$eTaskRead = $this->read($eTask);
		$this->assertEquals([$eTask['id']], $cTaskDone->getIds());
		$this->assertEquals([Task::DONE, self::WEEK, self::TODAY], [$eTaskRead['status'], $eTaskRead['doneWeek'], $eTaskRead['doneDate']], 'prévu vendredi, coché mercredi : noté appliqué vendredi');

		$eTask = $this->getTreatment('2026-W46', '2026-11-12');

		TaskLib::updateDoneCollection(new \Collection([$eTask['id'] => $eTask]), self::WEEK);

		$eTaskRead = $this->read($eTask);
		$this->assertEquals([Task::DONE, self::WEEK, self::TODAY], [$eTaskRead['status'], $eTaskRead['doneWeek'], $eTaskRead['doneDate']], 'prévu la semaine suivante : noté appliqué dans le futur');

	}

	/**
	 * Avec le suivi du temps : le traitement retiré n'est pas fait, aucun temps n'est écrit, sans `TypeError` à la
	 * relecture du jour fait. La pile des transactions ne se lit pas : seule celle du test reste ouverte.
	 */
	public function testUpdateDoneWithTime(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$eTask = $this->getTreatment(self::WEEK_PAST);
		if($eTask->empty()) {
			return;
		}

		// Décor : un temps prévu posé tel quel, que `build()` n'aurait vérifié que positif ; il ne sert qu'à donner une durée au temps.
		Task::model()->update($eTask, ['timeExpected' => 2.0]);
		$eTask['timeExpected'] = 2.0;

		$timeBefore = $this->read($eTask)['time'];

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get();

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		$eTimesheet = new Timesheet([
			'structure' => $eTask['structure'],
			'user' => $eUser,
		]);

		TaskLib::updateDoneWithTime($eTask, $eTimesheet, self::WEEK_PAST);

		\user\ConnectionLib::setOnline($eUserInitial);

		$eTaskRead = $this->read($eTask);
		$this->assertEquals([Task::TODO, $timeBefore], [$eTaskRead['status'], $eTaskRead['time']], 'resté à faire, sans temps');
		$this->assertTrue(Task::model()->inTransaction(), 'le geste n\'a rien annulé');

	}

	/**
	 * Le jour posté par une bulle : un jour de la semaine cochée, passé, ou rien.
	 */
	public function testCheckDoneDate(): void {

		$this->setClock(self::TODAY.' 10:00:00');

		$this->assertEquals(NULL, TaskLib::checkDoneDate('', self::WEEK));
		$this->assertEquals('2026-11-02', TaskLib::checkDoneDate('2026-11-02', self::WEEK));
		$this->assertEquals(['Task::done.future'], $this->fails(fn() => TaskLib::checkDoneDate('2026-11-05', self::WEEK)), 'demain');

		foreach(['2026-10-21', 'abc'] as $date) {
			try {
				TaskLib::checkDoneDate($date, self::WEEK);
				$this->assertTrue(FALSE, $date.' hors de la semaine');
			} catch(\NotExpectedAction) {
				$this->assertTrue(TRUE);
			}
		}

		$this->assertEquals([], $this->fails(fn() => TaskLib::validateDoneWeekPast(self::WEEK)), 'la semaine courante a des jours passés');
		$this->assertEquals(['Task::done.future'], $this->fails(fn() => TaskLib::validateDoneWeekPast(self::WEEK_NEXT)), 'une semaine à venir n\'en a pas');

	}

}
?>
