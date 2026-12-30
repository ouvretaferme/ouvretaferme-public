<?php
namespace sequence;

class Flow extends FlowElement {

	public static function getSelection(): array {

		return [
			'action' => \work\ActionElement::getSelection(),
			'toolsUses' => fn(Flow $e) => \work\ToolLib::getUses($e),
			'cTool?' => fn($e) => fn() =>\work\ToolLib::askCollection($e['tools'], $e['structure']),
			'cProduct?' => fn($e) => fn() =>\work\ToolLib::askCollection($e['products'], $e['structure']),
			'cMethod?' => fn($e) => fn() =>\work\MethodLib::askCollection($e['methods'], $e['structure']),
		] + parent::getSelection();

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canManage();

	}

	/**
	 * Une semaine d'itinéraire, relative à la saison (`$year` de -1 à 1, NULL pour une pérenne, lue en première saison),
	 * posée sur la saison `$season` : « 2026-W18 ». C'est la semaine qu'une frise de série montre et poste.
	 */
	public static function toSeasonWeek(int $season, int $week, ?int $year): string {
		return ($season + ($year ?? 0)).'-W'.sprintf('%02d', $week);
	}

	/**
	 * L'inverse de toSeasonWeek() : la semaine et l'année relatives d'une semaine « 2026-W18 » lue sur la saison
	 * `$season`, `[semaine, année]`, l'année NULL pour une pérenne. NULL pour une semaine qui n'en est pas, à plus d'un an
	 * de la saison, ou hors de la saison d'une pérenne.
	 */
	public static function fromSeasonWeek(int $season, mixed $week, bool $perennial): ?array {

		if(is_string($week) === FALSE or \Filter::check('week', $week) === FALSE) {
			return NULL;
		}

		$year = week_year($week) - $season;

		if($perennial) {
			return ($year === 0) ? [self::getWeekNumber($week), NULL] : NULL;
		}

		if($year < -1 or $year > 1) {
			return NULL;
		}

		return [self::getWeekNumber($week), $year];

	}

	/**
	 * Le numéro d'une semaine « 2026-W18 » dans un itinéraire. Une semaine 53 devient la 52, la dernière qu'il connaisse.
	 */
	public static function getWeekNumber(string $week): int {
		return min(week_number($week), 52);
	}

	/**
	 * La première et la dernière semaine qu'un itinéraire accepte, posées sur la saison `$season` : la saison seule pour
	 * une pérenne (fromSeasonWeek()), et pour une annuelle la fin de l'année d'avant et le début de la suivante
	 * (SequenceLib::checkCropWeeks()). La frise d'un itinéraire ne pose aucune étape au-delà.
	 */
	public static function getSeasonBounds(int $season, bool $perennial): array {

		if($perennial) {
			return [self::toSeasonWeek($season, 1, NULL), self::toSeasonWeek($season, 52, NULL)];
		}

		return [self::toSeasonWeek($season, SequenceSetting::MIN_WEEK_MINUS_1, -1), self::toSeasonWeek($season, SequenceSetting::MIN_WEEK_PLUS_1, 1)];

	}

	/**
	 * La saison sur laquelle Modifier l'itinéraire pose sa frise : l'année en cours, ou la plus proche avant elle dont
	 * ni l'année précédente ni la suivante n'a de semaine 53, qu'un itinéraire ne connaît pas (fromSeasonWeek()). La frise
	 * ne montre ni cette année ni ses dates, seulement n-1, n et n+1.
	 */
	public static function getReferenceSeason(): int {

		$has53 = fn(int $year) => (date('W', mktime(0, 0, 0, 12, 28, $year)) === '53');

		$season = \Clock::year();

		while($has53($season - 1) or $has53($season) or $has53($season + 1)) {
			$season--;
		}

		return $season;

	}

	public static function validateBatch(\Collection $cFlow): void {

		if($cFlow->empty()) {
			throw new \FailAction('sequence\Flow::flows.check');
		} else {

			$eSequence = $cFlow->first()['sequence'];

			foreach($cFlow as $eFlow) {

				$eFlow->validate('canWrite');

				if($eFlow['sequence']->is($eSequence) === FALSE) {
					throw new \NotExpectedAction('Different sequences');
				}

			}
		}

	}

	public static function properties(\PropertyList $l): void {

		$prepareYear = function(?int &$year): bool {

			$this->expects([
				'sequence' => ['cycle']
			]);

			if($this['sequence']['cycle'] === Sequence::PERENNIAL) {
				$year = NULL;
			} else {

				if($year < -1 or $year > 1) {
					$year = NULL;
				}

			}

			return TRUE;

		};

		$prepareSeason = function(?int &$season): bool {

			$this->expects([
				'sequence' => ['cycle', 'perennialLifetime']
			]);

			if($this['sequence']['cycle'] === Sequence::ANNUAL) {
				$season = NULL;
			} else {

				if(
					$season < 0 and
					$season >= $this['sequence']['perennialLifetime']
				) {
					$season = NULL;
				}

			}

			return TRUE;

		};

		// buildPeriod() et buildSeason() vident la période, ou les saisons de début et de fin, dès que le corps donne une
		// semaine ou une saison unique. Ils jouent après la construction, donc la valeur qui s'écrira se rend ici.
		$derivePeriod = fn(mixed $value, \PropertyList $l): mixed => ($l->input['weekOnly'] === NULL) ? $value : NULL;
		$deriveSeason = fn(?int $season, \PropertyList $l): ?int => ($l->input['seasonOnly'] === NULL) ? $season : NULL;

		$l->property('action')
			->addAfterCheck('usable', function(\work\Action $eAction): bool {

				$this->expects([
					'sequence' => ['structure']
				]);

				return \work\ActionLib::canUse($eAction, $this['sequence']['structure']);

			});

		$l->property('crop')
			->addAfterCheck('harvest', function(Crop $eCrop, \PropertyList $l): bool {

				$this->expects([
					'sequence' => ['cCrop']
				]);

				// Action saisie, on vérifie qu'en cas de récolte on ait bien un crop
				if($l->isBuilt('action')) {

					$this->expects([
						'action' => ['fqn']
					]);

					if(
						$eCrop->empty() and
						$this['action']['fqn'] === ACTION_RECOLTE
					) {
						Flow::fail('crop.empty');
					}

				}

				return (
					$eCrop->empty() or
					Crop::model()
						->select([
								'id', 'plant'
						])
						->whereSequence($this['sequence'])
						->get($eCrop)
				);

			});

		$l->property('fertilizer')
			->addBeforeCast('type', fn(mixed $fertilizer): bool => FlowLib::isNumbers($fertilizer, ['n', 'p', 'k', 'mgo']))
			->addAfterCast('action', function(?array &$fertilizer, \PropertyList $l): bool {

				if($l->isBuilt('action') === FALSE) {
					return TRUE;
				}

				$this->expects([
					'action' => ['fqn'],
				]);

				if($this['action']['fqn'] !== ACTION_FERTILISATION) {
					$fertilizer = NULL;
					return TRUE;
				}

				if($fertilizer !== NULL) {
					$fertilizer = \work\RoutineLib::checkFertilizer($fertilizer);
				}

				return TRUE;

			})
			->refuseReplaced(fn(?array $fertilizer, \PropertyList $l): array => \work\RoutineLib::filterFertilizer($l->input['fertilizer'], $fertilizer));

		$l->property('weekOnly')
			->replaceArgument(fn($property) => $property.'Week');

		$l->property('weekStart')
			->replaceArgument(fn($property) => $property.'Week')
			->refuseReplaced($derivePeriod);

		$l->property('weekStop')
			->replaceArgument(fn($property) => $property.'Week')
			->refuseReplaced($derivePeriod);

		// Sans semaine unique ni début de période, c'est weekOnly qui manque, et non l'année qui est de trop
		$l->property('yearOnly')
			->addAfterCast('cycle', $prepareYear)
			->refuseReplaced(fn(?int $year, \PropertyList $l): ?int => ($l->input['period'] === 'interval') ? NULL : $year);

		$l->property('yearStart')
			->addAfterCast('cycle', $prepareYear)
			->refuseReplaced($derivePeriod);

		$l->property('yearStop')
			->addAfterCast('cycle', $prepareYear)
			->refuseReplaced($derivePeriod);

		$l->property('frequency')
			->refuseReplaced($derivePeriod);

		$l->property('seasonOnly')
			->addAfterCast('cycle', $prepareSeason)
			->refuseReplaced();

		$l->property('seasonStart')
			->addAfterCast('cycle', $prepareSeason)
			->refuseReplaced($deriveSeason);

		$l->property('seasonStop')
			->addAfterCast('cycle', $prepareSeason)
			->refuseReplaced($deriveSeason);

		$l->property('method')
			->replaceCheck(function(\work\Method $eMethod, \PropertyList $l): bool {

				if($l->isBuilt('action') === FALSE) {
					return TRUE;
				}

				return $eMethod->empty() or \work\Method::model()
					->whereAction($this['action'])
					->exists($eMethod);

			});

		// Une seule référence écartée par l'étape `action` fait refuser la liste. Le corps se compare à lui-même sans cette
		// référence, et non à la liste filtrée : un autre ordre, un doublon ou une ligne vide ne perdent rien.
		foreach(['methods', 'tools', 'products'] as $property) {

			$l->property($property)
				->refuseReplaced(fn(array $references, \PropertyList $l): array => array_intersect((array)$l->input[$property], [...$references, '']));

		}

		$l->property('methods')
			->addBeforeCast('type', fn(mixed $methods): bool => FlowLib::isReferences($methods))
			->addAfterCast('action', function(mixed &$methods, \PropertyList $l): bool {

				$l->skipIfInvalid('action');
				$l->expectsBuilt('action');

				if($this['action']->empty()) {
					$methods = [];
				} else {

					$methods = \work\Method::model()
						->whereId('IN', (array)($methods ?? []))
						->whereStructure($this['structure'])
						->whereAction($this['action'])
						->getColumn('id');

				}

				return TRUE;

			});

		$l->property('tools')
			->addBeforeCast('type', fn(mixed $tools): bool => FlowLib::isReferences($tools))
			->addAfterCast('action', function(mixed &$tools, \PropertyList $l): bool {

				$l->skipIfInvalid('action');
				$l->expectsBuilt('action');

				if($this['action']->empty()) {
					$tools = [];
				} else {

					// Ce que l'élément porte en base reste accepté, même rangé là par une fusion. Un élément
					// neuf n'a rien en base, et seul le matériel de l'action y entre.
					$tools = \work\ToolLib::filterForWork($this['structure'], $this['action'], (array)($tools ?? []), $this->exists() ? $this['tools'] : []);

				}

				return TRUE;

			});

		// Le retrait entre dans `tools`, et ne se construit donc jamais sans lui
		$l->property('toolsRemoved')
			->addBeforeCast('type', fn(mixed $toolsRemoved): bool => FlowLib::isReferences($toolsRemoved))
			->addAfterCast('sequence', function(?array &$toolsRemoved, \PropertyList $l): bool {

				$l->skipIfNotBuilt('tools');

				$this->expects(['structure', 'sequence']);

				$toolsRemoved = \work\ToolLib::applyRemoval($this, $this['sequence'], $toolsRemoved);

				return TRUE;

			});

		$l->property('toolsQuantity')
			->addBeforeCast('type', fn(mixed $toolsQuantity): bool => \work\ToolLib::isQuantities($toolsQuantity))
			->addAfterCast('tools', function(?array &$toolsQuantity, \PropertyList $l): bool {

				$l->skipIfNotBuilt('toolsRemoved');

				$toolsQuantity = \work\ToolLib::filterQuantities($toolsQuantity, $this['tools']);

				return TRUE;

			})
			->addAfterCheck('removed', function(?array $toolsQuantity): bool {

				if(array_filter($this['toolsRemoved'] ?? [], fn(int $tool) => ($toolsQuantity[$tool] ?? NULL) === 0) === []) {
					return TRUE;
				}

				// Le nombre refusé est celui d'un matériel à retirer, saisi dans son propre bloc
				throw new \FailException('sequence\Flow::toolsQuantity.removed', wrapper: 'toolsRemoved');

			});

		$l->property('products')
			->addBeforeCast('type', fn(mixed $products): bool => FlowLib::isReferences($products, product: TRUE))
			->addAfterCast('action', function(mixed &$products, \PropertyList $l): bool {

				$l->skipIfInvalid('action');
				$l->expectsBuilt('action');

				$routineName = \work\RoutineLib::getProductByAction($this['action']);

				if($routineName === NULL) {
					$products = [];
					return TRUE;
				}

				$products = \work\ToolLib::filterProducts($this['structure'], $routineName, (array)($products ?? []));

				if($routineName === 'phyto') {
					$products = array_slice($products, 0, 1);
				}

				return TRUE;

			});

	}

	public function build(array $properties, array $input, \PropertyList $l = new \PropertyList()): void {

		$fw = new \FailWatch();

		parent::build($properties, $input, $l);

		if($fw->ok()) {

			$this->buildSeason($properties, $input);
			$this->buildPeriod($properties, $input);

		}

	}

	protected function buildPeriod(array $properties, array $input): void {

		$count = count(array_intersect($properties, ['weekOnly', 'yearOnly', 'weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency']));

		if($count === 0) {
			return;
		} else if($count < 7) {
			throw new \Exception('Inseparable properties');
		}

		switch($input['period'] ?? NULL) {

			case 'only' :
				$this->buildPeriodOnly();
				break;

			case 'interval' :
				$this->buildPeriodInterval();
				break;

			default :
				Flow::fail('weekOnly.empty');


		}

	}

	protected function buildPeriodOnly() {

		if($this['weekOnly'] === NULL) {
			Flow::fail('weekOnly.empty');
			return;
		}

		$this['weekStart'] = NULL;
		$this['yearStart'] = NULL;

		$this['weekStop'] = NULL;
		$this['yearStop'] = NULL;

		$this['frequency'] = NULL;

		if($this['sequence']['cycle'] === Sequence::PERENNIAL) {

			$this['yearOnly'] = NULL;

		} else {

			if($this['yearOnly'] === NULL) {
				Flow::fail('yearOnly.empty');
				return;
			}

			switch($this['yearOnly']) {

				case -1 :
					if($this['weekOnly'] < SequenceSetting::MIN_WEEK_MINUS_1) {
						Flow::fail('weekOnly.consistency0');
					}
					break;

				case 1 :
					if($this['weekOnly'] > SequenceSetting::MIN_WEEK_PLUS_1) {
						Flow::fail('weekOnly.consistency2');
					}
					break;

			}

		}

	}

	protected function buildPeriodInterval() {

		if($this['weekStart'] === NULL) {
			Flow::fail('weekStart.empty');
			return;
		}

		if($this['weekStop'] === NULL) {
			Flow::fail('weekStop.empty');
			return;
		}

		$this['weekOnly'] = NULL;
		$this['yearOnly'] = NULL;

		if($this['sequence']['cycle'] === Sequence::PERENNIAL) {

			$this['yearStart'] = NULL;
			$this['yearStop'] = NULL;

			if($this['weekStart'] >= $this['weekStop']) {
				Flow::fail('weekStop.consistency');
			}

		} else {

			if($this['yearStart'] === NULL) {
				Flow::fail('yearStart.empty');
				return;
			}

			if($this['yearStop'] === NULL) {
				Flow::fail('yearStop.empty');
				return;
			}

			if(
				$this['yearStart'] > $this['yearStop'] or
				($this['yearStart'] === $this['yearStop'] and $this['weekStart'] >= $this['weekStop'])
			) {
				Flow::fail('weekStop.consistency');
			}

			foreach(['Start', 'Stop'] as $key) {

				switch($this['year'.$key]) {

					case -1 :
						if($this['week'.$key] < SequenceSetting::MIN_WEEK_MINUS_1) {
							Flow::fail('week'.$key.'.consistency0');
						}
						break;

					case 1 :
						if($this['week'.$key] > SequenceSetting::MIN_WEEK_PLUS_1) {
							Flow::fail('week'.$key.'.consistency2');
						}
						break;


				}

			}

		}

		if($this['frequency'] === NULL) {
			Flow::fail('frequency.empty');
		}

	}

	protected function buildSeason(array $properties, array $input): void {

		$this->expects([
			'sequence' => ['cycle']
		]);

		switch($this['sequence']['cycle']) {

			case Sequence::ANNUAL :
				$this['seasonOnly'] = NULL;
				$this['seasonStart'] = NULL;
				$this['seasonStop'] = NULL;
				break;

			case Sequence::PERENNIAL :

				$count = count(array_intersect($properties, ['seasonOnly', 'seasonStart', 'seasonStop']));

				if($count === 0) {
					return;
				} else if($count < 3) {
					throw new \Exception('Inseparable properties');
				}

				switch($input['season'] ?? NULL) {

					case 'only' :
						$this->buildSeasonOnly();
						break;

					case 'interval' :
						$this->buildSeasonInterval();
						break;

					default :
						Flow::fail('seasonOnly.empty');


				}

				break;

		}

	}

	protected function buildSeasonOnly() {

		if($this['seasonOnly'] === NULL) {
			Flow::fail('seasonOnly.empty');
			return;
		}

		$this['seasonStart'] = NULL;
		$this['seasonStop'] = NULL;

	}

	protected function buildSeasonInterval() {

		if($this['seasonStart'] === NULL) {
			Flow::fail('seasonStart.empty');
			return;
		}

		$this['seasonOnly'] = NULL;

		if($this['seasonStop'] !== NULL and $this['seasonStart'] >= $this['seasonStop']) {
			Flow::fail('seasonStop.consistency');
		}

	}

}
?>
