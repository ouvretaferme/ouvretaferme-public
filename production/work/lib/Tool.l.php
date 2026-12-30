<?php
namespace work;

class ToolLib extends ToolCrud {

	use \ModuleDeferred;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'action', 'stock', 'comment', 'routineName', 'routineValue'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): \Closure {
		return function(Tool $e) use($origin) {

			if($e->isStandaloneRoutine()) {
				$properties = ['name', 'stock', 'comment', 'routineName', 'routineValue'];
			} else {
				$properties = ToolLib::getPropertiesCreate();
			}

			if(\toolbox\EquipmentLib::isFollowed($e)) {
				$properties = array_values(array_diff($properties, ['stock']));

				// L'API ne connaît pas le carnet : un corps sans compteur le couperait.
				if($origin !== 'api') {
					$properties[] = 'meter';
				}
			}

			return $properties;

		};
	}

	public static function deferred(\structure\Structure $eStructure): \Collection {

		$callback = fn() => Tool::model()
			->select([
				'id', 'name', 'vignette', 'action',
				'routineName', 'routineValue'
			])
			->whereStructure($eStructure)
			->getCollection(index: 'id');

		return self::getCache($eStructure['id'], $callback);

	}

	public static function countByStructure(\structure\Structure $eStructure, ?string $routineName): array {

		self::applyWhereRoutineName($routineName);

		return Tool::model()
			->select([
				// SUM() d'aucune ligne vaut NULL : une structure sans ce matériel en compte 0
				Tool::ACTIVE => new \Sql('COALESCE(SUM(status = "'.Tool::ACTIVE.'"), 0)', 'int'),
				Tool::INACTIVE => new \Sql('COALESCE(SUM(status = "'.Tool::INACTIVE.'"), 0)', 'int')
			])
			->whereStructure($eStructure)
			->get()
			->getArrayCopy() ?: [Tool::ACTIVE => 0, Tool::INACTIVE => 0];

	}

	public static function getNewTool(\structure\Structure $eStructure, ?string $routineName, ?string $amm = NULL): Tool {

		$eTool = new \work\Tool([
			'structure' => $eStructure,
			'name' => NULL,
			'routineName' => $routineName,
			'routineValue' => []
		]);

		// Une routine ne s'enregistre qu'avec son action : elle est choisie d'avance, cachée pour un produit, encore
		// modifiable pour un matériel (un plateau ouvert depuis la Pépinière)
		if($routineName !== NULL) {
			$eTool['action'] = $eTool->getActionFromRoutine($eStructure);
		}

		if($routineName === 'phyto') {
			self::loadPhyto($eTool, $amm, FALSE);
		}

		return $eTool;

	}

	/**
	 * L'intervention à laquelle la création lie d'avance le matériel, quand elle s'ouvre depuis l'étape d'une série
	 * (`ToolUi::getAutocompleteCreate()`). Elle se prend parmi les interventions de la structure (`$cAction`), et une
	 * intervention d'une autre structure laisse le matériel polyvalent.
	 */
	public static function getActionChosen(\Collection $cAction, ?int $action): Action {

		return $cAction->find(fn(Action $eAction) => $eAction['id'] === $action, limit: 1, default: new Action());

	}

	/**
	 * Ce que le champ d'un produit de traitement affiche : le produit du catalogue choisi, ses
	 * usages autorisés sur les espèces de la structure, ou la saisie à la main.
	 */
	public static function loadPhyto(Tool $eTool, ?string $amm, bool $manual, ?string $query = NULL): void {

		$eTool->expects(['structure']);

		$eTool->add([
			'phytoReprise' => FALSE,
			'phytoTasks' => NULL,
			'phytoTasksKept' => NULL,
		]);

		$eTool['phytoQuery'] = $query;

		$eTool['ePhyto'] = ($amm === NULL) ? new \reference\Phyto() : \reference\PhytoLib::getByAmm($amm);
		$eTool['phytoManual'] = ($manual and $eTool['ePhyto']->empty());

		if($eTool['ePhyto']->empty()) {
			$eTool['cPhytoUsage'] = new \Collection();
		} else {
			$eTool['cPhytoUsage'] = \reference\PhytoUsageLib::getByProductForPlants($eTool['ePhyto'], \plant\PlantLib::getByStructure($eTool['structure']));
		}

		if($eTool['phytoReprise'] and $eTool['ePhyto']->notEmpty()) {
			$eTool['eToolPhytoSame'] = self::getPhytoByAmm($eTool['structure'], $eTool['ePhyto']['amm'], $eTool);
		} else {
			$eTool['eToolPhytoSame'] = new Tool();
		}

	}

	/**
	 * Un matériel noté sur des traitements devient leur produit (carte de reprise du carnet de
	 * traitement). Si le produit choisi est déjà enregistré sous la même AMM, c'est lui que les
	 * traitements reçoivent (`ToolLib::update()`), et le formulaire le dit.
	 */
	public static function loadPhytoReprise(Tool $eTool, ?string $amm, bool $manual = FALSE, ?string $query = NULL): void {

		$eTool['routineName'] = 'phyto';
		$eTool['routineValue'] = [];
		$eTool['phytoReprise'] = TRUE;
		[
			'product' => $eTool['phytoTasks'],
			'tool' => $eTool['phytoTasksKept']
		] = \series\TaskLib::countByTool($eTool);

		self::loadPhyto($eTool, $amm, $manual, $query);

	}

	public static function getFromQuery(string $query, \structure\Structure $eStructure, Action $eAction, ?array $properties = []): \Collection {

		if($query !== '') {
			Tool::model()->whereName('LIKE', '%'.$query.'%');
		}

		if($eAction->notEmpty()) {
			Tool::model()->where('action IS NULL or action = '.$eAction['id']);
			self::applyWhereRoutineName(NULL);
		}

		return Tool::model()
			->select($properties ?: Tool::getSelection())
			->whereStructure($eStructure)
			->whereStatus(Tool::ACTIVE)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	public static function getActiveByName(\structure\Structure $eStructure, string $name): Tool {

		return Tool::model()
			->select(['id', 'routineName'])
			->whereStructure($eStructure)
			->whereName($name)
			->whereStatus(Tool::ACTIVE)
			->get();

	}

	/**
	 * Un matériel nommé dans la frise d'une série (CultivationLib::createToolsNew()) : plusieurs étapes enregistrées
	 * ensemble peuvent nommer le même, la première le crée et les suivantes le retrouvent par son nom, que l'index
	 * unique réserve. Un matériel actif de ce nom, même rattaché à une autre action, est repris tel quel.
	 */
	public static function createByName(Tool $e): Tool {

		$eToolExisting = self::getActiveByName($e['structure'], $e['name']);

		if($eToolExisting->notEmpty()) {
			return $eToolExisting;
		}

		self::create($e);

		return $e;

	}

	public static function getOneByStructure(\structure\Structure $eStructure, mixed $id): Tool {

		return Tool::model()
			->select(Tool::getSelection())
			->whereStructure($eStructure)
			->whereId($id)
			->get();

	}

	public static function getTraysByStructure(\structure\Structure $eStructure): \Collection|\Element {

		return \work\ToolLib::getByStructure($eStructure, routineName: 'tray');

	}

	public static function getByStructure(\structure\Structure $eStructure, mixed $id = NULL, ?string $routineName = NULL, \Search $search = new \Search()): \Collection|\Element {

		$expects = 'collection';

		if($id !== NULL) {
			$expects = 'element';
			Tool::model()->whereId($id);
		}

		if($search->get('name')) {
			Tool::model()->whereName('LIKE', '%'.$search->get('name').'%');
		}

		self::applyWhereRoutineName($routineName);

		if($search->get('action') and $search->get('action')->notEmpty()) {
			Tool::model()->whereAction($search->get('action'));
		}

		if($search->get('status')) {
			Tool::model()->whereStatus($search->get('status'));
		} else {
			Tool::model()->whereStatus(Tool::ACTIVE);
		}

		Tool::model()
			->select(Tool::getSelection())
			->whereStructure($eStructure);

		if($expects === 'element') {
			return Tool::model()->get();
		} else {
			return Tool::model()
				->getCollection(NULL, NULL, 'id')
				->sort('name', natural: TRUE);
		}

	}

	private static function applyWhereRoutineName(?string $routineName): void {

		if($routineName) {
			Tool::model()->whereRoutineName($routineName);
		} else {
			self::whereNotProduct()->call(Tool::model());
		}

	}

	/**
	 * Le matériel qui n'est pas un produit : sans routine, ou d'une routine qui n'est pas autonome.
	 */
	private static function whereNotProduct(): \Closure {

		return function() {

			$this->or(
				fn() => $this->whereRoutineName(NULL),
				fn() => $this->whereRoutineName('NOT IN', RoutineLib::getProducts())
			);

		};

	}

	/**
	 * Le formulaire ne rend le champ que si cette liste a au moins une ligne, et un champ absent ne
	 * poste rien, si bien que build() viderait le matériel de l'élément. Le matériel qu'il porte
	 * déjà est donc proposé avec le matériel actif de l'action, même archivé, supprimé ou rangé là
	 * par une fusion, pour que le champ reposte ce qu'il montre.
	 */
	public static function getForWork(\structure\Structure $eStructure, Action $eAction, array $tools = []): \Collection {

		if($eAction->empty()) {
			return new \Collection();
		}

		$whereForAction = self::whereForAction($eAction);

		return Tool::model()
			->select([
				'id', 'name'
			])
			->whereStructure($eStructure)
			->or(
				function() use($whereForAction) {
					$this->whereStatus(Tool::ACTIVE);
					$whereForAction->call($this);
				},
				fn() => $this->whereId('IN', $tools)
			)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	/**
	 * `$toolsKept` est ce que l'élément porte en base : `build()` le garde tel quel, même quand une
	 * fusion y a rangé un produit qui n'a pas d'autre place dans cette action.
	 */
	public static function filterForWork(\structure\Structure $eStructure, Action $eAction, array $tools, array $toolsKept): array {

		$whereForAction = self::whereForAction($eAction);

		return Tool::model()
			->whereId('IN', $tools)
			->whereStructure($eStructure)
			->or(
				fn() => $whereForAction->call($this),
				fn() => $this->whereId('IN', $toolsKept)
			)
			->getColumn('id');

	}

	/**
	 * Le matériel qu'une action propose : rattaché à elle ou à aucune, et qui n'est pas un produit.
	 */
	private static function whereForAction(Action $eAction): \Closure {

		// Lue ici et non dans la fonction rendue : le modèle qui l'exécute ne voit pas les méthodes privées de ce Lib.
		$whereNotProduct = self::whereNotProduct();

		return function() use($eAction, $whereNotProduct) {

			$whereNotProduct->call($this);
			$this->where('action IS NULL or action = '.$eAction['id']);

		};

	}

	/**
	 * Le matériel posté que `$e` retire, NULL s'il n'en reste aucun : ce que cite la série ou l'itinéraire, ou ce qu'elle
	 * retirait déjà, quelle que soit son action, sans les produits ni les plateaux. Il entre dans ses `tools`, déjà
	 * construits, qui portent tout son matériel.
	 */
	public static function applyRemoval(\series\Task|\sequence\Flow $e, \series\Series|\sequence\Sequence $eElementParent, ?array $tools): ?array {

		$tools = array_map(intval(...), array_diff($tools ?? [], ['']));

		if($tools === []) {
			return NULL;
		}

		$e->expects(['structure', 'tools']);

		$toolsAllowed = [
			...match($eElementParent::class) {
				\series\Series::class => \series\TaskLib::getToolsBySeries($e['structure'], $eElementParent),
				\sequence\Sequence::class => \sequence\FlowLib::getToolsBySequence($e['structure'], $eElementParent),
			},
			...($e->exists() ? $e['toolsRemoved'] ?? [] : [])
		];

		$toolsRemoved = Tool::model()
			->select(['id', 'routineName'])
			->whereId('IN', array_intersect($tools, $toolsAllowed))
			->whereStructure($e['structure'])
			->sort('id')
			->getCollection()
			->find(fn(Tool $eTool) => $eTool->isRemovable())
			->getIds();

		if($toolsRemoved === []) {
			return NULL;
		}

		$e['tools'] = array_values(array_unique([...$e['tools'], ...$toolsRemoved]));

		return $toolsRemoved;

	}

	/**
	 * Le nombre de chaque matériel, tel qu'il est posté ou lu, `{id: nombre}` : chaque valeur est vide, ou un nombre que
	 * le stock d'un matériel admettrait. Les clés ne se jugent pas ici, `filterQuantities()` ne gardant que le matériel de
	 * l'élément.
	 */
	public static function isQuantities(mixed $quantities): bool {

		if($quantities === NULL) {
			return TRUE;
		}

		if(is_array($quantities) === FALSE) {
			return FALSE;
		}

		return array_all($quantities, fn(mixed $quantity): bool => Tool::model()->check('stock', ($quantity === '') ? NULL : $quantity));

	}

	/**
	 * Les nombres d'une table qu'`isQuantities()` a admise, pour le seul matériel de `$tools`. Elle se relit en partant de
	 * `$tools` et jamais de ses clés : une clé qui n'est pas un identifiant arrêterait l'export de la structure.
	 */
	public static function filterQuantities(?array $quantities, array $tools): ?array {

		$quantitiesKept = [];

		foreach($tools as $tool) {

			$quantity = $quantities[$tool] ?? '';

			if($quantity !== '') {
				$quantitiesKept[$tool] = (int)$quantity;
			}

		}

		return ($quantitiesKept === []) ? NULL : $quantitiesKept;

	}

	/**
	 * Le matériel que cite une intervention, une répétition ou une intervention d'itinéraire, par identifiant : son nombre
	 * (`quantity`, NULL quand il n'est pas saisi, alors que 0 l'est) et s'il est retiré au lieu d'être posé (`removed`).
	 *
	 * Les trois colonnes se lisent par ici, où `tools` fait foi : ce que les deux autres disent d'un matériel que l'élément
	 * ne cite plus n'en sort pas. En base, elles le perdent quand `tools` s'écrit (`prepareUses()`).
	 */
	public static function getUses(\Element $e): array {

		$e->expects(['tools', 'toolsQuantity', 'toolsRemoved']);

		$uses = [];

		foreach($e['tools'] as $tool) {

			$uses[$tool] = [
				'quantity' => $e['toolsQuantity'][$tool] ?? NULL,
				'removed' => in_array($tool, $e['toolsRemoved'] ?? [], TRUE)
			];

		}

		return $uses;

	}

	/**
	 * L'inverse de `getUses()`, sur les trois colonnes de l'élément. L'écriture reste au Lib de l'élément.
	 */
	public static function applyUses(\Element $e, array $uses): void {

		$e['tools'] = array_keys($uses);
		$e['toolsQuantity'] = self::getUsesQuantity($uses);
		$e['toolsRemoved'] = self::getUsesRemoved($uses);

	}

	/**
	 * Pour les Lib qui modifient `tools`, parfois sans les deux autres colonnes (l'API, la saisie rapide, la tuile de la
	 * frise, la Pépinière) : elles s'écrivent avec lui, sans ce qu'elles disaient du matériel que l'élément ne cite plus.
	 * Remis plus tard, ce matériel est donc posé, sans nombre.
	 */
	public static function prepareUses(\Element $e, array &$properties): void {

		if(in_array('tools', $properties) === FALSE) {
			return;
		}

		self::applyUses($e, self::getUses($e));

		$properties = array_unique([...$properties, 'toolsQuantity', 'toolsRemoved']);

	}

	public static function getUsesQuantity(array $uses): ?array {

		$quantities = array_filter(array_map(fn(array $use) => $use['quantity'], $uses), fn(?int $quantity) => $quantity !== NULL);

		return ($quantities === []) ? NULL : $quantities;

	}

	public static function getUsesRemoved(array $uses): ?array {

		$tools = array_keys(self::filterUsesRemoved($uses));

		return ($tools === []) ? NULL : $tools;

	}

	/** Les seules utilisations qui retirent, dans la forme de `getUses()`. */
	public static function filterUsesRemoved(array $uses): array {
		return array_filter($uses, fn(array $use) => $use['removed']);
	}

	/** Le matériel que l'élément pose, sans celui qu'il retire. */
	public static function getLaid(\Element $e): array {
		return array_keys(array_filter(self::getUses($e), fn(array $use) => $use['removed'] === FALSE));
	}

	/** Le matériel que cite l'élément quand `$tools` remplace celui qu'il pose : ce qu'il retire y reste. */
	public static function replaceLaid(\Element $e, array $tools): array {
		return array_values(array_unique([...$tools, ...(self::getUsesRemoved(self::getUses($e)) ?? [])]));
	}

	/**
	 * Le matériel en place après chaque intervention d'une série ou d'un itinéraire, `[intervention => [matériel => nombre]]`.
	 * Un matériel qui n'y est pas n'est plus en place, et un nombre NULL dit qu'aucune pose ne l'a compté.
	 *
	 * Les interventions d'une série viennent dans l'ordre du calendrier (`\series\TaskLib::getBySeries()`). Celles d'un
	 * itinéraire se rangent ici, par saison, année et semaine, puis dans l'ordre choisi à l'écran, que
	 * `\sequence\FlowLib::getBySequence()` ne suit pas. `$c` peut réunir plusieurs séries, comptées chacune à part. Une
	 * intervention sans semaine ou hors série n'a pas de place dans le calendrier d'une série, et ne figure pas dans le résultat.
	 *
	 * Une répétition cite son matériel à chaque occurrence sans le reposer : elle compte une seule fois, au plus grand nombre
	 * dit jusque-là (décidé le 2026-12-22). Une fois tout retiré, elle compte à nouveau à son occurrence suivante, sauf si
	 * elle tombe la semaine d'un retrait qui ne laisse rien en place, même s'il n'a rien trouvé à retirer.
	 *
	 * Dans un itinéraire, une intervention étalée sur plusieurs semaines ou plusieurs années compte une fois, à la première.
	 * Un retrait total posé avant sa dernière semaine y vaut donc jusqu'au bout, alors que la répétition qu'elle devient
	 * dans la série repose le matériel à son occurrence suivante.
	 */
	public static function getInPlace(\structure\Structure $eStructure, \Collection $c): array {
		return array_map(fn(array $count) => $count['inPlace'], self::countUses($eStructure, $c));
	}

	/**
	 * Ce que chaque intervention pose ou retire, dans la forme de `getUses()`, réduit pour une occurrence à ce qu'elle ajoute
	 * à sa répétition. Données à des interventions qui ne se répètent pas, ces utilisations laissent le même matériel en
	 * place (`getInPlace()`, qui dit ce que `$c` attend).
	 *
	 * Une occurrence cite sans nombre le matériel dont le nombre posé est déjà compté. Elle ne cite plus celui dont le
	 * nombre retiré l'est déjà, ni celui qu'elle poserait la semaine où il est retiré en entier.
	 */
	public static function getUsesCounted(\structure\Structure $eStructure, \Collection $c): array {
		return array_map(fn(array $count) => $count['uses'], self::countUses($eStructure, $c));
	}

	/**
	 * Ce que chaque intervention retire (`toolsTaken`) et ce qui retire plus tard le matériel qu'elle pose
	 * (`toolsDepartures`), posés sur les interventions de `$c`, qui est ce qu'attend `getInPlace()`.
	 *
	 * `toolsTaken` est indexé par matériel, `quantity` le nombre retiré et `left` ce qui reste ensuite. Le nombre dit ne
	 * dépasse pas ce qui était en place, et NULL dit qu'il ne se connait pas : rien n'était en place, ou rien de compté.
	 *
	 * `toolsDepartures` porte par matériel ses retraits (`getDeparture()`) dans l'ordre du calendrier, jusqu'à celui qui ne
	 * laisse rien. Un retrait est partagé (`shared`) quand plus de matériel était en place que cette pose n'en a compté : son
	 * nombre ne vaut plus pour elle seule. Tant que rien n'est compté, le partage ne se sait pas, et le nombre reste celui que
	 * l'intervention dit.
	 */
	public static function fillRemovals(\structure\Structure $eStructure, \Collection $c): void {

		$cElement = new \Collection();
		$hasRemoved = FALSE;

		foreach($c as $e) {

			$e['toolsTaken'] = self::getTakenUncounted($e);
			$e['toolsDepartures'] = [];

			$cElement[$e['id']] = $e;
			$hasRemoved = ($hasRemoved or $e['toolsTaken'] !== []);

		}

		if($hasRemoved === FALSE) {
			return;
		}

		$laid = [];
		$inPlaceBefore = [];

		foreach(self::countUses($eStructure, $c) as $id => ['place' => $place, 'inPlace' => $inPlace, 'uses' => $uses, 'taken' => $taken]) {

			$e = $cElement[$id];
			$e['toolsTaken'] = $taken + $e['toolsTaken'];

			foreach($uses as $tool => ['removed' => $removed]) {

				if($removed === FALSE) {

					if(array_key_exists($tool, $inPlace)) {
						$laid[$place][$tool][] = ['e' => $e, 'rest' => $e['toolsQuantity'][$tool] ?? NULL];
					}

					continue;

				}

				$before = $inPlaceBefore[$place][$tool] ?? NULL;
				$left = array_key_exists($tool, $inPlace) ? $inPlace[$tool] : 0;
				$quantity = ($before === NULL or $left === NULL) ? $e['toolsTaken'][$tool]['quantity'] : (($before - $left) ?: NULL);

				foreach($laid[$place][$tool] ?? [] as $key => ['e' => $eElementLaid, 'rest' => $rest]) {

					$shared = ($before !== NULL and $before > ($rest ?? 0));

					$departures = $eElementLaid['toolsDepartures'];
					$departures[$tool][] = ['quantity' => $quantity, 'left' => $left, 'shared' => $shared] + self::getDeparture($e, self::getRank($eElementLaid));
					$eElementLaid['toolsDepartures'] = $departures;

					$laid[$place][$tool][$key]['rest'] = ($shared or $rest === NULL or $quantity === NULL) ? NULL : $rest - $quantity;

				}

				if($left === 0) {
					unset($laid[$place][$tool]);
				}

			}

			$inPlaceBefore[$place] = $inPlace;

		}

	}

	/**
	 * Ce que retire une intervention qui n'a pas de place dans le calendrier d'une série, dans la forme de `fillRemovals()` :
	 * le nombre qu'elle dit, faute de savoir ce qui est en place.
	 */
	public static function getTakenUncounted(\Element $e): array {

		return array_map(
			fn(array $use) => ['quantity' => $use['quantity'], 'left' => NULL],
			self::filterUsesRemoved(self::getUses($e))
		);

	}

	/**
	 * Ce que le formulaire de `$e` lit du matériel de sa série ou de son itinéraire, `$c`, dans l'ordre du calendrier : le
	 * matériel qu'elle peut retirer (`cToolRemovable`, `getRemovable()`) et ce qui retire plus tard celui qu'elle pose
	 * (`toolsDepartures`, `fillRemovals()`), à sa place `$rank` dans le calendrier (`getRank()`), NULL sans semaine : `$c` est
	 * alors vide.
	 *
	 * `$c` porte l'intervention enregistrée, `$eElementSaved`, vide à la création. À sa place enregistrée, elle garde son ordre
	 * dans la semaine. À une autre, elle vient après les interventions de la semaine, et ce qui retire plus tard ce qu'elle
	 * pose ne se dit plus.
	 */
	public static function fillRemovable(\series\Task|\sequence\Flow $e, \Collection $c, \series\Task|\sequence\Flow $eElementSaved, string|array|null $rank): void {

		$isMoved = ($eElementSaved->empty() or self::getRank($eElementSaved) !== $rank);

		$cElementBefore = new \Collection();
		$cElementAfter = new \Collection();

		$eRepeat = new \series\Repeat();

		$e['toolsDepartures'] = [];

		if($isMoved === FALSE) {
			self::fillRemovals($e['structure'], $c);
		}

		$isPassed = FALSE;

		foreach($c as $eElement) {

			if($eElement->is($eElementSaved)) {

				$isPassed = TRUE;
				$eRepeat = self::getRepeat($eElement);

				if($isMoved === FALSE) {
					$e['toolsDepartures'] = $eElement['toolsDepartures'];
				}

			} else if($isMoved ? (self::getRank($eElement) <= $rank) : ($isPassed === FALSE)) {
				$cElementBefore[] = $eElement;
			} else {
				$cElementAfter[] = $eElement;
			}

		}

		$e['cToolRemovable'] = self::getRemovable($e, $cElementBefore, $cElementAfter, $eRepeat, $rank);

	}

	/**
	 * Ce que « Matériel à retirer » propose à l'intervention `$e` : le matériel que `$cElementBefore` laisse en place, et celui
	 * qu'elle retire déjà, même s'il n'y est plus. Chacun porte s'il est retiré (`removed`), le nombre enregistré
	 * (`quantity`), celui en place (`inPlace`, NULL quand il ne se connait pas) et l'intervention de `$cElementAfter` qui le retire
	 * (`departure`, dans la forme de `getDeparture()`, vide si aucune). Les deux collections sont dans l'ordre du calendrier.
	 *
	 * Une répétition `$eRepeat` dit à chaque occurrence tout ce qu'elle retire : ce que les précédentes ont déjà retiré
	 * (`repeated`) compte encore dans le nombre en place, et la suivante n'est pas une autre intervention qui le retire.
	 *
	 * Le matériel de l'action de `$e` vient d'abord, puis le dernier posé.
	 */
	private static function getRemovable(\series\Task|\sequence\Flow $e, \Collection $cElementBefore, \Collection $cElementAfter, \series\Repeat $eRepeat, string|array|null $rank): \Collection {

		$e->expects(['structure', 'action', 'toolsUses']);

		$usesRemoved = self::filterUsesRemoved($e['toolsUses']);

		['inPlace' => $inPlace, 'counted' => $counted] = array_last(self::countUses($e['structure'], $cElementBefore)) ?? ['inPlace' => [], 'counted' => []];

		$laidLast = [];

		foreach($cElementBefore as $position => $eElementBefore) {
			foreach(self::getLaid($eElementBefore) as $tool) {
				$laidLast[$tool] = $position;
			}
		}

		$departures = [];

		foreach($cElementAfter as $eElementAfter) {

			if($eRepeat->notEmpty() and self::getRepeat($eElementAfter)->is($eRepeat)) {
				continue;
			}

			foreach(self::getUsesRemoved(self::getUses($eElementAfter)) ?? [] as $tool) {
				$departures[$tool] ??= self::getDeparture($eElementAfter, $rank);
			}

		}

		$cTool = new \Collection();

		// Des copies : ce matériel vient d'un cache commun à tous les écrans de la structure (`deferred()`)
		foreach(self::askCollection(array_keys($inPlace + $usesRemoved), $e['structure']) as $eTool) {

			$tool = $eTool['id'];
			$repeated = $eRepeat->empty() ? 0 : ($counted[$tool]['removed'][$eRepeat['id']] ?? 0);

			$eToolRemovable = clone $eTool;
			$eToolRemovable['removed'] = array_key_exists($tool, $usesRemoved);
			$eToolRemovable['quantity'] = $usesRemoved[$tool]['quantity'] ?? NULL;
			// Un matériel posé à 0, compté sur une autre série, n'a pas de nombre à retirer
			$eToolRemovable['inPlace'] = (($inPlace[$tool] ?? 0) === 0) ? NULL : $inPlace[$tool] + $repeated;
			$eToolRemovable['repeated'] = $repeated;
			$eToolRemovable['departure'] = $departures[$tool] ?? [];

			$cTool[] = $eToolRemovable;

		}

		$order = fn(Tool $eTool): array => [$eTool['action']->is($e['action']) === FALSE, -($laidLast[$eTool['id']] ?? -1), $eTool['id']];

		return $cTool->sort(fn(Tool $eTool1, Tool $eTool2) => $order($eTool1) <=> $order($eTool2));

	}

	/**
	 * L'intervention qui retire du matériel, le numéro de sa semaine, sa place dans le calendrier et si elle est faite. Son
	 * année et sa saison n'y sont que si elles diffèrent de celles de `$rankFrom`, la place d'où l'on parle. L'année d'une
	 * étape est relative à la saison (-1, 0 ou 1), celle d'une intervention est celle du calendrier.
	 */
	private static function getDeparture(\series\Task|\sequence\Flow $e, string|array $rankFrom): array {

		$rank = self::getRank($e);

		[$season, $year, $week] = ($e instanceof \sequence\Flow) ? $rank : [NULL, week_year($rank), week_number($rank)];
		[$seasonFrom, $yearFrom] = ($e instanceof \sequence\Flow) ? $rankFrom : [NULL, week_year($rankFrom)];

		return [
			'e' => $e,
			'week' => $week,
			'year' => ($year === $yearFrom) ? NULL : $year,
			'season' => ($season === $seasonFrom) ? NULL : $season,
			'rank' => $rank,
			'done' => ($e instanceof \series\Task and $e['doneWeek'] !== NULL)
		];

	}

	/** La place d'une intervention dans son calendrier, qui se compare par `<=>` : sa semaine, ou sa place dans l'itinéraire. */
	private static function getRank(\series\Task|\sequence\Flow $e): string|array|null {
		return ($e instanceof \sequence\Flow) ? \sequence\FlowLib::getRank($e) : ($e['doneWeek'] ?? $e['plannedWeek']);
	}

	/** Une étape d'itinéraire ne se répète pas : étalée sur plusieurs semaines, elle compte à la première. */
	private static function getRepeat(\series\Task|\sequence\Flow $e): \series\Repeat {
		return ($e instanceof \sequence\Flow) ? new \series\Repeat() : $e['repeat'];
	}

	/**
	 * Par intervention, dans l'ordre du calendrier : sa série ou son itinéraire (`place`), ce qui est en place après elle
	 * (`getInPlace()`), ce qu'elle ajoute à sa répétition (`getUsesCounted()`), ce qu'elle retire (`fillRemovals()`) et le
	 * nombre que chaque répétition a compté jusque-là (`counted`, `[matériel => ['laid' ou 'removed' => [répétition => nombre]]]`).
	 */
	private static function countUses(\structure\Structure $eStructure, \Collection $c): array {

		$cTool = self::deferred($eStructure);

		if($c->notEmpty() and $c->first() instanceof \sequence\Flow) {
			$c = \sequence\FlowLib::sortByCalendar($c);
		}

		$inPlace = [];
		$counted = [];
		$cleared = [];

		$output = [];

		foreach($c as $e) {

			if($e instanceof \series\Task) {

				$e->expects(['series', 'plannedWeek', 'doneWeek', 'repeat']);

				$week = self::getRank($e);

				if($e['series']->empty() or $week === NULL) {
					continue;
				}

				$place = $e['series']['id'];

			} else {

				$place = $e['sequence']['id'];
				$week = NULL;

			}

			$eRepeat = self::getRepeat($e);

			$inPlace[$place] ??= [];

			$uses = self::getUses($e);
			$taken = [];

			foreach($uses as $tool => ['quantity' => $quantity, 'removed' => $removed]) {

				// Un matériel effacé peut rester cité par une répétition
				if($cTool->offsetExists($tool) === FALSE or $cTool[$tool]->isRemovable() === FALSE) {
					continue;
				}

				$quantitySaid = $quantity;
				$already = NULL;

				if($eRepeat->notEmpty()) {

					// L'ordre de deux interventions d'une même semaine n'est pas toujours choisi : l'occurrence de la semaine où
					// tout est retiré ne repose pas ce que sa répétition avait posé
					if($removed === FALSE and ($cleared[$place][$tool][$eRepeat['id']] ?? NULL) === $week) {
						unset($uses[$tool]);
						continue;
					}

					$gesture = $removed ? 'removed' : 'laid';
					$already = $counted[$place][$tool][$gesture][$eRepeat['id']] ?? NULL;

					$counted[$place][$tool][$gesture][$eRepeat['id']] = ($quantity === NULL) ? $already : max($already ?? 0, $quantity);

					if($quantity !== NULL and $already !== NULL) {

						if($quantity > $already) {
							$quantity -= $already;
						} else if($removed) {

							$taken[$tool] = [
								'quantity' => $quantitySaid,
								'left' => array_key_exists($tool, $inPlace[$place]) ? $inPlace[$place][$tool] : 0
							];

							unset($uses[$tool]);
							continue;

						} else {
							$quantity = NULL;
						}

						$uses[$tool]['quantity'] = $quantity;

					}

				}

				$known = $inPlace[$place][$tool] ?? NULL;

				if($removed) {

					if($known !== NULL) {
						// Ce que la répétition a déjà retiré s'ajoute à ce que cette occurrence retire encore
						$quantityTaken = ($already ?? 0) + min($quantity ?? $known, $known);
						$taken[$tool]['quantity'] = ($quantityTaken === 0) ? NULL : $quantityTaken;
					} else {
						$taken[$tool]['quantity'] = array_key_exists($tool, $inPlace[$place]) ? $quantitySaid : NULL;
					}

				}

				if($removed === FALSE) {

					$inPlace[$place][$tool] = ($quantity === NULL) ? $known : ($known ?? 0) + $quantity;

				} else if(
					$quantity === NULL or
					array_key_exists($tool, $inPlace[$place]) === FALSE or
					($known !== NULL and $quantity >= $known)
				) {

					// Les répétitions qui l'avaient posé, y compris avant un retrait total précédent
					foreach(array_keys(($counted[$place][$tool]['laid'] ?? []) + ($cleared[$place][$tool] ?? [])) as $repeat) {
						$cleared[$place][$tool][$repeat] = $week;
					}

					unset($inPlace[$place][$tool], $counted[$place][$tool]);

				} else if($known !== NULL) {

					$inPlace[$place][$tool] = $known - $quantity;

				}

				if($removed) {
					$taken[$tool]['left'] = array_key_exists($tool, $inPlace[$place]) ? $inPlace[$place][$tool] : 0;
				}

			}

			$output[$e['id']] = [
				'place' => $place,
				'inPlace' => $inPlace[$place],
				'uses' => $uses,
				'taken' => $taken,
				'counted' => $counted[$place] ?? []
			];

		}

		return $output;

	}

	public static function filterProducts(\structure\Structure $eStructure, string $routineName, array $products): array {

		return Tool::model()
			->whereId('IN', array_map(intval(...), array_diff($products, [''])))
			->whereStructure($eStructure)
			->whereRoutineName($routineName)
			->getColumn('id');

	}

	/**
	 * Le formulaire ne rend le champ que si cette liste a au moins une ligne, et un champ absent ne
	 * poste rien, si bien que build() viderait les produits de l'élément. Les produits qu'il porte
	 * déjà, même archivés ou supprimés, sont donc proposés avec les produits actifs, pour que le
	 * champ reposte ce qu'il montre.
	 */
	public static function getProductsForWork(\structure\Structure $eStructure, Action $eAction, array $products = []): \Collection {

		$routineName = RoutineLib::getProductByAction($eAction);

		if($routineName === NULL) {
			return new \Collection();
		}

		return Tool::model()
			->select(Tool::getSelection())
			->whereStructure($eStructure)
			->or(
				fn() => $this->whereStatus(Tool::ACTIVE),
				fn() => $this->whereId('IN', $products)
			)
			->whereRoutineName($routineName)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	/**
	 * Une structure en agriculture biologique, ou en conversion, ne se voit proposer que les produits
	 * que le catalogue E-Phy dit utilisables en bio.
	 */
	public static function isOrganicOnly(\structure\Structure $eStructure): bool {

		$eStructure->expects(['organic']);

		return in_array($eStructure['organic'], [\structure\Structure::YES, \structure\Structure::CONVERSION], TRUE);

	}

	public static function getProductsFromQuery(string $query, \structure\Structure $eStructure, string $routineName, array $exclude = []): \Collection {

		if($query !== '') {

			$conditions = [
				fn() => $this->whereName('LIKE', '%'.$query.'%'),
			];

			// « Essenciel » doit trouver « Essen'ciel », comme dans le catalogue (\reference\PhytoLib).
			$compact = preg_replace('/[^\p{L}\p{N}]+/u', '', $query);

			if($compact !== '') {
				$conditions[] = fn() => $this->where('REGEXP_REPLACE(name, "[^[:alnum:]]", "") LIKE '.Tool::model()->format('%'.mb_strtolower($compact).'%'));
			}

			Tool::model()->or(...$conditions);

		}

		// Un produit saisi hors catalogue n'a pas d'AMM, donc rien qui dise s'il est utilisable en bio : il reste à qui l'a saisi.
		$organic = ($routineName === 'phyto' and self::isOrganicOnly($eStructure));

		return Tool::model()
			->select(Tool::getSelection())
			->whereId('NOT IN', $exclude, if: $exclude !== [])
			->where('(JSON_TYPE(JSON_EXTRACT(routineValue, "$.amm")) = "NULL" OR JSON_EXTRACT(routineValue, "$.organic") = TRUE)', if: $organic)
			->whereStructure($eStructure)
			->whereStatus(Tool::ACTIVE)
			->whereRoutineName($routineName)
			->getCollection()
			->sort('name', natural: TRUE);

	}

	/**
	 * Pose sur chaque produit de traitement sa ligne du catalogue (`ePhyto`), qui dit si son
	 * AMM a été retirée depuis qu'il a été noté. Vide pour un produit saisi hors catalogue, et pour un
	 * produit dont l'AMM n'y est plus : il n'est plus utilisable.
	 */
	public static function fillPhytoProduct(\Collection $cTool): void {

		$amms = [];

		foreach($cTool as $eTool) {
			if($eTool['routineName'] === 'phyto' and $eTool['routineValue']['amm'] !== NULL) {
				$amms[] = $eTool['routineValue']['amm'];
			}
		}

		$cPhyto = ($amms === []) ? new \Collection() : \reference\Phyto::model()
			->select(['amm', 'status', 'usableUntil'])
			->whereAmm('IN', $amms)
			->getCollection(index: 'amm');

		foreach($cTool as $eTool) {

			$amm = ($eTool['routineName'] === 'phyto') ? $eTool['routineValue']['amm'] : NULL;

			$eTool['ePhyto'] = ($amm !== NULL and $cPhyto->offsetExists($amm)) ? $cPhyto[$amm] : new \reference\Phyto();

		}

	}

	/**
	 * Les produits du catalogue que la structure n'a pas encore, quelques-uns par ordre alphabétique
	 * quand rien n'est saisi, et combien d'autres la liste laisse de côté (`others`).
	 */
	public static function getPhytoCatalogFromQuery(string $query, \structure\Structure $eStructure): array {

		$amms = array_keys(self::getPhytoIdsByAmm($eStructure));

		$organic = self::isOrganicOnly($eStructure);
		$limit = (trim($query) === '') ? 5 : 10;

		$cPhyto = \reference\PhytoLib::getCatalog($query, $organic, $limit, $amms);
		$others = ($cPhyto->count() < $limit) ? 0 : \reference\PhytoLib::countCatalog($query, $organic, $amms) - $cPhyto->count();

		self::fillPhytoCatalog($eStructure, $cPhyto);

		return [
			'cPhyto' => $cPhyto,
			'others' => $others,
		];

	}

	// Un NULL dans la liste d'un NOT IN écarterait toutes les lignes : un produit saisi hors catalogue n'y entre pas.
	public static function getPhytoIdsByAmm(\structure\Structure $eStructure): array {

		$cTool = Tool::model()
			->select([
				'id',
				'amm' => new \Sql('JSON_UNQUOTE(JSON_EXTRACT(routineValue, "$.amm"))', 'string')
			])
			->whereStructure($eStructure)
			->whereRoutineName('phyto')
			->whereStatus('!=', Tool::DELETED)
			->where('JSON_TYPE(JSON_EXTRACT(routineValue, "$.amm")) = "STRING"')
			->getCollection();

		$ids = [];

		foreach($cTool as $eTool) {
			$ids[$eTool['amm']] = $eTool['id'];
		}

		return $ids;

	}

	private static function fillPhytoCatalog(\structure\Structure $eStructure, \Collection $cPhyto): void {

		if($cPhyto->empty()) {
			return;
		}

		$cPlant = \plant\PlantLib::getByStructure($eStructure);

		foreach($cPhyto as $ePhyto) {
			$ePhyto['treatment'] = (\reference\PhytoUsageLib::getDefaultDose(\reference\PhytoUsageLib::getByProductForPlants($ePhyto, $cPlant)) ?? ['dose' => NULL, 'unit' => \reference\PhytoUsageLib::getDefaultUnit($ePhyto)]) + [
				'water' => NULL,
				'readyToUse' => $ePhyto->isReadyToUse()
			];
		}

	}

	public static function getPhytoByAmm(\structure\Structure $eStructure, string $amm, Tool $eToolExclude = new Tool()): Tool {

		return Tool::model()
			->select(Tool::getSelection())
			->whereStructure($eStructure)
			->whereRoutineName('phyto')
			->whereStatus('!=', Tool::DELETED)
			->whereId('!=', $eToolExclude, if: $eToolExclude->notEmpty())
			->where('JSON_UNQUOTE(JSON_EXTRACT(routineValue, "$.amm")) = '.Tool::model()->format($amm))
			->get();

	}

	/**
	 * Le doublon se refuse à la construction : l'index unique ne lèverait qu'au milieu de
	 * l'enregistrement de l'intervention, qui crée le produit (TaskLib::prepareProducts()).
	 */
	public static function getNewPhyto(\structure\Structure $eStructure, array $input): Tool {

		$eTool = self::getNewTool($eStructure, 'phyto');
		$eTool->build(['name'], $input);

		if(
			$eTool['name'] !== NULL and
			Tool::model()
				->whereStructure($eStructure)
				->whereName($eTool['name'])
				->whereStatus(Tool::ACTIVE)
				->exists()
		) {
			Tool::fail('name.duplicate');
		}

		return $eTool;

	}

	/**
	 * La dose de l'intervention devient celle du produit, comme pour un produit du catalogue.
	 * Des interventions construites ensemble (plusieurs séries, plusieurs traitements) portent
	 * chacune le produit à créer : la première le crée, les suivantes le retrouvent par son nom,
	 * que l'index unique réserve.
	 */
	public static function createPhytoNew(Tool $eTool, ?array $treatment): Tool {

		$eToolCreated = Tool::model()
			->select(Tool::getSelection())
			->whereStructure($eTool['structure'])
			->whereRoutineName('phyto')
			->whereName($eTool['name'])
			->whereStatus(Tool::ACTIVE)
			->get();

		if($eToolCreated->notEmpty()) {
			return $eToolCreated;
		}

		$fw = new \FailWatch();

		$eTool->build(['routineValue'], [
			'routineValue' => [
				'dose' => $treatment['dose'] ?? NULL,
				'unit' => $treatment['unit'] ?? NULL,
				'water' => $treatment['water'] ?? NULL,
			]
		]);

		// La construction de l'intervention a déjà exigé la dose et l'unité : un refus ici est un défaut du code.
		$fw->validate(onKo: fn() => throw new \Exception('Phyto product '.$eTool['name'].' could not be built'));

		self::create($eTool);

		return $eTool;

	}

	public static function createPhytoFromCatalog(\structure\Structure $eStructure, \reference\Phyto $ePhyto, ?array $treatment): Tool {

		$eTool = self::getPhytoByAmm($eStructure, $ePhyto['amm']);

		if($eTool->notEmpty()) {
			return $eTool;
		}

		$eTool = self::getNewTool($eStructure, 'phyto');

		$fw = new \FailWatch();

		$eTool->build(['name', 'routineValue'], [
			'name' => self::getFreeName($eStructure, $ePhyto),
			'routineValue' => [
				'amm' => $ePhyto['amm'],
				'dose' => $treatment['dose'] ?? NULL,
				'unit' => $treatment['unit'] ?? NULL,
				'water' => $treatment['water'] ?? NULL,
			]
		]);

		// La construction de l'intervention a déjà exigé la dose et l'unité : un refus ici est un défaut du code.
		$fw->validate(onKo: fn() => throw new \Exception('Phyto product '.$ePhyto['amm'].' could not be built'));

		self::create($eTool);

		return $eTool;

	}

	/**
	 * Un produit sans bouillie prend celle de l'intervention qui l'emploie, pour qu'elle ne se retape
	 * plus. Une bouillie déjà posée sur le produit reste la sienne, et un produit prêt à l'emploi n'en a pas.
	 * Le produit se relit sous verrou, dans la transaction de l'intervention : deux interventions
	 * enregistrées ensemble ne posent que la première bouillie.
	 */
	public static function updatePhytoWater(\structure\Structure $eStructure, array $products, int $water): void {

		$eTool = Tool::model()
			->select(['id', 'structure', 'routineName', 'routineValue'])
			->whereId('IN', $products)
			->whereStructure($eStructure)
			->whereRoutineName('phyto')
			->option('for-update')
			->get();

		if(
			$eTool->empty() or
			$eTool['routineValue']['readyToUse'] or
			$eTool['routineValue']['water'] !== NULL
		) {
			return;
		}

		$product = $eTool['routineValue'];

		// L'import du catalogue efface les produits qui en sortent, et `checkPhyto()` refuse alors l'AMM :
		// le produit garde son état plutôt que de faire tomber l'intervention qui l'emploie.
		if(
			$product['amm'] !== NULL and
			\reference\PhytoLib::getByAmm($product['amm'])->empty()
		) {
			return;
		}

		$fw = new \FailWatch();

		$eTool->build(['routineValue'], [
			'routineValue' => [
				'amm' => $product['amm'],
				'dose' => $product['dose'],
				'unit' => $product['unit'],
				'water' => $water,
			]
		]);

		// La dose et l'unité du produit ont passé le même contrôle à son enregistrement : un refus ici est un défaut du code.
		$fw->validate(onKo: fn() => throw new \Exception('Phyto product '.$eTool['id'].' could not take its water'));

		self::update($eTool, ['routineValue']);

	}

	private static function getFreeName(\structure\Structure $eStructure, \reference\Phyto $ePhyto): string {

		[, $max] = Tool::model()->getPropertyRange('name');

		$name = mb_substr($ePhyto->getDisplayName(), 0, $max);

		$exists = Tool::model()
			->whereStructure($eStructure)
			->whereName($name)
			->whereStatus('!=', Tool::DELETED)
			->exists();

		if($exists) {
			$suffix = ' '.$ePhyto['amm'];
			$name = mb_substr($ePhyto->getDisplayName(), 0, $max - mb_strlen($suffix)).$suffix;
		}

		return $name;

	}

	public static function getActionsByStructure(\structure\Structure $eStructure): \Collection {

		return Tool::model()
			->select([
				'action' => ['name']
			])
			->whereStructure($eStructure)
			->whereAction('!=', NULL)
			->group('action')
			->getColumn('action')
			->sort('name');

	}

	public static function create(Tool $e): void {

		// Un produit qui porte le nom d'un matériel de la structure ne crée pas un doublon : le
		// matériel devient ce produit et ses interventions le gardent, comme lorsqu'on modifie le
		// matériel en produit. Un stock ou une observation laissés vides ne l'effacent pas.
		if($e['routineName'] === 'phyto') {

			$eToolMaterial = Tool::model()
				->select('id')
				->whereStructure($e['structure'])
				->whereName($e['name'])
				->whereRoutineName(NULL)
				->whereStatus(Tool::ACTIVE)
				->get();

			if($eToolMaterial->notEmpty()) {

				$e['id'] = $eToolMaterial['id'];

				$properties = array_values(array_filter(
					['name', 'action', 'stock', 'comment', 'routineName', 'routineValue'],
					fn(string $property) => $e[$property] !== NULL
				));

				self::update($e, $properties);
				return;

			}

		}

		$e->add(['action' => new Action()]);

		// Un matériel qui arrive sans que sa catégorie ait été demandée (série, itinéraire, API, IA) prend celle que son nom
		// désigne. « Non catégorisé », choisi au formulaire, est une catégorie vide et le reste.
		if($e->offsetExists('category') === FALSE) {
			$e['category'] = ToolCategoryLib::getGuessed($e);
		}

		Tool::model()->beginTransaction();

		ToolCategoryLib::lockForTool($e);

		try {
			parent::create($e);
		} catch(\DuplicateException) {

			// Rien n'est écrit : un `rollBack()` déferait toute la pile de l'appelant
			Tool::model()->commit();

			Tool::fail('name.duplicate');

			return;

		}

		Tool::model()->commit();

		if($e['routineName'] === 'phyto') {
			\structure\FeatureLib::addToolbox($e['structure'], \toolbox\ToolboxSetting::TOOL_TREATMENT);
		}

	}

	public static function update(Tool $e, array $properties): void {

		$updateMeter = in_array('meter', $properties);
		$properties = array_values(array_diff($properties, ['meter']));

		// Un matériel qui devient un produit déjà enregistré sous la même AMM ne crée pas un doublon :
		// ses interventions reçoivent ce produit, et il s'efface.
		if(
			in_array('routineName', $properties) and
			$e['routineName'] === 'phyto' and
			$e['routineValue']['amm'] !== NULL and
			Tool::model()->whereId($e)->whereRoutineName(NULL)->exists()
		) {

			$eToolProduct = self::getPhytoByAmm($e['structure'], $e['routineValue']['amm'], $e);

			if($eToolProduct->notEmpty()) {
				self::mergeProduct($e, $eToolProduct);
				return;
			}

		}

		// Un produit n'a pas de catégorie : le matériel qui le devient quitte la sienne
		if(in_array('routineName', $properties) and $e->isStandaloneRoutine()) {
			$e['category'] = new ToolCategory();
			$properties = array_values(array_unique([...$properties, 'category']));
		}

		Tool::model()->beginTransaction();

		if(in_array('category', $properties)) {
			ToolCategoryLib::lockForTool($e);
		}

		$isRoutineChanged = (in_array('routineName', $properties) and self::isRoutineChanged($e));

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {

			Tool::model()->commit();

			Tool::fail('name.duplicate');

			return;

		}

		if($updateMeter) {
			\toolbox\EquipmentLib::update($e['eEquipment'], ['meter', 'registration']);
		}

		if($isRoutineChanged) {

			\series\TaskLib::synchronizeProduct($e);
			\series\RepeatLib::synchronizeProduct($e);
			\sequence\FlowLib::synchronizeProduct($e);

			if($e['routineName'] === 'phyto') {
				\structure\FeatureLib::addToolbox($e['structure'], \toolbox\ToolboxSetting::TOOL_TREATMENT);
			}

		}

		Tool::model()->commit();

	}

	/**
	 * Le type du matériel change, ou la dose et la bouillie qu'un produit de traitement donne à ses interventions
	 * (`TaskLib::fillTreatmentFromProducts()`). Lu sous verrou, avant l'écriture : un réglage renvoyé tel quel ne touche à aucune.
	 */
	private static function isRoutineChanged(Tool $e): bool {

		$eToolStored = Tool::model()
			->select(['routineName', 'routineValue'])
			->whereId($e)
			->getForUpdate();

		if($e['routineName'] !== $eToolStored['routineName']) {
			return TRUE;
		}

		if($e['routineName'] !== 'phyto') {
			return FALSE;
		}

		return array_any(['dose', 'unit', 'water'], fn(string $key): bool => (
			\ModuleApi::isSameValue($e['routineValue'][$key] ?? NULL, $eToolStored['routineValue'][$key] ?? NULL, NULL) === FALSE
		));

	}

	private static function mergeProduct(Tool $e, Tool $eToolProduct): void {

		Tool::model()->beginTransaction();

			\series\TaskLib::mergeProduct($e, $eToolProduct);
			\series\RepeatLib::mergeProduct($e, $eToolProduct);
			\sequence\FlowLib::mergeProduct($e, $eToolProduct);

			self::delete($e);

		Tool::model()->commit();

		// Comme à la création, l'appelant tient le matériel qui reste : l'API le relit par son id
		$e['id'] = $eToolProduct['id'];

	}

	public static function delete(Tool $e): void {

		$e->expects(['id', 'structure', 'routineName']);

		// L'usage, qui choisit entre le retrait et l'effacement, se lit en lecture verrouillante dans la transaction
		// qui écrit : une intervention ou un itinéraire qui cite le matériel entre la lecture et l'effacement
		// pointerait un matériel effacé (décidé le 2026-12-18). Les interventions se lisent sur l'index de la
		// structure : la lecture les tient le temps de la suppression, un geste rare.
		Tool::model()->beginTransaction();

		if(
			\series\Task::model()
				->whereStructure($e['structure'])
				->where('JSON_CONTAINS(tools, \''.$e['id'].'\') OR JSON_CONTAINS(products, \''.$e['id'].'\')')
				->option('for-update')
				->exists() or
			\sequence\Flow::model()
				->whereStructure($e['structure'])
				->where('JSON_CONTAINS(tools, \''.$e['id'].'\') OR JSON_CONTAINS(products, \''.$e['id'].'\')')
				->option('for-update')
				->exists() or
			(
				$e['routineName'] === 'tray' and
				\series\Cultivation::model()
					->whereStructure($e['structure'])
					->whereVarietiesTool($e)
					->option('for-update')
					->exists()
			) or
			\toolbox\EquipmentLib::isRecorded($e)
		) {

			// Deux matériels supprimés ne portent pas le même nom : celui d'une intervention passée se lit par lui. Rien n'est
			// encore écrit, `commit()` ferme la transaction sans défaire celle d'un appelant
			try {

				Tool::model()->update($e, [
					'status' => Tool::DELETED
				]);

			} catch(\DuplicateException) {
				Tool::model()->commit();
				Tool::fail('deletedDuplicate');
				return;
			}

			\toolbox\EquipmentLib::forget($e);

		} else {
			parent::delete($e);
		}

		Tool::model()->commit();

	}

	/** Une catégorie supprimée quitte tout le matériel qu'elle rangeait, désactivé ou supprimé compris. */
	public static function detachCategory(ToolCategory $eToolCategory): void {

		$eToolCategory->expects(['structure']);

		// En une requête et non par `update()` : seule la catégorie change, et le reste du matériel n'a pas à être relu
		Tool::model()
			->whereStructure($eToolCategory['structure'])
			->whereCategory($eToolCategory)
			// Par l'index de la structure, la requête verrouille tout son matériel, celui qu'une série vient de créer compris
			->option('index-force', ['category'])
			->update([
				'category' => new ToolCategory()
			]);

	}

}
?>
