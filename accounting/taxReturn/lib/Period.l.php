<?php
namespace taxReturn;

/**
 * La période que déclare une liasse. Un exercice va du premier jour d'un mois au dernier jour d'un mois, alors que la
 * première période imposée part du commencement des opérations (article 209 du CGI, I) et que la dernière finit, après
 * une liquidation, le jour où les associés approuvent les comptes du liquidateur (BOI-IS-DECLA-10-10-10 § 110). Ces deux
 * jours tombent souvent en cours de mois, et se corrigent sur la liasse :
 * - l'ouverture seulement sans exercice précédent, la clôture seulement sans exercice suivant : entre deux exercices,
 *   l'un commence le lendemain de la fin de l'autre, comme le veut déjà `FinancialYear` pour ses propres dates ;
 * - dans le mois où l'exercice commence, ou finit : au-delà, les écritures et les dotations de la liasse seraient
 *   celles d'une autre période.
 *
 * Tout ce qui se ramène à douze mois suit ces dates, et les cinq ans d'activité que demande l'exonération des petites
 * entreprises se comptent jusqu'à la clôture déclarée (ExemptionLib::applyEndDate()). Les mois entiers de l'exercice
 * (TaxReturnLib::getMonths()) restent ceux des en-têtes et de l'épargne de précaution.
 *
 * Limite : une activité qui cesse avant le dernier mois d'un exercice déjà écrit n'a pas de case. L'exercice ne se
 * raccourcit plus et la clôture déclarée reste dans son dernier mois : l'impôt et les cinq ans se comptent trop loin.
 */
class PeriodLib {

	/**
	 * Les cases des deux dates, par formulaire, sous la propriété de l'exercice qu'elles corrigent.
	 */
	const CODES = [
		TaxReturnLib::FORM_2139 => ['startDate' => DeclarationLib::START, 'endDate' => DeclarationLib::END],
		TaxReturnLib::FORM_2065_2033 => ['startDate' => Form2065_2026Lib::START, 'endDate' => Form2065_2026Lib::END],
		TaxReturnLib::FORM_2143 => ['startDate' => Form2143_2026Lib::DECLARATION_START, 'endDate' => Form2143_2026Lib::DECLARATION_END],
	];

	/**
	 * La dernière lettre du hash des écritures que la clôture passe elle-même, toutes au dernier jour de l'exercice :
	 * elles tombent après une clôture corrigée sans rien dire d'une activité qui aurait continué. La lettre des
	 * immobilisations est aussi celle d'une cession : datée de ce jour-là, elle ne se signale pas.
	 */
	const CLOSING_LETTERS = [
		\journal\JournalSetting::HASH_LETTER_ASSETS,
		\journal\JournalSetting::HASH_LETTER_DEFERRAL,
		\journal\JournalSetting::HASH_LETTER_INVENTORY,
		\journal\JournalSetting::HASH_LETTER_RECONCILIATION,
		\journal\JournalSetting::HASH_LETTER_ACCRUAL,
		\journal\JournalSetting::HASH_LETTER_SELF_CONSUMPTION,
	];

	/**
	 * Les dates de l'exercice et ce qui s'en corrige, que chaque liasse range avec l'identité de la structure.
	 *
	 * @return array{startDate: string, endDate: string, isStartEditable: bool, isEndEditable: bool}
	 */
	public static function getIdentity(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearPrevious): array {

		return [
			'startDate' => $eFinancialYear['startDate'],
			'endDate' => $eFinancialYear['endDate'],
			'isStartEditable' => $eFinancialYearPrevious->empty(),
			// Lu ici pour les trois formulaires : TaxSystemChangeLib::isLastReal() ne cherche l'exercice suivant que pour un
			// exercice qui remplit ses autres conditions, et ne peut pas le transmettre
			'isEndEditable' => \financialYear\FinancialYearLib::getNextFinancialYear($eFinancialYear)->empty(),
		];

	}

	/**
	 * Les deux cases d'une liasse, par code. Une date qui ne se corrige pas se recopie de l'exercice, même quand une
	 * saisie est restée d'avant la création de l'exercice voisin.
	 *
	 * @param array $identity Ce que rend getIdentity()
	 * @param array $entries Les saisies de la liasse, par code (EntryLib::getByFinancialYear())
	 */
	public static function getCases(string $form, array $identity, array $entries): array {

		['startDate' => $start, 'endDate' => $end] = self::CODES[$form];

		return [
			$start => self::getCase($identity['startDate'], $identity['isStartEditable'], $entries[$start] ?? NULL),
			$end => self::getCase($identity['endDate'], $identity['isEndEditable'], $entries[$end] ?? NULL),
		];

	}

	private static function getCase(string $date, bool $isEditable, ?array $entry): array {

		if($isEditable) {
			return DeclarationLib::getPrecomputedCase(DeclarationLib::DATE, $date, $entry);
		}

		return [
			'nature' => ResultLib::COPIED,
			'computed' => $date,
			'value' => $date,
			'isManual' => FALSE,
			'isToFill' => FALSE,
			'changed' => NULL,
			'entry' => NULL,
		];

	}

	/**
	 * Les dates sur lesquelles l'impôt et l'exonération se calculent : celles des deux cases, sauf ce que le contrôle bloque
	 * et qui rendrait une durée fausse, ou nulle. Une date hors du mois de l'exercice laisse la sienne à l'exercice, et deux
	 * dates qui se croisent les lui laissent toutes les deux.
	 *
	 * @param array $cases Ce que rend getCases()
	 * @return array{startDate: string, endDate: string}
	 */
	public static function getComputable(string $form, array $identity, array $cases): array {

		$dates = self::getAccepted($form, $identity, $cases);

		if($dates['startDate'] > $dates['endDate']) {
			return ['startDate' => $identity['startDate'], 'endDate' => $identity['endDate']];
		}

		return $dates;

	}

	/** Chaque date jugée seule : celle de sa case, ou celle de l'exercice quand la case en sort du mois. */
	private static function getAccepted(string $form, array $identity, array $cases): array {

		$dates = [];

		foreach(self::CODES[$form] as $property => $code) {

			$date = $cases[$code]['value'];

			$dates[$property] = self::acceptDate($date, $identity[$property]) ? $date : $identity[$property];

		}

		return $dates;

	}

	/**
	 * Les dates qu'une liasse déclare, lues dans ses données ou dans celles de sa photo : ce que les impôts reçoivent.
	 *
	 * @return array{startDate: string, endDate: string}
	 */
	public static function getDeclared(string $form, array $taxReturnData): array {

		$cases = match($form) {
			TaxReturnLib::FORM_2065_2033 => $taxReturnData['form2065']['cases'],
			TaxReturnLib::FORM_2139, TaxReturnLib::FORM_2143 => $taxReturnData['declaration']['cases'],
		};

		return array_map(fn(string $code) => $cases[$code]['value'], self::CODES[$form]);

	}

	/**
	 * Les dates que déclare la liasse affichée : celles de sa photo quand elle est déposée, sinon celles de ses deux cases,
	 * qui se lisent sans calculer le reste du brouillon.
	 *
	 * @param Deposit $eDepositShown Le dépôt affiché, vide pour un brouillon
	 * @return array{startDate: string, endDate: string}
	 */
	public static function getByDeposit(\financialYear\FinancialYear $eFinancialYear, string $form, Deposit $eDepositShown): array {

		if($eDepositShown->notEmpty()) {
			return self::getDeclared($form, DepositLib::getFromPhoto($eDepositShown)['taxReturnData']);
		}

		$identity = self::getIdentity($eFinancialYear, \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear));
		$cases = self::getCases($form, $identity, EntryLib::getByFinancialYear($eFinancialYear)['entries']);

		return array_map(fn(string $code) => $cases[$code]['value'], self::CODES[$form]);

	}

	/**
	 * La propriété de l'exercice que corrige une case, `startDate` ou `endDate`, NULL pour toute autre case.
	 */
	public static function getProperty(string $code): ?string {

		foreach(self::CODES as $codes) {

			$property = array_search($code, $codes, TRUE);

			if($property !== FALSE) {
				return $property;
			}

		}

		return NULL;

	}

	/**
	 * Une date du mois où l'exercice commence, ou finit. `isValid()` sert aux valeurs déjà en base, la saisie refusant
	 * toute date mal formée : sans lui, la comparaison du mois en accepterait une, et le dépôt ne serait plus bloqué.
	 */
	public static function acceptDate(string $date, string $dateFinancialYear): bool {

		return (
			\util\DateLib::isValid($date) and
			substr($date, 0, 7) === substr($dateFinancialYear, 0, 7)
		);

	}

	/**
	 * L'ouverture ne suit pas la clôture. La règle du mois l'assure déjà, sauf pour un exercice d'un seul mois, où les
	 * deux dates se corrigent dans le même. La date saisie se compare à l'autre telle que la liasse la lit : une saisie
	 * qu'un exercice voisin ou le mois écarte ne compte pas.
	 */
	public static function acceptOrder(\financialYear\FinancialYear $eFinancialYear, string $code, string $date): bool {

		if(substr($eFinancialYear['startDate'], 0, 7) !== substr($eFinancialYear['endDate'], 0, 7)) {
			return TRUE;
		}

		$property = self::getProperty($code);
		$form = array_find_key(self::CODES, fn(array $codes) => $codes[$property] === $code);

		$identity = self::getIdentity($eFinancialYear, \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear));
		$cases = self::getCases($form, $identity, EntryLib::getByFinancialYear($eFinancialYear)['entries']);

		$dates = [$property => $date] + self::getAccepted($form, $identity, $cases);

		return ($dates['startDate'] <= $dates['endDate']);

	}

	/**
	 * La période déclarée de chaque exercice, par exercice : ses dates, ou celles que la structure a corrigées sur sa
	 * liasse (getComputable()). Le formulaire et les exercices voisins ne se cherchent que pour un exercice qui porte une
	 * saisie.
	 *
	 * Le formulaire se lit avec l'activité annexe, qui peut faire passer l'exercice d'une société à l'impôt sur les
	 * sociétés, et sa correction à la 2065. Un tel exercice entre dans la moyenne des recettes de l'exonération quand il
	 * n'a aucune recette annexe : l'article 75 se juge sur les années d'avant, et une charge annexe suffit à la détacher.
	 *
	 * @param \Collection $cFinancialYear Des exercices, indexés par id
	 * @return array<int, array{startDate: string, endDate: string}>
	 */
	public static function getByFinancialYears(\structure\Structure $eStructure, \Collection $cFinancialYear): array {

		if($cFinancialYear->empty()) {
			return [];
		}

		$periods = [];

		foreach($cFinancialYear as $eFinancialYear) {
			$periods[$eFinancialYear['id']] = $eFinancialYear->extracts(['startDate', 'endDate']);
		}

		$cEntry = Entry::model()
			->select(['financialYear'])
			->whereFinancialYear('IN', $cFinancialYear)
			->whereCode('IN', array_merge(...array_map(array_values(...), array_values(self::CODES))))
			->getCollection();

		foreach(array_unique($cEntry->getColumnCollection('financialYear')->getIds()) as $id) {

			$eFinancialYear = $cFinancialYear[$id];
			$form = TaxReturnLib::getForm($eFinancialYear, TaxReturnLib::getAncillary($eFinancialYear, \overview\ThresholdLib::getArticle75($eStructure, $eFinancialYear)));

			// Une saisie d'un formulaire que l'exercice ne dépose plus, après un changement de régime, ne compte pas
			if(
				$form === NULL or
				array_key_exists($form, self::CODES) === FALSE
			) {
				continue;
			}

			// Les voisins se lisent en base : la liste ne porte que les exercices dont l'appelant lit les recettes, et un voisin
			// qui n'y est pas ferait prendre pour corrigée une date qui ne se corrige pas
			$identity = self::getIdentity($eFinancialYear, \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear));

			$periods[$id] = self::getComputable($form, $identity, self::getCases($form, $identity, EntryLib::getByFinancialYear($eFinancialYear)['entries']));

		}

		return $periods;

	}

	/**
	 * Ce qu'une date corrigée fait signaler, sans rien corriger :
	 * - `openingDate`, `closingDate` : une date hors du mois de l'exercice, enregistrée avant que la saisie ne la refuse
	 *   ou avant que l'exercice ne change de dates ;
	 * - `periodOrder` : une ouverture qui suit la clôture, quand les deux dates d'un exercice d'un seul mois ont été
	 *   enregistrées en même temps ;
	 * - `openingOperations`, `closingOperations` : une écriture de l'exercice datée hors de la période déclarée,
	 *   à-nouveaux compris, sans les écritures que la clôture passe elle-même. Une date hors du mois, ou deux dates qui
	 *   se croisent, ne le disent pas en plus.
	 *
	 * Sans correction, la case vaut la date de l'exercice, et rien n'est lu.
	 *
	 * @param array $cases Les cases de la déclaration, ou de la 2065
	 */
	public static function getGaps(\financialYear\FinancialYear $eFinancialYear, string $form, array $cases): array {

		$gaps = [
			'openingDate' => [],
			'closingDate' => [],
			'periodOrder' => [],
			'openingOperations' => [],
			'closingOperations' => [],
		];

		['startDate' => $start, 'endDate' => $end] = array_map(fn(string $code) => $cases[$code], self::CODES[$form]);

		$isStartAccepted = ($start['isManual'] and self::acceptDate($start['value'], $eFinancialYear['startDate']));
		$isEndAccepted = ($end['isManual'] and self::acceptDate($end['value'], $eFinancialYear['endDate']));

		if($start['isManual'] and $isStartAccepted === FALSE) {
			$gaps['openingDate'] = ['date' => $start['value'], 'limit' => $eFinancialYear['startDate']];
		}

		if($end['isManual'] and $isEndAccepted === FALSE) {
			$gaps['closingDate'] = ['date' => $end['value'], 'limit' => $eFinancialYear['endDate']];
		}

		if($isStartAccepted === FALSE and $isEndAccepted === FALSE) {
			return $gaps;
		}

		if(
			$isStartAccepted and
			$isEndAccepted and
			$start['value'] > $end['value']
		) {
			$gaps['periodOrder'] = ['startDate' => $start['value'], 'endDate' => $end['value']];
			return $gaps;
		}

		$dates = self::getOperationDates($eFinancialYear);

		if(
			$isStartAccepted and
			$dates['first'] !== NULL and
			$dates['first'] < $start['value']
		) {
			$gaps['openingOperations'] = ['date' => $start['value'], 'operation' => $dates['first']];
		}

		if(
			$isEndAccepted and
			$dates['last'] !== NULL and
			$dates['last'] > $end['value']
		) {
			$gaps['closingOperations'] = ['date' => $end['value'], 'operation' => $dates['last']];
		}

		return $gaps;

	}

	/**
	 * Les dates de la première et de la dernière écriture de l'exercice, la dernière sans celles que la clôture passe
	 * elle-même (CLOSING_LETTERS), NULL sans écriture.
	 *
	 * @return array{first: ?string, last: ?string}
	 */
	public static function getOperationDates(\financialYear\FinancialYear $eFinancialYear): array {

		$mOperation = \journal\Operation::model();
		$letters = implode(', ', array_map(fn(string $letter) => $mOperation->format($letter), self::CLOSING_LETTERS));

		$eOperation = $mOperation
			->select([
				'first' => new \Sql('MIN(date)', 'string'),
				'last' => new \Sql('MAX(IF(date = '.$mOperation->format($eFinancialYear['endDate']).' AND RIGHT(hash, 1) IN ('.$letters.'), NULL, date))', 'string'),
			])
			->whereFinancialYear($eFinancialYear)
			->get();

		return [
			'first' => $eOperation['first'],
			'last' => $eOperation['last'],
		];

	}

}
?>
