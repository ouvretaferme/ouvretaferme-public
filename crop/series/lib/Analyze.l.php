<?php
namespace series;

class AnalyzeLib {

	/** Une semaine appartient à l'année de son jeudi : la 53e de 2026 va jusqu'au 3 janvier 2027. */
	const WEEK_YEAR = 'YEARWEEK(date, 3) DIV 100';

	/** Une semaine se lit entière, sans se couper au 31 décembre. */
	private static function getPeriodSql(int $year, ?string $week): string {
		return is_week($week) ? 'YEARWEEK(date, 3) = '.($year * 100 + week_number($week)) : 'EXTRACT(YEAR FROM date) = '.$year;
	}

	public static function getStructureMonths(\structure\Structure $eStructure, int $year): \Collection {

		$cWorkingTimeMonth = \hr\WorkingTime::model()
			->select([
				'month' => new \Sql('EXTRACT(MONTH FROM date)', 'int'),
				'timeTotal' => new \Sql('SUM(time)', 'float')
			])
			->whereStructure($eStructure)
			->where(new \Sql('EXTRACT(YEAR FROM date)'), $year)
			->group(new \Sql('month'))
			->sort(new \Sql('month DESC'))
			->getCollection(NULL, NULL, ['month']);

		return $cWorkingTimeMonth;

	}

	public static function getStructureWeeks(\structure\Structure $eStructure, int $year): \Collection {

		$cWorkingTimeWeek = \hr\WorkingTime::model()
			->select([
				'week' => new \Sql('WEEK(date, 3)', 'int'),
				'timeTotal' => new \Sql('SUM(time)', 'float')
			])
			->whereStructure($eStructure)
			->where(new \Sql(self::WEEK_YEAR), $year)
			->group(new \Sql('week'))
			->sort(new \Sql('week DESC'))
			->getCollection(NULL, NULL, ['week']);

		return $cWorkingTimeWeek;

	}

	public static function getGlobalWorkingTime(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): ?float {

		$workingTime = \hr\WorkingTime::model()
			->whereStructure($eStructure)
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->getValue(new \Sql('SUM(time)', 'float'));

		if($workingTime !== NULL) {
			return round($workingTime, 2);
		} else {
			return NULL;
		}

	}

	public static function getMonthlyWorkingTime(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		$eUserOnline = \user\ConnectionLib::getOnline();

		return \hr\WorkingTime::model()
			->select([
				'user' => ['firstName', 'lastName', 'vignette'],
				'month' => new \Sql('SUBSTRING(date, 1, 7)'),
				'timeTotal' => new \Sql('SUM(time)', 'float')
			])
			->whereStructure($eStructure)
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['user', 'month'])
			->sort(new \Sql('IF(user = '.$eUserOnline['id'].', 0, user) ASC'))
			->getCollection(NULL, NULL, ['user', 'month']);

	}

	/**
	 * Le nombre de semaines de l'année par tranche de temps de travail, pour chaque personne présente. La tranche 0
	 * compte les semaines terminées où la personne était présente sans temps de travail.
	 */
	public static function getWeeklyWorkingTime(\structure\Structure $eStructure, int $year): array {

		$weeks = array_map(fn(int $number) => sprintf('%04d-W%02d', $year, $number), range(1, getWeeksInYear($year)));

		$ccPresence = \hr\PresenceLib::getBetween($eStructure, week_date_starts($weeks[0]), week_date_ends($weeks[array_key_last($weeks)]));

		$ccWorkingTime = \hr\WorkingTime::model()
			->select([
				'user',
				'week' => new \Sql('WEEK(date, 3)', 'int'),
				'timeTotal' => new \Sql('IF(SUM(time) < 11, 10, IF(SUM(time) < 40, 40, IF(SUM(time) < 50, 50, 51)))', 'int')
			])
			->whereStructure($eStructure)
			->where(new \Sql(self::WEEK_YEAR), $year)
			->group(['user', 'week'])
			->getCollection(NULL, NULL, ['user', 'week']);

		$distribution = [];

		foreach($ccPresence as $user => $cPresence) {

			$cWorkingTime = $ccWorkingTime[$user] ?? new \Collection();
			$distribution[$user] = [0 => 0];

			foreach($weeks as $week) {

				if($cWorkingTime->offsetExists(week_number($week))) {

					$timeTotal = $cWorkingTime[week_number($week)]['timeTotal'];
					$distribution[$user][$timeTotal] = ($distribution[$user][$timeTotal] ?? 0) + 1;

				} else if(
					$week < \Clock::week() and
					$cPresence->contains(fn(\hr\Presence $ePresence) => (
						$ePresence['from'] <= week_date_ends($week) and
						($ePresence['to'] === NULL or $ePresence['to'] >= week_date_starts($week))
					))
				) {
					$distribution[$user][0]++;
				}

			}

		}

		return $distribution;

	}

	public static function getActionTimesheetByUser(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		return Timesheet::model()
			->select([
				'user',
				'timeTotal' => new \Sql('SUM(m1.time)', 'float'),
			])
			->join(Task::model()
				->select([
					'action' => ['name', 'color'],
					'category' => ['name'],
				]), 'm2.id = m1.task')
			->where('m1.time > 0')
			->where('m1.structure', $eStructure)
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['user', 'action', 'category'])
			->sort(new \Sql('m1_timeTotal DESC'))
			->getCollection(index: ['user', NULL]);

	}

	public static function getCategoryTimesheetByUser(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		return Timesheet::model()
			->select([
				'user',
				'timeTotal' => new \Sql('SUM(m1.time)', 'float'),
			])
			->join(Task::model()
				->select([
					'category' => ['name'],
				]), 'm2.id = m1.task')
			->where('m1.structure', $eStructure)
			->where('m1.time > 0')
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['user', 'category'])
			->sort(new \Sql('m1_timeTotal DESC'))
			->getCollection(index: ['user', NULL]);

	}

	public static function getCategoryTimesheet(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		return Timesheet::model()
			->select([
				'timeTotal' => new \Sql('SUM(m1.time)', 'float'),
			])
			->join(Task::model()
				->select([
					'category' => ['name'],
				]), 'm2.id = m1.task')
			->where('m1.structure', $eStructure)
			->where('m1.time > 0')
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['category'])
			->sort(new \Sql('m1_timeTotal DESC'))
			->getCollection();

	}

	public static function getCategoryMonthly(\structure\Structure $eStructure, int $year): \Collection {

		return Timesheet::model()
			->select([
				'month' => new \Sql('EXTRACT(MONTH FROM date)', 'int'),
				'timeTotal' => new \Sql('SUM(m1.time)', 'float'),
			])
			->join(Task::model()
				->select([
					'category' => ['name'],
				]), 'm2.id = m1.task')
			->where('m1.structure', $eStructure)
			->where('m1.time > 0')
			->where('EXTRACT(YEAR FROM date) = '.$year)
			->group([new \Sql('m1_month'), 'category'])
			->getCollection(index: ['category', 'month']);

	}

	public static function getPlantCultivations(\plant\Plant $ePlant, int $year): \Collection {

		// On récupère les séries potentiellement concernées par l'année
		$cCultivation = Cultivation::model()
			->select(['id', 'series'])
			->whereStructure($ePlant['structure'])
			->wherePlant($ePlant)
			->whereSeason('IN', [$year - 1, $year, $year + 1])
			->getCollection();

		return $cCultivation;

	}

	public static function getPlantMonths(\plant\Plant $ePlant, \Collection $cCultivation, int $year): \Collection {
		return self::getPlantPeriod('month', $ePlant, $cCultivation, $year);
	}

	public static function getPlantWeeks(\plant\Plant $ePlant, \Collection $cCultivation, int $year): \Collection {
		return self::getPlantPeriod('week', $ePlant, $cCultivation, $year);
	}

	public static function getPlantPeriod(string $period, \plant\Plant $ePlant, \Collection $cCultivation, int $year): \Collection {

		if($cCultivation->empty()) {
			return new \Collection();
		}

		$cSeries = $cCultivation->getColumnCollection('series');

		return Timesheet::model()
			->select([
				$period => match($period) {
					'week' => new \Sql('WEEK(date, 3)', 'int'),
					'month' => new \Sql('EXTRACT(MONTH FROM date)', 'int')
				},
				'timeTotal' => new \Sql('SUM(IF(m1.series IS NOT NULL AND m1.cultivation IS NULL, m1.time / m2.plants, m1.time))')
			])
			->join(Series::model(), 'm2.id = m1.series', 'LEFT')
			->where('m1.structure', $ePlant['structure'])
			->or(
				fn() => $this->where('m1.series', 'IN', $cSeries),
				fn() => $this->where('m1.plant', $ePlant),
			)
			->or(
				fn() => $this->where('m1.cultivation', NULL),
				fn() => $this->where('m1.cultivation', 'IN', $cCultivation),
			)
			->where('m1.time > 0')
			->where(new \Sql(($period === 'week') ? self::WEEK_YEAR : 'EXTRACT(YEAR FROM date)'), $year)
			->group(new \Sql('m1_'.$period))
			->getCollection(NULL, NULL, $period);

	}

	public static function getPlantsTimesheet(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		return Timesheet::model()
			->select([
				'plant' => ['vignette', 'fqn', 'name'],
				'timeTotal' => function($e) {
					return round($e['timePlant'] + $e['timeShared'], 2);
				},
				'timePlant' => new \Sql('SUM(time)', 'float'),
				'timeNoSeries' => new \Sql('SUM(IF(series IS NULL, time, 0))', 'float'),
				'timeShared' => new TimesheetModel()
					->select([
						'propertySource' => new \Sql('m3.plant')
					])
					->join(Task::model(), 'm2.id = m1.task')
					->join(Cultivation::model(), 'm3.series = m2.series')
					->join(Series::model(), 'm4.id = m2.series')
					->where('m1.structure', $eStructure)
					->where('m2.cultivation IS NULL')
					->where(self::getPeriodSql($year, $week))
					->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
					->group(new \Sql('m3.plant'))
					->delegateProperty('propertySource', new \Sql('SUM(m1.time / m4.plants)', 'float'), fn($value) => $value ?? 0, 'plant')
			])
			->where('structure', $eStructure)
			->where('time > 0')
			->where('plant IS NOT NULL')
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['plant'])
			->sort(new \Sql('timePlant DESC'))
			->getCollection();

	}

	public static function getMonthlyPlantsTimesheet(\structure\Structure $eStructure, int $year): \Collection {

		return Timesheet::model()
			->select([
				'month' => new \Sql('EXTRACT(MONTH FROM date)', 'int'),
				'plant' => ['vignette', 'fqn', 'name'],
				'propertyDelegate' => new \Sql('CONCAT(plant, "-", EXTRACT(MONTH FROM date))'),
				'timeTotal' => function($e) {
					return round($e['timePlant'] + $e['timeShared'], 2);
				},
				'timePlant' => new \Sql('SUM(time)', 'float'),
				'timeNoSeries' => new \Sql('SUM(IF(series IS NULL, time, 0))', 'float'),
				'timeShared' => new TimesheetModel()
					->select([
						'propertySource' => new \Sql('CONCAT(m3.plant, "-", EXTRACT(MONTH FROM date))')
					])
					->join(Task::model(), 'm2.id = m1.task')
					->join(Cultivation::model(), 'm3.series = m2.series')
					->join(Series::model(), 'm4.id = m2.series')
					->where('m1.structure', $eStructure)
					->where('m2.cultivation IS NULL')
					->where('EXTRACT(YEAR FROM date) = '.$year)
					->group([new \Sql('CONCAT(m3.plant, "-", EXTRACT(MONTH FROM date))')])
					->delegateProperty('propertySource', new \Sql('SUM(m1.time / m4.plants)', 'float'), fn($value) => $value ?? 0, 'propertyDelegate')
			])
			->where('structure', $eStructure)
			->where('plant IS NOT NULL')
			->where('EXTRACT(YEAR FROM date) = '.$year)
			->group([new \Sql('CONCAT(plant, "-", EXTRACT(MONTH FROM date)), EXTRACT(MONTH FROM date), plant')])
			->getCollection(index: ['plant', 'month']);

	}

	public static function getPlantTimesheet(\plant\Plant $ePlant, int $year): \Collection {

		// On récupère les séries potentiellement concernées par l'année
		$cCultivation = Cultivation::model()
			->select(['id', 'series'])
			->whereStructure($ePlant['structure'])
			->wherePlant($ePlant)
			->whereSeason('BETWEEN', new \Sql(($year - 3).' AND '.($year + 3)))
			->getCollection();

		if($cCultivation->empty()) {
			return new \Collection();
		}

		$cSeries = $cCultivation->getColumnCollection('series');

		return Timesheet::model()
			->select([
				'year' => new \Sql('EXTRACT(YEAR FROM date)', 'int'),
				'timeTotal' => new \Sql('SUM(IF(m1.series IS NOT NULL AND m1.cultivation IS NULL, m1.time / m2.plants, m1.time))')
			])
			->join(Series::model(), 'm2.id = m1.series', 'LEFT')
			->where('m1.structure', $ePlant['structure'])
			->or(
				fn() => $this->where('m1.series', 'IN', $cSeries),
				fn() => $this->where('m1.plant', $ePlant),
			)
			->or(
				fn() => $this->where('m1.cultivation', NULL),
				fn() => $this->where('m1.cultivation', 'IN', $cCultivation),
			)
			->where(new \Sql('EXTRACT(YEAR FROM date)'), 'BETWEEN', new \Sql(($year - 2).' AND '.($year + 2)))
			->group(new \Sql('m1_year'))
			->sort(new \Sql('m1_year DESC'))
			->getCollection();

	}

	public static function getActionTimesheetByPlant(\plant\Plant $ePlant, int $year): array {

		// On récupère les séries potentiellement concernées par l'année
		$cCultivation = Cultivation::model()
			->select(['id', 'series'])
			->whereStructure($ePlant['structure'])
			->wherePlant($ePlant)
			->whereSeason('IN', [$year - 1, $year, $year + 1])
			->getCollection();

		if($cCultivation->empty()) {
			return [new \Collection(), new \Collection()];
		}

		$cSeries = $cCultivation->getColumnCollection('series');

		$ccTimesheet = Timesheet::model()
			->select([
				'timeTotal' => new \Sql('SUM(IF(m1.series IS NOT NULL AND m1.cultivation IS NULL, m1.time / m2.plants, m1.time))'),
				'user' => ['firstName', 'lastName', 'vignette']
			])
			->join(Series::model(), 'm2.id = m1.series', 'LEFT')
			->join(Task::model()
				->select([
					'action' => ['name', 'color'],
				]), 'm3.id = m1.task')
			->where('m1.structure', $ePlant['structure'])
			->or(
				fn() => $this->where('m1.series', 'IN', $cSeries),
				fn() => $this->where('m1.plant', $ePlant),
			)
			->or(
				fn() => $this->where('m1.cultivation', NULL),
				fn() => $this->where('m1.cultivation', 'IN', $cCultivation),
			)
			->where('m1.time > 0')
			->where('EXTRACT(YEAR FROM date) = '.$year)
			->group(['m3_action', 'm1_user'])
			->sort(new \Sql('m1_timeTotal DESC'))
			->getCollection(index: ['action', 'user']);

		$cTimesheetAction = new \Collection();
		$cTimesheetUser = new \Collection();

		foreach($ccTimesheet as $action => $cTimesheet) {

			$cTimesheetAction[$action] = new Timesheet([
				'action' => $cTimesheet->first()['action'],
				'timeTotal' => $cTimesheet->sum('timeTotal'),
				'cTimesheetUser' => $cTimesheet
			]);

			foreach($cTimesheet as $user => $eTimesheet) {

				if($cTimesheetUser->offsetExists($user) === FALSE) {
					$cTimesheetUser[$user] = new Timesheet([
						'user' => $eTimesheet['user'],
						'timeTotal' => 0,
					]);
				}

				$cTimesheetUser[$user]['timeTotal'] += $eTimesheet['timeTotal'];

			}

		}

		$cTimesheetUser->sort(['timeTotal' => SORT_DESC]);

		return [$cTimesheetAction, $cTimesheetUser];

	}

	public static function getSeriesTimesheet(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		return Timesheet::model()
			->select([
				'series' => ['name', 'structure', 'mode', 'season', 'area', 'areaTarget'],
				'timeTotal' => new \Sql('SUM(time)', 'float'),
			])
			->whereStructure($eStructure)
			->where('time > 0')
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['series'])
			->sort(new \Sql('timeTotal DESC'))
			->getCollection(index: 'series');

	}

	public static function getSeriesMonthly(\structure\Structure $eStructure, int $year): \Collection {

		return Timesheet::model()
			->select([
				'month' => new \Sql('EXTRACT(MONTH FROM date)', 'int'),
				'hasSeries' => new \Sql('series IS NOT NULL', 'bool'),
				'timeTotal' => new \Sql('SUM(time)', 'float'),
			])
			->whereStructure($eStructure)
			->where('time > 0')
			->where('EXTRACT(YEAR FROM date) = '.$year)
			->group([new \Sql('month'), 'hasSeries'])
			->sort('hasSeries')
			->getCollection(index: ['hasSeries', 'month']);

	}

	public static function getActionTimesheet(\structure\Structure $eStructure, int $year, ?int $month, ?string $week): \Collection {

		return Timesheet::model()
			->select([
				'timeTotal' => new \Sql('SUM(m1.time)', 'float'),
			])
			->join(Task::model()
				->select([
					'action' => ['name', 'color'],
					'category' => ['name'],
				]), 'm2.id = m1.task')
			->where('m1.structure', $eStructure)
			->where('m1.time > 0')
			->where(self::getPeriodSql($year, $week))
			->where(fn() => 'EXTRACT(MONTH FROM date) = '.$month, if: $month)
			->group(['action', 'category'])
			->sort(new \Sql('m1_timeTotal DESC'))
			->getCollection();


	}

	public static function getActionMonthly(\structure\Structure $eStructure, int $year): \Collection {

		return Timesheet::model()
			->select([
				'month' => new \Sql('EXTRACT(MONTH FROM date)', 'int'),
				'timeTotal' => new \Sql('SUM(m1.time)', 'float'),
			])
			->join(Task::model()
				->select([
					'action',
					'category',
				]), 'm2.id = m1.task')
			->where('m1.time > 0')
			->where('m1.structure', $eStructure)
			->where('EXTRACT(YEAR FROM date) = '.$year)
			->group([new \Sql('m1_month'), 'action', 'category'])
			->sort(new \Sql('m1_timeTotal DESC'))
			->getCollection(index: ['action', 'category', 'month']);


	}

	/**
	 * L'intervention dont le téléphone lit la productivité, une à la fois : celle que l'adresse demande, sinon la récolte, sinon la
	 * première qui porte un temps.
	 */
	public static function getPaceAction(\Collection $cAction, \Collection $cPlant, ?int $action): \work\Action {

		$eActionAsked = $cAction->find(fn($eAction) => $eAction['id'] === $action, limit: 1, default: new \work\Action());

		if($eActionAsked->notEmpty()) {
			return $eActionAsked;
		}

		$cActionWorked = $cAction->find(fn($eAction) => $cPlant->contains(fn($ePlant) => $ePlant['cTask']->offsetExists($eAction['id'])));

		return $cActionWorked->find(
			fn($eAction) => $eAction['pace'] === \work\Action::BY_HARVEST,
			limit: 1,
			default: $cActionWorked->empty() ? new \work\Action() : $cActionWorked->first()
		);

	}

	public static function getYears(\structure\Structure $eStructure): array {

		// MIN(date) se lit dans l'index (structure, date) en une lecture, une fonction sur la colonne fait parcourir toute la structure.
		$firstDate = Timesheet::model()
			->whereStructure($eStructure)
			->getValue(new \Sql('MIN(date)'));

		$firstYear = ($firstDate === NULL) ? \Clock::year() : (int)substr($firstDate, 0, 4);

		return range(\Clock::year(), min($firstYear, \Clock::year()));

	}

}
?>
