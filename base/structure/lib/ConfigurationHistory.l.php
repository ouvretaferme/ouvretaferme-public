<?php
namespace structure;

Class ConfigurationHistoryLib extends ConfigurationHistoryCrud {

	/**
	 * Tout l'historique, choix écrasés compris : l'écran les montre barrés. Toute autre lecture ne prend que les choix
	 * en vigueur (`overwrittenBy` vide).
	 */
	public static function getHistory(Structure $eStructure): \Collection {

		return ConfigurationHistory::model()
			->select(ConfigurationHistory::getSelection() + ['createdBy' => ['firstName', 'lastName']])
			->whereStructure($eStructure)
			->sort(['effectiveAt' => SORT_DESC])
			->getCollection(index: ['field', NULL]);

	}

	public static function getForDate(Structure $eStructure, string $field, string $date): ConfigurationHistory {

		return ConfigurationHistory::model()
			->select('value')
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->whereEffectiveAt('<=', $date)
			->sort(['effectiveAt' => SORT_DESC])
			->get();

	}


	public static function getByField(Structure $eStructure, string $field): \Collection {

		return ConfigurationHistory::model()
			->select(['value', 'effectiveAt', 'overwrittenBy', 'salesIgnoredAt'])
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->sort(['effectiveAt' => SORT_DESC])
			->getCollection();

	}

	/**
	 * Les choix qu'un changement daté du jour donné remplace : celui de la même date et tous ceux d'après.
	 */
	public static function getReplaced(Structure $eStructure, string $field, string $effectiveAt): \Collection {

		return ConfigurationHistory::model()
			->select(ConfigurationHistory::getSelection() + ['createdBy' => ['firstName', 'lastName']])
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->whereEffectiveAt('>=', $effectiveAt)
			->sort(['effectiveAt' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Le prochain changement programmé de chaque réglage, le premier après aujourd'hui.
	 *
	 * @return array<string, ConfigurationHistory> Par réglage, sans entrée pour un réglage qui n'en a pas
	 */
	public static function getNext(Structure $eStructure): array {

		$cConfigurationHistory = ConfigurationHistory::model()
			->select(['field', 'value', 'effectiveAt'])
			->whereStructure($eStructure)
			->whereField('IN', ['hasVat', 'vatChargeability'])
			->whereOverwrittenBy(NULL)
			->whereEffectiveAt('>', \Clock::date())
			->sort(['effectiveAt' => SORT_ASC])
			->getCollection();

		$next = [];

		// Un « non renseigné » borne une période d'exercice (createForPeriod()) : il n'annonce aucun changement
		foreach($cConfigurationHistory as $eConfigurationHistory) {
			if($eConfigurationHistory['value'][$eConfigurationHistory['field']] !== NULL) {
				$next[$eConfigurationHistory['field']] ??= $eConfigurationHistory;
			}
		}

		return $next;

	}

	public static function hasHistory(Structure $eStructure, string $field): bool {

		return ConfigurationHistory::model()
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->exists();

	}

	public static function createForPeriod(Structure $eStructure, string $field, bool $value, string $from, ?string $until = NULL): void {

		ConfigurationHistory::model()->beginTransaction();

		self::lock($eStructure);

		$cConfigurationHistory = new \Collection([
			new ConfigurationHistory(['structure' => $eStructure, 'field' => $field, 'value' => [$field => $value], 'effectiveAt' => $from]),
		]);

		if($until !== NULL) {

			$next = date('Y-m-d', strtotime($until.' + 1 day'));

			$hasNext = ConfigurationHistory::model()
				->whereStructure($eStructure)
				->whereField($field)
				->whereOverwrittenBy(NULL)
				->whereEffectiveAt('BETWEEN', new \Sql(ConfigurationHistory::model()->format(date('Y-m-d', strtotime($from.' + 1 day'))).' AND '.ConfigurationHistory::model()->format($next)))
				->exists();

			if($hasNext === FALSE) {
				$cConfigurationHistory[] = new ConfigurationHistory(['structure' => $eStructure, 'field' => $field, 'value' => [$field => NULL], 'effectiveAt' => $next]);
			}

		}

		foreach($cConfigurationHistory as $eConfigurationHistory) {
			self::put($eConfigurationHistory);
		}

		ConfigurationHistory::model()->commit();

	}

	/**
	 * Déplace une entrée posée sur une borne d'exercice quand cette borne bouge. Celle qui occupait
	 * déjà la nouvelle date est remplacée, comme le fait createForPeriod() : la valeur choisie pour
	 * l'exercice l'emporte sur la sienne.
	 */
	public static function move(Structure $eStructure, string $field, string $from, string $to): void {

		if($from === $to) {
			return;
		}

		ConfigurationHistory::model()->beginTransaction();

		self::lock($eStructure);

		$eConfigurationHistory = ConfigurationHistory::model()
			->select(ConfigurationHistory::getSelection())
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->whereEffectiveAt($from)
			->get();

		if($eConfigurationHistory->notEmpty()) {

			self::deleteHistory($eStructure, $from, $field);

			$eConfigurationHistory['effectiveAt'] = $to;

			self::put($eConfigurationHistory);

			// Les choix que l'entrée avait écrasés désignent la date d'effet qui l'a écrasée : ils la suivent. Écriture
			// de masse, d'où le tableau de valeurs
			ConfigurationHistory::model()
				->whereStructure($eStructure)
				->whereField($field)
				->whereOverwrittenBy($from)
				->update(['overwrittenBy' => $to]);

			self::signalSales($eStructure, $field, $from);

		}

		ConfigurationHistory::model()->commit();

	}

	/**
	 * Écrit une entrée en vigueur, à la place de celle qui occupait déjà sa date. L'appelant tient le verrou de lock() :
	 * aucune contrainte de la table ne garde l'unicité des choix en vigueur, un choix écrasé pouvant partager sa date.
	 * Un choix refait ou déplacé (move()) signale toutes ses ventes : la demande de ne plus le faire portait sur un autre.
	 */
	public static function put(ConfigurationHistory $eConfigurationHistory): void {

		$isReplaced = self::deleteHistory($eConfigurationHistory['structure'], $eConfigurationHistory['effectiveAt'], $eConfigurationHistory['field']);

		$eConfigurationHistory['salesIgnoredAt'] = NULL;

		ConfigurationHistory::model()->insert($eConfigurationHistory);

		if($isReplaced) {
			self::signalSales($eConfigurationHistory['structure'], $eConfigurationHistory['field'], $eConfigurationHistory['effectiveAt']);
		}

	}

	/**
	 * Ne signale plus les ventes que le changement de redevabilité de cette date laisse à corriger
	 * (\selling\VatChangeLib::getToCorrect()), quand leur sens et leur nombre sont encore ceux que l'écran a montrés. Une vente
	 * créée ensuite est signalée.
	 *
	 * @return bool Si ces ventes ne sont plus signalées. FALSE quand elles ont changé depuis l'affichage, et rien n'est écrit
	 */
	public static function ignoreSales(Structure $eStructure, string $effectiveAt, string $direction, int $number): bool {

		ConfigurationHistory::model()->beginTransaction();

			// Lu sous verrou : depuis l'affichage, le changement a pu être annulé ou refait à la même date, sa période s'allonger
			self::lock($eStructure);

			$change = \selling\VatChangeLib::getToCorrect($eStructure)[$effectiveAt] ?? NULL;

			if($change === NULL) {

				// Le même écran envoyé une seconde fois ne trouve plus ses ventes, et sa demande est déjà faite
				$isIgnored = self::getByField($eStructure, 'hasVat')
					->find(fn(ConfigurationHistory $e) => (
						$e['effectiveAt'] === $effectiveAt and
						$e['salesIgnoredAt'] !== NULL and
						$e['value']['hasVat'] === ($direction === \selling\VatChangeLib::MISSING)
					))
					->notEmpty();

			} else {

				$isIgnored = (
					$change['direction'] === $direction and
					array_sum(array_column($change['numbers'], 'number')) === $number
				);

				if($isIgnored) {

					// Par critère et en tableau de valeurs : une entrée n'a pas d'id
					ConfigurationHistory::model()
						->whereStructure($eStructure)
						->whereField('hasVat')
						->whereOverwrittenBy(NULL)
						->whereEffectiveAt($effectiveAt)
						->update(['salesIgnoredAt' => ConfigurationHistory::model()->now()]);

				}

			}

		ConfigurationHistory::model()->commit();

		return $isIgnored;

	}

	/**
	 * À appeler une fois qu'un choix de cette date, ou d'après elle, ne vaut plus. La période d'avant a pu s'allonger : elle
	 * reçoit alors des ventes que la structure n'avait pas vues en demandant de ne plus les signaler (ignoreSales()), et toutes
	 * le sont de nouveau. Une période qui commence à cette date laisse celle d'avant telle quelle.
	 */
	public static function signalSales(Structure $eStructure, string $field, string $effectiveAt): void {

		$entries = self::getByField($eStructure, $field)
			->find(fn(ConfigurationHistory $e) => $e['effectiveAt'] <= $effectiveAt)
			->makeArray(fn(ConfigurationHistory $e) => $e);

		// La période de cette date commence après le dernier choix d'une autre valeur
		$before = array_find($entries, fn(ConfigurationHistory $e) => $e['value'] !== $entries[0]['value'])['effectiveAt'] ?? NULL;

		// Par critère et en tableau de valeurs : une entrée n'a pas d'id
		ConfigurationHistory::model()
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->whereEffectiveAt('<=', $effectiveAt)
			->whereEffectiveAt('>', $before, if: $before !== NULL)
			->update(['salesIgnoredAt' => NULL]);

	}

	/**
	 * Sérialise les écritures de l'historique d'une structure sur sa ligne de configuration, dans l'ordre où
	 * ConfigurationLib::update() les prend : la ligne de configuration d'abord, l'historique ensuite.
	 */
	private static function lock(Structure $eStructure): void {

		Configuration::model()
			->whereStructure($eStructure)
			->getForUpdate();

	}

	/**
	 * Un changement daté remplace le choix de sa date et ceux d'après, qui restent dans l'historique, écrasés par lui.
	 * Par critère et en tableau de valeurs : une entrée n'a pas d'id, la date d'effet la désigne avec la structure et
	 * le réglage, et l'écriture en touche plusieurs.
	 */
	public static function overwriteReplaced(Structure $eStructure, string $field, string $effectiveAt): void {

		ConfigurationHistory::model()
			->whereStructure($eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->whereEffectiveAt('>=', $effectiveAt)
			->update(['overwrittenBy' => $effectiveAt]);

	}

	/**
	 * Annule un changement depuis le panneau d'historique. Les choix qu'il avait écrasés restent écrasés : ils ont été
	 * remplacés par une déclaration, et la supprimer ne les redéclare pas.
	 */
	public static function cancel(Structure $eStructure, string $field, string $effectiveAt): void {

		ConfigurationHistory::model()->beginTransaction();

			// Relue sous verrou : le réglage comparé au dernier changement est celui que l'écriture remplacera, et
			// il se verrouille avant l'historique, dans l'ordre où ConfigurationLib::update() les écrit
			$eConfiguration = Configuration::model()
				->select(Configuration::getSelection())
				->whereStructure($eStructure)
				->option('for-update')
				->get();

			$eConfiguration['structure'] = $eStructure;

			$cConfigurationHistory = self::getByField($eStructure, $field);

			// L'écran n'y met pas de corbeille : seul un envoi forgé, ou parti avant un changement enregistré entre-temps,
			// arrive ici. Rien n'est encore écrit, commit() ne fait que rendre le verrou
			if(self::isCancelable($field, $cConfigurationHistory, $effectiveAt) === FALSE) {
				ConfigurationHistory::model()->commit();
				throw new \NotExpectedAction('Oldest '.$field.' of structure #'.$eStructure['id'].' is followed by another value');
			}

			$value = self::getValueAfterCancel($eConfiguration, $field, $cConfigurationHistory, $effectiveAt);

			self::deleteHistory($eStructure, $effectiveAt, $field);
			self::signalSales($eStructure, $field, $effectiveAt);

			if($value !== $eConfiguration[$field]) {

				// Sans date d'effet postée, update() n'inscrit rien dans l'historique
				$eConfiguration[$field.'Old'] = $eConfiguration[$field];
				$eConfiguration[$field] = $value;

				ConfigurationLib::update($eConfiguration, [$field]);

			}

		ConfigurationHistory::model()->commit();

	}

	/**
	 * Le plus ancien choix de la redevabilité ne s'annule pas quand le choix suivant dit l'inverse (décidé le 2026-12-25) : la
	 * redevabilité ne serait plus connue avant ce changement, et la TVA de ces dates ne serait plus à déclarer. Suivi d'un
	 * choix de même valeur, il s'annule, et la question est posée de nouveau pour ses exercices. Un « non renseigné » borne
	 * une période d'exercice (createForPeriod()) et n'est pas un choix. L'exigibilité d'avant son plus ancien choix se
	 * déduit de lui (ConfigurationLib::getVatChargeabilityBefore()) : chacun de ses choix s'annule.
	 *
	 * @param \Collection $cConfigurationHistory Les choix en vigueur, du plus récent au plus ancien (getByField())
	 */
	public static function isCancelable(string $field, \Collection $cConfigurationHistory, string $effectiveAt): bool {

		if($field !== 'hasVat') {
			return TRUE;
		}

		$values = [];

		foreach($cConfigurationHistory as $eConfigurationHistory) {

			if($eConfigurationHistory['value']['hasVat'] !== NULL) {
				$values[$eConfigurationHistory['effectiveAt']] = $eConfigurationHistory['value']['hasVat'];
			}

		}

		ksort($values);

		return (
			array_key_first($values) !== $effectiveAt or
			count($values) === 1 or
			array_values($values)[1] === $values[$effectiveAt]
		);

	}

	/**
	 * La valeur du réglage une fois le changement de cette date annulé. Le réglage porte la valeur du choix en vigueur
	 * aujourd'hui (ConfigurationLib::update(), puis la tâche de la nuit pour un changement programmé) : il reprend celle
	 * du choix qui reste en vigueur aujourd'hui, sans quoi les ventes liraient le réglage et la comptabilité
	 * l'historique, chacune une valeur. Quand aucun choix ne reste en vigueur aujourd'hui, ou qu'il dit « non renseignée »,
	 * le réglage reste tel quel : la
	 * redevabilité n'a pas de valeur d'avant son premier changement, et la remettre à « non renseignée » rouvrirait une
	 * question à laquelle la structure a répondu. L'exigibilité qui perd le seul choix passé reprend celle que ce choix
	 * avait remplacée.
	 *
	 * @param \Collection $cConfigurationHistory Les choix en vigueur, du plus récent au plus ancien (getByField())
	 */
	public static function getValueAfterCancel(Configuration $eConfiguration, string $field, \Collection $cConfigurationHistory, string $effectiveAt): mixed {

		$cConfigurationHistoryKept = $cConfigurationHistory->find(fn(ConfigurationHistory $e) => $e['effectiveAt'] !== $effectiveAt);

		$eConfigurationHistoryToday = $cConfigurationHistoryKept->find(fn(ConfigurationHistory $e) => $e['effectiveAt'] <= \Clock::date(), limit: 1, default: new ConfigurationHistory());

		// Une redevabilité « non renseignée » dans l'historique borne une période d'exercice (createForPeriod()) : elle ne
		// remet pas en question la réponse du réglage
		if(
			$eConfigurationHistoryToday->notEmpty() and
			$eConfigurationHistoryToday['value'][$field] !== NULL
		) {
			return $eConfigurationHistoryToday['value'][$field];
		}

		if(
			$field === 'vatChargeability' and
			$effectiveAt <= \Clock::date() and
			$cConfigurationHistory->find(fn(ConfigurationHistory $e) => $e['effectiveAt'] === $effectiveAt)->notEmpty()
		) {
			return ConfigurationLib::getVatChargeabilityBefore($cConfigurationHistory);
		}

		return $eConfiguration[$field];

	}

	/**
	 * Les réglages dont l'historique ne commence qu'après aujourd'hui, sans choix pour les dates d'avant : écrits avant
	 * que le premier changement programmé pose la valeur d'origine (putOrigin()).
	 *
	 * @return array<int, list<string>> Les réglages par identifiant de structure
	 */
	public static function getWithoutOrigin(): array {

		// Balayage de la table entière, par le seul script de reprise : chaque structure est concernée, et l'index
		// (structure, field) ne sert pas un filtre sur le seul réglage
		$cConfigurationHistory = ConfigurationHistory::model()
			->select(['structure', 'field', 'effectiveAt' => new \Sql('MIN(effectiveAt)', 'date')])
			->whereField('IN', ['hasVat', 'vatChargeability'])
			->whereOverwrittenBy(NULL)
			->group(['structure', 'field'])
			->having('effectiveAt > '.ConfigurationHistory::model()->format(\Clock::date()))
			->getCollection();

		$fields = [];

		foreach($cConfigurationHistory as $eConfigurationHistory) {
			$fields[$eConfigurationHistory['structure']['id']][] = $eConfigurationHistory['field'];
		}

		ksort($fields);

		return $fields;

	}

	/**
	 * Pose dans l'historique la valeur de chaque réglage demandé depuis la création du compte, ou depuis le début du premier
	 * exercice quand il est plus ancien, une comptabilité pouvant commencer avant le compte. Un premier changement laisserait
	 * sinon chaque date d'avant lui sans valeur (ConfigurationLib::getHasVatByHistory()).
	 *
	 * Rien n'est posé quand un choix est déjà en vigueur aujourd'hui, pour un réglage jamais renseigné, ni pour un changement
	 * qui prend effet à l'origine ou avant elle : aucune date connue ne le précède.
	 *
	 * Un changement du jour ou du passé ne pose rien non plus sans exercice (décidé le 2026-12-24). La structure n'a aucune
	 * période à garder, et la valeur remplacée n'est peut-être pas un choix, le réglage ayant valu « redevable » par défaut
	 * jusqu'au 2026-09-13. L'accueil de la comptabilité applique au premier exercice le réglage du jour, sans rien demander
	 * quand il est renseigné (\company\OnboardingLib::getStep()) ; un exercice ajouté ou importé ensuite pose la question.
	 *
	 * Avant l'origine, rien n'est posé : l'historique y rend une redevabilité inconnue
	 * (ConfigurationLib::getHasVatByHistory()), et l'exigibilité sur la valeur opposée au plus ancien choix
	 * (ConfigurationLib::getVatChargeabilityBefore()), règle acceptée le 2026-12-10.
	 *
	 * @param Configuration $eConfiguration Les réglages tels qu'ils étaient avant le changement
	 * @param list<string> $fields
	 */
	public static function putOrigin(Configuration $eConfiguration, array $fields, string $effectiveAt): void {

		$eStructure = $eConfiguration['structure'];

		ConfigurationHistory::model()->beginTransaction();

		self::lock($eStructure);

		// Les réglages en littéral : la démonstration publique montre la valeur de chacun (DemoLib::COPY_HISTORY_FIELD_SHOW)
		foreach(['hasVat', 'vatChargeability'] as $field) {

			if(in_array($field, $fields) === FALSE or $eConfiguration[$field] === NULL) {
				continue;
			}

			$hasToday = ConfigurationHistory::model()
				->whereStructure($eStructure)
				->whereField($field)
				->whereOverwrittenBy(NULL)
				->whereEffectiveAt('<=', \Clock::date())
				->exists();

			if($hasToday) {
				continue;
			}

			$firstFinancialYearAt = self::getFirstFinancialYearDate($eStructure);

			if($firstFinancialYearAt === NULL and $effectiveAt <= \Clock::date()) {
				continue;
			}

			$createdAt = substr(Structure::model()
				->select('createdAt')
				->whereId($eStructure)
				->get()['createdAt'], 0, 10);

			$originAt = min($createdAt, $firstFinancialYearAt ?? $createdAt);

			if($effectiveAt <= $originAt) {
				continue;
			}

			self::put(new ConfigurationHistory([
				'structure' => $eStructure,
				'field' => $field,
				'value' => [$field => $eConfiguration[$field]],
				'effectiveAt' => $originAt,
			]));

		}

		ConfigurationHistory::model()->commit();

	}

	/**
	 * Le début du premier exercice, NULL sans comptabilité ou tant qu'aucun exercice n'est créé. La page des réglages n'ouvre
	 * pas la base de la structure : elle l'est ici le temps d'une lecture, sans la migrer, et une base absente de
	 * l'installation (une copie de la seule base commune) se lit comme une structure sans exercice.
	 */
	private static function getFirstFinancialYearDate(Structure $eStructure): ?string {

		if(
			$eStructure->hasAccounting() === FALSE or
			\data\SchemaLib::hasDatabase(StructureSetting::getDatabaseName($eStructure)) === FALSE
		) {
			return NULL;
		}

		return StructureLib::runInStructure($eStructure, migrate: FALSE, closure: fn() => \financialYear\FinancialYear::model()
			->sort(['startDate' => SORT_ASC])
			->getValue('startDate'));

	}

	/**
	 * Les périodes de l'historique d'un réglage, de la plus récente à la plus ancienne, pour l'écran d'historique.
	 * Deux changements de même valeur à la suite font une seule période. Chaque période porte ses lignes, du plus
	 * récent au plus ancien : un changement en vigueur est `first` s'il ouvre la période, `confirmed` sinon, et porte la
	 * valeur du réglage si on l'annule ; un choix écrasé (`overwritten`) se range dans la période qui couvre sa date.
	 * Avant le premier changement, une période sans début porte la valeur qu'il a remplacée, NULL pour la
	 * redevabilité, qui n'en a pas. Une période qui n'a pas encore commencé est `isFuture`. Sans changement en vigueur,
	 * une seule période sans bornes porte le réglage et les choix écrasés.
	 *
	 * @param \Collection $cConfigurationHistory Tout l'historique du réglage, écrasés compris, du plus récent au plus
	 * ancien (getHistory())
	 * @return list<array{from: ?string, until: ?string, value: mixed, isFuture: bool, changes: list<array{eConfigurationHistory: ConfigurationHistory, type: string, valueAfterCancel: mixed, isCancelable: bool}>}>
	 */
	public static function getPeriods(Configuration $eConfiguration, string $field, \Collection $cConfigurationHistory): array {

		$cConfigurationHistoryLive = $cConfigurationHistory->find(fn(ConfigurationHistory $e) => $e['overwrittenBy'] === NULL);
		$cConfigurationHistoryOverwritten = $cConfigurationHistory->find(fn(ConfigurationHistory $e) => $e['overwrittenBy'] !== NULL);

		$entries = $cConfigurationHistoryLive->makeArray(fn(ConfigurationHistory $e) => $e);
		$overwritten = $cConfigurationHistoryOverwritten->makeArray(fn(ConfigurationHistory $e) => $e);

		// Sans changement en vigueur, le réglage vaut pour toutes les dates : les choix écrasés qui restent se rangent sous lui
		if($entries === []) {

			if($overwritten === []) {
				return [];
			}

			usort($overwritten, fn(ConfigurationHistory $e1, ConfigurationHistory $e2) => strcmp($e2['effectiveAt'], $e1['effectiveAt']));

			return [[
				'from' => NULL,
				'until' => NULL,
				'value' => $eConfiguration[$field],
				'isFuture' => FALSE,
				'changes' => array_map(fn(ConfigurationHistory $eConfigurationHistory) => [
					'eConfigurationHistory' => $eConfigurationHistory,
					'type' => 'overwritten',
					'valueAfterCancel' => NULL,
					'isCancelable' => FALSE,
				], $overwritten),
			]];

		}

		$valueBefore = ($field === 'vatChargeability') ? ConfigurationLib::getVatChargeabilityBefore($cConfigurationHistoryLive) : NULL;

		// Du plus ancien au plus récent, pour savoir quel changement ouvre sa période
		$periods = [];
		$value = $valueBefore;

		foreach(array_reverse($entries) as $eConfigurationHistory) {

			$valueNew = $eConfigurationHistory['value'][$field];

			$change = [
				'eConfigurationHistory' => $eConfigurationHistory,
				'type' => ($periods !== [] and $valueNew === $value) ? 'confirmed' : 'first',
				'valueAfterCancel' => self::getValueAfterCancel($eConfiguration, $field, $cConfigurationHistoryLive, $eConfigurationHistory['effectiveAt']),
				'isCancelable' => self::isCancelable($field, $cConfigurationHistoryLive, $eConfigurationHistory['effectiveAt']),
			];

			if($change['type'] === 'first') {

				if($periods !== []) {
					$periods[array_key_last($periods)]['until'] = date('Y-m-d', strtotime($eConfigurationHistory['effectiveAt'].' - 1 day'));
				}

				$periods[] = [
					'from' => $eConfigurationHistory['effectiveAt'],
					'until' => NULL,
					'value' => $valueNew,
					'changes' => [],
				];

			}

			$periods[array_key_last($periods)]['changes'][] = $change;
			$value = $valueNew;

		}

		array_unshift($periods, [
			'from' => NULL,
			'until' => date('Y-m-d', strtotime($entries[array_key_last($entries)]['effectiveAt'].' - 1 day')),
			'value' => $valueBefore,
			'changes' => [],
		]);

		foreach($overwritten as $eConfigurationHistory) {

			foreach($periods as $key => $period) {

				if(
					($period['from'] === NULL or $period['from'] <= $eConfigurationHistory['effectiveAt']) and
					($period['until'] === NULL or $period['until'] >= $eConfigurationHistory['effectiveAt'])
				) {

					$periods[$key]['changes'][] = [
						'eConfigurationHistory' => $eConfigurationHistory,
						'type' => 'overwritten',
						'valueAfterCancel' => NULL,
						'isCancelable' => FALSE,
					];

				}

			}

		}

		foreach($periods as $key => $period) {
			usort($periods[$key]['changes'], fn(array $change1, array $change2) => strcmp($change2['eConfigurationHistory']['effectiveAt'], $change1['eConfigurationHistory']['effectiveAt']));
			$periods[$key]['isFuture'] = ($period['from'] !== NULL and $period['from'] > \Clock::date());
		}

		return array_reverse($periods);

	}

	/** @return bool Si un choix en vigueur occupait cette date */
	public static function deleteHistory(Structure $eStructure, string $effectiveAt, string $field): bool {

		$deleted = ConfigurationHistory::model()
			->whereStructure($eStructure)
			->whereEffectiveAt($effectiveAt)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->delete();

		return ($deleted > 0);

	}

}
