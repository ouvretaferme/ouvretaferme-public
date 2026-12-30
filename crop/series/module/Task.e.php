<?php
namespace series;

class Task extends TaskElement {

	public static function getSelection(): array {

		return parent::getSelection() + [
			'plant' => ['name', 'fqn', 'vignette', 'seedsSafetyMargin', 'plantsSafetyMargin'],
			'structure' => ['name'],
			'cultivation' => ['startWeek', 'startAction', 'mainUnit', 'density', 'bunchWeight', 'unitWeight'],
			'toolsUses' => fn(Task $e) => \work\ToolLib::getUses($e),
			'cTool?' => fn($e) => fn() => \work\ToolLib::askCollection($e['tools'], $e['structure']),
			'cProduct?' => fn($e) => fn() => \work\ToolLib::askCollection($e['products'], $e['structure']),
			'cMethod?' => fn($e) => fn() => \work\MethodLib::askCollection($e['methods'], $e['structure']),
			'variety' => ['name'],
			'category' => ['fqn', 'name'],
			'series' => ['name', 'structure', 'cycle', 'perennialStatus', 'mode', 'season', 'status', 'area', 'areaTarget', 'length', 'lengthTarget', 'bedWidth', 'alleyWidth', 'use'],
			'action' => \work\ActionElement::getSelection(),
			'repeat' => ['frequency', 'current', 'stop', 'completed'],
			'delayed' => function(Task $e): bool {

				$week = \Clock::week();

				return (
					$e['status'] === Task::TODO and
					$e['plannedWeek'] !== NULL and
					strcmp($e['plannedWeek'], $week) < 0
				);

			},
			'harvestSize' => ['name'],
			'createdBy' => ['firstName', 'lastName', 'visibility'],
		];

	}

	public static function validateBatch(\Collection $cTask): void {

		if($cTask->empty()) {
			throw new \FailAction('series\Task::tasks.check');
		} else {

			$eStructure = $cTask->first()['structure'];

			foreach($cTask as $eTask) {

				if($eTask['structure']->is($eStructure) === FALSE) {
					throw new \NotExpectedAction('Different structures');
				}

			}
		}

	}

	public static function validateSameAction(\Collection $cTask, ?\work\Action $eAction = NULL): void {

		if($cTask->empty()) {
			return;
		}

		$eAction ??= $cTask->first()['action'];

		foreach($cTask as $eTask) {

			if($eTask['action']->is($eAction) === FALSE) {
				throw new \FailAction('series\Task::actions.check');
			}

		}

	}

	public static function validateSameHarvest(\Collection $cTask): void {

		if($cTask->empty()) {
			return;
		}

		$eTaskReference = $cTask->first();

		foreach($cTask as $eTask) {

			if(
				$eTask['plant']->empty() or
				$eTaskReference['plant']->empty()
			) {
				throw new \FailAction('series\Task::harvestConsistency.plant');
			}

			if(
				$eTask['plant']->is($eTaskReference['plant']) === FALSE or
				$eTask['variety']->is($eTaskReference['variety']) === FALSE or
				$eTask['harvestUnit'] !== $eTaskReference['harvestUnit'] or
				$eTask['harvestSize']->is($eTaskReference['harvestSize']) === FALSE
			) {
				throw new \FailAction('series\Task::harvestConsistency.check');
			}

		}

	}

	public function canRead(): bool {

		$this->expects(['structure']);
		return $this['structure']->canWrite();

	}

	public function canWrite(): bool {

		$this->expects(['structure']);
		return $this['structure']->canPlanning();

	}

	public function isTodo(): bool {
		return ($this['status'] === Task::TODO);
	}

	public function isDone(): bool {
		return ($this['status'] === Task::DONE);
	}

	/**
	 * La dernière modification de l'intervention, ou sa création quand elle n'a jamais été modifiée : `updatedAt`
	 * reste nul tant qu'aucune écriture ne l'a posé. C'est la date que `TaskLib::whereUpdatedFrom()` compare.
	 */
	public function getUpdatedOrCreatedAt(): string {

		$this->expects(['createdAt', 'updatedAt']);

		return $this['updatedAt'] ?? $this['createdAt'];

	}

	public function isStarted(): bool {

		$this->expects(['time', 'harvest']);

		return (
			$this['time'] > 0.0 or
			$this['harvest'] > 0.0
		);

	}

	/**
	 * Une récolte faite qui ne porte plus rien : ni quantité un jour, ni temps, ni note, commentaire, matériel,
	 * fertilisation, traitement, personne prévue, temps prévu, photo ni emplacement, et qui ne revient pas
	 * d'elle-même par une répétition. Une récolte encore à faire est une prévision, jamais une coquille. Les
	 * lignes rattachées se lisent sur leurs tables (`TaskLib::getHarvestShellSelection()`), seules sources : le
	 * total `harvest`, décrémenté en SQL, peut garder un reste que leur somme arrondie n'a pas.
	 *
	 * Les méthodes d'une récolte hors série ne la retiennent pas : elles ne disent que comment la quantité a été
	 * récoltée, et c'est par elles qu'une saisie de la semaine la rejoint (règle du 06/11), donc sans quantité
	 * elles ne qualifient plus rien (07/11).
	 */
	public function isHarvestShell(): bool {

		$this->expects([
			'cultivation', 'status', 'description', 'tools', 'methods', 'products', 'fertilizer', 'treatment', 'plannedUsers', 'timeExpected', 'repeat',
			'hasHarvest', 'hasTimesheet', 'hasComment', 'hasPhoto', 'hasPlace'
		]);

		return (
			$this['status'] === Task::DONE and
			$this['hasHarvest'] === FALSE and
			$this['hasTimesheet'] === FALSE and
			$this['description'] === NULL and
			$this['hasComment'] === FALSE and
			$this['tools'] === [] and
			($this['methods'] === [] or $this['cultivation']->empty()) and
			$this['products'] === [] and
			$this['fertilizer'] === NULL and
			$this['treatment'] === NULL and
			$this['plannedUsers'] === [] and
			$this['timeExpected'] === NULL and
			$this['repeat']->empty() and
			$this['hasPhoto'] === FALSE and
			$this['hasPlace'] === FALSE
		);

	}

	/**
	 * La part de la série traitée, en %. Un traitement saisi avant que la part existe, ou à 100 %, n'en
	 * porte pas (`RoutineLib::checkTreatment()`).
	 */
	public function getTreatmentPart(): float {

		$this->expects(['treatment']);

		return $this['treatment']['part'] ?? 100;

	}

	/**
	 * La surface traitée d'une intervention hors série, en m², quand elle est saisie : sans série, elle ne
	 * se rapporte à rien d'autre.
	 */
	public function getTreatmentArea(): ?float {

		$this->expects(['treatment']);

		return $this['treatment']['area'] ?? NULL;

	}

	/**
	 * Une dose ou une bouillie saisie. Sans l'une ni l'autre, l'intervention prend celles de son produit
	 * (`TaskLib::fillTreatmentFromProducts()`), même si sa surface traitée est posée.
	 */
	public function hasTreatmentDose(): bool {

		$this->expects(['treatment']);

		return (
			$this['treatment'] !== NULL and
			($this['treatment']['dose'] !== NULL or $this['treatment']['water'] !== NULL)
		);

	}

	/**
	 * La première ligne écrite de la note, sans la marque d'une case (« o » à cocher, « x » cochée, que
	 * `TaskUi::getDescription()` dessine en case) ni le tiret d'une liste, que suit un blanc comme la marque :
	 * un tiret collé est un signe (« -5 °C »). C'est le nom d'une intervention qui n'a ni série ni espèce, lu en
	 * un seul endroit pour qu'elle se cherche par le nom qu'elle affiche. Vide sans note.
	 */
	public function getDescriptionStart(): string {

		$this->expects(['description']);

		if($this['description'] === NULL) {
			return '';
		}

		foreach(preg_split('/\R/', $this['description']) as $line) {

			$line = trim(preg_replace('/^\s*[oOxX-]\s/', '', $line));

			if($line !== '') {
				return $line;
			}

		}

		return '';

	}

	/**
	 * Une intervention commencée garde son jour : son temps ou sa récolte ont été saisis ce jour-là. Un commentaire
	 * ne la fige pas, il ne dit rien du jour où l'on a travaillé (retour 366).
	 */
	public function acceptPlanned(): bool {

		return (
			$this->isTodo() and
			$this->isStarted() === FALSE
		);

	}

	/**
	 * Une intervention faite d'une série clôturée reste faite tant que la série n'est pas rouverte : remise à faire,
	 * elle sortirait du planning (`TaskLib::applyOpenSeries()`) sans que rien le dise (décidé le 2026-12-27).
	 */
	public function acceptTodo(): bool {

		$this->expects(['series']);

		return (
			$this->isDone() and
			($this['series']->empty() or $this['series']->isOpen())
		);

	}

	/**
	 * Le registre phytosanitaire date chaque application d'un produit au jour : un traitement ne se fait pas à la
	 * semaine seule, puisqu'il ne se fait pas sans produit (`getDoneMissing()`). Les autres interventions, si.
	 */
	public function acceptDoneWithoutDay(): bool {

		$this->expects([
			'action' => ['fqn'],
		]);

		return $this['action']['fqn'] !== ACTION_TRAITEMENT;

	}

	/**
	 * Ce qui manque à un traitement pour passer à fait, parmi `product`, `dose` et `area` : le registre
	 * phytosanitaire exporte chaque application avec son produit, sa dose et sa surface traitée. La dose est celle
	 * de l'intervention, la seule que l'export lit. La surface est celle de la série, placée : une série qui n'a que
	 * sa surface prévue sort de l'export sans surface. Hors série, c'est celle que le traitement porte. Vide pour une
	 * autre intervention. Le produit est un produit de traitement de la structure, un outil de routine `phyto`
	 * (`\work\RoutineLib::list()`) : un engrais seul n'en est pas un.
	 */
	public function getDoneMissing(): array {

		$this->expects([
			'structure',
			'action' => ['fqn'],
			'products', 'treatment', 'series',
		]);

		if($this['action']['fqn'] !== ACTION_TRAITEMENT) {
			return [];
		}

		$missing = [];

		if(
			$this['products'] === [] or
			\work\ToolLib::filterProducts($this['structure'], 'phyto', $this['products']) === []
		) {
			$missing[] = 'product';
		}

		if($this['treatment'] === NULL or $this['treatment']['dose'] === NULL) {
			$missing[] = 'dose';
		}

		if($this['series']->empty()) {
			$area = $this->getTreatmentArea();
		} else {
			$this['series']->expects(['area']);
			$area = $this['series']['area'];
		}

		if($area === NULL) {
			$missing[] = 'area';
		}

		return $missing;

	}

	/**
	 * Un traitement dont l'action est construite sans erreur : les étapes de `done` qui ne jugent qu'un traitement
	 * le demandent, et laissent l'erreur de l'action dire la sienne.
	 */
	private function isTreatmentToCheck(\PropertyList $l): bool {

		if($l->hasProperty('action')) {

			if($l->isInvalid('action')) {
				return FALSE;
			}

			$l->expectsBuilt('action');

		} else {
			$this->expects(['action' => ['fqn']]);
		}

		return $this['action']['fqn'] === ACTION_TRAITEMENT;

	}

	/**
	 * Refuse un traitement fait à qui il manque ce que le registre phytosanitaire exporte (`getDoneMissing()`), sauf ce qui lui
	 * manquait déjà en base.
	 */
	private function checkDoneComplete(\PropertyList $l): void {

		$this->expects(['series']);

		// La surface est celle de la série au moment de la coche, que l'élément a pu lire avant qu'elle change.
		$eTaskChecked = new Task([
			'structure' => $this['structure'],
			'action' => $this['action'],
			'products' => $this['products'],
			'treatment' => $this['treatment'],
			'series' => $this['series']->empty() ?
				new Series() :
				Series::model()
					->select(['area'])
					->whereId($this['series'])
					->get()
		]);

		$missing = $eTaskChecked->getDoneMissing();

		// Un produit choisi dans le catalogue, ou créé depuis la recherche, n'entre dans `products` qu'à
		// l'enregistrement (étape `action` de `products`) : il compte déjà comme un produit appliqué.
		if($l->hasProperty('products') and ($this['ePhytoNew']->notEmpty() or $this['eToolNew']->notEmpty())) {
			$missing = array_values(array_diff($missing, ['product']));
		}

		if($missing === []) {
			return;
		}

		// Un traitement déjà fait à cette semaine garde ce qu'il était : sa retouche passe tant qu'elle ne lui fait
		// rien perdre. Une semaine changée demande tout, comme le jour.
		$eTaskStored = $this->getDoneStored();

		if($eTaskStored->notEmpty()) {

			$missing = array_values(array_diff($missing, $eTaskStored->getDoneMissing()));

			if($missing === []) {
				return;
			}

		}

		// Le refus se dit sur chaque rangée qui manque, le produit sous Produit, la dose et la surface sous
		// Traitement, et non sous le jour qui fait du traitement une intervention faite.
		$missingByWrapper = array_filter([
			'products' => array_values(array_intersect($missing, ['product'])),
			'treatment' => array_values(array_intersect($missing, ['dose', 'area'])),
		]);

		$wrapperLast = array_key_last($missingByWrapper);

		foreach($missingByWrapper as $wrapper => $missingWrapper) {

			$arguments = [$missingWrapper, $this['series']->notEmpty()];

			if($wrapper === $wrapperLast) {
				throw new \FailException('series\Task::done.treatmentIncomplete', $arguments, $wrapper);
			}

			Task::fail('done.treatmentIncomplete', $arguments, wrapper: $wrapper);

		}

	}

	/**
	 * L'intervention telle qu'elle est en base quand elle y est déjà faite à la semaine construite, vide sinon : ce
	 * qu'elle était avant la retouche.
	 */
	private function getDoneStored(): Task {

		if($this->exists() === FALSE) {
			return new Task();
		}

		return new TaskModel()
			->select([
				'structure', 'doneDate',
				'action' => ['fqn'],
				'products', 'treatment',
				'series' => ['area'],
			])
			->whereId($this['id'])
			->whereStatus(Task::DONE)
			->whereDoneWeek($this['doneWeek'])
			->get();

	}

	public function acceptPostpone(): bool {

		$this->expects(['series']);

		return (
			$this->isTodo() and
			$this['plannedWeek'] !== NULL and
			($this['series']->empty() or $this['series']->isOpen())
		);

	}

	/**
	 * Un décalage mène à une semaine que la saison admet (`acceptSeason()`). Une intervention qui en est déjà sortie se
	 * ramène en plusieurs décalages : chacun passe s'il va vers sa saison sans la dépasser.
	 */
	public function acceptIncrementSeason(string $week): bool {

		$this->expects(['season', 'plannedWeek']);

		return (
			$this->acceptSeason($week) or
			((week_year($week) < $this['season']) ? ($week >= $this['plannedWeek']) : ($week <= $this['plannedWeek']))
		);

	}

	/**
	 * Cochée à sa semaine prévue, comme dans la page de sa série, l'intervention serait faite cette semaine-là
	 * (`TaskLib::getDoneSql()`) et sa saison l'admet.
	 */
	public function acceptDonePlanned(): bool {

		$this->expects(['season', 'plannedWeek', 'timesheetStop']);

		return (
			$this['plannedWeek'] !== NULL and
			$this['plannedWeek'] <= \Clock::week() and
			($this['timesheetStop'] === NULL or toWeek($this['timesheetStop']) <= $this['plannedWeek']) and
			$this->acceptSeason($this['plannedWeek'])
		);

	}

	/**
	 * La règle d'une série, que l'intervention soit prévue, faite ou récoltée : l'année de sa saison, la précédente ou la
	 * suivante.
	 */
	public function acceptSeason(string $week): bool {

		return (
			$this['season'] === NULL or
			abs(week_year($week) - $this['season']) <= 1
		);

	}

	/**
	 * La règle hors série, où aucune saison ne borne l'intervention : pas plus de cinq ans d'écart avec aujourd'hui.
	 */
	public function acceptInterval(string $week): bool {

		$interval = 86400 * 365 * 5;

		return (
			$this['season'] !== NULL or (
				$week > toDate(\Clock::timestamp() - $interval) and
				$week < toDate(\Clock::timestamp() + $interval)
			)
		);

	}

	public function acceptSoil(): bool {

		$this->expects([
			'series',
			'category' => ['fqn']
		]);

		return (
			$this['series']->empty() and
			in_array($this['category']['fqn'], [CATEGORIE_CULTURE, CATEGORIE_PRODUCTION])
		);

	}

	public function format(string $property, array $options = []): ?string {

		switch($property) {

			case 'harvest' :
			case 'harvestPeriod' :
				if($this[$property] > 0) {
					return \sequence\CropUi::getYield($this, $property, 'harvestUnit', $options);
				} else {
					return NULL;
				}

			case 'fertilizer' :
				if($this[$property] !== NULL) {

					[$major, $minor] = new \sequence\FlowUi()->getFertilizer($this);

					$h = implode('&nbsp;&nbsp;', $major);
					if($major and $minor) {
						$h .= ' + ';
					}
					$h .= implode('&nbsp;&nbsp;', $minor);

					return $h;

				} else {
					return NULL;
				}

			default :
				return parent::format($property, $options);

		}

	}

	/**
	 * Un produit à créer prend sa dose de la ligne Traitement (TaskLib::prepareProducts()), que l'étape `newProduct` de
	 * `treatment` exige. Une liste qui construit `products` sans `treatment` n'a aucune dose à lui donner.
	 */
	private static function expectsTreatmentForNewProduct(\PropertyList $l): void {

		if($l->hasProperty('treatment') === FALSE) {
			throw new \FailException('series\Task::treatment.newProduct');
		}

	}

	/**
	 * Une quantité saisie à la main : la virgule vaut un point, et seuls des chiffres passent. Le cast par
	 * défaut la donnerait au `(float)` de PHP, qui lit « 6,5 » comme 6, « 1 000 » comme 1, « 1e400 » comme
	 * INF, sans échec et avant le contrôle du schéma. `Filter::check('float')` refuserait « .5 » et « 6. »,
	 * qu'un champ `number` poste.
	 * L'écran poste la quantité en texte, un corps d'API en nombre JSON : rien d'autre n'est une quantité.
	 */
	private static function castDecimal(mixed &$value): bool {

		if(is_int($value) or is_float($value)) {
			$value = (float)$value;
			return is_finite($value);
		}

		if(is_string($value) === FALSE) {
			return FALSE;
		}

		$value = str_replace(',', '.', $value);

		if(preg_match('/^-?(\d+\.?\d*|\.\d+)$/', $value) !== 1) {
			return FALSE;
		}

		$value = (float)$value;

		return is_finite($value);

	}

	public static function properties(\PropertyList $l): void {

		$l->property('planned')
			// planned n'est pas une colonne : comme done, l'étape reçoit la valeur postée telle quelle, et une
			// semaine envoyée en chaîne par l'API n'est pas l'objet attendu
			->replaceCheck(function(mixed $planned): bool {

				$this->expects(['status']);

				if($planned !== NULL and is_array($planned) === FALSE) {
					return FALSE;
				}

				// La date l'emporte sur la semaine, qui n'est alors pas lue : elle est refusée si ce n'est pas un texte.
				if($planned !== NULL and array_filter(array_intersect_key($planned, ['date' => TRUE, 'week' => TRUE]), fn($value) => $value !== NULL and is_string($value) === FALSE) !== []) {
					return FALSE;
				}

				if($planned !== NULL and isset($planned['date'])) {

					if(\Filter::check('date', $planned['date'])) {
						$this['plannedDate'] = $planned['date'];
						$this['plannedWeek'] = toWeek($planned['date']);
					} else {
						return FALSE;
					}

				} else if($planned !== NULL and isset($planned['week'])) {

					if(\Filter::check('week', $planned['week'])) {
						$this['plannedDate'] = NULL;
						$this['plannedWeek'] = $planned['week'];
					} else {
						return FALSE;
					}

				} else {

					$this['plannedDate'] = NULL;
					$this['plannedWeek'] = NULL;

				}

				return TRUE;

			})
			->addAfterCheck('season', function(): bool {
				return ($this['plannedWeek'] === NULL or $this->acceptSeason($this['plannedWeek']));
			})
			->addAfterCheck('interval', function(): bool {
				return ($this['plannedWeek'] === NULL or $this->acceptInterval($this['plannedWeek']));
			});

		$l->property('done')
			// done n'est pas une colonne : l'étape `treatmentDay`, typée `?array`, fait refuser par le cadriciel ce
			// qui n'est pas une liste avant cette étape (Property::getStepType())
			->replaceCheck(function(mixed $done): bool {

				$this->expects(['status']);

				if(is_array($done) === FALSE) {
					return FALSE;
				}

				if(array_filter(array_intersect_key($done, ['date' => TRUE, 'week' => TRUE]), fn($value) => $value !== NULL and is_string($value) === FALSE) !== []) {
					return FALSE;
				}

				if(isset($done['date'])) {

					if(\Filter::check('date', $done['date'])) {
						$this['doneDate'] = $done['date'];
						$this['doneWeek'] = toWeek($done['date']);
					} else {
						return FALSE;
					}

				} else if(isset($done['week'])) {

					if(\Filter::check('week', $done['week'])) {
						$this['doneDate'] = NULL;
						$this['doneWeek'] = $done['week'];
					} else {
						return FALSE;
					}

				} else {
					return FALSE;
				}

				return TRUE;

			})
			->addAfterCheck('season', function(): bool {
				return $this->acceptSeason($this['doneWeek']);
			})
			->addAfterCheck('treatmentIncomplete', function(?array $done, \PropertyList $l): bool {

				if($this->isTreatmentToCheck($l) === FALSE) {
					return TRUE;
				}

				foreach(['products', 'treatment'] as $property) {

					if($l->hasProperty($property)) {

						if($l->isInvalid($property)) { // La propriété génère déjà une erreur
							return TRUE;
						}

						$l->expectsBuilt($property);

					} else {
						$this->expects([$property]);
					}

				}

				$this->checkDoneComplete($l);

				return TRUE;

			})
			->addAfterCheck('treatmentDay', function(?array $done, \PropertyList $l): bool {

				if($this['doneDate'] !== NULL) {
					return TRUE;
				}

				if($this->isTreatmentToCheck($l) === FALSE) {
					return TRUE;
				}

				// Le formulaire de modification reposte la semaine à chaque enregistrement : un traitement déjà fait à cette
				// semaine sans jour garde ce qu'il était, et le jour ne se demande que si l'on change sa semaine.
				$eTaskStored = $this->getDoneStored();

				return (
					$eTaskStored->notEmpty() and
					$eTaskStored['doneDate'] === NULL
				);

			})
			->addAfterCheck('interval', function(): bool {
				return $this->acceptInterval($this['doneWeek']);
			});

		$l->property('timeExpected')
			->addAfterCast('empty', function(?float &$timeExpected): bool {

				// Une estimation à zéro n'en est pas une : elle s'écrit NULL, que les écrans lisent
				// comme « pas d'estimation » au lieu d'afficher 0h00.
				if($timeExpected === 0.0) {
					$timeExpected = NULL;
				}

				return TRUE;

			});

		$l->property('action')
			->acceptStored(['usable'], [])
			// À part de `usable`, dont la dispense laisserait passer une action non chargée, que la suite lit
			->addAfterCheck('owned', function(\work\Action $eAction): bool {

				$this->expects(['structure']);

				return \work\ActionLib::canUse($eAction, $this['structure']);

			})
			->addAfterCheck('usable', function(\work\Action $eAction): bool {

				$this->expects(['category']);

				return in_array($this['category']['id'], $eAction['categories']);

			})
			->addAfterCheck('harvest', function(\work\Action $eAction, \PropertyList $l): bool {

				if($l->for === 'update') {

					$this->expects([
						'action' => ['fqn'],
					]);

					return (
						$this['action']['fqn'] !== ACTION_RECOLTE and
						$eAction['fqn'] !== ACTION_RECOLTE
					);

				} else {
					return TRUE;
				}

			});

		$l->property('repeatMaster')
			->replaceCheck(function(mixed $value, \PropertyList $l) {

				// Pas de fréquence, pas de répétition
				$frequency = var_filter($l->input['frequency'] ?? NULL, '?string');

				if($frequency === NULL) {
					$this['repeatMaster'] = new Repeat();
					return TRUE;
				}

				$eRepeat = new Repeat([
					'task' => $this
				]);

				$fw = new \FailWatch();

				$eRepeat->build(['frequency', 'stop'], $l->input);

				if($fw->ok()) {
					$this['repeatMaster'] = $eRepeat;
					return TRUE;
				} else {
					return FALSE;
				}

			})
			// Une répétition part de la semaine de l'intervention, qu'une intervention non planifiée n'a pas.
			->addAfterCheck('planned', function(mixed $value, \PropertyList $l) {

				return (
					$l->isInvalid('repeatMaster') or
					$l->isInvalid('planned') or
					$this['repeatMaster']->empty() or
					$this['status'] !== Task::TODO or
					$this['plannedWeek'] !== NULL
				);

			})
			->addAfterCheck('consistency', function(mixed $value, \PropertyList $l) {

				if(
					$l->isInvalid('repeatMaster') or
					$this['repeatMaster']->empty()
				) {
					return TRUE;
				}

				switch($this['status']) {

					case Task::TODO :
						if($l->isInvalid('planned')) {
							return TRUE;
						}
						return ($this['repeatMaster']['stop'] > $this['plannedWeek']);

					case Task::DONE :
						if($l->isInvalid('done')) {
							return TRUE;
						}
						return ($this['repeatMaster']['stop'] > $this['doneWeek']);

				}

			});

		$l->property('harvest')
			->addAfterCast('action', function(?float &$harvest, \PropertyList $l): bool {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					return TRUE;
				}

				$this->expects([
					'action' => ['fqn'],
					'status',
				]);

				if($this['action']['fqn'] !== ACTION_RECOLTE) {
					$harvest = NULL;
					return TRUE;
				}

				if($this['action']['fqn'] === ACTION_RECOLTE and $this['status'] === Task::DONE and $harvest === NULL) {
					return FALSE;
				} else {
					return TRUE;
				}

			});

		$l->property('harvestSize')
			->addAfterCast('action', function(\plant\Size &$eSize, \PropertyList $l): bool {

				if($l->isInvalid('action') or $l->isInvalid('plant')) { // L'action ou l'espèce génère déjà une erreur
					return TRUE;
				}

				$this->expects([
					'action' => ['fqn'],
				]);

				if($this['action']['fqn'] !== ACTION_RECOLTE) {
					$eSize = new \plant\Size();
					return TRUE;
				}

				return (
					$eSize->empty() or
					\plant\Size::model()
						->whereStructure($this['structure'])
						->wherePlant($this['plant'])
						->exists($eSize)
				);

			})
			->refuseReplaced();

		// La ligne de récolte du panneau d'une intervention (liste `detail`) n'écrit qu'une quantité : nulle, ce
		// que le cast fait aussi d'une valeur vide ou d'un champ non posté, elle n'ajouterait rien sans le dire.
		$l->property('harvestMore')
			->replaceCast(function(mixed &$harvest): bool {

				if($harvest === NULL or $harvest === '') {
					$harvest = 0.0;
					return TRUE;
				}

				return self::castDecimal($harvest);

			})
			->addAfterCast('missing', function(float $harvest, \PropertyList $l): bool {

				// Une récolte s'écrit au centième : un retrait plus petit ne retirerait rien. La saisie de la semaine peut
				// compter en caisses, et ne s'arrondit qu'une fois en kilos.
				return (
					($l->for !== 'detail' or round($harvest, TaskLib::HARVEST_PRECISION) !== 0.0) and
					($l->for === 'week' or $harvest >= 0.0 or round($harvest, TaskLib::HARVEST_PRECISION) < 0.0)
				);

			})
			->addAfterCheck('negative', function(?float $harvest, \PropertyList $l): bool {

				// La saisie de la semaine retire du jour saisi, jusqu'à sa récolte : ce plancher-là est le sien
				// (`TaskLib::writeHarvestForWeek()`, `harvestMore.day`), et le refus doit nommer le jour, pas le
				// total d'une intervention que la saisie ne choisit pas. `buildHarvests()` garde ce total ensuite.
				// L'action n'y a pas à être vérifiée : la saisie n'écrit que dans une récolte (`HarvestWeekLib::getTaskForWrite()`).
				if($l->for === 'week') {
					$this['harvestMore'] = $harvest;
					return TRUE;
				}

				$this->expects([
					'harvest',
				]);

				$harvestExact = $this->exists() ? (TaskLib::getHarvestsExact(new \Collection([$this]))[$this['id']] ?? 0.0) : 0.0;

				if(
					$this['action']['fqn'] === ACTION_RECOLTE and
					round($harvestExact + $harvest, TaskLib::HARVEST_PRECISION) >= 0.0
				) {
					$this['harvestMore'] = $harvest;
					return TRUE;
				} else {
					return FALSE;
				}

			});

		$l->property('harvestDay')
			->replaceCast(function(mixed &$harvest): bool {

				if($harvest === NULL or $harvest === '') {
					$harvest = NULL;
					return TRUE;
				}

				return self::castDecimal($harvest);

			})
			->addAfterCheck('negative', function(?float $harvest): bool {

				if($harvest !== NULL and $harvest >= 0.0) {
					$this['harvestDay'] = $harvest;
					return TRUE;
				} else {
					return FALSE;
				}

			});

		$l->property('fertilizer')
			->addBeforeCast('type', fn(mixed $fertilizer): bool => \sequence\FlowLib::isNumbers($fertilizer, ['n', 'p', 'k', 'mgo']))
			->addAfterCast('action', function(?array &$fertilizer, \PropertyList $l): bool {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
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

		$l->property('treatment')
			// Une valeur d'un autre type est refusée même hors d'un traitement, qui l'efface, sous la clé que
			// \work\RoutineLib::checkTreatment() emploie pour la même valeur dans un traitement
			->addBeforeCast('type', fn(mixed $treatment): bool => ($treatment === NULL or is_array($treatment)))
			->addBeforeCast('dose', fn(mixed $treatment): bool => \sequence\FlowLib::isNumbers($treatment, ['dose']))
			->addBeforeCast('unit', fn(mixed $treatment): bool => (is_array($treatment) === FALSE or \Filter::check('?text8', $treatment['unit'] ?? NULL)))
			->addBeforeCast('water', fn(mixed $treatment): bool => \sequence\FlowLib::isNumbers($treatment, ['water']))
			->addBeforeCast('part', fn(mixed $treatment): bool => \sequence\FlowLib::isNumbers($treatment, ['part']))
			->addBeforeCast('area', fn(mixed $treatment): bool => \sequence\FlowLib::isNumbers($treatment, ['area']))
			->addAfterCast('action', function(?array &$treatment, \PropertyList $l): bool {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					return TRUE;
				}

				$this->expects([
					'action' => ['fqn'],
					'series',
				]);

				if($this['action']['fqn'] !== ACTION_TRAITEMENT or $treatment === NULL) {
					$treatment = NULL;
					return TRUE;
				}

				// L'élément porte encore le traitement enregistré, `build()` ne posant la valeur qu'après cette étape.
				if($this->exists()) {
					$this->expects(['treatment']);
					$current = $this['treatment'];
				} else {
					$current = NULL;
				}

				$treatment = \work\RoutineLib::checkTreatment($treatment, $current, $this['series']->notEmpty());

				return TRUE;

			})
			->addAfterCheck('newProduct', function(?array $treatment, \PropertyList $l): bool {

				if($l->hasProperty('products') === FALSE or $l->isInvalid('products')) {
					return TRUE;
				}

				$l->expectsBuilt('products');

				if($this['ePhytoNew']->empty() and $this['eToolNew']->empty()) {
					return TRUE;
				}

				return ($treatment['dose'] ?? NULL) !== NULL and ($treatment['unit'] ?? NULL) !== NULL;

			})
			->refuseReplaced(function(?array $treatment, \PropertyList $l): array {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					throw new \PropertySuccess();
				}

				$isTreatment = ($this['action']['fqn'] === ACTION_TRAITEMENT);
				$keys = ['dose', 'unit', 'water', $this['series']->empty() ? 'area' : 'part'];

				// La route complète le corps d'un traitement qui change de produit : une clé vide, ou relue, reste admise
				// quand l'intervention quitte cette action dans la même écriture.
				return array_filter($l->input['treatment'], fn(mixed $value, int|string $key): bool => (
					$value === '' or
					($isTreatment and in_array($key, $keys, TRUE)) or
					($this->exists() and \ModuleApi::isSameValue($value, $this['treatment'][$key] ?? NULL))
				), ARRAY_FILTER_USE_BOTH);

			});

		// L'API modifie un traitement fait sans renvoyer `done`, dont l'étape `treatmentIncomplete` le juge. La dernière construite de
		// ces trois propriétés le juge alors, sa valeur posée ; si l'une a été refusée, aucune ne juge.
		foreach(['action', 'products', 'treatment'] as $property) {

			$l->property($property)
				->replaceEnd(function(mixed $value, \PropertyList $l): void {

					if(
						$l->origin !== 'api' or
						$l->for !== 'update' or
						$l->hasProperty('done') or
						$this->isDone() === FALSE
					) {
						return;
					}

					// Une dose envoyée dont il ne reste rien a déjà son refus (`RoutineLib::checkTreatment()`)
					if(($l->input['treatment']['dose'] ?? '') !== '' and $this['treatment'] === NULL) {
						return;
					}

					$left = array_filter(['action', 'products', 'treatment'], fn(string $name): bool => $l->hasProperty($name) and $l->isBuilt($name) === FALSE);

					if(count($left) === 1) {
						$this->checkDoneComplete($l);
					}

				});

		}

		// Les compléments du registre phytosanitaire ne décrivent qu'un traitement.
		foreach(['treatmentStart', 'treatmentStop', 'treatmentReentry', 'treatmentBbch'] as $property) {

			$l->property($property)
				->addAfterCast('action', function(mixed &$value, \PropertyList $l): bool {

					if($l->isInvalid('action')) { // L'action génère déjà une erreur
						return TRUE;
					}

					if($l->hasProperty('action')) {
						$l->expectsBuilt('action');
					} else {
						$this->expects(['action' => ['fqn']]);
					}

					if($this['action']['fqn'] !== ACTION_TRAITEMENT) {
						$value = NULL;
					}

					return TRUE;

				})
				->refuseReplaced();

		}

		$l->property('treatmentStop')
			->addAfterCheck('order', function(?string $stop, \PropertyList $l): bool {

				if($stop === NULL) {
					return TRUE;
				}

				// Une écriture de l'API peut n'envoyer que la fin : elle se compare alors au début enregistré. La base rend les
				// secondes que le formulaire n'envoie pas, d'où la comparaison à la minute dans les deux étapes.
				if($l->hasProperty('treatmentStart')) {

					if($l->isInvalid('treatmentStart')) {
						return TRUE;
					}

					$l->expectsBuilt('treatmentStart');

				} else {
					$this->expects(['treatmentStart']);
				}

				return (
					$this['treatmentStart'] === NULL or
					strcmp(substr($stop, 0, 5), substr($this['treatmentStart'], 0, 5)) > 0
				);

			});

		// Le début seul, envoyé par l'API, se compare à la fin enregistrée ; construit avec la fin, c'est l'étape de la fin
		// qui compare les deux.
		$l->property('treatmentStart')
			->addAfterCheck('order', function(?string $start, \PropertyList $l): bool {

				if($start === NULL or $l->hasProperty('treatmentStop')) {
					return TRUE;
				}

				$this->expects(['treatmentStop']);

				return (
					$this['treatmentStop'] === NULL or
					strcmp(substr($this['treatmentStop'], 0, 5), substr($start, 0, 5)) > 0
				);

			});

		$l->property('cultivation')
			->addAfterCheck('series', function(Cultivation $eCultivation, \PropertyList $l): bool {

				$this->expects([
					'category' => ['fqn']
				]);

				if($this['category']['fqn'] !== CATEGORIE_CULTURE) {
					return FALSE;
				}

				switch($l->for) {

					case 'create':

						$this->expects(['series']);

						return (
							$eCultivation->empty() or
							Cultivation::model()
								->select(['mainUnit'])
								->whereSeries($this['series'])
								->get($eCultivation)
						);

					case 'update':

						$this->expects(['structure', 'plant', 'action', 'season', 'cultivation', 'series']);

						// Cas 3
						// Une récolte hors série rejoint une culture de son espèce, dans une série ouverte dont la saison est à un an au plus de sa semaine (« Associer » de l'écran Récoltes)
						if($this['series']->empty()) {

							$this->expects(['doneWeek', 'plannedWeek']);

							// Une récolte sans semaine prévue ni faite n'a que celle de ses quantités : la saison ne l'écarte pas
							$week = $this['doneWeek'] ?? $this['plannedWeek'];

							if(
								$this['action']['fqn'] === ACTION_RECOLTE and
								$eCultivation->notEmpty() and
								Cultivation::model()
									->select(['series' => ['season', 'status'], 'plant', 'mainUnit', 'bunchWeight', 'unitWeight'])
									->whereStructure($this['structure'])
									->wherePlant($this['plant'])
									->get($eCultivation) and
								$eCultivation['series']->isOpen() and
								($week === NULL or abs(week_year($week) - $eCultivation['series']['season']) <= 1)
							) {
								$this['oldCultivation'] = $this['cultivation'];
								return TRUE;
							}

							return FALSE;

						}

						// Avec une série, on peut changer de cultivation dans deux cas

						// Cas 1
						// Sur la même espèce et sur la même saison...

						if(
							$eCultivation->notEmpty() and
							Cultivation::model()
								->select(['series', 'plant', 'mainUnit', 'bunchWeight', 'unitWeight'])
								->whereStructure($this['structure'])
								->wherePlant($this['plant']) // On peut changer de Cultivation, mais sur la même espèce...
								->whereSeason($this['season']) // ... et sur la même saison
								->get($eCultivation)
						) {
							$this['oldCultivation'] = $this['cultivation'];
							return TRUE;
						}

						// Cas 2
						// Dans la même série et pas sur les récoltes
						if(
							$this['action']['fqn'] !== ACTION_RECOLTE and
							(
								$eCultivation->empty() or
								Cultivation::model()
									->select([
										'series' => ['season'],
										'plant'
									])
									->whereSeries($this['series'])
									->get($eCultivation)
							)
						) {
							$this['oldCultivation'] = $this['cultivation'];
							return TRUE;
						}

						return FALSE;

				}

			});

		$l->property('variety')
			->replaceCheck(function(\plant\Variety $eVariety): bool {

				$this->expects(['cultivation']);

				return $eVariety->empty() or Slice::model()
					->whereCultivation($this['cultivation'])
					->whereVariety($eVariety)
					->exists();

			});

		$l->property('size')
			->replaceCheck(function(\plant\Size $eSize): bool {

				$this->expects(['plant']);

				return $eSize->empty() or \plant\Size::model()
					->wherePlant($this['plant'])
					->exists($eSize);

			});

		// Une seule référence écartée par l'étape `action` fait refuser la liste. Le corps se compare à lui-même sans cette
		// référence, et non à la liste filtrée : un autre ordre, un doublon ou une ligne vide ne perdent rien.
		foreach(['methods', 'tools'] as $property) {

			$l->property($property)
				->refuseReplaced(fn(array $references, \PropertyList $l): array => array_intersect((array)$l->input[$property], [...$references, '']));

		}

		$l->property('methods')
			->addBeforeCast('type', fn(mixed $methods): bool => \sequence\FlowLib::isReferences($methods))
			->addAfterCast('action', function(mixed &$methods, \PropertyList $l): bool {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					return TRUE;
				}

				if($l->hasProperty('action')) {
					$l->expectsBuilt('action');
				} else {
					$this->expects(['action']);
				}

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
			->addBeforeCast('type', fn(mixed $tools): bool => \sequence\FlowLib::isReferences($tools))
			->addAfterCast('action', function(mixed &$tools, \PropertyList $l): bool {

				if($l->hasProperty('action')) {
					$l->expectsBuilt('action');
				} else {
					$this->expects(['action']);
				}

				if($this['action']->empty()) {
					$tools = [];
				} else {

					// Ce que l'élément porte en base reste accepté, même rangé là par une fusion. Un élément
					// neuf n'a rien en base, et seul le matériel de l'action y entre.
					$tools = \work\ToolLib::filterForWork($this['structure'], $this['action'], (array)($tools ?? []), $this->exists() ? $this['tools'] : []);

				}

				return TRUE;

			});

		// Le retrait entre dans `tools`, et ne se construit donc jamais sans lui. Une intervention hors série n'a rien à
		// retirer : rien ne dit ce qui y est en place.
		$l->property('toolsRemoved')
			->addBeforeCast('type', fn(mixed $toolsRemoved): bool => \sequence\FlowLib::isReferences($toolsRemoved))
			->addAfterCast('series', function(?array &$toolsRemoved, \PropertyList $l): bool {

				$l->skipIfNotBuilt('tools');

				$this->expects(['structure', 'series']);

				// Une intervention qui change de culture n'en prend la série qu'à l'écriture (TaskLib::prepareUpdate())
				$eSeries = ($l->for === 'update' and $l->isBuilt('cultivation') and $this['cultivation']->notEmpty()) ?
					$this['cultivation']['series'] :
					$this['series'];

				$toolsRemoved = $eSeries->empty() ? NULL : \work\ToolLib::applyRemoval($this, $eSeries, $toolsRemoved);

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
				throw new \FailException('series\Task::toolsQuantity.removed', wrapper: 'toolsRemoved');

			});

		$l->property('products')
			->addBeforeCast('type', fn(mixed $products): bool => \sequence\FlowLib::isReferences($products, product: TRUE))
			->addAfterCast('action', function(mixed &$products, \PropertyList $l): bool {

				$this['ePhytoNew'] = new \reference\Phyto();
				$this['eToolNew'] = new \work\Tool();

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					return TRUE;
				}

				if($l->hasProperty('action')) {
					$l->expectsBuilt('action');
				} else {
					$this->expects(['action']);
				}

				$routineName = \work\RoutineLib::getProductByAction($this['action']);

				if($routineName === NULL) {
					$products = [];
					return TRUE;
				}

				$values = array_values(array_diff((array)($products ?? []), ['']));

				// Un produit du catalogue arrive sous son AMM, et ne devient un matériel de la structure qu'à l'enregistrement.
				if($routineName === 'phyto') {

					$values = array_slice($values, 0, 1);

					// Le texte saisi dans la recherche sans qu'un produit soit choisi ensuite (Task.js) : une valeur qui n'est pas un texte n'en porte aucun.
					$query = $l->input['productQuery'] ?? '';
					$query = is_string($query) ? $query : '';

					if($query !== '') {
						throw new \FailException('series\Task::products.unknown', [$this, $query], wrapper: 'products');
					}

					// Un produit créé depuis la recherche n'est enregistré qu'avec l'intervention, qui lui donne sa dose.
					if($values === ['new']) {

						// Une valeur qui n'est pas un tableau ne porte aucun nom, et reçoit le refus d'un produit sans nom.
						$productNew = $l->input['productNew'] ?? [];

						$this['eToolNew'] = \work\ToolLib::getNewPhyto($this['structure'], is_array($productNew) ? $productNew : []);
						$products = [];
						self::expectsTreatmentForNewProduct($l);
						return TRUE;
					}

					if($values !== [] and str_starts_with((string)$values[0], 'amm-')) {

						$amm = substr($values[0], 4);
						$eTool = \work\ToolLib::getPhytoByAmm($this['structure'], $amm);

						if($eTool->notEmpty()) {
							$values = [$eTool['id']];
						} else {
							$this['ePhytoNew'] = \reference\PhytoLib::getByAmm($amm);
							$products = [];

							if($this['ePhytoNew']->empty()) {
								return FALSE;
							}

							self::expectsTreatmentForNewProduct($l);
							return TRUE;

						}

					}

				}

				$products = \work\ToolLib::filterProducts($this['structure'], $routineName, $values);

				return TRUE;

			})
			->refuseReplaced(function(array $products, \PropertyList $l): array {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					throw new \PropertySuccess();
				}

				$values = (array)$l->input['products'];
				$value = array_first(array_diff($values, [''])) ?? '';

				// Un produit du catalogue ou à créer se désigne sans identifiant, et l'étape `action` a déjà refusé une AMM inconnue
				if(
					\work\RoutineLib::getProductByAction($this['action']) === 'phyto' and
					($value === 'new' or str_starts_with($value, 'amm-'))
				) {
					$products = [$value];
				}

				return array_intersect($values, [...$products, '']);

			});

		$l->property('plant')
			->addAfterCheck('action', function(\plant\Plant $ePlant, \PropertyList $l): bool {

				if($l->isInvalid('action')) { // L'action génère déjà une erreur
					return TRUE;
				}

				$this->expects([
					'category' => ['fqn'],
					'action' => ['fqn']
				]);

				// Plante obligatoire pour les récoltes facultative sinon
				if($ePlant->empty()) {

					if(
						$this['category']['fqn'] === CATEGORIE_CULTURE and
						$this['action']['fqn'] === ACTION_RECOLTE
					) {
						return FALSE;
					} else {
						return TRUE;
					}

				}

				return (
					$ePlant->empty() or
					\plant\Plant::model()
						->select('name') // Requis pour traitement futur
						->get($ePlant)
				);
			})
			->addAfterCheck('owned', function(\plant\Plant $ePlant): bool {

				$this->expects(['structure']);

				return (
					$ePlant->empty() or
					\plant\Plant::model()
						->whereStructure($this['structure'])
						->exists($ePlant)
				);

			});

		$l->property('status')
			->replaceCheck(function(?string $status): bool {

				$this->expects(['status']);

				if(empty($this['id'])) {
					return in_array($status, [Task::DONE, Task::TODO]);
				} else {

					switch($status) {

						case Task::DONE :
							return FALSE;

						case Task::TODO :
							return ($this['status'] === Task::DONE);

						default :
							return FALSE;

					}

				}

			});

	}

}
?>
