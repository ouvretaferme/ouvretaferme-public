<?php
namespace sequence;

class FlowLib extends FlowCrud {

	// Le champ que l'écran poste avec une intervention déplacée, et la position qu'il range
	private const POSITION_FIELDS = [
		'only' => 'positionOnly',
		'start' => 'positionStart',
		'stop' => 'positionStop',
	];

	public static function getPropertiesCreate(?string $origin = NULL): array {

		$properties = ['action', 'methods', 'crop', 'description', 'fertilizer', 'seasonOnly', 'seasonStart', 'seasonStop', 'weekOnly', 'yearOnly', 'weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency', 'products', 'tools'];

		// En dernier : le retrait entre dans `tools`, et le nombre se juge sur le retrait
		if($origin !== 'api') {
			$properties[] = 'toolsRemoved';
			$properties[] = 'toolsQuantity';
		}

		return $properties;

	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return self::getPropertiesCreate($origin);
	}

	/**
	 * Une liste de références (méthodes, matériel, produits) que l'étape de l'action filtre ensuite.
	 * Le filtre écarte une référence inconnue, pas une valeur d'un autre type : un texte, ou une liste
	 * dans la liste, est refusé ici sous le nom de la propriété. Une ligne vide vaut une référence nulle,
	 * comme pour une propriété élément (ModuleModel::cast()). Un produit se désigne aussi sous son AMM
	 * (`amm-<numéro>`) ou par « new », et se poste seul quand le champ n'en prend qu'un.
	 */
	public static function isReferences(mixed $value, bool $product = FALSE): bool {

		if($product and is_array($value) === FALSE) {
			$value = [$value];
		}

		if($value === NULL) {
			return TRUE;
		}

		if(is_array($value) === FALSE) {
			return FALSE;
		}

		return array_filter($value, fn($reference) => (
			\Filter::check('?int32', ($reference === '') ? NULL : $reference) === FALSE and
			($product === FALSE or is_string($reference) === FALSE or ($reference !== 'new' and str_starts_with($reference, 'amm-') === FALSE))
		)) === [];

	}

	/**
	 * Un apport (`n`, `p`, `k`, `mgo`), ou une dose de traitement : chaque valeur est un nombre, ou
	 * vide. \work\RoutineLib::checkFertilizer() écarte ensuite sans refus un nombre hors des bornes,
	 * comme le formulaire, mais une valeur qui n'est pas un nombre est refusée ici. Un champ laissé
	 * vide vaut un nombre nul, comme pour une colonne (ModuleModel::cast()).
	 */
	public static function isNumbers(mixed $value, array $keys): bool {

		if($value === NULL) {
			return TRUE;
		}

		if(is_array($value) === FALSE) {
			return FALSE;
		}

		return array_filter(array_intersect_key($value, array_flip($keys)), fn($number) => self::isNumber($number) === FALSE) === [];

	}

	/** Un nombre au sens d'une colonne `?float32`, la virgule et la ligne vide comprises. */
	public static function isNumber(mixed $number): bool {

		\Filter::normalize('float32', $number);

		return \Filter::check('?float32', ($number === '') ? NULL : $number);

	}

	public static function synchronizeProduct(\work\Tool $eTool): void {

		$eTool->expects(['id', 'structure', 'routineName']);

		self::moveTool($eTool, $eTool);

	}

	public static function mergeProduct(\work\Tool $eTool, \work\Tool $eToolProduct): void {

		$eTool->expects(['id', 'structure']);

		self::moveTool($eTool, $eToolProduct);

	}

	private static function moveTool(\work\Tool $eToolFrom, \work\Tool $eToolTo): void {

		$cFlow = Flow::model()
			->select(['id', 'tools', 'toolsQuantity', 'toolsRemoved', 'products', 'action' => ['fqn']])
			->whereStructure($eToolFrom['structure'])
			->where('JSON_CONTAINS(tools, \''.$eToolFrom['id'].'\') OR JSON_CONTAINS(products, \''.$eToolFrom['id'].'\')')
			->getCollection();

		foreach($cFlow as $eFlow) {

			$eToolTo->applyMove($eFlow, $eToolFrom);

			Flow::model()
				->select(['tools', 'toolsQuantity', 'toolsRemoved', 'products'])
				->update($eFlow);

		}

	}

	/**
	 * Le matériel que citent les interventions de l'itinéraire, qu'elles le posent ou le retirent.
	 */
	public static function getToolsBySequence(\structure\Structure $eStructure, Sequence $eSequence): array {

		$eSequence->expects(['id']);

		return array_values(array_unique(array_merge(...array_values(Flow::model()
			->select('id', 'tools')
			->whereStructure($eStructure)
			->whereSequence($eSequence)
			->getCollection()
			->getColumn('tools')))));

	}

	/**
	 * Le matériel que le formulaire de `$e` propose de retirer (`cToolRemovable`, `\work\ToolLib::getRemovable()`) et ce qui
	 * retire plus tard celui qu'elle pose (`toolsDepartures`), à la place `$rank` de `getRank()`. Sans place, faute de semaine,
	 * il reste ce que l'intervention retire déjà. `$eFlowSaved` est l'intervention en base, vide à la création.
	 */
	public static function fillRemovable(Flow $e, Sequence $eSequence, ?array $rank, Flow $eFlowSaved = new Flow()): void {

		$e->expects(['structure']);

		$cFlow = ($rank === NULL) ? new \Collection() : self::sortByCalendar(Flow::model()
			->select([
				'id', 'structure', 'sequence',
				'seasonOnly', 'seasonStart', 'yearOnly', 'yearStart', 'weekOnly', 'weekStart', 'positionOnly', 'positionStart',
				'tools', 'toolsQuantity', 'toolsRemoved'
			])
			->whereStructure($e['structure'])
			->whereSequence($eSequence)
			->sort('id')
			->getCollection());

		\work\ToolLib::fillRemovable($e, $cFlow, $eFlowSaved, $rank);

	}

	public static function getBySequence(Sequence $eSequence, ?int $season = NULL, array $properties = []): \Collection {

		if($season !== NULL) {

			Flow::model()->where('
				seasonOnly = '.$season.' OR
				'.$season.' BETWEEN seasonStart AND seasonStop OR
				('.$season.' >= seasonStart AND seasonStop IS NULL)
			');

		}

		return Flow::model()
			->select(Flow::getSelection())
			->select($properties)
			->sort([
				new \Sql('IF(weekOnly IS NOT NULL, CAST(weekOnly AS SIGNED) + CAST(yearOnly AS SIGNED) * 100, CAST(weekStart AS SIGNED) + CAST(yearStart AS SIGNED) * 100)'),
				'id' => SORT_ASC
			])
			->whereSequence($eSequence)
			->getCollection();

	}

	/** Les plantations et semis directs de l'itinéraire, dont « Par rapport à… » compte l'écart (`FlowUi::getRelativeDrawer()`). */
	public static function getImplantations(Sequence $eSequence, Flow $eFlowExclude = new Flow()): \Collection {

		return self::getBySequence($eSequence, properties: ['plant' => ['name']])->find(fn(Flow $eFlow) => (
			in_array($eFlow['action']['fqn'], [ACTION_PLANTATION, ACTION_SEMIS_DIRECT], TRUE) and
			$eFlow->is($eFlowExclude) === FALSE
		));

	}

	public static function getByCrops(\Collection $cCrop, ?int $season, array $properties = []): \Collection {

		if($season !== NULL) {

			Flow::model()->where('
				seasonOnly = '.$season.' OR
				'.$season.' BETWEEN seasonStart AND seasonStop OR
				('.$season.' >= seasonStart AND seasonStop IS NULL)
			');

		}

		return Flow::model()
			->select(Flow::getSelection())
			->select($properties)
			->whereCrop('IN', $cCrop)
			->sort([
				'weekStart' => SORT_ASC,
				'id' => SORT_ASC
			])
			->getCollection();

	}

	public static function changeWeekStart(\Collection $cFlow, int $startWeek): void {

		if($cFlow->empty()) {
			return;
		}

		$weekDifference = ($cFlow->first()['weekOnly'] ?? $cFlow->first()['weekStart']) - $startWeek;

		foreach($cFlow as $eFlow) {

			if($eFlow['weekOnly']) {

				$eFlow['weekOnly'] -= $weekDifference;
				self::moveWeek($eFlow, 'weekOnly', 'yearOnly');

			} else {

				$eFlow['weekStart'] -= $weekDifference;
				self::moveWeek($eFlow, 'weekStart', 'yearStart');

				$eFlow['weekStop'] -= $weekDifference;
				self::moveWeek($eFlow, 'weekStop', 'yearStop');

			}

		}

	}

	private static function moveWeek(Flow $eFlow, string $weekProperty, string $yearProperty): void {

		if($eFlow[$weekProperty] < 1) {
			$eFlow[$weekProperty] += 52;
			$eFlow[$yearProperty]--;
		} else if($eFlow[$weekProperty] > 52) {
			$eFlow[$weekProperty] -= 52;
			$eFlow[$yearProperty]++;
		}

	}

	public static function reorder(Sequence $eSequence, \Collection $cFlow): array {

		$eSequence->expects(['cycle']);

		if($cFlow->empty()) {
			return [];
		}

		// Sans autre lecture : quand `$cFlow` n'est que la première saison, le retrait d'une saison suivante ne s'y dit pas
		\work\ToolLib::fillRemovals($eSequence['structure'], $cFlow);

		$events = [];

		foreach($cFlow as $eFlow) {

			if($eSequence['cycle'] === Sequence::PERENNIAL) {

				if($eFlow['seasonOnly'] !== NULL) {
					$seasons = [$eFlow['seasonOnly']];
				} else {
					$seasons = [];
					$lastSeason = $eFlow['seasonStop'] ?? SequenceSetting::MAX_SEASON_STOP;
					for($season = $eFlow['seasonStart']; $season <= $lastSeason; $season++) {
						$seasons[] = $season;
					}
				}

			} else {
				$seasons = [0];
			}

			$endless = ($eFlow['seasonStart'] !== NULL and $eFlow['seasonStop'] === NULL);

			foreach($seasons as $season) {

				if($eSequence['cycle'] === Sequence::PERENNIAL) {
					$year = 0;
				} else {
					$year = NULL; // Sera écrasé par la bonne valeur
				}

				if($eFlow['weekOnly'] !== NULL) {

					$events[$season][$year ?? $eFlow['yearOnly']][$eFlow['weekOnly']][] = [
						'position' => $eFlow['positionOnly'],
						'field' => 'only',
						'flow' => $eFlow,
						'endless' => $endless
					];

				} else {

					$events[$season][$year ?? $eFlow['yearStart']][$eFlow['weekStart']][] = [
						'position' => $eFlow['positionStart'],
						'field' => 'start',
						'flow' => $eFlow,
						'endless' => $endless
					];

					$events[$season][$year ?? $eFlow['yearStop']][$eFlow['weekStop']][] = [
						'position' => $eFlow['positionStop'],
						'field' => 'stop',
						'flow' => $eFlow,
						'endless' => $endless
					];

				}

			}

		}


		foreach($events as $season => $years) {

			foreach($years as $year => $weeks) {

				foreach($weeks as $week => $flows) {

					// 0 à égalité : au-delà de seize interventions sans position, le tri de PHP ne garde l'ordre qu'à ce prix
					uasort($events[$season][$year][$week], fn($a, $b) => ($a['position'] ?? PHP_INT_MAX) <=> ($b['position'] ?? PHP_INT_MAX));

				}

				ksort($events[$season][$year]);

			}

			ksort($events[$season]);

		}

		ksort($events);

		return $events;

	}

	// `$notify` à FALSE pour qui crée plusieurs interventions d'un coup et ne signale l'itinéraire qu'une fois.
	public static function create(Flow $e, bool $notify = TRUE, bool $recalculate = TRUE): void {

		$e->expects([
			'crop',
			'sequence' => ['structure', 'cycle']
		]);

		Flow::model()->beginTransaction();

		$e['structure'] = $e['sequence']['structure'];

		if($e['crop']->notEmpty()) {

			$e['crop']->expects(['plant']);
			$e['plant'] = $e['crop']['plant'];

		}

		Flow::model()->insert($e);

		if($recalculate) {
			SequenceLib::recalculate($e['structure'], $e['sequence']);
		}

		Flow::model()->commit();

		if($notify) {
			SequenceLib::changed($e['sequence']);
		}

	}

	// `$notify` à FALSE pour qui modifie plusieurs interventions d'un coup et ne signale l'itinéraire qu'une fois,
	// `$recalculate` à FALSE pour qui recalcule ensuite l'itinéraire une seule fois (SequenceLib::updateWithCrops()).
	public static function update(Flow $e, array $properties, bool $notify = TRUE, bool $recalculate = TRUE): void {

		\work\ToolLib::prepareUses($e, $properties);

		Flow::model()->beginTransaction();

		if(in_array('crop', $properties)) {

			if($e['crop']->notEmpty()) {

				$e['crop']->expects(['plant']);
				$e['plant'] = $e['crop']['plant'];

			} else {
				$e['plant'] = new \plant\Plant();
			}

			$properties[] = 'plant';

		}

		parent::update($e, $properties);

		if($recalculate and array_intersect(['weekOnly', 'weekStart', 'weekStop'], $properties)) {
			SequenceLib::recalculate($e['structure'], $e['sequence']);
		}

		Flow::model()->commit();

		// Sans condition : une description ou une action changée se recopie aussi.
		if($notify) {
			SequenceLib::changed($e['sequence']);
		}

	}

	/**
	 * Les positions que l'écran poste après un glisser-déposer, décodées d'un champ json : une liste de paires
	 * [intervention, champ] dans l'ordre de l'écran. Le corps posté peut être n'importe quelle valeur json, et il
	 * se refuse entier avant toute écriture.
	 */
	public static function updatePosition(Sequence $eSequence, mixed $positions): void {

		if(self::acceptPositions($positions) === FALSE) {
			Flow::fail('positions.check');
			return;
		}

		foreach($positions as $position => [$flow, $field]) {

			Flow::model()
				->whereId($flow)
				->whereSequence($eSequence)
				->update([
					self::POSITION_FIELDS[$field] => $position
				]);

		}

		SequenceLib::changed($eSequence);

	}

	private static function acceptPositions(mixed $positions): bool {

		if(
			is_array($positions) === FALSE or
			array_is_list($positions) === FALSE
		) {
			return FALSE;
		}

		foreach($positions as $position) {

			if(
				is_array($position) === FALSE or
				array_is_list($position) === FALSE or
				count($position) !== 2 or
				is_int($position[0]) === FALSE or
				is_string($position[1]) === FALSE or
				array_key_exists($position[1], self::POSITION_FIELDS) === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/**
	 * Décale des interventions, toutes ou aucune : un refus posé par shift() les laisse à leur semaine, sans quoi une
	 * récolte refusée resterait en place derrière un semis décalé, qu'un second essai décalerait encore.
	 */
	public static function incrementWeekCollection(\Collection $c, int $increment): bool {

		foreach($c as $e) {
			if(self::shift($e, $increment) === FALSE) {
				return FALSE;
			}
		}

		Flow::model()->beginTransaction();

		foreach($c as $e) {
			self::updateWeeks($e);
		}

		// Un recalcul et une recopie par itinéraire, la collection pouvant en couvrir plusieurs
		$cFlowSequence = new \Collection();

		foreach($c as $e) {
			$cFlowSequence[$e['sequence']['id']] = $e;
		}

		foreach($cFlowSequence as $eFlow) {
			SequenceLib::recalculate($eFlow['structure'], $eFlow['sequence']);
		}

		Flow::model()->commit();

		foreach($cFlowSequence as $eFlow) {
			SequenceLib::changed($eFlow['sequence']);
		}

		return TRUE;

	}

	/** Écrit les semaines que shift() a décalées en mémoire. */
	private static function updateWeeks(Flow $e): void {

		Flow::model()
			->select([
				'weekOnly', 'weekStart', 'weekStop',
				'yearOnly', 'yearStart', 'yearStop'
			])
			->update($e);

	}

	/**
	 * Décale en mémoire les semaines d'une intervention, sans rien écrire. Rend FALSE sur un décalage de plus de
	 * SequenceSetting::SHIFT_MAX semaines ou qui sort l'intervention des années de l'itinéraire, le refus posé par
	 * Flow::fail() sauf pour le premier, que l'appelant nomme ; l'intervention est alors à moitié décalée. `$fail` à FALSE
	 * pour qui nomme aussi le second (SequenceLib::duplicate()).
	 */
	public static function shift(Flow $e, int $increment, bool $fail = TRUE): bool {

		if(abs($increment) > SequenceSetting::SHIFT_MAX) {
			return FALSE;
		}

		$e->expects([
			'sequence' => ['cycle'],
			'weekOnly', 'weekStart', 'weekStop',
			'yearOnly', 'yearStart', 'yearStop',
		]);

		foreach(['Only', 'Start', 'Stop'] as $property) {

			if($e['week'.$property] === NULL) {
				continue;
			}

			$refusal = self::shiftWeek($e, $property, $increment);

			if($refusal !== NULL) {

				if($fail) {
					Flow::fail($refusal);
				}

				return FALSE;

			}

		}

		return TRUE;

	}

	// `$notify` à FALSE pour qui décale plusieurs interventions d'un coup et ne signale l'itinéraire qu'une fois,
	// `$recalculate` à FALSE pour qui recalcule ensuite l'itinéraire une seule fois (SequenceLib::updateWithCrops(), par shiftFollowing()).
	public static function incrementWeek(Flow $e, int $increment, bool $notify = TRUE, bool $recalculate = TRUE): bool {

		if(self::shift($e, $increment) === FALSE) {
			return FALSE;
		}

		self::updateWeeks($e);

		if($recalculate) {
			SequenceLib::recalculate($e['structure'], $e['sequence']);
		}

		if($notify) {
			SequenceLib::changed($e['sequence']);
		}

		return TRUE;

	}

	/**
	 * Déplace une seule borne d'une période, sans toucher à l'autre.
	 *
	 * C'est le geste des poignées : étendre ou raccourcir un trait par un bout.
	 * Les bornes ne peuvent pas se croiser ni se rejoindre, une période durant au
	 * moins deux semaines (cf. Flow::buildPeriodInterval()).
	 *
	 * Étirer une intervention ponctuelle la transforme en période : c'est le seul
	 * moyen d'allonger une récolte d'une seule semaine sans passer par le
	 * formulaire.
	 */
	public static function incrementWeekBound(Flow $e, string $bound, int $increment): bool {

		if(abs($increment) > SequenceSetting::SHIFT_MAX) {
			return FALSE;
		}

		$e->expects([
			'sequence' => ['cycle'],
			'weekOnly', 'weekStart', 'weekStop',
			'yearOnly', 'yearStart', 'yearStop',
			'positionOnly', 'positionStart', 'positionStop',
			'frequency',
		]);

		if($e['weekOnly'] !== NULL) {

			$e['weekStart'] = $e['weekOnly'];
			$e['weekStop'] = $e['weekOnly'];
			$e['yearStart'] = $e['yearOnly'];
			$e['yearStop'] = $e['yearOnly'];
			$e['positionStart'] = $e['positionOnly'];
			$e['positionStop'] = $e['positionOnly'];

			$e['weekOnly'] = NULL;
			$e['yearOnly'] = NULL;
			$e['positionOnly'] = NULL;

			// Une période a toujours une fréquence, une intervention ponctuelle non.
			if($e['frequency'] === NULL) {
				$e['frequency'] = Flow::W1;
			}

		}

		if($e['weekStart'] === NULL or $e['weekStop'] === NULL) {
			return FALSE;
		}

		$property = match($bound) {
			'start' => 'Start',
			'stop' => 'Stop'
		};

		$refusal = self::shiftWeek($e, $property, $increment);

		if($refusal !== NULL) {
			Flow::fail($refusal);
			return FALSE;
		}

		if($e['sequence']['cycle'] === Sequence::PERENNIAL) {
			$crossed = ($e['weekStart'] >= $e['weekStop']);
		} else {
			$crossed = (
				$e['yearStart'] > $e['yearStop'] or
				($e['yearStart'] === $e['yearStop'] and $e['weekStart'] >= $e['weekStop'])
			);
		}

		if($crossed) {
			Flow::fail('weekStop.consistency');
			return FALSE;
		}

		Flow::model()
			->select([
				'weekOnly', 'weekStart', 'weekStop',
				'yearOnly', 'yearStart', 'yearStop',
				'positionOnly', 'positionStart', 'positionStop',
				'frequency'
			])
			->update($e);

		SequenceLib::recalculate($e['structure'], $e['sequence']);

		SequenceLib::changed($e['sequence']);

		return TRUE;

	}

	// Rend le nom du refus d'une semaine qui sort de l'itinéraire, NULL si elle y tient
	private static function shiftWeek(Flow $e, string $property, int $increment): ?string {

		$propertyWeek = 'week'.$property;
		$propertyYear = 'year'.$property;

		$e[$propertyWeek] += $increment;

		if($e[$propertyWeek] < 1) {

			if($e['sequence']['cycle'] === Sequence::PERENNIAL) {
				return 'weekTooSoonPerennial';
			} else {

				$e[$propertyWeek] += 52;
				$e[$propertyYear]--;

			}

		} else if($e[$propertyWeek] > 52) {

			if($e['sequence']['cycle'] === Sequence::PERENNIAL) {
				return 'weekTooLatePerennial';
			} else {

				$e[$propertyWeek] -= 52;
				$e[$propertyYear]++;

			}

		}

		if($e['sequence']['cycle'] === Sequence::ANNUAL) {

			if(
				$e[$propertyYear] < -1 or
				($e[$propertyYear] === -1 and $e[$propertyWeek] < SequenceSetting::MIN_WEEK_MINUS_1)
			) {
				return 'weekTooSoonAnnual';
			}

			if(
				$e[$propertyYear] > 1 or
				($e[$propertyYear] === 1 and $e[$propertyWeek] > SequenceSetting::MIN_WEEK_PLUS_1)
			) {
				return 'weekTooLateAnnual';
			}

		}

		return NULL;

	}

	/**
	 * La place d'une intervention dans l'itinéraire, qui se compare par `<=>` : la saison, puis l'année, puis la semaine.
	 */
	public static function getRank(Flow $e): array {

		return [
			$e['seasonOnly'] ?? $e['seasonStart'] ?? 0,
			$e['yearOnly'] ?? $e['yearStart'] ?? 0,
			$e['weekOnly'] ?? $e['weekStart'] ?? 0
		];

	}

	/**
	 * Les interventions de `$cFlow` par saison, année et semaine, puis dans l'ordre choisi à l'écran. À égalité, l'ordre
	 * reçu reste. `$cFlow` ne change pas.
	 */
	public static function sortByCalendar(\Collection $cFlow): \Collection {

		$rank = function(Flow $e): array {
			$position = $e['positionOnly'] ?? $e['positionStart'];
			return [...self::getRank($e), $position === NULL, $position];
		};

		return new \Collection()
			->mergeCollection($cFlow)
			->sort(fn(Flow $e1, Flow $e2) => $rank($e1) <=> $rank($e2));

	}

	/**
	 * Décale une intervention et tout ce qui la suit dans l'itinéraire.
	 *
	 * « Ce qui suit », c'est l'ordre du diagramme : la saison, puis l'année, puis
	 * la semaine. Une intervention qui tombe la même semaine que celle qu'on
	 * déplace suit aussi — sinon décaler un semis laisserait sur place la
	 * fertilisation qui l'accompagne.
	 */
	public static function incrementWeekFollowing(Flow $e, int $increment): void {

		$e->expects(['sequence', 'structure']);

		$from = self::getRank($e);

		// incrementWeek() a besoin du cycle de l'itinéraire pour savoir si une
		// semaine peut déborder sur l'année suivante : la sélection par défaut ne
		// le porte pas.
		$cFlow = Flow::model()
			->select(Flow::getSelection() + ['sequence' => ['cycle']])
			->whereSequence($e['sequence'])
			->getCollection();

		self::incrementWeekCollection($cFlow->find(fn(Flow $eFlow) => self::getRank($eFlow) >= $from), $increment);

	}

	/**
	 * Conçu pour supprimer des interventions issus du même itinéraire technique
	 */
	public static function deleteCollection(\Collection $c): void {

		Flow::model()->beginTransaction();

			Flow::model()->delete($c);

			SequenceLib::recalculate($c->first()['structure'], $c->first()['sequence']);

		Flow::model()->commit();

		SequenceLib::changed($c->first()['sequence']);

	}

	// `$notify` à FALSE pour qui supprime plusieurs interventions d'un coup et ne signale l'itinéraire qu'une fois,
	// `$recalculate` à FALSE pour qui recalcule ensuite l'itinéraire une seule fois (SequenceLib::updateWithCrops()).
	public static function delete(Flow $e, bool $notify = TRUE, bool $recalculate = TRUE): void {

		$e->expects(['id', 'sequence', 'structure']);

		Flow::model()->beginTransaction();

			Flow::model()->delete($e);

			if($recalculate) {
				SequenceLib::recalculate($e['structure'], $e['sequence']);
			}

		Flow::model()->commit();

		if($notify) {
			SequenceLib::changed($e['sequence']);
		}

	}

	/**
	 * La récolte d'un itinéraire tirée d'une liste de semaines « 2026-W18 » lues sur la saison `$season` : de la première
	 * à la dernière, une semaine seule ou une période, qui a toujours une fréquence (Flow::buildPeriodInterval()) : celle
	 * que l'intervention porte déjà, sinon chaque semaine. Une pérenne n'a pas d'année. N'écrit rien.
	 */
	public static function buildHarvest(Flow $eFlow, array $weeks, int $season, bool $perennial = FALSE): void {

		$first = min($weeks);
		$last = max($weeks);

		$year = fn(string $week) => $perennial ? NULL : week_year($week) - $season;

		// Les semaines 52 et 53 d'une année n'en font qu'une dans un itinéraire
		if(week_year($first) === week_year($last) and Flow::getWeekNumber($first) === Flow::getWeekNumber($last)) {

			$eFlow['weekOnly'] = Flow::getWeekNumber($first);
			$eFlow['yearOnly'] = $year($first);
			$eFlow['weekStart'] = NULL;
			$eFlow['yearStart'] = NULL;
			$eFlow['weekStop'] = NULL;
			$eFlow['yearStop'] = NULL;
			$eFlow['frequency'] = NULL;

		} else {

			$eFlow['weekOnly'] = NULL;
			$eFlow['yearOnly'] = NULL;
			$eFlow['weekStart'] = Flow::getWeekNumber($first);
			$eFlow['yearStart'] = $year($first);
			$eFlow['weekStop'] = Flow::getWeekNumber($last);
			$eFlow['yearStop'] = $year($last);
			$eFlow['frequency'] ??= Flow::W1;

		}

	}

	/**
	 * Une étape de la frise d'un itinéraire (CropLib::writeFlows()) se déplace d'ici quand une seule intervention de sa
	 * production la porte, comme une étape de série (\series\TaskLib::acceptImplantationUpdate()) : à une semaine pour
	 * une implantation, à une semaine ou sur une période de chaque semaine pour la récolte. Plusieurs interventions, ou
	 * une récolte répétée à un autre rythme, ne se réduiraient pas à une tuile sans en perdre : la tuile se montre alors
	 * sans crayon. Aucune intervention, l'étape se crée.
	 */
	public static function acceptFrise(\Collection $cFlowStep, bool $harvest): bool {

		if($cFlowStep->count() > 1) {
			return FALSE;
		}

		if($cFlowStep->empty()) {
			return TRUE;
		}

		$eFlow = $cFlowStep->first();

		if($harvest) {
			return ($eFlow['weekOnly'] !== NULL or in_array($eFlow['frequency'], [NULL, Flow::W1], TRUE));
		} else {
			return ($eFlow['weekOnly'] !== NULL);
		}

	}

	/**
	 * Les autres interventions d'une production suivent son implantation déplacée de `$weeks` semaines, comme celles
	 * d'une série (\series\CultivationLib::shiftTasks()) : à une semaine, ni d'implantation ni de récolte, que la frise
	 * porte par ses tuiles. Une intervention commune à l'itinéraire suit la première production du formulaire (`$first`),
	 * et une pérenne ne décale que sa première saison, celle que la frise montre. Les autres productions ne bougent pas,
	 * à la différence de incrementWeekFollowing(), qui décale tout l'itinéraire. L'appelant recalcule et signale l'itinéraire.
	 */
	public static function shiftFollowing(Crop $eCrop, int $weeks, bool $first): void {

		if($weeks === 0) {
			return;
		}

		if(abs($weeks) > SequenceSetting::SHIFT_MAX) {
			Flow::fail('increment.check');
			return;
		}

		$eSequence = $eCrop['sequence'];
		$eSequence->expects(['cycle']);

		$cFlow = Flow::model()
			->select(Flow::getSelection())
			->whereSequence($eSequence)
			->whereWeekOnly('!=', NULL)
			->getCollection()
			->find(fn(Flow $eFlow) => (
				in_array($eFlow['action']['fqn'], [ACTION_SEMIS_PEPINIERE, ACTION_SEMIS_DIRECT, ACTION_PLANTATION, ACTION_RECOLTE], TRUE) === FALSE and
				($eFlow['crop']->empty() ? $first : $eFlow['crop']->is($eCrop)) and
				($eSequence['cycle'] === Sequence::ANNUAL or $eFlow['seasonOnly'] === 1)
			));

		foreach($cFlow as $eFlow) {

			// incrementWeek() lit le cycle pour savoir si une semaine passe sur l'année voisine
			$eFlow['sequence'] = $eSequence;

			// Une intervention qui sortirait de l'itinéraire est refusée par un fail, que l'appelant lit avant de valider
			if(self::incrementWeek($eFlow, $weeks, notify: FALSE, recalculate: FALSE) === FALSE) {
				return;
			}

		}

	}

}
?>
