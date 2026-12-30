<?php
namespace toolbox;

/**
 * Le carnet de traitement (lot L4' du chantier production-finir, planche pf-l4-v3). Il ne porte
 * aucune donnée : il lit les interventions de traitement faites sur une année civile, et les range
 * par mois. Le produit d'un traitement est le premier de ses produits (`series\Task.products`), comme
 * sur l'intervention (`series\TaskLib::fillTreatment()`).
 *
 * L'année est celle du jour du traitement, jamais la saison de sa série (retour du
 * 27/09) : le contrôle porte sur ce qui a été épandu dans l'année, et une saison déborde sur
 * l'année d'avant. Un traitement noté à la semaine prend l'année ISO de sa semaine.
 */
class TreatmentLib {

	public static function getAction(\structure\Structure $eStructure): \work\Action {
		return \work\ActionLib::getByStructure($eStructure, fqn: ACTION_TRAITEMENT);
	}

	/**
	 * Les produits de traitement de la structure, désactivés et supprimés compris : un produit retiré
	 * reste celui des traitements qui l'ont noté.
	 */
	public static function getProducts(\structure\Structure $eStructure): \Collection {

		return \work\Tool::model()
			->select(\work\Tool::getSelection())
			->whereStructure($eStructure)
			->whereRoutineName('phyto')
			->getCollection(index: 'id')
			->sort('name', natural: TRUE);

	}

	/**
	 * Les produits de traitement de la structure dont le nom ou le numéro d'AMM contient le texte tapé, pour la recherche du
	 * registre (`treatment:query`). Supprimés compris, comme les traitements qui les ont notés et que le registre montre.
	 */
	public static function getProductsByQuery(\structure\Structure $eStructure, string $query): \Collection {

		$needle = toFqn($query);

		return self::getProducts($eStructure)
			->find(fn(\work\Tool $eTool) => (
				str_contains(toFqn($eTool['name']), $needle) or
				str_contains(toFqn($eTool['routineValue']['amm'] ?? ''), $needle)
			), limit: 20);

	}

	public static function hasProducts(\structure\Structure $eStructure): bool {

		return \work\Tool::model()
			->whereStructure($eStructure)
			->whereRoutineName('phyto')
			->whereStatus(\work\Tool::ACTIVE)
			->exists();

	}

	/**
	 * Les traitements faits dans l'année, le plus récent en tête, avec ce que le carnet en montre.
	 * La recherche borne à une espèce (`plant`) et à un produit (`tool`) : un traitement porte son
	 * produit dans la liste json `products`, que seul JSON_CONTAINS sait lire.
	 */
	public static function getTasks(\structure\Structure $eStructure, \work\Action $eAction, int $year, \Search $search = new \Search()): \Collection {

		if($eAction->empty()) {
			return new \Collection();
		}

		$ePlant = $search->get('plant', new \plant\Plant());
		$eTool = $search->get('tool', new \work\Tool());

		if($eTool->notEmpty()) {
			\series\Task::model()->where(new \Sql('JSON_CONTAINS(products, '.\series\Task::model()->format((string)$eTool['id']).')'));
		}

		return \series\Task::model()
			->select([
				'id', 'structure', 'status', 'doneWeek', 'doneDate', 'timesheetStart', 'timesheetStop', 'createdAt', 'updatedAt', 'description', 'tools', 'toolsQuantity', 'toolsRemoved', 'products', 'treatment',
				'treatmentStart', 'treatmentStop', 'treatmentReentry', 'treatmentBbch',
				'plant' => ['name', 'fqn', 'vignette'],
				'cultivation', 'variety',
				'series' => ['name', 'structure', 'mode', 'area', 'areaTarget', 'use', 'cccPlace' => \series\PlaceLib::delegateBySeries()],
			])
			->whereStructure($eStructure)
			->where(self::getYearCondition($year))
			->whereStatus(\series\Task::DONE)
			->whereAction($eAction)
			->wherePlant($ePlant, if: $ePlant->notEmpty())
			->sort(['doneWeek' => SORT_DESC, 'doneDate' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(index: 'id');

	}

	/**
	 * Les traitements cochés dans le carnet, ou celui que le planning coche, pour les compléter (`TreatmentUi::complete()`).
	 * Une intervention d'une autre structure ou d'une autre action ne passe pas : l'id vient du POST.
	 */
	public static function getTasksByIds(\structure\Structure $eStructure, \work\Action $eAction, array $ids): \Collection {

		if($eAction->empty() or $ids === []) {
			return new \Collection();
		}

		$select = \series\Task::getSelection();
		$select['action'] = ['fqn'];

		return \series\Task::model()
			->select($select)
			->whereId('IN', $ids)
			->whereStructure($eStructure)
			->whereAction($eAction)
			->getCollection(index: 'id');

	}

	/**
	 * Les années qui portent au moins un traitement, la plus récente en tête : ce sont les onglets du
	 * carnet. L'année en cours en est toujours, puisque c'est là qu'un nouveau traitement se range.
	 */
	public static function getYears(\structure\Structure $eStructure, \work\Action $eAction): array {

		$years = [\Clock::year()];

		if($eAction->notEmpty()) {

			$years = array_merge($years, \series\Task::model()
				->whereStructure($eStructure)
				->whereStatus(\series\Task::DONE)
				->whereAction($eAction)
				->getColumn(new \Sql('DISTINCT IF(doneDate IS NULL, CAST(SUBSTRING(doneWeek, 1, 4) AS UNSIGNED), YEAR(doneDate))', 'int')));

		}

		$years = array_unique($years);
		rsort($years);

		return $years;

	}

	/**
	 * Le carnet d'une année, tel que la recherche le borne : ses traitements et ce que `fill()` en tire.
	 * Les chiffres en tête du carnet se comptent sur les mêmes traitements que ses lignes.
	 */
	public static function getBook(\structure\Structure $eStructure, \work\Action $eAction, int $year, \Search $search): array {

		$cTask = self::getTasks($eStructure, $eAction, $year, $search);

		\series\TaskLib::fillDoneProposed($eStructure, $eAction, $cTask);
		self::fillTools($eStructure, $cTask);

		return ['cTask' => $cTask] + self::fill($cTask, self::getProducts($eStructure), $search->get('without', FALSE));

	}

	/**
	 * Pose sur chaque traitement le matériel employé (`cTool`), sans celui qu'il retire. Les produits n'y sont pas : ils ont
	 * leur propre liste (`products`), que le carnet montre dans sa colonne.
	 */
	public static function fillTools(\structure\Structure $eStructure, \Collection $cTask): void {

		foreach($cTask as $eTask) {
			$eTask['cTool'] = \work\ToolLib::askCollection(\work\ToolLib::getLaid($eTask), $eStructure);
		}

	}

	/**
	 * L'intervention que le panneau « + Produit » édite : celle qui est cochée seule, avec son produit
	 * et son traitement, ou une intervention vide quand plusieurs le sont, puisque leurs produits
	 * diffèrent. Le traitement vide se propose d'après le produit, comme sur le formulaire complet.
	 */
	public static function getProductTask(\structure\Structure $eStructure, \work\Action $eAction, \Collection $cTask): \series\Task {

		if($cTask->count() === 1) {
			$eTask = $cTask->first();
		} else {
			$eTask = new \series\Task([
				'products' => [],
				'treatment' => NULL,
				'cProduct?' => fn() => new \Collection(),
			]);
		}

		$eTask['structure'] = $eStructure;
		$eTask['action'] = $eAction;
		$eTask['hasProducts'] = \work\ToolLib::getProductsForWork($eStructure, $eAction);

		\series\TaskLib::fillTreatmentFromProducts($eTask, $eTask['cProduct?']());

		return $eTask;

	}

	/**
	 * Les traitements qui reçoivent le produit et le traitement du panneau : ceux à qui il manque le produit ou la dose,
	 * ou tous quand aucun n'en manque, ce que faisait « Choisir le produit » avant que le panneau complète.
	 */
	public static function getTasksForProduct(\Collection $cTask): \Collection {

		$cTaskMissing = $cTask->find(fn(\series\Task $eTask) => array_intersect(['product', 'dose'], $eTask->getDoneMissing()) !== []);

		return $cTaskMissing->empty() ? $cTask : $cTaskMissing;

	}

	/**
	 * Ce que le panneau « Traitement fait » ou « Compléter » montre de chaque traitement : sa surface (`fillArea()`), ce
	 * qui lui manque pour passer à fait (`missing`, `\series\Task::getDoneMissing()`) et les jours où le choisir
	 * (`days`, NULL sans rangée). Un traitement fait à la semaine reçoit les jours de sa semaine. Un traitement à faire
	 * coché dans `$week` reçoit ceux de cette semaine, où il est montré fait : avec le jour que la coche lui donnerait
	 * (`TaskLib::getDoneDeduced()`) choisi d'avance, aujourd'hui s'il est à venir, sinon avec le jour proposé
	 * (`TaskLib::fillDoneProposed()`). Un traitement que la coche ferait dans une semaine prévue plus tard, avec son
	 * jour, n'a pas de rangée.
	 */
	public static function fillComplete(\structure\Structure $eStructure, \work\Action $eAction, \Collection $cTask, ?string $week): void {

		$cTaskDeduced = ($week === NULL) ?
			new \Collection() :
			\series\TaskLib::getDoneDeduced($cTask->find(fn(\series\Task $eTask) => $eTask->isTodo()), $week);

		$cTaskProposed = new \Collection();

		foreach($cTask as $eTask) {

			self::fillArea($eTask);

			$eTask['missing'] = $eTask->getDoneMissing();
			$eTask['days'] = NULL;

			if($eTask->isDone()) {

				if($eTask['doneDate'] === NULL) {
					$eTask['days'] = \planning\TaskCreateLib::getDays($eTask['doneWeek']);
					$cTaskProposed[$eTask['id']] = $eTask;
				}

			} else if($cTaskDeduced->offsetExists($eTask['id'])) {

				$eTaskDeduced = $cTaskDeduced[$eTask['id']];

				if($eTaskDeduced['doneDateDeduced'] === NULL) {
					$eTask['doneWeek'] = $week;
					$eTask['days'] = \planning\TaskCreateLib::getDays($week);
					$cTaskProposed[$eTask['id']] = $eTask;
				} else if($eTaskDeduced['doneWeekDeduced'] === $week) {
					$eTask['doneWeek'] = $week;
					$eTask['days'] = \planning\TaskCreateLib::getDays($week);
					// Un jour prévu plus tard dans la semaine courante ne se choisit pas encore : aujourd'hui le remplace, que
					// « Enregistrer » poste, sans quoi la coche ferait le traitement à ce jour à venir.
					$eTask['doneProposed'] = ['date' => min($eTaskDeduced['doneDateDeduced'], \Clock::date())];
				}

			}

		}

		\series\TaskLib::fillDoneProposed($eStructure, $eAction, $cTaskProposed);

	}

	/**
	 * Le lieu que le panneau « Compléter » du carnet propose de poser quand il manque (`placed`) : un traitement de série est
	 * placé par sa série, un traitement hors série par ses propres emplacements, comme dans l'export (`fillExport()`).
	 */
	public static function fillPlaced(\structure\Structure $eStructure, \Collection $cTask): void {

		$series = [];
		$tasksOutside = [];

		foreach($cTask as $eTask) {

			if($eTask['series']->empty()) {
				$tasksOutside[] = $eTask['id'];
			} else {
				$series[] = $eTask['series']['id'];
			}

		}

		$seriesPlaced = ($series === []) ? [] : \series\Place::model()
			->whereStructure($eStructure)
			->whereSeries('IN', array_unique($series))
			->getColumn(new \Sql('DISTINCT series', 'int'));

		$tasksPlaced = ($tasksOutside === []) ? [] : \series\Place::model()
			->whereStructure($eStructure)
			->whereTask('IN', $tasksOutside)
			->getColumn(new \Sql('DISTINCT task', 'int'));

		foreach($cTask as $eTask) {

			$eTask['placed'] = $eTask['series']->empty() ?
				in_array($eTask['id'], $tasksPlaced) :
				in_array($eTask['series']['id'], $seriesPlaced);

		}

	}

	/**
	 * La surface traitée d'un traitement (`area`), la part de la série (`part`, `areaPartial`) et la surface de celle-ci (`areaSeries`),
	 * ou hors série celle que le traitement porte, sans laquelle il n'a pas de quantité. Une série qui n'est pas encore
	 * placée n'a que sa surface prévue : le carnet la montre comme telle (`areaPlanned`), pour un ordre de grandeur.
	 */
	public static function fillArea(\series\Task $eTask): void {

		$eTask['part'] = $eTask->getTreatmentPart();

		if($eTask['series']->empty()) {
			$eTask['areaSeries'] = NULL;
			$eTask['area'] = $eTask->getTreatmentArea();
			$eTask['areaPlanned'] = FALSE;
		} else {
			$eTask['areaSeries'] = $eTask['series']->getAreaOrTarget();
			$eTask['area'] = ($eTask['areaSeries'] === NULL) ? NULL : $eTask['areaSeries'] * $eTask['part'] / 100;
			$eTask['areaPlanned'] = ($eTask['series']['area'] === NULL and $eTask['series']['areaTarget'] !== NULL);
		}

		// Le carnet ne dit la part que si elle réduit une surface qu'il connaît.
		$eTask['areaPartial'] = ($eTask['areaSeries'] !== NULL and $eTask['part'] < 100);

	}

	/**
	 * Ce que le panneau « + Produit » poste pour l'un des traitements cochés, quand ils sont plusieurs :
	 * le panneau arrive vierge, donc une dose ou une bouillie laissée vide garde celle du traitement, et
	 * l'unité suit sa dose. Une bouillie que le panneau n'a pas postée, parce qu'un produit prêt à
	 * l'emploi désactive son champ, n'est pas reprise : le traitement n'en a plus.
	 */
	public static function getTreatmentInput(\series\Task $eTask, array $input): array {

		$eTask->expects(['treatment']);

		if($eTask['treatment'] === NULL) {
			return $input;
		}

		if(($input['treatment']['dose'] ?? NULL) === '') {
			$input['treatment']['dose'] = $eTask['treatment']['dose'];
			$input['treatment']['unit'] = $eTask['treatment']['unit'];
		}

		if(($input['treatment']['water'] ?? NULL) === '') {
			$input['treatment']['water'] = $eTask['treatment']['water'];
		}

		return $input;

	}

	/**
	 * Un traitement daté au jour se range par l'année de son jour, un traitement noté à la semaine par
	 * l'année ISO de sa semaine, comme `getYears()`.
	 */
	private static function getYearCondition(int $year): \Sql {

		$format = fn(string $value) => \series\Task::model()->format($value);

		return new \Sql('doneDate BETWEEN '.$format($year.'-01-01').' AND '.$format($year.'-12-31').' OR (doneDate IS NULL AND doneWeek LIKE '.$format($year.'-%').')');

	}

	/**
	 * Pose sur chaque traitement son produit (`eToolPhyto`), sa surface, et la quantité de produit que
	 * sa dose donne sur cette surface (`quantity`, dans l'unité de sa dose, `unit`). Rend les
	 * traitements rangés par mois, le plus récent en tête (`tasksByMonth`), et ceux qui n'ont pas de
	 * produit (`cTaskWithout`). Avec `$without`, les mois ne rangent que ces derniers : c'est le filtre
	 * « Produit à renseigner » du carnet, qui garde les deux comptes de ses chiffres.
	 *
	 * La surface est celle de `fillArea()`.
	 */
	public static function fill(\Collection $cTask, \Collection $cToolPhyto, bool $without = FALSE): array {

		$cTaskWithout = new \Collection();
		$tasksByMonth = [];

		foreach($cTask as $eTask) {

			$eToolPhyto = new \work\Tool();

			foreach($eTask['products'] as $product) {
				if($cToolPhyto->offsetExists($product)) {
					$eToolPhyto = $cToolPhyto[$product];
					break;
				}
			}

			$eTask['eToolPhyto'] = $eToolPhyto;

			self::fillArea($eTask);

			if($eToolPhyto->empty()) {

				$eTask['unit'] = NULL;
				$eTask['quantity'] = NULL;
				$cTaskWithout[$eTask['id']] = $eTask;

			} else {

				// La dose se lit dans l'intervention seule : celle du produit change, et le carnet rend compte de ce qui a été épandu.
				$dose = $eTask['treatment']['dose'] ?? NULL;
				$eTask['unit'] = $eTask['treatment']['unit'] ?? $eToolPhyto['routineValue']['unit'];

				$eTask['quantity'] = ($eTask['area'] === NULL or $dose === NULL) ? NULL : $eTask['area'] * $dose / 10000;

				if($without) {
					continue;
				}

			}

			$month = self::getMonth($eTask);
			$tasksByMonth[$month] ??= new \Collection();
			$tasksByMonth[$month][$eTask['id']] = $eTask;

		}

		krsort($tasksByMonth);

		return [
			'tasksByMonth' => $tasksByMonth,
			'cTaskWithout' => $cTaskWithout
		];

	}

	/**
	 * Un traitement noté à la semaine se range dans le mois de son jeudi, qui est toujours dans l'année
	 * ISO de la semaine : le lundi de la semaine 1 tombe parfois en décembre, et le traitement
	 * s'afficherait alors sous un mois de l'année d'avant, dans l'onglet de la suivante.
	 */
	private static function getMonth(\series\Task $eTask): string {
		return substr($eTask['doneDate'] ?? week_date_day($eTask['doneWeek'], 4), 0, 7);
	}

	/**
	 * Le registre en PDF, rangé par mois du plus ancien au plus récent. Il porte aussi les traitements
	 * notés à la semaine, à la place de leur semaine, même si un registre demande le jour (décision de
	 * du 28/09). `getTasks()` rend du plus récent au plus ancien, par semaine puis par jour :
	 * l'ordre se renverse sans nouveau tri, et un traitement sans jour passe avant les jours de sa
	 * semaine, là où l'écran le range après.
	 */
	public static function getRegister(\Collection $cTask): array {

		$tasksByMonth = [];

		foreach($cTask->reverse(preserveKeys: TRUE) as $eTask) {

			$month = self::getMonth($eTask);
			$tasksByMonth[$month] ??= new \Collection();
			$tasksByMonth[$month][$eTask['id']] = $eTask;

		}

		return $tasksByMonth;

	}

	/**
	 * Ce que le registre phytopharmaceutique demande en plus du carnet (arrêté du 24/12/2025, annexe II, partie A) : un point
	 * représentatif du lieu traité (`point`, en [latitude, longitude], NULL quand rien n'est tracé) et la conduite en
	 * agriculture biologique (`organic`, NULL quand ni l'atelier ni le profil ne la disent).
	 *
	 * Les lieux d'une série sont ceux que `getTasks()` a chargés, ceux d'un traitement hors série se lisent ici. Le point de la
	 * structure n'en tient pas lieu : il désigne la ferme, pas la parcelle traitée. Les parcelles des lieux (`zones`) disent
	 * lesquelles dessiner quand le point manque (`getMissing()`).
	 */
	public static function fillExport(\structure\Structure $eStructure, \Collection $cTask): void {

		$tasksOutside = [];
		$plants = [];
		$series = [];

		foreach($cTask as $eTask) {

			if($eTask['series']->empty()) {
				$tasksOutside[] = $eTask['id'];
			} else {
				$series[] = $eTask['series']['id'];
			}

			if($eTask['plant']->notEmpty()) {
				$plants[] = $eTask['plant']['id'];
			}

		}

		$cCultivation = ($series === []) ? new \Collection() : \series\Cultivation::model()
			->select(['id', 'series', 'plant' => ['name', 'reference'], 'varietiesUnit'])
			->whereStructure($eStructure)
			->whereSeries('IN', array_unique($series))
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		$cSlice = $cCultivation->empty() ? new \Collection() : \series\Slice::model()
			->select(['cultivation', 'variety' => ['oepp', 'reference'], 'partPercent', 'partArea', 'partLength', 'partPlant', 'partTray'])
			->whereStructure($eStructure)
			->whereCultivation('IN', $cCultivation->getIds())
			->sort(['id' => SORT_ASC])
			->getCollection();

		$cultivationsBySeries = [];
		$slicesByCultivation = [];

		foreach($cCultivation as $eCultivation) {
			$cultivationsBySeries[$eCultivation['series']['id']][] = $eCultivation;
		}

		foreach($cSlice as $eSlice) {
			$slicesByCultivation[$eSlice['cultivation']['id']][] = $eSlice;
		}

		$cPlaceOutside = ($tasksOutside === []) ? new \Collection() : \series\Place::model()
			->select(['task', 'zone', 'plot' => ['zoneFill']])
			->whereStructure($eStructure)
			->whereTask('IN', $tasksOutside)
			->sort(['plot' => SORT_ASC, 'bed' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$places = [];

		foreach($cTask as $eTask) {

			$places[$eTask['id']] = [];

			if($eTask['series']->notEmpty()) {
				foreach($eTask['series']['cccPlace'] as $ccPlace) {
					foreach($ccPlace as $cPlace) {
						foreach($cPlace as $ePlace) {
							$places[$eTask['id']][] = $ePlace;
						}
					}
				}
			}

		}

		foreach($cPlaceOutside as $ePlace) {
			$places[$ePlace['task']['id']][] = $ePlace;
		}

		$plots = [];
		$zones = [];

		foreach($places as $list) {
			foreach($list as $ePlace) {
				$plots[] = $ePlace['plot']['id'];
				$zones[] = $ePlace['zone']['id'];
			}
		}

		$cPlot = ($plots === []) ? new \Collection() : \map\Plot::model()
			->select(['id', 'coordinates'])
			->whereId('IN', array_unique($plots))
			->whereStructure($eStructure)
			->getCollection(index: 'id');

		$cZone = ($zones === []) ? new \Collection() : \map\Zone::model()
			->select(['id', 'coordinates'])
			->whereId('IN', array_unique($zones))
			->whereStructure($eStructure)
			->getCollection(index: 'id');

		$cPlant = ($plants === []) ? new \Collection() : \plant\Plant::model()
			->select(['id', 'structure', 'name', 'reference', 'productions'])
			->whereId('IN', array_unique($plants))
			->getCollection(index: 'id');

		// Une variété que vise un traitement sans tranche dans sa culture se lit à part.
		$varieties = [];

		foreach($cTask as $eTask) {
			if($eTask['variety']->notEmpty()) {
				$varieties[] = $eTask['variety']['id'];
			}
		}

		$cVariety = ($varieties === []) ? new \Collection() : \plant\Variety::model()
			->select(['id', 'oepp', 'reference'])
			->whereId('IN', array_unique($varieties))
			->getCollection(index: 'id');

		// Une collection neuve : un clone de `$cPlant` partagerait son stockage.
		$cPlantCrop = new \Collection($cPlant->getArrayCopy());

		foreach($cCultivation as $eCultivation) {
			$cPlantCrop[$eCultivation['plant']['id']] = $eCultivation['plant'];
		}

		foreach($cSlice as $eSlice) {
			$cVariety[$eSlice['variety']['id']] = $eSlice['variety'];
		}

		$oepp = \plant\VarietyLib::getOeppReference($cPlantCrop, $cVariety);

		$cProduction = $eStructure->productions();

		\plant\PlantLib::reportWithoutProductions($cPlant);

		foreach($cTask as $eTask) {

			$ePlant = $eTask['plant']->empty() ? new \plant\Plant() : $cPlant[$eTask['plant']['id']];

			$eTask['point'] = self::getPoint($places[$eTask['id']], $cPlot, $cZone);
			$eTask['zones'] = array_values(array_unique(array_map(fn($ePlace) => $ePlace['zone']['id'], $places[$eTask['id']])));

			$eTask['crops'] = self::getCrops($eTask, $ePlant, $cultivationsBySeries, $slicesByCultivation, $cVariety, $oepp);
			$eTask['organic'] = self::getOrganic($cProduction, $eStructure['organic'], $ePlant);

		}

	}

	/**
	 * Les lignes du registre d'un traitement, une par culture traitée et par culture du référentiel du ministère, chacune avec
	 * sa dénomination (`name`) et sa surface (`area`, NULL quand le traitement n'en a pas de connue). Un traitement de série
	 * vaut pour la culture qu'il vise (`cultivation`, sinon son espèce) ou pour toutes celles de la série, chacune sur toute
	 * la surface traitée. Les variétés d'une culture qui changent de dénomination (une batavia et une feuille de chêne) se
	 * partagent cette surface selon leur part dans la culture (décidé le 2026-12-18), et la dernière ligne reçoit l'arrondi.
	 */
	public static function getCrops(\series\Task $eTask, \plant\Plant $ePlant, array $cultivationsBySeries, array $slicesByCultivation, \Collection $cVariety, array $oepp): array {

		$area = $eTask['areaPlanned'] ? NULL : $eTask['area'];

		$cultivations = $eTask['series']->empty() ? [] : ($cultivationsBySeries[$eTask['series']['id']] ?? []);

		if($eTask['cultivation']->notEmpty()) {
			$cultivations = array_filter($cultivations, fn(\series\Cultivation $eCultivation) => $eCultivation->is($eTask['cultivation']));
		} else if($eTask['plant']->notEmpty()) {
			$cultivations = array_filter($cultivations, fn(\series\Cultivation $eCultivation) => $eCultivation['plant']->is($eTask['plant']));
		}

		if($cultivations === []) {

			if($ePlant->empty()) {
				return [];
			}

			$eVariety = $eTask['variety']->empty() ? new \plant\Variety() : $cVariety[$eTask['variety']['id']];

			return self::splitArea($area, [self::getCropName($ePlant, $eVariety, $oepp) => 1]);

		}

		$crops = [];

		foreach($cultivations as $eCultivation) {

			$shares = [];

			foreach($slicesByCultivation[$eCultivation['id']] ?? [] as $eSlice) {

				if($eTask['variety']->notEmpty() and $eSlice['variety']->is($eTask['variety']) === FALSE) {
					continue;
				}

				$name = self::getCropName($eCultivation['plant'], $eSlice['variety'], $oepp);

				$shares[$name] = ($shares[$name] ?? 0) + (match($eCultivation['varietiesUnit']) {
					\series\Cultivation::PERCENT => $eSlice['partPercent'],
					\series\Cultivation::AREA => $eSlice['partArea'],
					\series\Cultivation::LENGTH => $eSlice['partLength'],
					\series\Cultivation::PLANT => $eSlice['partPlant'],
					\series\Cultivation::TRAY => $eSlice['partTray'],
				} ?? 0);

			}

			// Une culture sans variété, ou dont les parts ne disent rien, garde la dénomination de son espèce.
			if(array_sum($shares) <= 0) {
				$eVariety = $eTask['variety']->empty() ? new \plant\Variety() : $cVariety[$eTask['variety']['id']];
				$shares = [self::getCropName($eCultivation['plant'], $eVariety, $oepp) => 1];
			}

			$crops = array_merge($crops, self::splitArea($area, $shares));

		}

		return $crops;

	}

	/**
	 * La dénomination du référentiel du ministère d'une espèce et de sa variété (`\plant\VarietyLib::getOeppReference()`),
	 * sinon le nom de l'espèce : celle que la structure a choisie pour la variété, sinon celle de sa variété du référentiel,
	 * sinon celle de l'espèce du référentiel.
	 */
	private static function getCropName(\plant\Plant $ePlant, \plant\Variety $eVariety, array $oepp): string {

		$code = $eVariety->empty() ?
			NULL :
			($eVariety['oepp'] ?? $oepp['variety'][$eVariety['id']] ?? NULL);

		$code ??= $oepp['plant'][$ePlant['id']] ?? NULL;

		return ($code === NULL) ? $ePlant['name'] : \reference\OeppLib::CULTURES[$code][0];

	}

	/**
	 * Une surface partagée selon des parts (`[dénomination => part]`), arrondie au centième, la dernière ligne recevant
	 * l'arrondi pour que la somme retombe sur la surface.
	 */
	private static function splitArea(?float $area, array $shares): array {

		$total = array_sum($shares);
		$rest = $area;
		$last = array_key_last($shares);

		$crops = [];

		foreach($shares as $name => $share) {

			if($area === NULL) {
				$part = NULL;
			} else if($name === $last) {
				$part = round($rest, 2);
			} else {
				$part = round($area * $share / $total, 2);
				$rest -= $part;
			}

			$crops[] = [
				'name' => (string)$name,
				'area' => $part,
			];

		}

		return $crops;

	}

	/**
	 * Ce qui manque au registre pour qu'aucune ligne du CSV ne sorte sans SIRET, sans mode de conduite ni sans point GPS
	 * (décidé le 2026-12-18) : le SIRET de la structure (`siret`), le nombre de traitements dont la conduite reste inconnue
	 * (`organic`), les parcelles à dessiner des traitements sans point (`cZone`), et les traitements sans emplacement, qu'aucun
	 * dessin ne situe (`cTaskUnplaced`). Une année sans traitement ne demande rien. Les traitements ont reçu `fillExport()`.
	 */
	public static function getMissing(\structure\Structure $eStructure, \Collection $cTask): array {

		$organic = 0;
		$zones = [];
		$cTaskUnplaced = new \Collection();

		foreach($cTask as $eTask) {

			if($eTask['organic'] === NULL) {
				$organic++;
			}

			if($eTask['point'] === NULL) {

				if($eTask['zones'] === []) {
					$cTaskUnplaced[$eTask['id']] = $eTask;
				} else {
					$zones = array_merge($zones, $eTask['zones']);
				}

			}

		}

		$cZone = ($zones === []) ? new \Collection() : \map\Zone::model()
			->select(['id', 'name'])
			->whereId('IN', array_unique($zones))
			->whereStructure($eStructure)
			->sort(['name' => SORT_ASC])
			->getCollection(index: 'id');

		return [
			// Le SIRET manque là où le produit le demande, comme pour toute information légale : à une structure juridique établie
			// en France. Une structure sans existence juridique ou établie ailleurs n'en a pas à donner (décidé le 2026-12-18).
			'siret' => ($cTask->notEmpty() and in_array('siret', $eStructure->getLegalMissing())),
			'organic' => $organic,
			'cZone' => $cZone,
			'cTaskUnplaced' => $cTaskUnplaced,
		];

	}

	public static function isComplete(array $missing): bool {

		return (
			$missing['siret'] === FALSE and
			$missing['organic'] === 0 and
			$missing['cZone']->empty() and
			$missing['cTaskUnplaced']->empty()
		);

	}

	/**
	 * Ce qui manque au registre des traitements du carnet, pour l'écran : NULL quand aucun traitement n'a de manque ou que
	 * l'utilisateur ne peut ni exporter ni compléter (`canManage()`, comme l'export), sinon `getMissing()` et le nombre de
	 * traitements à compléter (`count`). Chaque traitement reçoit ce qui lui manque (`exportMissing`, `getTaskMissing()`),
	 * que le filtre « À compléter » du carnet affiche sur sa ligne. La tuile compte le jour, le lieu, le produit, la dose et
	 * la surface, avec le SIRET, le statut bio et la parcelle à dessiner, au-delà de ce qui retient l'export
	 * (`getExportIncomplete()`, décidé le 2026-12-19). Remplit `fillExport()` ; les traitements ont reçu `fill()`.
	 * Le nom reste celui d'avant l'extension : il est lu par la page du carnet en deux endroits, dont un que tient un autre
	 * lot en cours, et le renommer se fait d'un geste avec lui.
	 */
	public static function getExportMissing(\structure\Structure $eStructure, \Collection $cTask): ?array {

		if($eStructure->canManage() === FALSE) {
			return NULL;
		}

		self::fillExport($eStructure, $cTask);
		$missing = self::getMissing($eStructure, $cTask);

		$count = 0;

		foreach($cTask as $eTask) {

			$eTask['exportMissing'] = self::getTaskMissing($missing, $eTask);

			if($eTask['exportMissing'] !== []) {
				$count++;
			}

		}

		if($count === 0) {
			return NULL;
		}

		$missing['count'] = $count;

		return $missing;

	}

	/**
	 * Ce qui retient l'export au format légal : `getMissing()`, ou NULL quand aucune ligne ne sortirait sans SIRET, sans mode
	 * de conduite ni sans point GPS (décidé le 2026-12-18). Le jour, le produit, la dose et la surface manquants laissent
	 * sortir la ligne, vide à leur place.
	 */
	public static function getExportIncomplete(\structure\Structure $eStructure, \Collection $cTask): ?array {

		self::fillExport($eStructure, $cTask);
		$missing = self::getMissing($eStructure, $cTask);

		return self::isComplete($missing) ? NULL : $missing;

	}

	/**
	 * Ce qui manque à une ligne du registre : le SIRET (`siret`) et le statut bio (`organic`), qui se règlent sur la structure,
	 * la parcelle à dessiner (`cZone`) quand le lieu est connu sans position GPS, ou le lieu (`place`) quand aucun n'est noté ;
	 * puis le jour (`day`) d'un traitement noté à la semaine, le produit (`product`), la dose d'un produit noté (`dose`) et la
	 * surface (`area`), celle d'une série qui n'est que prévue ne comptant pas, comme dans l'export (`getCrops()`).
	 */
	private static function getTaskMissing(array $missing, \series\Task $eTask): array {

		$taskMissing = [];

		if($missing['siret']) {
			$taskMissing['siret'] = TRUE;
		}

		if($eTask['organic'] === NULL) {
			$taskMissing['organic'] = TRUE;
		}

		if($eTask['point'] === NULL) {

			if($eTask['zones'] === []) {
				$taskMissing['place'] = TRUE;
			} else {
				$taskMissing['cZone'] = $missing['cZone']->find(fn(\map\Zone $eZone) => in_array($eZone['id'], $eTask['zones']));
			}

		}

		if($eTask['doneDate'] === NULL) {
			$taskMissing['day'] = TRUE;
		}

		if($eTask['eToolPhyto']->empty()) {
			$taskMissing['product'] = TRUE;
		} else if(($eTask['treatment']['dose'] ?? NULL) === NULL) {
			$taskMissing['dose'] = TRUE;
		}

		if($eTask['area'] === NULL or $eTask['areaPlanned']) {
			$taskMissing['area'] = TRUE;
		}

		return $taskMissing;

	}

	/**
	 * Le carnet réduit aux traitements à compléter, pour le filtre « À compléter » : les traitements ont reçu
	 * `getExportMissing()`, et un mois sans traitement à compléter disparaît.
	 */
	public static function filterMissing(array $tasksByMonth): array {

		$filtered = [];

		foreach($tasksByMonth as $month => $cTask) {

			$cTaskMissing = $cTask->find(fn(\series\Task $eTask) => $eTask['exportMissing'] !== []);

			if($cTaskMissing->notEmpty()) {
				$filtered[$month] = $cTaskMissing;
			}

		}

		return $filtered;

	}

	/**
	 * Le centre du premier jardin tracé parmi les lieux (`map\Plot`), sinon de la première parcelle tracée (`map\Zone`), en
	 * [latitude, longitude]. Le jardin passe d'abord parce qu'il est dans la parcelle et plus près de ce qui a été traité ; un
	 * jardin qui couvre toute sa parcelle (`zoneFill`) n'a pas de contour à lui.
	 */
	public static function getPoint(array $places, \Collection $cPlot, \Collection $cZone): ?array {

		$coordinates = NULL;

		foreach($places as $ePlace) {

			$plotId = $ePlace['plot']['id'];

			if($ePlace['plot']['zoneFill'] === FALSE and $cPlot->offsetExists($plotId) and $cPlot[$plotId]['coordinates'] !== NULL) {
				$coordinates = $cPlot[$plotId]['coordinates'];
				break;
			}

		}

		if($coordinates === NULL) {

			foreach($places as $ePlace) {

				$zoneId = $ePlace['zone']['id'];

				if($cZone->offsetExists($zoneId) and $cZone[$zoneId]['coordinates'] !== NULL) {
					$coordinates = $cZone[$zoneId]['coordinates'];
					break;
				}

			}

		}

		if($coordinates === NULL) {
			return NULL;
		}

		return array_reverse(\map\MapLib::getOrigin(\map\MapLib::getVertices($coordinates)));

	}

	/**
	 * La conduite en agriculture biologique d'un traitement : celle des ateliers végétaux actifs où se cultive l'espèce traitée
	 * (`plant\Plant`, `productions`), ou de tous les ateliers végétaux actifs quand l'espèce n'en désigne aucun. Une conversion
	 * compte pour bio, puisque le cahier des charges s'applique déjà. Quand ces ateliers ne s'accordent pas, que la structure
	 * n'en a pas déclaré ou que la liste de l'espèce est à NULL, c'est le profil qui répond, et rien quand il ne dit rien.
	 */
	public static function getOrganic(\Collection $cProduction, ?string $profile, \plant\Plant $ePlant): ?bool {

		$cProductionCrop = $cProduction->find(fn($eProduction) => (
			$eProduction['status'] === \structure\Production::ACTIVE and
			$eProduction->isDomain(\reference\Production::CROP)
		));

		if($ePlant->notEmpty()) {

			$ePlant->expects(['productions']);

			// NULL n'est pas une liste vide : retenir tous les ateliers affirmerait une conduite que rien n'établit.
			if($ePlant['productions'] === NULL) {

				$cProductionCrop = new \Collection();

			} else {

				$cProductionPlant = $cProductionCrop->find(fn($eProduction) => in_array($eProduction['production']['id'], $ePlant['productions'], TRUE));

				if($cProductionPlant->notEmpty()) {
					$cProductionCrop = $cProductionPlant;
				}

			}

		}

		$values = array_unique($cProductionCrop->makeArray(fn($eProduction) => ($eProduction['organic'] !== \structure\Production::NO)));

		if(count($values) === 1) {
			return $values[0];
		}

		return match($profile) {
			NULL => NULL,
			\structure\Structure::NO => FALSE,
			\structure\Structure::YES, \structure\Structure::CONVERSION => TRUE,
		};

	}

	/**
	 * Le matériel à proposer comme produit de traitement (carte de reprise, planche pf-l4-v3) : celui
	 * qui revient le plus souvent sur les traitements de l'année sans produit. Il est lié à l'action
	 * de traitement, sans type de matériel, actif, et la question n'y a pas déjà reçu « Non »
	 * (`work\Tool.phytoRefused`). Le nombre de traitements qui le portent est posé en `tasks`.
	 */
	public static function getToolReprise(\structure\Structure $eStructure, \work\Action $eAction, \Collection $cTaskWithout): \work\Tool {

		$tasks = [];

		foreach($cTaskWithout as $eTask) {
			foreach(\work\ToolLib::getLaid($eTask) as $tool) {
				$tasks[$tool] = ($tasks[$tool] ?? 0) + 1;
			}
		}

		if($tasks === []) {
			return new \work\Tool();
		}

		$cTool = \work\Tool::model()
			->select(['id', 'name'])
			->whereStructure($eStructure)
			->whereId('IN', array_keys($tasks))
			->whereAction($eAction)
			->whereRoutineName(NULL)
			->wherePhytoRefused(FALSE)
			->whereStatus(\work\Tool::ACTIVE)
			->getCollection();

		if($cTool->empty()) {
			return new \work\Tool();
		}

		foreach($cTool as $eTool) {
			$eTool['tasks'] = $tasks[$eTool['id']];
		}

		return $cTool
			->sort(['tasks' => SORT_DESC, 'name' => SORT_ASC])
			->first();

	}

}
?>
