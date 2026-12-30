<?php
namespace cash;

class CashLib extends CashCrud {

	public static function getPropertiesCreate(?string $origin = NULL): \Closure {

		return function(Cash $e) use ($origin) {

			// Une écriture adossée à une transaction Stripe tient son sens et son montant du
			// compte : les laisser construire depuis le POST laisserait le cahier s'en écarter
			$properties = ($e['transaction'] ?? new Transaction())->notEmpty() ? [] : ['type', 'amountIncludingVat'];

			if($e->acceptAssociateAccount()) {
				$properties[] = 'associate';
			}

			// Hors de l'API : une modification par l'API exige chaque propriété de la liste dans son corps
			// (`Api::convertProperties()`), et le client écrit sans le tiers y serait refusé
			if($origin !== 'api' and $e->acceptThirdParty()) {
				$properties[] = 'thirdParty';
			}

			if(
				$e->acceptAccount() or
				$e->acceptAssociateAccount() or
				$e->acceptAssociationFunds() or
				$e->acceptCashReceiptsNature()
			) {
				$properties[] = 'accountNumber';
			}

			// Construits même sans TVA : les callbacks `amountExcludingVat.empty`, `vatRate.empty`
			// et `vat.empty` de Cash.e.php remettent alors les trois champs à NULL. Les exclure de
			// la liste rendait ce nettoyage inatteignable — un montant HT saisi du temps où la
			// structure avait la TVA restait ensuite figé en base, même quand le TTC était corrigé.
			// La TVA autoliquidée vient avant eux : elle change ce que le montant HT et la TVA doivent faire.
			if($e['source'] === Cash::BUY_MANUAL) {
				$properties[] = 'vatAutoLiquidation';
			}

			$properties[] = 'amountExcludingVat';
			$properties[] = 'vatRate';
			$properties[] = 'vat'; // En dernier pour les contrôles de cohérence

			if($e['source'] !== NULL) {
				$properties[] = 'description';
			}

			return $properties;

		};

	}

	public static function getPropertiesUpdate(?string $origin = NULL): \Closure {

		return function(Cash $e) use ($origin) {

			switch($e['status']) {

				case Cash::DRAFT :

					// La date d'une écriture adossée à une transaction est celle du mouvement.
					// Elle passe avant le reste : c'est elle qui désigne l'exercice, donc le plan
					// comptable dans lequel accountNumber est cherché.
					$properties = ($e['transaction'] ?? new Transaction())->empty() ? ['date'] : [];

					$properties = array_merge($properties, array_diff(CashLib::getPropertiesCreate($origin)($e), ['type']));

					// La liste se calcule sur la date enregistrée, quand le compte d'un apport suit la forme juridique de
					// l'exercice de la date postée : le formulaire, redessiné à cette date, montre l'associé ou non, et sur
					// tout cahier les fonds propres d'une association. Hors de l'API, qui exige chaque propriété de la liste
					// dans son corps (`Api::convertProperties()`)
					if(
						$origin !== 'api' and
						in_array('date', $properties, TRUE) and
						in_array($e['source'], CashSetting::SOURCE_PRIVATE_ACCOUNTS, TRUE)
					) {

						$moved = $e['register']['hasAccounts'] ? ['associate', 'accountNumber'] : ['accountNumber'];

						$properties = array_values(array_diff($properties, $moved));
						array_splice($properties, array_search('amountExcludingVat', $properties), 0, $moved);

					}

					// Juste après le compte, sur lequel le choix se décide (R-100b)
					if($e->assertWithoutProof()) {
						array_splice($properties, array_search('accountNumber', $properties) + 1, 0, 'isWithoutProof');
					}

					if($e->acceptReconcile()) {
						$properties[] = 'cashflow';
					}

					// L'API ne déclare pas la TVA autoliquidée. Le build juge les montants d'une ligne cochée avec la case
					// enregistrée (Cash::isVatAutoLiquidation()), et rejuge la case quand la date ou le compte change
					if($origin === 'api') {
						$properties = array_values(array_diff($properties, ['vatAutoLiquidation']));
					}

					return $properties;

				// Ce que Cash::acceptUpdate() laisse ouvert sur une ligne validée, et rien d'autre
				case Cash::VALID :

					$properties = [];

					if($e->acceptAccountCompletion()) {

						if($e->requireAssociateAccount()) {
							$properties[] = 'associate';
						}

						$properties[] = 'accountNumber';

					}

					if($e->acceptReconcile()) {
						$properties[] = 'cashflow';
					}

					return $properties;

			}

		};

	}

	public static function fill(Cash $eCash): void {

		if($eCash->requireAssociateAccount()) {

			$eCash['cAccount'] = \account\AccountLib::getAssociates(\financialYear\FinancialYearLib::getLastFinancialYear());

			// Une ligne passée sur un compte que les choix du dernier exercice ne proposent pas, celui d'un autre
			// exercice ou un 455 que `AccountLib::isAssociateClass()` écarte, le retrouve parmi eux
			if(
				$eCash->exists() and
				$eCash['accountNumber'] !== NULL and
				$eCash['cAccount']->offsetExists($eCash['accountNumber']) === FALSE
			) {

				$eAccount = \account\AccountLib::askByClass($eCash['accountNumber'], \financialYear\FinancialYearLib::getFinancialYearForDateOrLast($eCash['date']));

				if($eAccount->notEmpty()) {
					$eCash['cAccount'][$eAccount['class']] = $eAccount;
				}

			}

		}

		// Le numéro d'une ligne neuve se pose toujours, même sans préremplissage : la nature d'une
		// recette « Autre » au livre se demande aussi sur un cahier qui ne tient pas ses numéros
		if($eCash->exists() === FALSE) {
			$eCash['accountNumber'] = NULL;
			$eCash['vatAutoLiquidation'] = FALSE;
		}

		if(
			$eCash->exists() === FALSE and
			$eCash->acceptAccount()
		) {

			$eCash['accountNumber'] = match($eCash['source']) {

				Cash::BANK_MANUAL => $eCash['register']['bankAccountNumber'] ?? \account\AccountSetting::BANK_ACCOUNT_CLASS,

				default => NULL

			};

			// Le champ du formulaire est un autocomplete, qui affiche un compte et non un numéro :
			// sans l'élément, le défaut posé juste au-dessus n'apparaît pas et la saisie part à vide.
			if($eCash['accountNumber'] !== NULL) {
				$eCash['eAccount'] = \account\AccountLib::askByClass($eCash['accountNumber']);
			}

		}

		$eCash['vatRequired'] = $eCash->requireVat();
		$eCash['vatAutoLiquidationAccepted'] = $eCash->acceptVatAutoLiquidation();

	}

	/**
	 * Le choix « Sans justificatif » d'une ligne marquée (R-63), offert seulement sur un compte qui le
	 * reçoit (R-100b). Le traitement vient du panneau quand la personne vient de le choisir, sinon de
	 * la ligne : sa trace, ou son compte hors des charges. Une charge garde la TVA de la ligne, et une
	 * ligne qui n'en a pas s'ouvre à 0 %.
	 */
	public static function fillWithoutProof(Cash $eCash, ?string $treatment): void {

		$eCash['withoutProof'] = NULL;
		$eCash['missingTreatment'] = NULL;

		$eFinancialYear = \financialYear\FinancialYearLib::getByDate($eCash['date']);

		if(
			$eCash->assertWithoutProofTreatment() === FALSE or
			$eFinancialYear->empty()
		) {
			return;
		}

		$eCash['withoutProof'] = \proof\WithoutProofLib::prepare(\structure\Structure::getConnected(), $eFinancialYear) + [
			'hasVat' => \structure\ConfigurationLib::getHasVatByDate(\structure\Structure::getConnected(), $eCash['date']),
		];

		if(in_array($treatment, [\proof\WithoutProofLib::NOT_CHARGE, \proof\WithoutProofLib::CHARGE], TRUE)) {
			$eCash['missingTreatment'] = $treatment;
		} else if($eCash['isWithoutProof']) {
			$eCash['missingTreatment'] = \proof\WithoutProofLib::CHARGE;
		} else if($eCash['accountNumber'] !== NULL and \proof\WithoutProofLib::isNotChargeAccount($eCash['accountNumber'])) {
			$eCash['missingTreatment'] = \proof\WithoutProofLib::NOT_CHARGE;
		}

		if($eCash['missingTreatment'] === \proof\WithoutProofLib::NOT_CHARGE) {
			$eCash['vatRequired'] = FALSE;
		} else if($eCash['missingTreatment'] === \proof\WithoutProofLib::CHARGE) {

			if($eCash['accountNumber'] !== NULL and \proof\WithoutProofLib::isNotChargeAccount($eCash['accountNumber'])) {
				$eCash['accountNumber'] = NULL;
				$eCash['vatRequired'] = $eCash->requireVat();
				$eCash['vatAutoLiquidationAccepted'] = $eCash->acceptVatAutoLiquidation();
			}

			if($eCash['vatRequired']) {
				self::fillVatAmounts($eCash);
			}

		}

	}

	/** Un TTC tapé avant le choix laisse le HT et la TVA enregistrés à l'ancien montant : ils se recalculent au taux de la ligne. */
	private static function fillVatAmounts(Cash $eCash): void {

		$eCash['vatRate'] ??= 0.0;

		$isAutoLiquidation = $eCash['vatAutoLiquidation'];
		$paid = round($eCash['amountExcludingVat'] + ($isAutoLiquidation ? 0.0 : $eCash['vat']), 2);

		if($paid === round($eCash['amountIncludingVat'], 2)) {
			return;
		}

		if($isAutoLiquidation) {
			$eCash['amountExcludingVat'] = $eCash['amountIncludingVat'];
			$eCash['vat'] = round($eCash['amountIncludingVat'] * $eCash['vatRate'] / 100, 2);
		} else {
			$eCash['amountExcludingVat'] = round($eCash['amountIncludingVat'] / (1 + $eCash['vatRate'] / 100), 2);
			$eCash['vat'] = round($eCash['amountIncludingVat'] - $eCash['amountExcludingVat'], 2);
		}

	}

	/**
	 * Chaque mois de la vie du cahier, avec ce qu'il contient et ce qu'il en reste à faire.
	 *
	 * `count` est le total d'opérations du mois, `draft` celles qui attendent encore d'être validées.
	 * C'est `draft` que le menu des mois affiche : un mois clos à 185 opérations et un mois ouvert à 312 ne
	 * demandent pas la même chose, et le total ne le dit pas.
	 */
	public static function getMonthsByRegister(Register $eRegister): array {

		$cCash = Cash::model()
			->select([
				'month' => new \Sql('SUBSTRING(date, 1, 7)'),
				'count' => new \Sql('COUNT(*)', 'int'),
				'draft' => new \Sql('SUM(IF(status = "'.Cash::DRAFT.'", 1, 0))', 'int'),
				'closed' => fn($e) => $eRegister['closedAt'] >= date('Y-m-d', strtotime('last day of '.$e['month']))
			])
			->whereRegister($eRegister)
			->whereStatus('!=', Cash::DELETED)
			->group('month')
			->sort(['month' => SORT_DESC])
			->getCollection(index: 'month');

		$nextMonth = $cCash->last()['month'];
		$lastMonth = \Clock::date();

		$monthsData = [];

		while($nextMonth <= $lastMonth) {

			$currentMonth = $nextMonth;
			$nextMonth = date('Y-m', strtotime($currentMonth.' + 1 MONTH'));
			$closeDate = date('Y-m-d', strtotime('last day of '.$currentMonth));

			if($cCash->offsetExists($currentMonth)) {
				$monthData = $cCash[$currentMonth]->getArrayCopy();
			} else {;
				$monthData = [
					'month' => $currentMonth,
					'count' => 0,
					'draft' => 0,
					'closed' => $eRegister['closedAt'] >= $closeDate,
				];
			}

			$monthData['isClosable'] = self::isMonthClosable($eRegister, $currentMonth);

			$monthsData[$currentMonth] = $monthData;

		}

		return array_reverse($monthsData);

	}

	/**
	 * Le mois d'une ligne de ce cahier, sur lequel ouvrir la page quand l'adresse la désigne par `id`.
	 *
	 * Une ligne d'un autre cahier, supprimée ou inconnue rend NULL, et la page garde son mois d'entrée.
	 * La lecture se fait dans la base de la structure connectée : une ligne d'une autre structure n'y
	 * est jamais lue, et un numéro qu'elle partagerait avec une ligne d'ici est borné par le cahier.
	 */
	public static function getMonthById(Register $eRegister, int $id): ?string {

		$eCash = Cash::model()
			->select(['date'])
			->whereId($id)
			->whereRegister($eRegister)
			->whereStatus('!=', Cash::DELETED)
			->get();

		return $eCash->empty() ? NULL : mb_substr($eCash['date'], 0, 7);

	}

	/**
	 * Le mois sur lequel ouvrir la page quand l'URL n'en impose pas.
	 *
	 * Le plus ancien mois dont le brouillard n'est pas vide : c'est le seul qui attende quelque
	 * chose, et rien d'autre dans la page ne le signale. Sans lui, un cahier dont l'unique
	 * brouillon dort en juillet s'ouvre sur un mois d'août vide, alors que sa carte annonce
	 * « 1 opération dans le brouillard ».
	 *
	 * À défaut, le mois mémorisé lors de la dernière visite — ou le mois le plus récent, s'il
	 * pointe hors de la vie du cahier.
	 */
	public static function getEntryMonth(Register $eRegister, array $monthsData): string {

		$monthsDraft = array_keys(array_filter($monthsData, fn($monthData) => $monthData['draft'] > 0));

		if($monthsDraft !== []) {
			return min($monthsDraft);
		}

		$month = $eRegister['selectedMonth'] ?? \Clock::month();

		if(array_key_exists($month, $monthsData) === FALSE) {
			// monthsData est trié du plus récent au plus ancien
			$month = array_key_first($monthsData) ?? \Clock::month();
		}

		return $month;

	}

	/**
	 * Le prochain mois à valider, à proposer depuis un autre mois du cahier.
	 *
	 * C'est le premier mois après la date validée qui a quelque chose à valider, qu'il soit avant ou après le
	 * mois affiché : un mois déjà sous les yeux, ou que le cahier n'atteint pas encore, n'a pas de bouton qui y
	 * mène. Seul un mois fini se valide (`isMonthClosable()`), et il a quelque chose à valider quand sa tuile
	 * « À valider » se montrerait (`isClosingEmpty()`) : il garde un brouillon, il porte des opérations toutes
	 * validées sans que la date validée couvre sa fin et l'import du partenaire l'atteint, il a une opération à
	 * importer, la file « À traiter » porte une ligne datée de ce mois ou d'avant ($todoFrom, `TodoLib::getByRegister()`), ou la clôture d'un exercice attend le cahier
	 * ($awaited, `isAwaitedByFinancialYear()`), qui rend à valider tout mois fini, même vide, comme avant le 2026-12-07.
	 */
	public static function getMonthNext(Register $eRegister, array $monthsData, string $selectedMonth, bool $awaited, ?string $todoFrom): ?string {

		if($eRegister['closedAt'] === NULL) {
			return NULL;
		}

		$month = date('Y-m', strtotime($eRegister['closedAt'].' + 1 DAY'));
		$todoMonth = ($todoFrom === NULL) ? NULL : mb_substr($todoFrom, 0, 7);

		while(array_key_exists($month, $monthsData)) {

			$monthData = $monthsData[$month];

			if(
				$monthData['isClosable'] and
				(
					$monthData['draft'] > 0 or
					// Des opérations toutes validées : la validation de la fin du mois, quand l'import l'atteint
					($monthData['count'] > 0 and self::isImportBehindAt($eRegister, date('Y-m-d', strtotime('last day of '.$month))) === FALSE) or
					$monthData['import'] > 0 or
					($todoMonth !== NULL and $todoMonth <= $month) or
					$awaited
				)
			) {
				return ($month === $selectedMonth) ? NULL : $month;
			}

			$month = date('Y-m', strtotime($month.'-01 + 1 MONTH'));

		}

		return NULL;

	}

	/**
	 * Les mois du cahier rangés par année, du plus récent au plus ancien comme `getMonthsByRegister()` les rend : la frise
	 * montre l'année du mois choisi.
	 */
	public static function groupMonthsByYear(array $monthsData): array {

		$monthsByYear = [];

		foreach($monthsData as $month => $monthData) {
			$monthsByYear[(int)substr($month, 0, 4)][$month] = $monthData;
		}

		return $monthsByYear;

	}

	/**
	 * Pose sur chaque mois ce que la file « À traiter » y attend (`todo`, `TodoLib::countByMonth()`) et ce qui y reste à
	 * faire en tout (`remaining`), le chiffre de sa case dans la frise : son brouillard, ce qui reste à importer de ce mois
	 * et ce que la file y attend, chaque ligne une fois. Une vente proposée en face d'une transaction a déjà quitté la
	 * file (`TodoLib::getByRegister()`), et un cahier relié ne reçoit aucune suggestion d'import : rien ne compte deux fois.
	 *
	 * Une ligne de la file datée d'un mois que le cahier ne porte pas, avant sa première opération, n'a pas de case : la
	 * frise ne l'affiche pas, le titre du mois et les tuiles la comptent avec les lignes jusqu'à la date de validation.
	 */
	public static function fillMonthsRemaining(array &$monthsData, array $todoByMonth): void {

		foreach($monthsData as $month => $monthData) {

			$todo = array_key_exists($month, $todoByMonth) ? $todoByMonth[$month] : 0;

			$monthsData[$month]['todo'] = $todo;
			$monthsData[$month]['remaining'] = $monthData['draft'] + $monthData['import'] + $todo;

		}

	}

	/**
	 * Le mois que la flèche de l'année `$year` ouvre : le plus récent du cahier dans cette année, NULL si le cahier n'y
	 * a aucun mois, la flèche restant alors éteinte.
	 */
	public static function getYearMonth(array $monthsData, int $year): ?string {

		$months = array_filter(array_keys($monthsData), fn($month) => (int)substr($month, 0, 4) === $year);

		return ($months === []) ? NULL : max($months);

	}

	/**
	 * Ce que la validation du mois choisi emporte avec lui, que le titre du mois écrit sous le bouton :
	 * - `from` et `to`, les mois d'avant qu'elle valide aussi, du lendemain de la date validée au mois précédent, NULL
	 *   quand elle ne porte que sur le mois ;
	 * - `financialYear`, vrai quand la fin de l'exercice où commence la période ouverte arrête la validation avant le
	 *   dernier jour du mois (`getMonthCloseDate()`) : elle s'arrête alors là, et les mois d'après se valident ensuite.
	 *
	 * $closeDate est la date de validation du mois choisi, que `getClosingDate()` rend.
	 */
	public static function getClosingScope(Register $eRegister, array $monthsData, string $selectedMonth, string $closeDate): array {

		$financialYear = ($closeDate < date('Y-m-d', strtotime('last day of '.$selectedMonth)));

		$from = ($eRegister['closedAt'] === NULL) ?
			array_key_last($monthsData) :
			date('Y-m', strtotime($eRegister['closedAt'].' + 1 DAY'));

		$to = date('Y-m', strtotime($selectedMonth.'-01 - 1 MONTH'));

		if($financialYear or $from > $to) {
			return ['from' => NULL, 'to' => NULL, 'financialYear' => $financialYear];
		}

		return ['from' => $from, 'to' => $to, 'financialYear' => FALSE];

	}

	/**
	 * Le mois $month (AAAA-MM) du cahier se valide-t-il ? Seul un mois fini se valide (décidé le 2026-12-08), et son
	 * dernier jour n'est fini que le lendemain : une vente du soir ne tombe jamais dans un jour déjà validé. Un mois
	 * que la date validée couvre déjà n'a plus rien à valider.
	 */
	public static function isMonthClosable(Register $eRegister, string $month): bool {

		$date = date('Y-m-d', strtotime('last day of '.$month));

		return (
			$date < \Clock::date() and
			($eRegister['closedAt'] === NULL or $date > $eRegister['closedAt'])
		);

	}

	/**
	 * Le jour à partir duquel le mois $month (AAAA-MM) du cahier se validera, NULL quand il est déjà fini ou validé :
	 * le lendemain de son dernier jour, par la règle de `isMonthClosable()`.
	 */
	public static function getMonthClosableFrom(Register $eRegister, string $month): ?string {

		$date = date('Y-m-d', strtotime('last day of '.$month));

		if(
			$date < \Clock::date() or
			($eRegister['closedAt'] !== NULL and $date <= $eRegister['closedAt'])
		) {
			return NULL;
		}

		return date('Y-m-d', strtotime($date.' + 1 DAY'));

	}

	/**
	 * La date jusqu'à laquelle le mois $month (AAAA-MM) du cahier se valide, NULL s'il ne se valide pas
	 * (`isMonthClosable()`) : son dernier jour, que la fin de l'exercice où commence la période ouverte arrête
	 * plus tôt. C'est à cette date que la synthèse de l'exercice attend le cahier, et une saisie fausse de
	 * l'exercice suivant, un passage en négatif par exemple, ne doit pas empêcher de le clore.
	 *
	 * Seule règle de la date de validation : la frise (`isClosable`), le titre du mois et son panneau
	 * (`getClosingDate()`), la fiche d'une opération (`fillOperation()`) et le refus des routes
	 * (`acceptCloseDate()`) la lisent.
	 */
	public static function getMonthCloseDate(Register $eRegister, string $month): ?string {

		if(self::isMonthClosable($eRegister, $month) === FALSE) {
			return NULL;
		}

		$date = date('Y-m-d', strtotime('last day of '.$month));

		if($eRegister['closedAt'] !== NULL) {

			$eFinancialYear = \financialYear\FinancialYearLib::getByDate(date('Y-m-d', strtotime($eRegister['closedAt'].' + 1 DAY')));

			if($eFinancialYear->notEmpty() and $eFinancialYear['endDate'] < $date) {
				return $eFinancialYear['endDate'];
			}

		}

		return $date;

	}

	/**
	 * Une validation au $date est-elle celle que l'écran propose pour son mois (`getMonthCloseDate()`) ? L'écran
	 * n'en propose jamais d'autre : une autre date vient d'un envoi forgé.
	 */
	public static function acceptCloseDate(Register $eRegister, string $date): bool {

		return (self::getMonthCloseDate($eRegister, mb_substr($date, 0, 7)) === $date);

	}

	/**
	 * Jusqu'où la validation proposée par l'écran pour le mois affiché peut aller, NULL s'il n'y a rien à valider ou
	 * qu'aucun mois n'est affiché, en recherche : la date du mois (`getMonthCloseDate()`).
	 *
	 * La page s'en sert pour mesurer ce que cette validation-là enfermerait, le titre du mois et le panneau pour
	 * l'annoncer : les deux disent la même date.
	 */
	public static function getClosingDate(Register $eRegister, ?array $monthData): ?string {

		if($monthData === NULL) {
			return NULL;
		}

		return self::getMonthCloseDate($eRegister, $monthData['month']);

	}

	/**
	 * Une clôture au $closeDate enfermerait-elle une transaction encore en attente ?
	 *
	 * La période close n'accepte plus aucune écriture : le montant de cette transaction manquerait
	 * définitivement au cahier, qui s'écarterait du solde du compte sans plus aucun moyen de le
	 * rattraper. La date de la plus ancienne transaction en attente est préparée par la page.
	 */
	public static function isClosingBlocked(Register $eRegister, ?string $closeDate): bool {

		$waitingDate = $eRegister['transactionWaitingDate'] ?? NULL;

		return (
			$closeDate !== NULL and
			$waitingDate !== NULL and
			$waitingDate <= $closeDate
		);

	}

	/**
	 * Le brouillard que « Importer et valider » validerait, une fois importées les suggestions $cSuggestion : le solde
	 * d'arrivée, le premier passage sous zéro s'il y en a un, et combien de ces suggestions entrent au lendemain de la
	 * clôture déjà faite plutôt qu'à leur date (`Register::getImportDate()`).
	 *
	 * Le geste relit ces soldes en base après l'import (`RegisterLib::checkClose()`) : ce calcul ne sert qu'à ne pas
	 * offrir un bouton que le serveur refuserait. Brouillons et lignes importées se suivent dans l'ordre du cahier
	 * (`compareReverseOrder()`). Une ligne importée n'a pas encore d'identifiant : elle vient après les brouillons de
	 * même rang, dans l'ordre où `SuggestionLib::importCollection()` l'écrit, suivie de sa commission (`cardFee`,
	 * `SuggestionLib::fillCardFee()`). $grouped est `groupByTransaction()` du cahier.
	 *
	 * @return array{balance: float, negative: ?array{date: string, balance: float}, redated: int}
	 */
	public static function getDraftAfterImport(Register $eRegister, \Collection $cCashDraft, \Collection $cSuggestion, bool $grouped): array {

		$lines = [];
		$redated = 0;

		foreach($cCashDraft as $eCash) {
			$lines[] = self::getOrderLine($eCash);
		}

		$position = 0;

		foreach($cSuggestion as $eSuggestion) {

			$date = $eRegister->getImportDate($eSuggestion['date']);

			if($date !== $eSuggestion['date']) {
				$redated++;
			}

			$lines[] = [
				'date' => $date,
				'transaction' => NULL,
				'type' => $eSuggestion['type'],
				'cashflow' => ($eSuggestion['source'] === Cash::BANK_CASHFLOW),
				'rank' => [1, $position++],
				'amount' => ($eSuggestion['type'] === Cash::DEBIT ? -1 : 1) * $eSuggestion['amountIncludingVat'],
			];

			// La ligne de frais s'écrit juste après sa remise, au même jour et sans mouvement bancaire
			if($eSuggestion['cardFee'] !== NULL) {
				$lines[] = [
					'date' => $date,
					'transaction' => NULL,
					'type' => Cash::DEBIT,
					'cashflow' => FALSE,
					'rank' => [1, $position++],
					'amount' => -1 * $eSuggestion['cardFee'],
				];
			}

		}

		usort($lines, fn($line1, $line2) => self::compareReverseOrder($grouped, $line1, $line2));

		$balance = $eRegister['balance'];
		$negative = NULL;

		foreach($lines as $line) {

			$balance = round($balance + $line['amount'], 2);

			if($balance < 0 and $negative === NULL) {
				$negative = ['date' => $line['date'], 'balance' => $balance];
			}

		}

		return [
			'balance' => $balance,
			'negative' => $negative,
			'redated' => $redated,
		];

	}

	/**
	 * Une clôture au $closeDate enfermerait-elle des jours où la caisse a contenu moins que rien ?
	 *
	 * Le solde d'arrivée ne suffit pas à en juger : la caisse peut plonger en cours de période et
	 * remonter avant la date de clôture, qui figerait alors définitivement une saisie manquante ou
	 * fausse. On relit les soldes cumulés que `getByRegister()` porte déjà sur chaque brouillon,
	 * plutôt que de les recalculer ici : l'ordre des opérations d'une même journée y est arrêté, et
	 * c'est aussi celui que la page affiche.
	 */
	public static function isBalanceNegativeUntil(Register $eRegister, string $closeDate): bool {

		$cCashDraft = self::getByRegister($eRegister)[Cash::DRAFT] ?? new \Collection();

		return $cCashDraft
			->find(fn($eCash) => $eCash['date'] <= $closeDate and $eCash['balance'] !== NULL and $eCash['balance'] < 0)
			->notEmpty();

	}

	/**
	 * Borne une lecture des opérations de caisse à celles que la comptabilité reprend : une opération déjà
	 * importée, quel que soit son cahier, ou une opération d'un cahier de statut $status. Une opération validée
	 * d'un cahier désactivé qui n'est pas encore en comptabilité n'y entre plus (décidé le 2026-11-24) : ni
	 * proposée à l'import, ni réclamée à la clôture, ni portée au livre des recettes. Elle reste dans son cahier
	 * avec sa signature, et l'écran du cahier dit combien n'en sont pas reprises (`getNotImportedTotals()`).
	 *
	 * Avec `Register::INACTIVE` et `accountingHash` vide, la même condition rend ce qui reste ainsi hors de la
	 * comptabilité, que la clôture montre sans bloquer (`countWaitingAccountingImport()`).
	 */
	public static function whereForAccounting(CashModel $mCash, string $status = Register::ACTIVE): CashModel {

		$mRegister = new RegisterModel()
			->whereId(new \Sql('m1.register'))
			->whereStatus($status);

		return $mCash->where('(m1.accountingHash IS NOT NULL OR '.$mRegister->existsSql().')');

	}

	/**
	 * Les opérations validées d'un cahier, hors solde initial et ses corrections, qui ne sont pas en comptabilité : leur nombre, la
	 * somme et le nombre des encaissements, ceux des sorties, et le nombre de toutes ses opérations validées. Un cahier
	 * désactivé les garde hors de la comptabilité (`whereForAccounting()`) : la confirmation de la désactivation,
	 * l'écran du cahier et son journal les disent.
	 *
	 * @return array{nCash: int, credit: float, nCredit: int, debit: float, nDebit: int, nValid: int}
	 */
	public static function getNotImportedTotals(Register $eRegister): array {

		$eCash = Cash::model()
			->select([
				'nCash' => new \Sql('COALESCE(SUM(accountingHash IS NULL), 0)', 'int'),
				'credit' => new \Sql('COALESCE(SUM(IF(accountingHash IS NULL AND type = '.Cash::model()->format(Cash::CREDIT).', amountIncludingVat, 0)), 0)', 'float'),
				'nCredit' => new \Sql('COALESCE(SUM(accountingHash IS NULL AND type = '.Cash::model()->format(Cash::CREDIT).'), 0)', 'int'),
				'debit' => new \Sql('COALESCE(SUM(IF(accountingHash IS NULL AND type = '.Cash::model()->format(Cash::DEBIT).', amountIncludingVat, 0)), 0)', 'float'),
				'nDebit' => new \Sql('COALESCE(SUM(accountingHash IS NULL AND type = '.Cash::model()->format(Cash::DEBIT).'), 0)', 'int'),
				'nValid' => new \Sql('COUNT(*)', 'int'),
			])
			->whereRegister($eRegister)
			->whereStatus(Cash::VALID)
			->whereSource('NOT IN', CashSetting::SOURCES_OUTSIDE_ACCOUNTING)
			->get();

		return [
			'nCash' => $eCash['nCash'],
			'credit' => round($eCash['credit'], 2),
			'nCredit' => $eCash['nCredit'],
			'debit' => round($eCash['debit'], 2),
			'nDebit' => $eCash['nDebit'],
			'nValid' => $eCash['nValid'],
		];

	}

	/**
	 * Les opérations validées entre $startDate et $endDate qui attendent encore leur import en
	 * comptabilité, regroupées par cahier, pour les cahiers de statut $status.
	 *
	 * Une opération n'entre en écriture qu'une fois importée depuis la pré-comptabilité, qui pose
	 * alors son `accountingHash` : sans lui, elle reste invisible du livre-journal et de la balance.
	 * Le solde initial et ses corrections en sont exclus, ils ne sont jamais importés (cf. `ResumeLib::filterCash()`). Avec
	 * `Register::INACTIVE`, ce sont les opérations qu'aucun import ne reprendra (`whereForAccounting()`).
	 */
	public static function countWaitingAccountingImport(string $startDate, string $endDate, string $status = Register::ACTIVE): \Collection {

		return self::whereForAccounting(Cash::model(), $status)
			->select([
				'register' => [
					'id', 'color',
					'paymentMethod' => fn($e) => \payment\MethodLib::ask($e['paymentMethod'], \structure\Structure::getConnected()),
				],
				'operations' => new \Sql('COUNT(*)', 'int'),
				'firstDate' => new \Sql('MIN(date)', 'string'),
			])
			->whereStatus(Cash::VALID)
			->whereSource('NOT IN', CashSetting::SOURCES_OUTSIDE_ACCOUNTING)
			->whereDate('>=', $startDate)
			->whereDate('<=', $endDate)
			->where('m1.accountingHash IS NULL')
			->group('register')
			->getCollection();

	}

	/** Le brouillard de la période, regroupé par cahier : une archive de caisse refuse une période qui en porte. */
	public static function countDraft(string $startDate, string $endDate): \Collection {

		return Cash::model()
			->select([
				'register' => [
					'id', 'color',
					'paymentMethod' => fn($e) => \payment\MethodLib::ask($e['paymentMethod'], \structure\Structure::getConnected()),
				],
				'operations' => new \Sql('COUNT(*)', 'int'),
				'firstDate' => new \Sql('MIN(date)', 'string'),
			])
			->whereStatus(Cash::DRAFT)
			->whereDate('>=', $startDate)
			->whereDate('<=', $endDate)
			->group('register')
			->getCollection();

	}

	public static function getByRegister(Register $eRegister, ?int $page = NULL, \Search $search = new \Search()): \Collection {

		$number = ($page === NULL) ? NULL : 200;
		$position = ($page === NULL) ? NULL : $page * $number;

		if($search->get('source')) {
			Cash::model()->whereSource('IN', CashSetting::SEARCH_SOURCES[$search->get('source')]);
		}

		if($search->get('accountNumber')) {

			Cash::model()->whereSource('IN', array_merge(CashSetting::SOURCE_ACCOUNTS, CashSetting::SOURCE_PRIVATE_ACCOUNTS));

			switch($search->get('accountNumber')) {

				case 'with' :
					Cash::model()->whereAccountNumber('!=', NULL);
					break;

				case 'without' :
					Cash::model()->whereAccountNumber(NULL);
					break;

			}

		}

		$select = Cash::getSelection();
		$select['payment'] = ['method' => ['fqn', 'name']];
		$select['transaction'] = [
			'source', 'type', 'status', 'reconciliation', 'partner', 'externalId', 'date', 'disputeStatus',
			// Comme la fiche de l'opération (`fillOperation()`) : seules les lignes vivantes jugent l'annulation
			'cCash' => new CashModel()
				->select(['id', 'status'])
				->whereStatus('!=', Cash::DELETED)
				->delegateCollection('transaction')
		];

		$ccCash = Cash::model()
			->select($select + [
				'cSaleMarket' => \selling\Sale::model()
					->select(\selling\SaleElement::getSelection())
					->whereStructure(\structure\Structure::getConnected())
					->whereProfile(\selling\Sale::SALE_MARKET)
					->wherePriceIncludingVat('>=', CashSetting::AMOUNT_THRESHOLD)
					->delegateCollection('marketParent', propertyParent: 'sale')
			])
			->option('count')
			->whereRegister($eRegister)
			->whereDate('LIKE', $search->get('month').'-%', if: $search->get('month'))
			->whereType($search->get('type'), if: $search->get('type'))
			->whereStatus('!=', Cash::DELETED)
			->sort(self::getOrder($eRegister))
			->getCollection($position, $number, index: ['status', NULL]);

		if($ccCash->offsetExists(Cash::DRAFT)) {

			$balance = $eRegister['balance'];
			$balanceNegative = FALSE;

			if($search->get('month')) {

				$balance += Cash::model()
					->whereRegister($eRegister)
					->whereStatus(Cash::DRAFT)
					->whereDate('<', $search->get('month').'-01')
					->getValue(new \Sql('SUM(IF(type = \''.\cash\Cash::DEBIT.'\', -1, 1) * amountIncludingVat)', 'float'));

			}

			foreach($ccCash[Cash::DRAFT]->reverse() as $eCash) {

				$balance += $eCash->getSignedAmountIncludingVat();
				$balance = round($balance, 2);

				if($balance < 0) {
					$balanceNegative = TRUE;
				}

				$eCash['balance'] = $balance;
				$eCash['balanceNegative'] = $balanceNegative;

			}

		}

		return $ccCash;

	}

	/**
	 * Le brouillard que `validateUntilDate()` validerait jusqu'au $date : tout brouillon du cahier daté
	 * jusqu'à cette date, mois antérieurs compris, du plus récent au plus ancien comme l'écran l'affiche.
	 * Chaque opération porte le solde que sa validation lui donnerait, cumulé depuis le solde validé du
	 * cahier dans l'ordre où la validation les prend (`getReverseOrder()`).
	 *
	 * La vue mensuelle ne charge que le brouillard du mois affiché, alors que la validation de sa fin de
	 * mois emporte aussi celui des mois d'avant : ce que la carte annonce se lit donc ici.
	 */
	public static function getDraftByRegisterUntil(Register $eRegister, string $date): \Collection {

		$cCash = Cash::model()
			->select(['id', 'date', 'type', 'amountIncludingVat', 'transaction', 'cashflow'])
			->whereRegister($eRegister)
			->whereDate('<=', $date)
			->whereStatus(Cash::DRAFT)
			->sort(self::getReverseOrder($eRegister))
			->getCollection();

		$balance = $eRegister['balance'];

		foreach($cCash as $eCash) {
			$balance = round($balance + $eCash->getSignedAmountIncludingVat(), 2);
			$eCash['balance'] = $balance;
		}

		return $cCash->reverse(preserveKeys: TRUE);

	}

	/**
	 * Ce que montre la page d'une opération (`/@/cahier-de-caisse/operation/{id}`) au-delà de sa sélection : la
	 * transaction et ses autres lignes, le mouvement bancaire, le droit de lire la vente ou la facture, et pour un
	 * brouillon le solde que la ligne porte dans le brouillard, calculé comme la liste du cahier.
	 *
	 * Le droit de lire la vente ou la facture liée (`documentReadable`) se juge comme sa propre page (`canRead()`) et
	 * comme la liste (`fillDocumentReadable()`) : sans lui, la ligne « Opération » la nomme sans lien.
	 */
	public static function fillOperation(Cash $eCash): void {

		Cash::model()
			->select([
				'payment' => ['method' => ['fqn', 'name']],
				'cashflow' => ['date', 'amount', 'type'],
				'transaction' => [
					'register', 'payment', 'source', 'type', 'status', 'reconciliation', 'partner', 'externalId', 'date', 'disputeStatus', 'createdAt',
					// Une annulation laisse ses lignes supprimées sur la transaction : rapprochée de nouveau, elle ne se juge que
					// sur les lignes vivantes, comme le Lib qui annule (`TransactionLib::cancelReconciliation()`)
					'cCash' => new CashModel()
						->select(['id', 'status'])
						->whereStatus('!=', Cash::DELETED)
						->delegateCollection('transaction')
				],
			])
			->get($eCash);

		// Plusieurs transactions qui paient ensemble une vente de caisse : la fiche les nomme toutes, et leurs lignes
		// au cahier sont celles d'un même paiement
		$eCash['cTransactionGroup'] = ($eCash['transaction']->notEmpty() and $eCash['transaction']['reconciliation'] === Transaction::GROUP) ?
			TransactionLib::getPaying($eCash['transaction']) :
			new \Collection();

		$eCash['cCashLinked'] = $eCash['transaction']->empty() ?
			new \Collection() :
			Cash::model()
				->select(Cash::getSelection() + [
					'transaction' => ['source', 'type', 'partner', 'date', 'disputeStatus']
				])
				->whereTransaction('IN', $eCash['cTransactionGroup'], if: $eCash['cTransactionGroup']->notEmpty())
				->whereTransaction($eCash['transaction'], if: $eCash['cTransactionGroup']->empty())
				->whereId('!=', $eCash['id'])
				->whereStatus('!=', Cash::DELETED)
				->sort(['id' => SORT_ASC])
				->getCollection();

		if($eCash['sale']->notEmpty()) {

			// Relue par la sélection de `/vente/{id}` : le droit se juge sur ce que juge cette page, boutique partagée comprise
			$eCash['documentReadable'] = \selling\SaleLib::getById($eCash['sale']['id'])->canRead();

		} else {
			$eCash['documentReadable'] = ($eCash['invoice']->notEmpty() and $eCash['invoice']->canRead());
		}

		$eCash['balanceNegative'] = FALSE;
		$eCash['closeDate'] = NULL;

		if($eCash['status'] === Cash::DRAFT) {

			$eCash['balance'] = NULL;

			foreach(self::getDraftByRegisterUntil($eCash['register'], $eCash['date'])->reverse() as $eCashDraft) {

				$eCash['balanceNegative'] = ($eCash['balanceNegative'] or $eCashDraft['balance'] < 0);

				if($eCashDraft->is($eCash)) {
					$eCash['balance'] = $eCashDraft['balance'];
					break;
				}

			}

			// La fiche propose la validation du mois de l'opération
			$eCash['closeDate'] = self::getMonthCloseDate($eCash['register'], mb_substr($eCash['date'], 0, 7));

		}

	}

	/**
	 * L'historique de la page d'une opération, du plus récent au plus ancien. Aucune table ne le tient : chaque
	 * étape se lit là où elle a laissé sa trace, l'import en comptabilité dans ses écritures, la validation dans le
	 * journal de sécurisation, l'entrée au cahier dans la ligne elle-même. Le rapprochement bancaire et celui de la
	 * vente n'ont pas de date propre : ils se disent sans date. L'auteur d'une étape ne se lit qu'avec `$withAuthor`,
	 * que la page pose pour qui gère la comptabilité, comme l'historique d'un justificatif.
	 */
	public static function getEvents(Cash $eCash, bool $withAuthor): array {

		$events = [];

		if($eCash['accountingHash'] !== NULL) {

			// La première écriture du groupe date l'import, et c'est tout ce que l'historique en dit
			$eOperation = \journal\Operation::model()
				->select(['createdAt'] + ($withAuthor ? ['createdBy' => ['firstName', 'lastName']] : []))
				->whereHash($eCash['accountingHash'])
				->sort(['id' => SORT_ASC])
				->get();

			$events[] = [
				'type' => 'accounting',
				'at' => $eOperation->empty() ? NULL : $eOperation['createdAt'],
				'by' => ($eOperation->empty() or $withAuthor === FALSE) ? new \user\User() : $eOperation['createdBy'],
			];

		}

		if($eCash['status'] === Cash::VALID) {

			$eLog = \securing\LogLib::getByRegisterClosing($eCash['register'], $eCash['date'], $eCash['createdAt'], $withAuthor);

			$events[] = [
				'type' => 'validated',
				'at' => $eLog->empty() ? NULL : $eLog['doneAt'],
				'by' => ($eLog->empty() or $withAuthor === FALSE) ? new \user\User() : $eLog['doneBy'],
				'to' => $eLog->empty() ? NULL : $eLog['data']['to'],
			];

		}

		if($eCash['cashflow']->notEmpty()) {
			$events[] = ['type' => 'cashflow', 'at' => NULL, 'by' => new \user\User(), 'cashflow' => $eCash['cashflow']['id'], 'date' => $eCash['cashflow']['date']];
		}

		if(
			$eCash['transaction']->notEmpty() and
			$eCash['transaction']['status'] === Transaction::RECONCILED and
			($eCash['sale']->notEmpty() or $eCash['invoice']->notEmpty())
		) {
			$events[] = ['type' => 'reconciled', 'at' => NULL, 'by' => new \user\User()];
		}

		$events[] = [
			'type' => $eCash['transaction']->notEmpty() ? 'imported' : 'created',
			'at' => $eCash['createdAt'],
			'by' => new \user\User(),
		];

		return $events;

	}

	/**
	 * Combien de ces brouillons sont datés avant le mois de $date : ceux que la validation de ce mois
	 * emporte sans que l'écran du mois les montre.
	 */
	public static function countDraftBeforeMonth(\Collection $cCashDraft, string $date): int {

		$monthStart = mb_substr($date, 0, 7).'-01';

		return $cCashDraft
			->find(fn($eCash) => $eCash['date'] < $monthStart)
			->count();

	}

	/**
	 * Le passage sous zéro qui retient la validation au $closeDate (`CashUi::getClosingState()`) : le premier brouillon
	 * du brouillard que la clôture validerait (`fillDraftUntilClose()`) dont le solde passe sous zéro (`eCash`, vide s'il
	 * n'y en a pas), et `negative` vrai dès que ce brouillard ou son solde d'arrivée passe sous zéro. Le solde d'arrivée
	 * ne dit rien du chemin parcouru : une caisse remontée avant la date figerait quand même des jours où elle a contenu
	 * moins que rien. Rien sur un cahier où le négatif ne retient pas la validation (`Register::isBalanceNegativeBlocking()`).
	 *
	 * Quand le panneau offre « Importer et valider » (`importAndCloseOffered`), rien non plus : la validation porte alors
	 * sur le brouillard d'après l'import (`importDraft`), où une vente encore à importer peut remonter la caisse avant le
	 * jour où le brouillard seul passe sous zéro. Le négatif de ce brouillard-là est celui que le panneau et la tuile
	 * disent « après l'import », et le geste relit les soldes en base après l'import (`RegisterLib::checkClose()`).
	 *
	 * @return array{negative: bool, eCash: Cash}
	 */
	public static function getClosingNegative(Register $eRegister, string $closeDate): array {

		if(
			$eRegister['importAndCloseOffered'] or
			$eRegister->isBalanceNegativeBlocking($closeDate) === FALSE
		) {
			return ['negative' => FALSE, 'eCash' => new Cash()];
		}

		$cCashDraft = $eRegister['cCashDraftUntilClose'];

		// Le solde théorique porté par la dernière opération que la clôture validerait ; à défaut, celui du cahier
		$balance = $cCashDraft->notEmpty() ? $cCashDraft->first()['balance'] : $eRegister['balance'];

		// La collection va du plus récent au plus ancien : le premier passage en négatif, celui qu'il faut corriger,
		// se trouve sur la collection retournée
		$eCash = $cCashDraft
			->reverse()
			->find(fn($eCash) => $eCash['balance'] !== NULL and $eCash['balance'] < 0, limit: 1, default: new Cash());

		return [
			'negative' => ($eCash->notEmpty() or $balance < 0),
			'eCash' => $eCash,
		];

	}

	/**
	 * Le nombre que la tuile « À valider » donne : le brouillard que la clôture validerait (`fillDraftUntilClose()`).
	 * NULL quand ce brouillard est vide et que la période attend encore des opérations à traiter, à importer ou à
	 * rattacher : « Aucune opération » contredirait ce qui va y entrer.
	 */
	public static function getClosingDrafts(Register $eRegister): ?int {

		$drafts = $eRegister['cCashDraftUntilClose']->count();

		$pending = $eRegister['todoUntilClose'] + $eRegister['suggestionsUntilClose'] + $eRegister['cashflowsWithoutCashUntilClose'];

		return ($drafts === 0 and $pending > 0) ? NULL : $drafts;

	}

	/**
	 * La validation au $closeDate n'emporterait-elle rien ? Le brouillard est vide jusqu'à cette date, et la période
	 * n'attend rien : ni transaction à traiter, ni opération à importer, ni versement à rattacher (`getClosingDrafts()`),
	 * ni transaction en attente, ni acompte à régler, ni solde négatif, ni écart avec le compte, ni clôture d'exercice. Elle
	 * n'avancerait que la date validée : le cahier ne la propose pas (décidé le 2026-12-07), comme le tableau de bord ne compte
	 * pas en retard un cahier sans brouillard (`DashboardLib::isLate()`).
	 *
	 * Un mois qui porte des opérations (`monthOperations`, le compte du mois affiché) n'est jamais vide de ce point de
	 * vue (demandé le 2026-12-19) : la date validée s'y arrête avant son dernier jour, toutes ses lignes validées, quand
	 * la validation libre, retirée le 2026-12-08, avait validé jusqu'à une ligne en laissant `closedAt` à sa veille
	 * (`validateInternal()`). Sans la validation de sa fin, la frise ne le coche pas, et rien d'autre n'y mène. Tant que
	 * l'import du partenaire n'atteint pas $closeDate, le serveur la refuserait (`RegisterLib::checkClose()`) : elle ne
	 * se propose pas.
	 */
	public static function isClosingEmpty(Register $eRegister, ?string $closeDate): bool {

		if($closeDate === NULL) {
			return FALSE;
		}

		$gap = $eRegister['stripeGap'];

		return (
			($eRegister['monthOperations'] === 0 or self::isImportBehindAt($eRegister, $closeDate)) and
			$eRegister['closingDrafts'] === 0 and
			$eRegister['closingBlocked'] === FALSE and
			($eRegister['eDepositAwaited'] ?? new \selling\Invoice())->empty() and
			$eRegister['closingNegative']['negative'] === FALSE and
			($gap === NULL or abs($gap['gap']) < CashSetting::STRIPE_GAP_TOLERANCE) and
			self::isAwaitedByFinancialYear($eRegister) === FALSE
		);

	}

	/**
	 * L'import du partenaire manque-t-il pour valider au $date ? Même règle que `RegisterLib::isImportBehind()`, lue sur
	 * `importBehindFrom` que la page prépare (`RegisterLib::getImportBehindFrom()`).
	 */
	public static function isImportBehindAt(Register $eRegister, string $date): bool {

		return ($eRegister['importBehindFrom'] !== NULL and $date >= $eRegister['importBehindFrom']);

	}

	/**
	 * Un exercice fini et encore ouvert attend-il la validation de ce cahier ? Sa clôture refuse un cahier qui a des
	 * opérations et n'est pas validé jusqu'à sa fin (`RegisterLib::getNotClosedUntil()`), même sans brouillard : une
	 * période vide reste alors à valider, sans quoi rien ne mènerait le cahier à cette date.
	 */
	public static function isAwaitedByFinancialYear(Register $eRegister): bool {

		$today = \Clock::date();

		return $eRegister['cFinancialYearOpen']->contains(fn($eFinancialYear) => (
			$eFinancialYear['endDate'] < $today and
			($eRegister['closedAt'] === NULL or $eFinancialYear['endDate'] > $eRegister['closedAt'])
		));

	}

	/**
	 * Pose sur le cahier le brouillard que la clôture au $closeDate validerait (`cCashDraftUntilClose`), que la
	 * carte compte et solde, et combien en sont datés avant le mois de la clôture (`draftsBeforeMonth`).
	 *
	 * La vue mensuelle ne charge que le mois affiché, alors que la validation de sa fin de mois emporte aussi le
	 * brouillard des mois d'avant (`validateUntilDate()`). En flux, le brouillard chargé est celui du cahier entier.
	 */
	public static function fillDraftUntilClose(Register $eRegister, \Collection $ccCash, bool $flow, ?string $closeDate): void {

		$eRegister['draftsBeforeMonth'] = 0;

		if($closeDate === NULL) {
			$eRegister['cCashDraftUntilClose'] = new \Collection();
		} else if($flow) {
			$eRegister['cCashDraftUntilClose'] = $ccCash->offsetExists(Cash::DRAFT) ?
				$ccCash[Cash::DRAFT]->find(fn($eCash) => $eCash['date'] <= $closeDate) :
				new \Collection();
		} else {
			$eRegister['cCashDraftUntilClose'] = self::getDraftByRegisterUntil($eRegister, $closeDate);
			$eRegister['draftsBeforeMonth'] = self::countDraftBeforeMonth($eRegister['cCashDraftUntilClose'], $closeDate);
		}

	}

	/**
	 * Sur un cahier Stripe ou SumUp, une vente et sa ligne de frais partagent la même transaction : les
	 * trier ensemble évite de les présenter en deux blocs séparés, ce que l'ordre par id produit dès que
	 * les ventes préexistent aux frais — le cas de tout cahier repris au moment de sa liaison.
	 *
	 * La comparaison porte sur l'identifiant du moyen de règlement, présent sur un simple
	 * RegisterElement : requireStripe() exigerait un fqn que Cash::getSelection() ne résout pas.
	 */
	public static function groupByTransaction(Register $eRegister): bool {

		$eStructure = \structure\Structure::getConnected();

		foreach([\payment\MethodLib::ONLINE_CARD, \payment\MethodLib::SUMUP_CARD] as $fqn) {

			$eMethod = \payment\MethodLib::getByFqn($eStructure, $fqn);

			if($eMethod->notEmpty() and $eRegister['paymentMethod']->is($eMethod)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	private static function getOrder(Register $eRegister): array {

		$order = [
			'status' => new \Sql('FIELD(status, "'.Cash::DRAFT.'", "'.Cash::VALID.'")'),
			'position' => SORT_DESC,
			'date' => SORT_DESC,
		];

		$grouped = self::groupByTransaction($eRegister);

		if($grouped) {
			$order['transaction'] = SORT_DESC;
		}

		$order['type'] = new \Sql('FIELD(type, "'.Cash::DEBIT.'", "'.Cash::CREDIT.'")');

		// Un versement retient ses frais avant de verser : son mouvement bancaire sort après eux
		if($grouped) {
			$order['cashflow'] = new \Sql('cashflow IS NULL');
		}

		$order['id'] = SORT_DESC;

		return $order;

	}

	/**
	 * Exact miroir de getOrder() : c'est lui qui fixe l'ordre des positions à la validation, et le
	 * solde courant affiché se calcule en parcourant l'affichage à l'envers. Les deux doivent rester
	 * symétriques, sans quoi le cahier validé ne ressemblerait pas à ce qui a été présenté.
	 */
	private static function getReverseOrder(Register $eRegister): array {

		$order = [
			'status' => new \Sql('FIELD(status, "'.Cash::VALID.'", "'.Cash::DRAFT.'")'),
			'position' => SORT_ASC,
			'date' => SORT_ASC,
		];

		$grouped = self::groupByTransaction($eRegister);

		if($grouped) {
			$order['transaction'] = SORT_ASC;
		}

		$order['type'] = new \Sql('FIELD(type, "'.Cash::CREDIT.'", "'.Cash::DEBIT.'")');

		if($grouped) {
			$order['cashflow'] = new \Sql('cashflow IS NOT NULL');
		}

		$order['id'] = SORT_ASC;

		return $order;

	}

	/**
	 * `getReverseOrder()` sur des lignes qui ne sont pas encore en base : date, transaction si $grouped (sans
	 * transaction d'abord, comme MySQL range NULL), entrées avant sorties, sans mouvement bancaire d'abord si
	 * $grouped, puis `rank`, l'identifiant d'un brouillon [0, id] ou le rang d'écriture d'une ligne à venir [1, n].
	 * Une modification de l'un se reporte sur l'autre.
	 *
	 * @param array{date: string, transaction: ?int, type: string, cashflow: bool, rank: array{int, int}} $line1
	 */
	public static function compareReverseOrder(bool $grouped, array $line1, array $line2): int {

		$key = fn(array $line) => [
			$line['date'],
			$grouped ? ($line['transaction'] === NULL ? [0, 0] : [1, $line['transaction']]) : [0, 0],
			$line['type'] === Cash::CREDIT ? 0 : 1,
			$grouped ? (int)$line['cashflow'] : 0,
			$line['rank'],
		];

		return $key($line1) <=> $key($line2);

	}

	/**
	 * Une ligne du cahier comme `compareReverseOrder()` la range, avec son mouvement signé.
	 *
	 * @return array{date: string, transaction: ?int, type: string, cashflow: bool, rank: array{int, int}, amount: float}
	 */
	public static function getOrderLine(Cash $eCash): array {

		return [
			'date' => $eCash['date'],
			'transaction' => $eCash['transaction']->empty() ? NULL : $eCash['transaction']['id'],
			'type' => $eCash['type'],
			'cashflow' => $eCash['cashflow']->notEmpty(),
			'rank' => [0, $eCash['id']],
			'amount' => $eCash->getSignedAmountIncludingVat(),
		];

	}

	public static function create(Cash $e): void {

		$e->expects([
			'register',
			'type', 'source', 'date'
		]);

		$e['associate'] ??= new \thirdParty\ThirdParty();
		$e['settlesTransaction'] ??= FALSE;

		$eRegister = $e['register'];

		Register::model()
			->select(Register::getSelection())
			->get($eRegister);

		// Un versement repéré en banque entre sans transaction : c'est le même mouvement, constaté
		// depuis l'autre bord quand la synchronisation ne l'a pas rapporté, et il porte son
		// mouvement bancaire pour preuve. Sans lui, le cahier resterait décalé du compte sans
		// aucun recours — rien ne peut plus être écrit dans une période close.
		// La légitimité du mouvement est vérifiée par `SuggestionLib::import()`, seule à connaître
		// le libellé qui désigne un versement du compte.
		$eCashflow = ($e['source'] === Cash::BANK_CASHFLOW) ? ($e['cashflow'] ?? new \bank\Cashflow()) : new \bank\Cashflow();

		// La régularisation entre pour la même raison, quand le versement bancaire lui-même manque :
		// c'est le dernier recours d'un cahier dont l'écart n'a plus aucune explication à sa portée, et
		// sans elle il ne pourrait plus jamais être clôturé, n'acceptant ni saisie libre ni écart de
		// caisse, réservé aux espèces. Elle emprunte la saisie manuelle ordinaire (`Cash::OTHER`), qui
		// porte déjà le compte, la TVA et le libellé qu'une écriture comptable demande.
		// L'ouverture est donc conditionnelle, et c'est ce qui la distingue d'une saisie libre :
		// `RegisterLib::loadRegularization()` ne dit oui que sur un cahier en écart dont plus aucun
		// geste du produit ne peut rendre compte. Elle est relue ici, au dernier rempart, plutôt que
		// reçue de l'appelant — et seulement dans ce cas de figure, qui est rare : l'import, qui écrit
		// l'essentiel de ce cahier, porte toujours une transaction et sort avant.
		if(
			$e['source'] !== Cash::INITIAL and
			$eCashflow->empty() and
			$eRegister->isFedByPartner() and
			($e['transaction'] ?? new Transaction())->empty()
		) {

			// L'écart affiché peut venir d'une ligne que l'import n'a pas encore écrite, celle d'une facture dont l'acompte vient
			// d'être réglé. Écrite ici, elle change l'écart : le montant saisi la compterait une seconde fois
			if(
				$e['source'] === Cash::OTHER and
				$eRegister->isLinked()
			) {

				// Les fails sont coupés : une ligne que l'import n'écrit pas reste dans l'écart, et cette saisie est là pour elle.
				// Son échec se lirait dans le FailWatch de la page, qui refuserait une saisie déjà enregistrée
				\Fail::disable();

				try {
					$imported = TransactionLib::importReconciledInCash($eRegister);
				} finally {
					\Fail::enable();
				}

				if($imported > 0) {
					throw new \FailAction('cash\Cash::regularizationStale');
				}

			}

			if($e['source'] !== Cash::OTHER or RegisterLib::loadRegularization($eRegister) === NULL) {
				$eStructure = \structure\Structure::getConnected();
				throw new \Exception('Register '.$eRegister['id'].' for structure '.$eStructure['id'].' is fed by a partner and requires a transaction');
			}

		}

		Cash::model()->beginTransaction();

			// Le solde initial, le nombre d'opérations et la date de validation se relisent sous le verrou du cahier, que
			// la validation du brouillard tient aussi (`validateUntilDate()`) : lus avant, ils laisseraient une ligne
			// entrer dans une période qu'une validation concurrente vient de fermer
			if(
				Register::model()->reloadForUpdate($eRegister, ['operations', 'closedAt', 'balance']) === FALSE or
				self::acceptRegisterLocked($e, $eRegister) === FALSE
			) {

				Cash::model()->commit();

				// Une période validée entre l'affichage du formulaire et l'envoi se dit comme la date refusée du formulaire
				if($eRegister->notEmpty() and $e['source'] !== Cash::INITIAL and $eRegister['operations'] > 0) {
					throw new \FailAction('cash\Cash::date.past', [$e, $e['date']]);
				}

				$eStructure = \structure\Structure::getConnected();
				throw new \Exception('Register '.$eRegister['id'].' for structure '.$eStructure['id'].' has no initial balance, already has one or is closed by date');

			}

			// Une saisie qui solde une transaction en attente (« À traiter ») la relit sous verrou avant d'écrire sa ligne :
			// deux envois de la même saisie, que la page a tous deux trouvée en attente, en écriraient sinon deux. Les autres
			// lignes qui portent une transaction naissent d'un rapprochement qui l'a déjà soldée. Le cahier se verrouille avant
			// la transaction, comme sous l'import, qui la relit ensuite (`TransactionLib::reconciliateWithCash()`).
			if($e['settlesTransaction']) {

				if(
					Transaction::model()->reloadForUpdate($e['transaction'], ['status']) === FALSE or
					$e['transaction']['status'] !== Transaction::WAITING
				) {
					Cash::model()->commit();
					throw new \FailAction('cash\Cash::transactionStale');
				}

			}

			// La correction se recalcule sous le verrou du cahier, avant tout le reste : deux envois simultanés liraient
			// sinon le même solde initial, et corrigeraient deux fois le même écart
			if($e['source'] === Cash::INITIAL_CORRECTION) {
				self::prepareInitialCorrection($e);
			}

			// Choisi avec l'associé, un autre de ses comptes courants reste
			if($e['associate']->notEmpty() and $e->isAssociateAccount($e['accountNumber']) === FALSE) {
				$e['accountNumber'] = \account\AccountLib::getOrCreateAssociate($e['associate'], \financialYear\FinancialYearLib::getByDate($e['date']))['class'];
			}

			match($e['source']) {

				Cash::INITIAL => self::createInitial($e),
				Cash::INITIAL_CORRECTION => self::createInitialCorrection($e),
				Cash::BALANCE => self::createBalance($e),
				Cash::PRIVATE => self::createPrivate($e),
				Cash::BANK_MANUAL, Cash::BANK_CASHFLOW, Cash::WALLET => self::createWithoutVat($e),
				Cash::OTHER, Cash::BUY_MANUAL, Cash::SELL_MANUAL, Cash::INVOICING => self::createWithVat($e),
				Cash::SELL_INVOICE, Cash::SELL_SALE => self::createTransaction($e),

			};

			// Propriétés requises
			$e->expects([
				'amountIncludingVat', 'amountExcludingVat',
				'hasVat', 'vat', 'vatRate',
				'type', 'status'
			]);

			// Propriétés requises pour signatures et complétées si besoin
			$e->add([
				'description' => NULL,
				'cashflow' => new \bank\Cashflow(),
				'transaction' => new Transaction(),
				'sale' => new \selling\Sale(),
				'invoice' => new \selling\Invoice(),
				'invoicing' => new \invoicing\Invoicing(),
			]);

			// Ajout de l'opération
			parent::create($e);

			// Une écriture saisie faute de document solde la transaction qu'elle porte, et entraîne
			// avec elle les frais prélevés dessus. Les transactions rapprochées d'un document sont
			// déjà soldées quand leur ligne de caisse arrive ici.
			if($e['transaction']->notEmpty()) {
				TransactionLib::reconciliateWithCash($e['transaction'], $e);
			}

			// Mise à jour de la balance et du nombre de lignes
			// Seuls le solde initial et ses corrections naissent validés, et ils restent refusés sous zéro sur tout cahier
			if($e['status'] === Cash::VALID) {
				self::validateInternal($e, TRUE);
			}

			// Signature de l'opération
			self::sign($e);

			// Les imports passent aussi par ici, ligne à ligne, et chacun se relève une fois pour sa passe :
			// la saisie à la main se relève dans son action, et ici restent les lignes qui déplacent le solde
			// sans venir d'un encaissement, le point de départ du cahier, sa correction et la régularisation.
			$event = match($e['source']) {
				Cash::INITIAL => \securing\LogSetting::EVENT_CASH_INITIAL,
				Cash::INITIAL_CORRECTION => \securing\LogSetting::EVENT_CASH_INITIAL_CORRECTION,
				Cash::BALANCE => \securing\LogSetting::EVENT_CASH_BALANCE,
				default => NULL,
			};

			if($event !== NULL) {
				\securing\LogLib::createByValues($event, $e);
			}

			if($e->acceptProof()) {
				\proof\MatchLib::push(\structure\Structure::getConnected());
			}

		Cash::model()->commit();

	}

	private static function createInitial(Cash $e): void {

		$e->expects(['amountIncludingVat']);

		$e['amountExcludingVat'] = NULL;
		$e['hasVat'] = NULL;
		$e['vat'] = NULL;
		$e['vatRate'] = NULL;
		$e['description'] = NULL;
		$e['status'] = Cash::VALID;

	}

	/**
	 * La première opération est nécessairement le solde initial, et une autre ne se place jamais avant la dernière
	 * opération validée. Jugé sur le cahier relu sous verrou.
	 */
	private static function acceptRegisterLocked(Cash $e, Register $eRegister): bool {

		if($e['source'] === Cash::INITIAL) {
			return ($eRegister['operations'] === 0);
		}

		return (
			$eRegister['operations'] > 0 and
			$eRegister->isClosedByDate($e['date']) === FALSE
		);

	}

	/**
	 * L'écart de caisse que le comptage `$expected` constate au jour de la ligne, recalculé sous le verrou du cahier
	 * depuis son solde et son brouillard, comme la correction du solde initial (`prepareInitialCorrection()`) : la page
	 * l'a calculé avant, et deux envois du même comptage écriraient sinon deux fois le même écart. Le second, qui
	 * attend le premier, ne trouve plus d'écart et n'écrit rien. Rend FALSE dans ce cas.
	 */
	public static function correctBalance(Cash $e, float $expected): bool {

		$e->expects(['register', 'date']);

		Cash::model()->beginTransaction();

			if(Register::model()->reloadForUpdate($e['register'], ['balance']) === FALSE) {
				Cash::model()->commit();
				throw new \NotExistsAction('Register #'.$e['register']['id']);
			}

			$draft = Cash::model()
				->whereRegister($e['register'])
				->whereStatus(Cash::DRAFT)
				->whereDate('<=', $e['date'])
				->getValue(new \Sql('COALESCE(SUM(IF(type = '.Cash::model()->format(Cash::DEBIT).', -1, 1) * amountIncludingVat), 0)', 'float'));

			$gap = round($expected - ($e['register']['balance'] + $draft), 2);

			if($gap === 0.0) {
				Cash::model()->commit();
				return FALSE;
			}

			$e['source'] = Cash::BALANCE;
			$e['type'] = ($gap < 0.0) ? Cash::DEBIT : Cash::CREDIT;
			$e['amountIncludingVat'] = abs($gap);

			self::create($e);

		Cash::model()->commit();

		return TRUE;

	}

	/**
	 * Le sens et le montant de la correction se tirent du solde initial réel (`expected`), relu contre le solde initial
	 * et les corrections déjà validées, sous le verrou du cahier, que `validateInternal()` lit ensuite. Les mêmes refus
	 * que la page, qui les a déjà dits à l'utilisateur : ici, ils ne lèvent que sur un envoi qu'un autre a devancé.
	 */
	private static function prepareInitialCorrection(Cash $e): void {

		$e->expects(['expected']);

		$eRegister = RegisterLib::lock($e['register']);
		$e['register'] = $eRegister;

		if($eRegister->acceptUpdateInitial(self::countInitialCorrections($eRegister, lock: TRUE)) === FALSE) {
			throw new \NotExpectedAction('Register '.$eRegister['id'].' does not accept an initial correction');
		}

		$dates = RegisterLib::getInitialCorrectionDates($eRegister, lock: TRUE);

		if(
			$e['date'] < $dates['min'] or
			($dates['max'] !== NULL and $e['date'] > $dates['max'])
		) {
			throw new \NotExpectedAction('Initial correction of register '.$eRegister['id'].' is out of its dates');
		}

		$correction = self::getInitialCorrection($eRegister, $e['expected'], lock: TRUE);

		if($correction === NULL) {
			throw new \NotExpectedAction('Initial correction of register '.$eRegister['id'].' is refused');
		}

		$e['type'] = ($correction > 0) ? Cash::CREDIT : Cash::DEBIT;
		$e['amountIncludingVat'] = abs($correction);

	}

	/**
	 * L'écart entre le solde initial réel et celui du cahier, corrections comprises, ou NULL quand il n'y a rien à
	 * corriger, que le solde réel est négatif ou que la correction ferait passer la caisse sous zéro.
	 */
	public static function getInitialCorrection(Register $eRegister, ?float $expected, bool $lock = FALSE): ?float {

		if($expected === NULL or $expected < 0.0) {
			return NULL;
		}

		$correction = round($expected - self::getInitialAmount($eRegister, $lock), 2);

		if(
			$correction === 0.0 or
			round($eRegister['balance'] + $correction, 2) < 0.0
		) {
			return NULL;
		}

		return $correction;

	}

	private static function createInitialCorrection(Cash $e): void {

		$e->expects(['amountIncludingVat', 'description']);

		$e['amountExcludingVat'] = NULL;
		$e['hasVat'] = NULL;
		$e['vat'] = NULL;
		$e['vatRate'] = NULL;
		$e['accountNumber'] = NULL;

		// Seule écriture qui valide le cahier hors d'une fin de mois (décidé le 2026-12-08) : la correction naît validée
		// à sa date, et ce n'est pas un geste de validation
		$e['status'] = Cash::VALID;

	}

	private static function createBalance(Cash $e): void {

		$e->expects(['amountIncludingVat']);

		$e['amountExcludingVat'] = NULL;
		$e['hasVat'] = NULL;
		$e['vat'] = NULL;
		$e['vatRate'] = NULL;
		$e['status'] = Cash::DRAFT;

		if($e['register']['hasAccounts']) {

			$e['accountNumber'] = match($e['type']) {
				Cash::DEBIT => \account\AccountSetting::CHARGES_OTHER_CLASS,
				Cash::CREDIT => \account\AccountSetting::PRODUCT_OTHER_CLASS,
			};

		}

	}

	private static function createPrivate(Cash $e): void {

		self::createWithoutVat($e);

		if($e->getPrivateAccountByDate() === (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS) {
			$e['accountNumber'] = \account\AccountSetting::OWNER_S_ACCOUNT_CLASS;
		}

	}

	private static function createWithoutVat(Cash $e): void {

		$e->expects(['amountIncludingVat']);

		$e['amountExcludingVat'] = NULL;
		$e['hasVat'] = NULL;
		$e['vat'] = NULL;
		$e['vatRate'] = NULL;
		$e['status'] = Cash::DRAFT;

	}

	private static function createWithVat(Cash $e): void {

		$e['status'] = Cash::DRAFT;

		if($e->requireVat() === FALSE) {
			$e['amountExcludingVat'] = $e['amountIncludingVat'];
			$e['hasVat'] = FALSE;
			$e['vat'] = 0.0;
			$e['vatRate'] = 0.0;
		} else {
			$e['hasVat'] = TRUE;
		}

	}

	private static function createTransaction(Cash $e): void {

		$e['status'] = Cash::DRAFT;

	}

	/**
	 * Valide tout le brouillard du cahier daté jusqu'au $date et rend le nombre d'opérations validées.
	 */
	public static function validateUntilDate(Register $eRegister, string $date): int {

		// Le cahier se relit en entier, la question tenant à sa méthode de paiement, que les appelants ne chargent pas tous
		$isBalanceNegativeBlocking = RegisterLib::getById($eRegister['id'])->isBalanceNegativeBlocking($date);

		$nCash = 0;
		$cashSkipped = [];

		while(TRUE) {

			// Chaque validation est indépendante. Le solde du cahier s'écrit en valeur absolue (`validateInternal()`) : il
			// se relit sous le verrou du cahier, en première lecture, que tiennent aussi la saisie d'une ligne et la
			// correction du solde initial (`create()`). La ligne se relit ensuite sous son propre verrou, que tient la
			// suppression d'un brouillon : supprimée ou validée par un autre geste depuis, elle est passée, et la boucle
			// l'écarte, l'instantané d'une transaction appelante pouvant la rendre encore en brouillon
			Cash::model()->beginTransaction();

				$eRegisterLocked = RegisterLib::lock($eRegister);

				$eCash = Cash::model()
					->select(Cash::getSelection())
					->whereRegister($eRegister)
					->whereDate('<=', $date)
					->whereStatus(Cash::DRAFT)
					->whereId('NOT IN', $cashSkipped, if: $cashSkipped !== [])
					->sort(self::getReverseOrder($eRegister))
					->get();

				if($eCash->empty()) {
					Cash::model()->commit();
					return $nCash;
				}

				if(
					Cash::model()->reloadForUpdate($eCash, ['status', 'type', 'amountIncludingVat', 'date']) === FALSE or
					$eCash['status'] !== Cash::DRAFT or
					$eCash['date'] > $date
				) {
					$cashSkipped[] = $eCash['id'];
					Cash::model()->commit();
					continue;
				}

				$eCash['register'] = $eRegisterLocked;
				$eCash['status'] = Cash::VALID;

				self::validateInternal($eCash, $isBalanceNegativeBlocking);
				self::update($eCash, ['status']);

				$nCash++;

			Cash::model()->commit();

		}

	}

	/**
	 * Écrit le solde et la position de la ligne, que getSignatureData() signe : la ligne se signe après,
	 * sans quoi le dernier maillon de sa chaîne porterait les valeurs du brouillard.
	 */
	private static function validateInternal(Cash $e, bool $isBalanceNegativeBlocking): void {

		$eRegister = $e['register'];

		$additional = match($e['type']) {
			Cash::CREDIT => $e['amountIncludingVat'],
			Cash::DEBIT => -1 * $e['amountIncludingVat']
		};

		// Le solde se signe tel que la ligne le porte, et la base le range en decimal(10, 2) : un cumul en float
		// (0,1 + 0,2) signerait un résidu que la ligne relue ne porte plus
		$eRegister['balance'] = round($eRegister['balance'] + $additional, 2);
		$eRegister['closedAt'] = date('Y-m-d', strtotime($e['date'].' - 1 DAY'));
		$eRegister['operations']++;

		if($isBalanceNegativeBlocking and $eRegister['balance'] < 0) {
			throw new \Exception('Balance is negative');
		}

		Register::model()
			->select('balance', 'closedAt', 'operations')
			->update($eRegister);

		$e['balance'] = $eRegister['balance'];
		$e['position'] = $eRegister['operations'];

		Cash::model()
			->select('balance', 'position')
			->update($e);

		if($e['cashflow']->notEmpty()) {
			\bank\ReconciliationLib::updateByCash($e);
		}

	}

	public static function update(Cash $e, array $properties): void {

		Cash::model()->beginTransaction();

			if(in_array('cashflow', $properties, TRUE)) {

				// Un cashflow a été sélectionné pour rapprocher l'opération : bascule automatiquement en BANK_CASHFLOW
				if($e['cashflow']->notEmpty()) {

					$eCashflow = \bank\CashflowLib::getById($e['cashflow']['id'])->validate('acceptReconciliate');

					SuggestionLib::associateExisting($e, $eCashflow);

				} else {
					self::reconcile($e, new \bank\Cashflow());
				}

				$properties = array_diff($properties, ['cashflow']);

			}

			if(in_array('associate', $properties, TRUE)) {

				$accountNumberStored = Cash::model()
					->select('accountNumber')
					->whereId($e)
					->getValue('accountNumber');

				// La liste ouvre l'associé d'un apport quel que soit l'exercice (`getPropertiesUpdate()`) : son compte courant
				// ne se crée que dans le plan d'un exercice en société. Choisi avec lui, un autre de ses comptes reste
				if(
					$e['associate']->notEmpty() and
					$e->requireAssociateAccount() and
					$e->isAssociateAccount($e['accountNumber'], isStored: $e['accountNumber'] === $accountNumberStored) === FALSE
				) {
					$e['accountNumber'] = \account\AccountLib::getOrCreateAssociate($e['associate'], \financialYear\FinancialYearLib::getByDate($e['date']))['class'];
				}

				$properties = array_diff($properties, ['associate']);

			}

			// Un apport ou un retrait qui change de date prend le compte de son nouvel exercice, comme à la création
			// (`createPrivate()`) : celui de l'exploitant, ou aucun sur un cahier sans numéros, où l'export le déduit.
			// À la même date, un numéro enregistré reste, et seul celui de l'exploitant qui manque se complète.
			// Au plan des associations, il garde le compte de fonds propres que la structure a choisi
			if(
				in_array($e['source'], CashSetting::SOURCE_PRIVATE_ACCOUNTS, TRUE) and
				$e['status'] === Cash::DRAFT and
				$e->acceptAssociationFunds() === FALSE
			) {

				$eCashStored = Cash::model()
					->select(['date', 'accountNumber'])
					->whereId($e)
					->get();

				$hasNewDate = ($e['date'] !== $eCashStored['date']);

				if(
					($hasNewDate or $eCashStored['accountNumber'] === NULL) and
					$e->getPrivateAccountByDate() === (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS
				) {
					$e['accountNumber'] = (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS;
					$properties[] = 'accountNumber';
				} else if($hasNewDate === FALSE and $e->requireAssociateAccount() === FALSE) {
					$e['accountNumber'] = $eCashStored['accountNumber']; // Le formulaire ne montre pas ce numéro et n'en envoie aucun
				} else if($e['register']['hasAccounts'] === FALSE) {
					$e['accountNumber'] = NULL;
					$properties[] = 'accountNumber';
				}

				$properties = array_values(array_unique($properties));

			}

			if(in_array('proofStatus', $properties, TRUE)) {

				self::prepareProofReason($e);
				$properties = array_values(array_unique([...$properties, 'proofReason', 'proofReasonText']));

			}

			if($properties !== []) {
				parent::update($e, $properties);
			}

			if(in_array('proofStatus', $properties, TRUE) and $e['proofStatus'] === Cash::NOT_REQUIRED) {
				\proof\SuggestionLib::deleteByCash($e, \proof\Suggestion::PROPOSED);
			}

			// Le libellé porte la référence que les propositions de justificatifs comparent (R-V2a-6)
			if(array_intersect($properties, ['date', 'amountIncludingVat', 'type', 'proofStatus', 'description']) !== []) {
				\proof\MatchLib::push(\structure\Structure::getConnected());
			}

			// Signature de l'opération
			self::sign($e);

		Cash::model()->commit();

	}

	public static function updateProofStatus(Cash $e): void {

		self::prepareProofReason($e);

		Cash::model()
			->select('proofStatus', 'proofReason', 'proofReasonText')
			->update($e);

	}

	public static function unmarkWithoutProof(Cash $e): void {

		$e['isWithoutProof'] = FALSE;

		Cash::model()
			->select('isWithoutProof')
			->update($e);

	}

	private static function prepareProofReason(Cash $e): void {

		if($e['proofStatus'] !== Cash::MISSING) {
			$e['proofReason'] = NULL;
		}

		if($e['proofReason'] !== Cash::OTHER) {
			$e['proofReasonText'] = NULL;
		}

	}

	public static function setImported(Cash $e, string $hash): void {

		Cash::model()->update($e, ['accountingHash' => $hash]);

	}

	/**
	 * Le montant des opérations qu'un cahier actif a importées sous ce hash, une entrée en positif, ou NULL si aucun
	 * ne l'a écrit. Les cahiers sont ceux dont `RegisterLib::getHoldersForEntries()` reconnaît les écritures : actifs,
	 * tenant un compte. Le hash d'un cahier désactivé ne compte pas, le cahier ne tenant plus son compte.
	 */
	public static function getImportedAmount(string $hash): ?float {

		$cCash = Cash::model()
			->select(['type', 'amountIncludingVat', 'register' => ['status', 'hasAccounts', 'accountNumber']])
			->whereAccountingHash($hash)
			->whereStatus(Cash::VALID)
			->getCollection()
			->find(fn(Cash $eCash) => (
				$eCash['register']['status'] === Register::ACTIVE and
				$eCash['register']['hasAccounts'] and
				$eCash['register']['accountNumber'] !== NULL
			));

		if($cCash->empty()) {
			return NULL;
		}

		return round($cCash->reduce(fn(Cash $eCash, float $amount) => $amount + ($eCash['type'] === Cash::CREDIT ? $eCash['amountIncludingVat'] : -$eCash['amountIncludingVat']), 0.0), 2);

	}

	/**
	 * Retire des lignes de caisse les numéros de compte que `$classesKept` ne contient pas, à la
	 * réinitialisation de la comptabilité (`ResetLib::reset()`) : le plan qui les portait est effacé.
	 * Écriture de masse en tableau : le numéro de compte d'une ligne n'entre pas dans sa signature
	 * (`getSignatureData()`), et le geste ne change rien d'autre à la ligne.
	 */
	public static function removeAccountNumbers(array $classesKept): void {

		Cash::model()
			->whereAccountNumber('NOT IN', $classesKept)
			->update(['accountNumber' => NULL]);

	}

	public static function deleteWaiting(Register $e): void {

		$cCash = Cash::model()
			->select(Cash::getSelection())
			->whereStatus(Cash::DRAFT)
			->whereRegister($e)
			->getCollection();

		foreach($cCash as $eCash) {
			self::delete($eCash, acceptSiblings: FALSE);
		}


	}

	/**
	 * Les lignes d'une même pièce ou d'un même règlement partent ensemble ou pas du tout : une ligne qu'`acceptDelete()`
	 * refuse seule ne part pas avec une voisine qui l'accepte. Le geste de la personne, depuis la page ou l'API, a jugé la
	 * ligne désignée ; ses voisines, relues sous verrou par `lockDraft()`, sont jugées ici. La désactivation du cahier
	 * (`deleteWaiting()`) emporte tous ses brouillons, sans les juger un à un.
	 */
	public static function delete(Cash $e, bool $acceptSiblings = TRUE): void {

		Cash::model()->beginTransaction();

			$cCash = self::lockDraft(self::getImpactedCashes($e));

			// Les lignes d'un groupe sont toutes du même cahier, et un brouillon après `lockDraft()` : seule leur date les
			// sépare, celle d'un règlement de facture électronique pouvant changer d'une ligne à l'autre. Un groupe que
			// `acceptDelete()` refuse en entier vient d'un appelant qui ne le juge pas, comme l'annulation d'un rapprochement
			$cCashRefused = $cCash->find(fn($eCash) => $eCash->acceptDelete() === FALSE);

			if(
				$acceptSiblings and
				$cCashRefused->notEmpty() and
				$cCashRefused->count() < $cCash->count()
			) {
				// Rien n'est écrit, et un rollBack() annulerait aussi la transaction de l'appelant
				Cash::model()->commit();
				Cash::fail('deleteSiblingClosed');
				return;
			}

			foreach($cCash as $eCash) {

				self::markAsDeleted($eCash);

				self::restoreLinked($eCash);
				\bank\ReconciliationLib::deleteOneByCash($eCash);

			}

		Cash::model()->commit();

	}

	public static function deleteByRegister(Register $eRegister): void {

		Cash::model()->beginTransaction();

			$cCash = Cash::model()
				->select(Cash::getSelection())
				->whereRegister($eRegister)
				->getCollection();

			// RegisterLib::delete() l'a refusé avant : une ligne validée ici, hors du solde initial, est une faute. La
			// garde passe avant toute écriture, un rollBack() annulant aussi la transaction de l'appelant
			$cCashValidated = $cCash->find(fn($eCash) => $eCash['status'] === Cash::VALID and $eCash['source'] !== Cash::INITIAL);

			if($cCashValidated->notEmpty()) {
				Cash::model()->commit();
				throw new \Exception('Cash #'.$cCashValidated->first()['id'].' is validated and cannot be deleted with its register');
			}

			if($cCash->notEmpty()) {

				self::restoreByCollection($cCash);

				foreach($cCash as $eCash) {
					self::markAsDeleted($eCash);
				}

			}

		Cash::model()->commit();
	}

	public static function transferCustomer(\selling\Sale $e, \selling\Customer $eCustomer): void {

		Cash::model()
			->whereSale($e)
			->update(['customer' => $eCustomer]);

	}

	/**
	 * La fusion de deux fiches reporte les opérations de la fiche absorbée, validées comprises : celles d'une facture,
	 * et celles sans vente ni facture, comme un litige Stripe. Le client n'entre pas dans `getSignatureData()` : les
	 * opérations signées gardent leur signature.
	 *
	 * La mise à jour porte sur le client et non sur des identifiants lus avant : dans la transaction de la fusion, une
	 * lecture simple suit un instantané pris plus tôt et manquerait une opération créée depuis, que la mise à jour voit.
	 * `customer` n'ayant pas d'index, elle verrouille tout le cahier jusqu'à la fin de la fusion : un import ou une
	 * validation attend ce commit, une lecture non. `lockDraft()` relit par clé primaire des lignes que la suppression
	 * connaît déjà, alors que la fusion doit atteindre toute opération de la fiche absorbée, même créée depuis.
	 */
	public static function updateCustomer(\selling\Customer $eCustomerFrom, \selling\Customer $eCustomerTo): void {

		Cash::model()
			->whereCustomer($eCustomerFrom)
			->update(['customer' => $eCustomerTo]);

	}

	/**
	 * Un solde initial ne se supprime pas tant que son cahier existe (`Cash::acceptDelete()`, réservé au brouillard) :
	 * une ligne supprimée est celle d'un cahier effacé, que `RegisterLib::delete()` garde avec son id de cahier, et dont
	 * l'id a pu être rendu à un autre cahier.
	 */
	public static function getInitialByRegister(Register $eRegister): Cash {

		return Cash::model()
			->select(Cash::getSelection())
			->whereRegister($eRegister)
			->whereSource(Cash::INITIAL)
			->whereStatus('!=', Cash::DELETED)
			->get();

	}

	/** Le solde initial du cahier, corrections validées comprises : celui que le cahier tient pour son point de départ. */
	public static function getInitialAmount(Register $eRegister, bool $lock = FALSE): float {

		$mCash = self::applyInitial(Cash::model())
			->whereRegister($eRegister);

		if($lock) {
			$mCash->option('for-update');
		}

		return round($mCash->getValue(self::getSignedSum()), 2);

	}

	private static function applyInitial(CashModel $mCash): CashModel {

		return $mCash
			->whereSource('IN', [Cash::INITIAL, Cash::INITIAL_CORRECTION])
			->whereStatus(Cash::VALID);

	}

	/** Ce que les lignes lues laissent dans la caisse, les sorties en moins. */
	public static function getSignedSum(): \Sql {

		return new \Sql('COALESCE(SUM(IF(type = '.Cash::model()->format(Cash::CREDIT).', amountIncludingVat, -amountIncludingVat)), 0)', 'float');

	}

	public static function countInitialCorrections(Register $eRegister, bool $lock = FALSE): int {

		$mCash = Cash::model()
			->whereRegister($eRegister)
			->whereSource(Cash::INITIAL_CORRECTION)
			->whereStatus(Cash::VALID);

		if($lock) {
			$mCash->option('for-update');
		}

		return $mCash->count();

	}

	/**
	 * Le droit de lire la vente ou la facture de chaque ligne de la liste (`documentReadable`), jugé comme à la page
	 * de l'opération (`fillOperation()`) : sur la vente relue avec ce que lit `Sale::canRead()`, boutique partagée
	 * comprise, en une requête pour toute la liste.
	 */
	public static function fillDocumentReadable(\Collection $ccCash): void {

		$saleIds = [];

		foreach($ccCash as $cCash) {
			foreach($cCash as $eCash) {
				if($eCash['sale']->notEmpty()) {
					$saleIds[] = $eCash['sale']['id'];
				}
			}
		}

		$cSale = \selling\SaleLib::getByIds($saleIds, ['id', 'structure', 'shopShared', 'shop' => ['structure', 'shared']], index: 'id');

		foreach($ccCash as $cCash) {
			foreach($cCash as $eCash) {

				if($eCash['sale']->notEmpty()) {
					$eCash['documentReadable'] = ($cSale->offsetExists($eCash['sale']['id']) and $cSale[$eCash['sale']['id']]->canRead());
				} else {
					$eCash['documentReadable'] = ($eCash['invoice']->notEmpty() and $eCash['invoice']->canRead());
				}

			}
		}

	}

	/**
	 * Le solde initial que chaque correction affichée a établi, en suivant les corrections dans l'ordre du cahier
	 * (`initialCorrected`). Aucune requête quand aucune correction n'est affichée.
	 */
	public static function fillInitialCorrected(Register $eRegister, \Collection $ccCash): void {

		if($ccCash->contains(fn(\Collection $cCash) => $cCash->contains(fn(Cash $eCash) => $eCash['source'] === Cash::INITIAL_CORRECTION)) === FALSE) {
			return;
		}

		$cCashInitial = Cash::model()
			->select(['id', 'type', 'amountIncludingVat'])
			->whereRegister($eRegister)
			->whereSource('IN', [Cash::INITIAL, Cash::INITIAL_CORRECTION])
			->whereStatus(Cash::VALID)
			->sort(['position' => SORT_ASC])
			->getCollection();

		$amount = 0.0;
		$amounts = [];

		foreach($cCashInitial as $eCashInitial) {

			$amount += match($eCashInitial['type']) {
				Cash::CREDIT => $eCashInitial['amountIncludingVat'],
				Cash::DEBIT => -1 * $eCashInitial['amountIncludingVat'],
			};

			$amounts[$eCashInitial['id']] = round($amount, 2);

		}

		foreach($ccCash as $cCash) {

			foreach($cCash as $eCash) {

				if($eCash['source'] === Cash::INITIAL_CORRECTION) {
					$eCash['initialCorrected'] = $amounts[$eCash['id']];
				}

			}

		}

	}

	public static function getLastValidDate(Register $eRegister): ?string {

		return Cash::model()
			->whereRegister($eRegister)
			->whereStatus(Cash::VALID)
			->whereSource('!=', Cash::INITIAL)
			->getValue(new \Sql('MAX(date)'));

	}

	/**
	 * Le solde de chaque cahier à une date passée, indexé par cahier.
	 *
	 * `Register.balance` porte le solde d'aujourd'hui, jamais celui d'une date révolue. Une clôture
	 * d'exercice se faisant plusieurs mois après sa fin, avec des opérations déjà saisies sur
	 * l'exercice suivant, les deux diffèrent presque toujours : mesuré sur un cahier réel, 525,23 €
	 * de solde courant pour 114,20 € au 31 décembre de l'exercice à clôturer.
	 *
	 * Chaque ligne porte le solde qui suit son écriture : le solde à une date se lit donc sur la
	 * dernière ligne qui la précède, sans rien resommer. L'ordre est celui du cahier, `position`,
	 * qui suit la date et départage deux écritures du même jour.
	 */
	public static function getBalanceUntil(\Collection $cRegister, string $date): array {

		$balances = [];

		foreach($cRegister as $eRegister) {

			$eCash = Cash::model()
				->select(['balance'])
				->whereRegister($eRegister)
				->whereStatus(Cash::VALID)
				->whereDate('<=', $date)
				->sort(['position' => SORT_DESC])
				->get();

			// Un cahier ouvert après la date n'avait pas de solde : zéro, et non son solde du jour.
			$balances[$eRegister['id']] = $eCash->notEmpty() ? (float)$eCash['balance'] : 0.0;

		}

		return $balances;

	}

	/**
	 * Le mouvement du brouillard de chaque cahier jusqu'à une date, signé et indexé par cahier.
	 *
	 * Une ligne du brouillard n'a pas de solde, il n'est calculé qu'à la validation : le mouvement
	 * se resomme donc, là où `getBalanceUntil()` le lit sur la dernière ligne validée.
	 */
	public static function getDraftUntil(\Collection $cRegister, string $date): array {

		$drafts = [];

		foreach($cRegister as $eRegister) {

			$drafts[$eRegister['id']] = (float)Cash::model()
				->whereRegister($eRegister)
				->whereStatus(Cash::DRAFT)
				->whereDate('<=', $date)
				->getValue(new \Sql('IFNULL(SUM(IF(type = "'.Cash::DEBIT.'", -1, 1) * amountIncludingVat), 0)', 'float'));

		}

		return $drafts;

	}

	private static function markAsDeleted(Cash $e): void {

		// Le statut se pose sur l'élément : la trace signée de la suppression le porte
		$e['status'] = Cash::DELETED;

		$affected = Cash::model()->update($e, $e->extracts(['status']));

		if($affected > 0) {

			$ePayment = $e['payment'];

			if($ePayment->notEmpty()) {
				\payment\PaymentLib::unlock($ePayment);
			}

			self::signDeleted($e);

			\proof\CashLib::deleteByCash($e);

		}

	}

	/**
	 * Les lignes sœurs, lues en brouillon, se relisent sous verrou par leur clé primaire, dans la transaction de la
	 * suppression : la lecture verrouillante prend leur dernière version, et une ligne qu'une validation concurrente a
	 * passée validée depuis reste au cahier, où son solde la compte déjà. Par la clé primaire et non par l'index de la
	 * vente ou de la cagnotte, que la cagnotte n'a pas : le verrou ne tient que ces lignes, et non tout le cahier. Elles
	 * se rendent dans leur version verrouillée, que signe la trace de la suppression.
	 */
	private static function lockDraft(\Collection $cCash): \Collection {

		if($cCash->empty()) {
			return $cCash;
		}

		return Cash::model()
			->select(Cash::getSelection())
			->whereId('IN', $cCash)
			->whereStatus(Cash::DRAFT)
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection();

	}

	private static function getImpactedCashes(Cash $eCash): \Collection {

		// Une transaction Stripe donne plusieurs lignes (vente et frais) : elles se suppriment ensemble
		if($eCash->offsetExists('transaction') and $eCash['transaction']->notEmpty()) {

			return Cash::model()
				->select(Cash::getSelection())
				->whereStatus(Cash::DRAFT)
				->whereTransaction($eCash['transaction'])
				->whereRegister($eCash['register'])
				->getCollection();

		}

		switch($eCash['source']) {

			case Cash::SELL_INVOICE :
				return Cash::model()
					->select(Cash::getSelection())
					->whereStatus(Cash::DRAFT)
					->whereInvoice($eCash['invoice'])
					->whereRegister($eCash['register'])
					->getCollection();

			case Cash::SELL_SALE :
				return Cash::model()
					->select(Cash::getSelection())
					->whereStatus(Cash::DRAFT)
					->whereSale($eCash['sale'])
					->whereRegister($eCash['register'])
					->getCollection();

			case Cash::WALLET :
				return Cash::model()
					->select(Cash::getSelection())
					->whereStatus(Cash::DRAFT)
					->whereWallet($eCash['wallet'])
					->whereRegister($eCash['register'])
					->getCollection();

			// Le règlement et non la facture, comme l'annonce la confirmation (`CashUi::getDelete()`)
			case Cash::INVOICING :

				// Chercher les lignes d'un règlement vide rendrait tous les brouillons du cahier qui n'en portent pas
				if($eCash['payment']->empty()) {
					return new \Collection([$eCash]);
				}

				return Cash::model()
					->select(Cash::getSelection())
					->whereStatus(Cash::DRAFT)
					->wherePayment($eCash['payment'])
					->whereRegister($eCash['register'])
					->getCollection();

			default:
				return new \Collection([$eCash]);

		}

	}

	private static function restoreByCollection(\Collection $cCash): void {

		foreach($cCash as $eCash) {
			if($eCash['source'] === Cash::BANK_CASHFLOW) {
				\bank\ReconciliationLib::detachAllForCash($eCash);
			}
		}

		$cPayment = \selling\HistoryLib::getPaymentsWithInvoice(\payment\Payment::model()
			->whereStructure(\structure\Structure::getConnected())
			->whereCash('IN', $cCash));

		\payment\Payment::model()
			->whereStructure(\structure\Structure::getConnected())
			->whereCash('IN', $cCash)
			->update([
				'cash' => new Cash(),
				'register' => new Register(),
				'cashStatus' => \payment\Payment::WAITING
			]);

		\selling\HistoryLib::createByPayments($cPayment, 'invoice-cash-unreconciled');

	}

	/**
	 * Le mode du règlement de cagnotte que porte la ligne, à défaut celui du cahier : une ligne écrite avant qu'elle
	 * porte son règlement n'a que lui.
	 */
	private static function getWalletMethod(Cash $eCash): \payment\Method {

		if($eCash['payment']->notEmpty()) {

			$ePayment = \payment\Payment::model()
				->select(['method'])
				->whereStructure(\structure\Structure::getConnected())
				->whereId($eCash['payment'])
				->get();

			if($ePayment->notEmpty()) {
				return $ePayment['method'];
			}

		}

		return $eCash['register']['paymentMethod'];

	}

	private static function restoreLinked(Cash $eCash): void {

			// Une transaction soldée à la main n'a ni règlement ni document derrière elle : sans
			// cette remise en attente, elle ne réapparaîtrait nulle part une fois sa ligne supprimée
			if($eCash->offsetExists('transaction') and $eCash['transaction']->notEmpty()) {
				TransactionLib::restore($eCash['transaction']);
			}

			switch($eCash['source']) {

				case Cash::BANK_CASHFLOW :
					\bank\ReconciliationLib::detachAllForCash($eCash);
					break;

				case Cash::SELL_INVOICE :
				case Cash::SELL_SALE :
				case Cash::INVOICING :
					$cPayment = \selling\HistoryLib::getPaymentsWithInvoice(\payment\Payment::model()
						->whereStructure(\structure\Structure::getConnected())
						->whereCash($eCash));
					\payment\Payment::model()
						->whereStructure(\structure\Structure::getConnected())
						->whereCash($eCash)
						->update([
							'cash' => new Cash(),
							'register' => new Register(),
							'cashStatus' => \payment\Payment::WAITING
						]);
					\selling\HistoryLib::createByPayments($cPayment, 'invoice-cash-unreconciled');
					break;

				case Cash::WALLET :
					// Le mode est celui du règlement que porte la ligne, et non ceux que le cahier reçoit ce jour :
					// la cagnotte peut avoir été rechargée par un autre mode, qu'un autre cahier tient
					$eMethodWallet = self::getWalletMethod($eCash);
					// Seuls les règlements que la ligne tenait ont une ligne à écrire : l'écriture de masse
					// remet aussi en attente ceux qu'aucune ligne n'avait rattachés. Celui d'une ligne sœur validée
					// reste au cahier avec elle
					$cPayment = \selling\HistoryLib::getPaymentsWithInvoice(\payment\Payment::model()
						->whereStructure(\structure\Structure::getConnected())
						->whereWallet($eCash['wallet'])
						->whereMethod($eMethodWallet)
						->whereCash($eCash));
					\payment\Payment::model()
						->whereStructure(\structure\Structure::getConnected())
						->whereWallet($eCash['wallet'])
						->whereMethod($eMethodWallet)
						->or(
							fn() => $this->whereCash($eCash),
							fn() => $this->whereCash(NULL),
						)
						->update([
							'cash' => new Cash(),
							'register' => new Register(),
							'cashStatus' => \payment\Payment::WAITING
						]);
					\selling\HistoryLib::createByPayments($cPayment, 'invoice-cash-unreconciled');
					break;
			}
	}

	public static function moveAccount(\Collection $cCash, string $class): void {

		if($cCash->empty()) {
			return;
		}

		// Écriture de masse en tableau : un élément passé à update() ajouterait AND id = <id>
		Cash::model()
			->whereId('IN', $cCash->getIds())
			->update(['accountNumber' => $class]);

	}

	/**
	 * Détache la ligne de son opération bancaire. Ni suggestion de justificatif ni rapprochement automatique,
	 * seul le lien change.
	 */
	public static function detachCashflow(Cash $eCash): void {
		self::reconcile($eCash, new \bank\Cashflow());
	}

	/**
	 * Détache les brouillons dont l'opération bancaire n'existe plus : un compte bancaire a pu se supprimer avec des
	 * opérations importées au cahier. Ils redeviennent des versements saisis à la main, que la structure complète, supprime ou
	 * rapproche de l'opération si elle l'importe de nouveau.
	 *
	 * Une ligne validée ne change pas : la méthode rend le nombre de celles qui sont dans ce cas. Leur reprise se fait
	 * structure par structure (`migration/2026-12-28-caisse-versements-valides-sans-operation.md`).
	 */
	public static function detachCashflowMissing(): int {

		foreach(self::getCashflowMissing(Cash::DRAFT) as $eCash) {
			self::detachCashflowManual($eCash);
		}

		return self::getCashflowMissing(Cash::VALID)->count();

	}

	/** Les lignes de ce statut qui citent une opération bancaire qui n'existe plus, verrouillées quand `$lock` est vrai. */
	public static function getCashflowMissing(string $status, bool $lock = FALSE): \Collection {

		if($lock) {
			Cash::model()->option('for-update');
		}

		return Cash::model()
			->select(['id', 'register', 'date', 'status', 'type', 'amountIncludingVat', 'accountingHash'])
			->whereCashflow('!=', NULL)
			->whereStatus($status)
			->where('NOT '.\bank\Cashflow::model()->whereId(new \Sql('m1.cashflow'))->existsSql())
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/** Détache une ligne de son opération bancaire et en fait un versement saisi à la main. */
	public static function detachCashflowManual(Cash $eCash): void {
		self::reconcile($eCash, new \bank\Cashflow(), sourceDetached: Cash::BANK_MANUAL);
	}

	/**
	 * Le seul chemin qui change l'opération bancaire d'une ligne existante, une opération vide l'en détachant.
	 * Le lien est signé, donc la ligne est re-signée. Sur une ligne validée, le changement se journalise avec
	 * l'opération et la source d'avant (BOI-TVA-DECLA-30-10-30, § 100).
	 *
	 * Tout se lit sur la ligne relue sous verrou dans la transaction, jamais sur l'élément de l'appelant : il a
	 * pu être lu avant qu'un autre geste ne valide ou ne rapproche la ligne, et la signature reprendrait alors
	 * son statut d'avant, ou le second rapprochement écraserait le premier.
	 *
	 * Une ligne détachée garde sa source, sauf quand `$sourceDetached` la donne.
	 */
	public static function reconcile(Cash $eCash, \bank\Cashflow $eCashflow, ?string $sourceDetached = NULL): void {

		Cash::model()->beginTransaction();

			$eCashLocked = Cash::model()
				->select(Cash::model()->getProperties())
				->whereId($eCash)
				->getForUpdate();

			// Les deux sorties qui suivent n'ont encore rien écrit : un rollBack() annulerait aussi la transaction de l'appelant
			if($eCashLocked['cashflow']->is($eCashflow)) {
				Cash::model()->commit();
				return;
			}

			if($eCashflow->notEmpty() and $eCashLocked->acceptReconcile() === FALSE) {
				Cash::model()->commit();
				throw new \Exception('Cash #'.$eCash['id'].' is not eligible for reconciliation');
			}

			$cashflowBefore = $eCashLocked['cashflow'];
			$sourceBefore = $eCashLocked['source'];

			$eCashLocked['cashflow'] = $eCashflow;

			// Une ligne rapprochée reproduit désormais le mouvement de la banque
			if($eCashflow->notEmpty()) {
				$eCashLocked['source'] = Cash::BANK_CASHFLOW;
			} else if($sourceDetached !== NULL) {
				$eCashLocked['source'] = $sourceDetached;
			}

			Cash::model()
				->select(['cashflow', 'source'])
				->update($eCashLocked);

			$eCash['cashflow'] = $eCashLocked['cashflow'];
			$eCash['source'] = $eCashLocked['source'];

			// Une ligne supprimée garde la forme de sa trace d'effacement
			if($eCashLocked['status'] === Cash::DELETED) {
				self::signDeleted($eCashLocked);
			} else {
				self::sign($eCashLocked);
			}

			if($eCashLocked['status'] === Cash::VALID) {

				\securing\LogLib::createByValues(\securing\LogSetting::EVENT_CASH_CASHFLOW, [
					'cash' => $eCash,
					'before' => $cashflowBefore,
					'after' => $eCashflow,
					'sourceBefore' => $sourceBefore,
					'sourceAfter' => $eCashLocked['source'],
				]);

			}

		Cash::model()->commit();

	}

	public static function getSignatureData(Cash $eCash): array {

		$data = [
			'position' => $eCash['position'],
			'register' => $eCash['register']['id'],
			'balance' => $eCash['balance'],
			'amountIncludingVat' => $eCash['amountIncludingVat'],
			'amountExcludingVat' => $eCash['amountExcludingVat'],
			'vat' => $eCash['vat'],
			'vatRate' => $eCash['vatRate'],
			'type' => $eCash['type'],
			'date' => $eCash['date'],
			'description' => $eCash['description'],
			'status' => $eCash['status'],
			'source' => $eCash['source'],
			'cashflow' => $eCash['cashflow']->empty() ? NULL : $eCash['cashflow']['id'],
			'sale' => $eCash['sale']->empty() ? NULL : $eCash['sale']['id'],
			'invoice' => $eCash['invoice']->empty() ? NULL : $eCash['invoice']['id'],
		];

		// Absente quand la case est décochée : les lignes signées avant elle, toutes décochées, gardent leur signature
		if($eCash['vatAutoLiquidation']) {
			$data['vatAutoLiquidation'] = TRUE;
		}

		return $data;

	}

	public static function sign(Cash $eCash): void {

		\securing\SignatureLib::sign(\structure\Structure::getConnected(), \securing\Signature::CASH, $eCash['id'], self::getSignatureData($eCash));

	}

	/**
	 * La trace signée d'une ligne supprimée : ce que la ligne signait, statut `DELETED` compris, et son id.
	 * L'id n'entre que dans cette forme, `getSignatureData()` ne pouvant le gagner sans changer la signature de
	 * toutes les lignes déjà signées. Sous le HMAC, il dit quelle ligne a été supprimée, ce que la colonne
	 * `reference` du maillon, en clair, ne garantit pas (CGI, art. 286, I, 3° bis).
	 */
	public static function getDeletedSignatureData(Cash $eCash): array {

		return ['id' => $eCash['id']] + self::getSignatureData($eCash);

	}

	public static function signDeleted(Cash $eCash): void {

		\securing\SignatureLib::sign(\structure\Structure::getConnected(), \securing\Signature::CASH, $eCash['id'], self::getDeletedSignatureData($eCash));

	}

	public static function controlSignatures(\structure\Structure $eStructure): void {

		\structure\StructureLib::connectDatabase($eStructure);

		$cCash = Cash::model()
			->select(Cash::getSelection())
			->recordset()
			->sort(['id' => SORT_ASC])
			->getCollection();

		$counter = 0;

		foreach($cCash as $eCash) {

			echo "\r".(++$counter).' verified';

			$eSignature = \securing\Signature::model()
				->select(\securing\Signature::getSelection())
				->whereSource(\securing\Signature::CASH)
				->whereReference($eCash['id'])
				->sort([
					'id' => SORT_DESC
				])
				->get();

			if($eSignature->empty()) {
				echo "\r".'* Cash '.$eCash['id'].': No signature'."\n";
				continue;
			}

			// Le dernier maillon d'une ligne supprimée signe sa suppression (`signDeleted()`). Jusqu'au 18/10/2026, cette
			// trace ne portait aucune donnée : ces maillons sont signés et ne se réécrivent pas, donc les deux formes
			// coexistent. Une donnée vide ne vient que de l'ancienne trace, toute autre forme portant au moins l'id
			if($eCash['status'] === Cash::DELETED) {
				$eSignature['data'] = serialize($eSignature['data'] === serialize([]) ? [] : self::getDeletedSignatureData($eCash));
			} else {
				$eSignature['data'] = serialize(self::getSignatureData($eCash));
			}

			$hmac = \securing\SignatureLib::getHmac($eSignature);

			if($hmac !== $eSignature['hmac']) {
				echo "\r".'* Cash '.$eCash['id'].': '.$hmac.' expected, '.$eSignature['hmac'].' found'."\n";
			}

		}

		echo "\n";

	}


	/**
	 * Les acomptes réglés hors du cahier (virement, chèque…) avant le premier exercice, dont la finale est émise : sa
	 * reprise solde au 4191 et au 44587 une avance que seuls les à-nouveaux peuvent porter. Clé `avec avance` quand les
	 * à-nouveaux du premier exercice portent un 4191 créditeur, sur la structure entière et non par client, `sans avance`
	 * sinon, suivie de l'état de l'exercice de la finale (getFinancialYearClosing()), de sa tenue et de sa fin
	 * (getFinancialYearKeeping()), et de la tenue de l'exercice suivant (getNextKeeping()).
	 *
	 * @return array<string, int>
	 */
	public static function countDepositsBeforeFirstYear(\structure\Structure $eStructure): array {

		\financialYear\FinancialYearLib::deleteCache($eStructure);

		$eFinancialYearFirst = \financialYear\FinancialYearLib::getFirstFinancialYear();

		if($eFinancialYearFirst->empty()) {
			return [];
		}

		$payments = \selling\Invoice::model()
			->whereStructure($eStructure)
			->where('depositPayment IS NOT NULL')
			->getColumn('depositPayment')
			->getIds();

		if($payments === []) {
			return [];
		}

		$cPayment = \payment\Payment::model()
			->select(['id', 'invoice'])
			->whereId('IN', $payments)
			->whereStatus(\payment\Payment::PAID)
			->where('paidAt < '.\payment\Payment::model()->format($eFinancialYearFirst['startDate']))
			->getCollection();

		$paymentsInRegister = $cPayment->empty() ? [] : Cash::model()
			->wherePayment('IN', $cPayment->getIds())
			->whereStatus('!=', Cash::DELETED)
			->getColumn('payment')
			->getIds();

		$deposits = [];

		foreach($cPayment as $ePayment) {
			if(in_array($ePayment['id'], $paymentsInRegister, TRUE) === FALSE) {
				$deposits[$ePayment['invoice']['id']] = TRUE;
			}
		}

		if($deposits === []) {
			return [];
		}

		$finals = [];

		foreach(\selling\Invoice::model()->select(['date', 'deposits'])->whereStructure($eStructure)->where('JSON_LENGTH(deposits) > 0')->getCollection() as $eInvoiceFinal) {
			foreach($eInvoiceFinal['deposits'] as $deposit) {
				if(isset($deposits[(int)$deposit])) {
					$closing = self::getFinancialYearClosing($eInvoiceFinal['date']).', '.self::getFinancialYearKeeping($eInvoiceFinal['date']).', exercice suivant '.self::getNextKeeping($eInvoiceFinal['date']);
					$finals[$closing] = ($finals[$closing] ?? 0) + 1;
				}
			}
		}

		if($finals === []) {
			return [];
		}

		$advance = (float)\journal\Operation::model()
			->whereFinancialYear($eFinancialYearFirst)
			->whereIsOpening(TRUE)
			->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%')
			->getValue(new \Sql('SUM(IF(type = "'.\journal\Operation::CREDIT.'", amount, -amount))', 'float'));

		$counts = [];

		foreach($finals as $closing => $number) {
			$counts[(($advance > 0.0) ? 'avec avance' : 'sans avance').', '.$closing] = $number;
		}

		return $counts;

	}

	/**
	 * Où en est l'exercice d'une date au regard de la clôture : `clos`, `ouvert, fin avant le 31/12` (une clôture
	 * possible en décembre), `ouvert, fin au 31/12 ou après`, ou `hors exercice`.
	 */
	public static function getFinancialYearClosing(string $date): string {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, new \Collection());

		if($eFinancialYear->empty()) {
			return 'hors exercice';
		} else if($eFinancialYear['status'] === \financialYear\FinancialYear::CLOSE) {
			return 'clos';
		} else if($eFinancialYear['endDate'] < \Clock::year().'-12-31') {
			return 'ouvert, fin avant le 31/12';
		} else {
			return 'ouvert, fin au 31/12 ou après';
		}

	}

	/**
	 * La tenue de l'exercice d'une date et sa fin, pour qui reprend un cas à la main : `engagement, fin 2026-12-31`,
	 * `trésorerie, …`, `livre des recettes, …`, ou `hors exercice`.
	 */
	public static function getFinancialYearKeeping(string $date): string {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, new \Collection());

		if($eFinancialYear->empty()) {
			return 'hors exercice';
		}

		if($eFinancialYear['accountingMode'] === \financialYear\FinancialYear::CASH_RECEIPTS) {
			$keeping = 'livre des recettes';
		} else if($eFinancialYear['accountingType'] === \financialYear\FinancialYear::ACCRUAL) {
			$keeping = 'engagement';
		} else {
			$keeping = 'trésorerie';
		}

		return $keeping.', fin '.$eFinancialYear['endDate'];

	}

	/**
	 * La tenue de l'exercice qui suit celui d'une date au livre des recettes : `réel`, `livre des recettes`, ou
	 * `pas encore créé`, aucun réglage ne prévoyant la tenue d'un exercice avant sa création. `-` pour une date au réel ou
	 * hors exercice. Un livre des recettes qui passe au réel ne s'ouvre pas tant qu'un acompte repris laisse 4191 et
	 * 44587 (OpeningLib::open(), garde opening.check).
	 */
	public static function getNextKeeping(string $date): string {

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, new \Collection());

		if($eFinancialYear->empty() or $eFinancialYear['accountingMode'] !== \financialYear\FinancialYear::CASH_RECEIPTS) {
			return '-';
		}

		$eFinancialYearNext = \financialYear\FinancialYearLib::getNextFinancialYear($eFinancialYear);

		if($eFinancialYearNext->empty()) {
			return 'pas encore créé';
		} else if($eFinancialYearNext['accountingMode'] === \financialYear\FinancialYear::CASH_RECEIPTS) {
			return 'livre des recettes';
		} else {
			return 'réel';
		}

	}

	/**
	 * Une ligne pas encore en comptabilité peut y entrer : son cahier est actif, et sa date tombe dans un exercice ouvert.
	 * Une ligne d'un cahier désactivé, d'un exercice clos ou d'une date qu'aucun exercice ne couvre n'y entrera pas.
	 */
	public static function canEnterAccounting(Cash $eCash): bool {

		$eCash->expects(['date', 'register' => ['status']]);

		return (
			$eCash['register']['status'] === Register::ACTIVE and
			\financialYear\FinancialYearLib::getOpenFinancialYearByDate($eCash['date'])->notEmpty()
		);

	}

	/**
	 * Les acomptes réglés au cahier, en tout ou en partie, par la ligne de caisse de leur règlement : sur la vente
	 * (`sell-sale`), qui s'écrit en vente au 70, sur la facture d'acompte (`sell-invoice`), qui s'écrit au 4191, ou sur
	 * une facture électronique d'acompte (`invoicing`). Pour chacun, si cette ligne est importée au journal, et si la
	 * finale est émise, où en est l'exercice de la finale (getFinancialYearClosing()), sa tenue et sa fin
	 * (getFinancialYearKeeping()), la tenue de l'exercice suivant (getNextKeeping()), et si la ligne peut encore entrer en
	 * comptabilité (canEnterAccounting()). Lecture seule, en nombres et en codes, sur la structure donnée et sa base ouverte.
	 *
	 * @return list<array{source: string, imported: bool, final: bool, closing: string, keeping: string, next: string, importable: bool}>
	 */
	public static function getDepositsInRegister(\structure\Structure $eStructure): array {

		$deposits = [];

		$cInvoiceDeposit = \selling\Invoice::model()
			->select(['id', 'depositPayment'])
			->whereStructure($eStructure)
			->whereProfile(\selling\Invoice::DEPOSIT)
			->where('depositPayment IS NOT NULL')
			->getCollection(NULL, NULL, 'id');

		$payments = [];

		foreach($cInvoiceDeposit as $eInvoiceDeposit) {
			$payments[$eInvoiceDeposit['depositPayment']['id']] = $eInvoiceDeposit['id'];
		}

		if($payments !== []) {

			$cCash = Cash::model()
				->select(['payment', 'source', 'accountingHash', 'date', 'register' => ['status']])
				->wherePayment('IN', array_keys($payments))
				->whereSource('IN', [Cash::SELL_SALE, Cash::SELL_INVOICE])
				->whereStatus('!=', Cash::DELETED)
				->getCollection();

			$finals = [];

			$cInvoiceFinal = \selling\Invoice::model()
				->select(['date', 'deposits'])
				->whereStructure($eStructure)
				->whereProfile(\selling\Invoice::FINAL)
				->where('JSON_LENGTH(deposits) > 0')
				->getCollection();

			\financialYear\FinancialYearLib::deleteCache($eStructure);

			foreach($cInvoiceFinal as $eInvoiceFinal) {
				foreach($eInvoiceFinal['deposits'] as $deposit) {
					$finals[(int)$deposit] = [self::getFinancialYearClosing($eInvoiceFinal['date']), self::getFinancialYearKeeping($eInvoiceFinal['date']), self::getNextKeeping($eInvoiceFinal['date'])];
				}
			}

			$byPayment = [];

			// Un règlement à plusieurs taux a une ligne par taux : il compte une fois, importé quand l'une de ses lignes l'est
			foreach($cCash as $eCash) {

				$payment = $eCash['payment']['id'];

				$byPayment[$payment] ??= ['source' => $eCash['source'], 'imported' => FALSE, 'final' => isset($finals[$payments[$payment]]), 'closing' => $finals[$payments[$payment]][0] ?? '-', 'keeping' => $finals[$payments[$payment]][1] ?? '-', 'next' => $finals[$payments[$payment]][2] ?? '-', 'importable' => FALSE];
				$byPayment[$payment]['imported'] = ($byPayment[$payment]['imported'] or $eCash['accountingHash'] !== NULL);

				// Sa finale l'attend tant qu'elle peut entrer en comptabilité (FecLib::getDepositCashAwaited()), et s'importe
				// sans elle sinon
				$byPayment[$payment]['importable'] = ($byPayment[$payment]['importable'] or self::canEnterAccounting($eCash));

			}

			$deposits = array_values($byPayment);

		}

		$cCashInvoicing = Cash::model()
			->select(['accountingHash', 'date', 'register' => ['status'], 'invoicing' => ['profile']])
			->whereSource(Cash::INVOICING)
			->whereStatus('!=', Cash::DELETED)
			->getCollection();

		foreach($cCashInvoicing as $eCash) {

			if($eCash['invoicing']->notEmpty() and $eCash['invoicing']['profile'] === \invoicing\Invoicing::DEPOSIT) {
				$deposits[] = ['source' => Cash::INVOICING, 'imported' => ($eCash['accountingHash'] !== NULL), 'final' => FALSE, 'closing' => '-', 'keeping' => '-', 'next' => '-', 'importable' => self::canEnterAccounting($eCash)];
			}

		}

		return $deposits;

	}

	/**
	 * Les finales soldées dont chaque règlement est écrit au journal, et dont le 4191 garde pourtant un solde sur leur
	 * numéro et ceux de leurs acomptes : la reprise ne s'est écrite sur aucun règlement. C'est le cas d'une finale réglée
	 * au cahier puis par virement, importée dans le mois de son acompte, lot à part. Lecture seule, sur la base de
	 * structure déjà connectée.
	 */
	public static function countDepositsNotTakenOver(\structure\Structure $eStructure): int {

		$cInvoiceFinal = \selling\Invoice::model()
			->select(['id', 'accountingHash', 'deposits'])
			->whereStructure($eStructure)
			->whereProfile(\selling\Invoice::FINAL)
			->wherePaymentStatus(\selling\Invoice::PAID)
			->where('JSON_LENGTH(deposits) > 0')
			->getCollection();

		$number = 0;

		foreach($cInvoiceFinal as $eInvoiceFinal) {

			$cPaymentFinal = \payment\Payment::model()
				->select(['id', 'accountingHash'])
				->whereInvoice($eInvoiceFinal)
				->whereStatus(\payment\Payment::PAID)
				->getCollection(NULL, NULL, 'id');

			$paymentsImported = ($cPaymentFinal->empty()) ? [] : Cash::model()
				->whereSource(Cash::SELL_INVOICE)
				->wherePayment('IN', $cPaymentFinal->getIds())
				->where('accountingHash IS NOT NULL')
				->getColumn('payment')
				->getIds();

			// Une finale dont un règlement attend son import garde son avance pour l'instant
			foreach($cPaymentFinal as $ePayment) {
				if($ePayment['accountingHash'] === NULL and in_array($ePayment['id'], $paymentsImported) === FALSE) {
					continue 2;
				}
			}

			// Les pièces de la finale et de ses acomptes, factures, règlements et lignes de caisse : l'avance s'écrit sur
			// celles de l'acompte, sa reprise sur celles de la finale
			$cInvoiceDeposit = \selling\Invoice::model()
				->select(['id', 'accountingHash'])
				->whereId('IN', $eInvoiceFinal['deposits'])
				->getCollection();

			$cPayment = \payment\Payment::model()
				->select(['id', 'accountingHash'])
				->whereInvoice('IN', array_merge([$eInvoiceFinal['id']], $cInvoiceDeposit->getIds()))
				->getCollection();

			$hashes = array_merge(
				[$eInvoiceFinal['accountingHash']],
				$cInvoiceDeposit->getColumn('accountingHash'),
				$cPayment->getColumn('accountingHash'),
				$cPayment->empty() ? [] : Cash::model()
					->wherePayment('IN', $cPayment->getIds())
					->getColumn('accountingHash')
			);

			$hashes = array_values(array_unique(array_filter($hashes)));

			if($hashes === []) {
				continue;
			}

			$balance = \journal\Operation::model()
				->whereHash('IN', $hashes)
				->whereAccountLabel('LIKE', \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS.'%')
				->getValue(new \Sql('IFNULL(SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount)), 0)', 'float'));

			if(round((float)$balance, 2) !== 0.0) {
				$number++;
			}

		}

		return $number;

	}

	/**
	 * Les pièces du cahier écrites au journal en partie double dont le débit ne vaut pas le crédit, et parmi elles celles
	 * qui portent un 4191 : la reprise d'un acompte au cahier sans le produit qui la solde. En nombres et en codes
	 * seulement : le mois, la nature et l'état de la ligne de caisse qui a écrit la pièce, l'écart au crédit, et si elle
	 * porte un 4191.
	 *
	 * @return list<array{month: string, source: string, status: string, gap: float, hasDeposit: bool}>
	 */
	public static function getUnbalancedPieces(): array {

		// Le livre des recettes n'écrit que la recette, sans contrepartie : ses pièces ne s'équilibrent pas
		$financialYears = \financialYear\FinancialYear::model()
			->select('id')
			->whereAccountingMode('!=', \financialYear\FinancialYear::CASH_RECEIPTS)
			->getColumn('id');

		if($financialYears === []) {
			return [];
		}

		$cOperation = \journal\Operation::model()
			->select([
				'hash',
				'gap' => new \Sql('ROUND(SUM(IF(type = "'.\journal\Operation::CREDIT.'", amount, -1 * amount)), 2)', 'float'),
				'hasDeposit' => new \Sql('MAX(accountLabel LIKE "'.\account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%")', 'int'),
			])
			->whereFinancialYear('IN', $financialYears)
			->whereHash('IN', new CashModel()->select('accountingHash')->where('accountingHash IS NOT NULL')->getSql())
			->group('hash')
			->having('gap != 0')
			->getCollection(NULL, NULL, 'hash');

		if($cOperation->empty()) {
			return [];
		}

		$cCash = Cash::model()
			->select(['accountingHash', 'date', 'source', 'status'])
			->whereAccountingHash('IN', array_keys($cOperation->getArrayCopy()))
			->sort('id')
			->getCollection(NULL, NULL, 'accountingHash');

		$pieces = [];

		foreach($cOperation as $hash => $eOperation) {

			$eCash = $cCash[$hash];

			$pieces[] = [
				'month' => substr($eCash['date'], 0, 7),
				'source' => $eCash['source'],
				'status' => $eCash['status'],
				'gap' => $eOperation['gap'],
				'hasDeposit' => ($eOperation['hasDeposit'] === 1),
			];

		}

		return $pieces;

	}

	/**
	 * Une ligne du cahier saisie à la main ou un prélèvement personnel : l'écriture importée n'a ni vente ni facture derrière
	 * elle. Une ligne au 627 est écartée, même saisie à la main : les opérations de paiement sont exonérées (article 261 C du
	 * CGI, 1°, c ; repris au 1er janvier 2027 par CIBS, art. L213-140), son absence de TVA est gardée.
	 */
	public static function isEnteredWithoutDocument(string $hash): bool {

		return Cash::model()
			->whereAccountingHash($hash)
			->whereSale(NULL)
			->whereInvoice(NULL)
			->whereInvoicing(NULL)
			->or(
				fn() => $this->whereAccountNumber(NULL),
				fn() => $this->whereAccountNumber('NOT LIKE', \account\AccountSetting::CHARGE_BANK_ACCOUNT_CLASS.'%')
			)
			->exists();

	}

}
?>
