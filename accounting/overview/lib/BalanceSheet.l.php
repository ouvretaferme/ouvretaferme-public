<?php
namespace overview;

/**
 * Traitements relatifs au Bilan Comptable
 */
Class BalanceSheetLib {

	const VIEW_BASIC = 'basic';
	const VIEW_DETAILED = 'detailed';


	/**
	 * @param \Collection $cOperationThirdParty les écritures de getThirdPartyOperations(), lues par l'appelant qui juge plusieurs exercices
	 */
	public static function getData(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isDetailed, ?string $type = NULL, \Collection $cOperationThirdParty = new \Collection()): array {

		$isOpening = in_array($type, [\financialYear\DocumentLib::OPENING, \financialYear\DocumentLib::OPENING_DETAILED]);

		// Les comptes soldés par sens se lisent une fois : le bilan les range par classe à trois chiffres, le détail par numéro
		$cOperationSplit = self::getSplitOperations($eFinancialYear, $eFinancialYearComparison, $isOpening, $cOperationThirdParty);

		$cOperation = self::getOperations($eFinancialYear, $eFinancialYearComparison, $isOpening, $cOperationSplit);

		return self::formatOperations($cOperation, $cOperationSplit, $eFinancialYear, $eFinancialYearComparison, $isDetailed, $isOpening);

	}

	/**
	 * Bilan d'ouverture PROVISOIRE : la position d'ouverture CALCULÉE à partir des écritures, quand
	 * les à-nouveau n'ont pas (encore) été générés (clôture de N-1 / ouverture de N non réalisées).
	 * Égale au bilan de clôture de l'exercice précédent — définitif si N-1 est clos, lui-même
	 * provisoire sinon (chaîne de report). Premier exercice (pas de N-1) → bilan vide.
	 *
	 * Sert à vérifier que la future clôture sera correcte sans avoir à la matérialiser. À afficher
	 * avec un badge « provisoire » (position calculée, non enregistrée en comptabilité).
	 */
	/**
	 * L'exercice comparé porte-t-il quelque chose ?
	 *
	 * Une structure entrée dans l'outil avec l'exercice courant a bien un exercice
	 * précédent en base, mais sans une écriture : la colonne de comparaison sort alors
	 * vide sur toute la hauteur du bilan, et le lecteur cherche ce qu'il a raté.
	 */
	public static function hasComparison(array $totals): bool {

		foreach(self::getCategories() as $category) {

			if((int)round($totals[$category]['comparisonNet'] ?? 0) !== 0) {
				return TRUE;
			}

		}

		return FALSE;

	}

	public static function getProvisionalOpeningData(\financialYear\FinancialYear $eFinancialYear, bool $isDetailed = FALSE): array {

		$ePrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		if($ePrevious->notEmpty()) {
			return self::getData($ePrevious, new \financialYear\FinancialYear(), $isDetailed);
		}

		// Premier exercice : aucune position antérieure à reporter.
		return self::getEmpty();
	}

	/**
	 * Les rubriques du bilan, dans l'ordre des modèles du système de base (PCG art. 821-1) et du système
	 * abrégé (PCG art. 822-1) : les provisions forment une rubrique du passif entre les capitaux propres
	 * et les dettes.
	 */
	public static function getCategories(): array {
		return ['fixedAssets', 'currentAssets', 'equity', 'provisions', 'debts'];
	}

	private static function getEmpty(): array {

		$emptyTotals = [
			'currentBrut' => 0, 'currentDepreciation' => 0, 'currentNet' => 0,
			'comparisonBrut' => 0, 'comparisonDepreciation' => 0, 'comparisonNet' => 0,
		];

		$balanceSheetData = [];
		$totals = [];

		foreach(self::getCategories() as $category) {
			$balanceSheetData[$category] = [];
			$totals[$category] = $emptyTotals;
		}

		return [$balanceSheetData, $totals, ['current' => NULL, 'comparison' => NULL]];

	}

	/**
	 * Un bilan sans aucune ligne est vide, et le calcul rend ses rubriques même quand elles n'en ont pas.
	 * Un exercice sans écriture n'a pas non plus de bilan, sauf en ouverture provisoire, qui montre la
	 * clôture de l'exercice précédent : celle-ci se juge sur ses lignes seules.
	 */
	public static function isEmpty(array $balanceSheetData, string $bilanType, int $nOperation): bool {

		if(array_filter($balanceSheetData) === []) {
			return TRUE;
		}

		return (
			$bilanType !== \financialYear\DocumentLib::OPENING_PROVISIONAL and
			$nOperation === 0
		);

	}

	/**
	 * Les classes à lire dans le plan de comptes pour nommer les lignes du bilan : chaque classe, sans ses zéros
	 * pour qu'un compte exact du détail soit trouvé, son compte à deux chiffres, et les deux comptes du résultat.
	 * Rien sans ligne, pour qu'un bilan vide ne demande aucun compte.
	 */
	public static function getAccountClasses(array $balanceSheetData): array {

		if(count($balanceSheetData) === 0) {
			return [];
		}

		$classes = [];
		foreach($balanceSheetData as $list) {
			$classes = array_unique(array_merge($classes, array_map(fn($element) => $element['class'], $list)));
		}
		$twoNumbersClasses = array_map(fn($class) => substr($class, 0, 2), $classes);
		$completeNumbersClasses = array_map(fn($class) => trim($class, '0'), $classes);

		return array_unique(array_merge(
			$twoNumbersClasses, $completeNumbersClasses,
			[\account\AccountSetting::LOSS_RESULT_CLASS, \account\AccountSetting::PROFIT_RESULT_CLASS]
		));

	}

	/**
	 * Les sous-totaux par classe à deux chiffres de chaque rubrique (PCG art. 811-5), indexés par
	 * rubrique puis par classe.
	 *
	 * Un sous-total ne vaut que s'il regroupe au moins deux comptes portant un montant : sur un seul,
	 * il répéterait la ligne au-dessus sous un autre intitulé. Les comptes détaillés (numéro à plus de
	 * trois chiffres, vue détaillée) sont déjà comptés dans le compte à trois chiffres qui les porte.
	 */
	public static function getGroups(array $balanceSheetData): array {

		$groups = [];

		foreach($balanceSheetData as $category => $lines) {

			$groups[$category] = [];

			foreach($lines as $line) {

				if(mb_strlen((string)$line['class']) > 3) {
					continue;
				}

				if(
					(int)round($line['currentBrut']) === 0 and (int)round($line['currentDepreciation']) === 0 and
					(int)round($line['currentNet']) === 0 and (int)round($line['comparisonNet']) === 0
				) {
					continue;
				}

				$class = mb_substr((string)$line['class'], 0, 2);

				$groups[$category][$class] ??= [
					'class' => $class,
					'currentBrut' => 0.0, 'currentDepreciation' => 0.0, 'currentNet' => 0.0,
					'comparisonBrut' => 0.0, 'comparisonDepreciation' => 0.0, 'comparisonNet' => 0.0,
					'lines' => 0,
				];

				foreach(['currentBrut', 'currentDepreciation', 'currentNet', 'comparisonBrut', 'comparisonDepreciation', 'comparisonNet'] as $key) {
					$groups[$category][$class][$key] += $line[$key];
				}

				$groups[$category][$class]['lines']++;

			}

			$groups[$category] = array_filter($groups[$category], fn($group) => $group['lines'] >= 2);

		}

		return $groups;

	}

	private static function formatOperations(\Collection $cOperation, \Collection $cOperationSplit, \financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isDetailed, bool $isOpening): array {
		
		// Les totaux sont entièrement RECALCULÉS en fin de méthode à partir de $balanceSheetData.
		// On les initialise à zéro ici uniquement pour l'ordre des catégories et l'early-return.
		[$balanceSheetData, $totals, $results] = self::getEmpty();

		if($cOperation->empty()) {
			return [$balanceSheetData, $totals, $results];
		}

		if($isDetailed) {
			$cOperationDetail = self::getDetailData($eFinancialYear, $eFinancialYearComparison, $isOpening, $cOperationSplit);
		} else {
			$cOperationDetail = new \Collection();
		}

		$cBankAccount = \bank\BankAccountLib::getList();

		foreach($cOperation as $eOperation) {

			if($eOperation['amount'] === 0.0) {
				continue;
			}

			// Recherche des détails d'opération (même exercice comptable + numéro de compte ou amortissement/dépréciation de cette classe)
			$operationsSubClasses = $cOperationDetail->find(function($e) use($eOperation): bool {

				$isSameClass = (mb_substr($e['class'], 0, 3) === $eOperation['class']);

				$classFromAmortizationOrDepreciation = rtrim(\account\AccountLabelLib::getClassFromAmortizationOrDepreciationClass($e['class']), '0');
				// On prend le plus petit nombre de chiffres significatifs
				$length = min(mb_strlen($classFromAmortizationOrDepreciation), mb_strlen(rtrim($eOperation['class'], '0')));

				$isAmortizationOrDepreciationClass = (
					$classFromAmortizationOrDepreciation !== "" and
					mb_substr($classFromAmortizationOrDepreciation, 0, $length) === mb_substr($eOperation['class'], 0, $length)
				);

				$isFinancialYear = $eOperation['financialYear']->is($e['financialYear']);

				// Un compte soldé par sens n'emporte que le détail de son côté du bilan.
				$isSameSide = (self::isSplitClass($eOperation['class']) === FALSE or ($e['amount'] > 0) === ($eOperation['amount'] > 0));

				return (($isSameClass or $isAmortizationOrDepreciationClass) and $isFinancialYear and $isSameSide);
			})->getArrayCopy();

			$generalClass = (int)substr($eOperation['class'], 0, 1);

			switch($generalClass) {

				case \account\AccountSetting::ASSET_GENERAL_CLASS:
					// Pour le bilan d'ouverture, les immos viennent des écritures OD Bilan
					// Pour le bilan courant, elles sont traitées séparément via getDataForBalanceSheet
					if($isOpening) {
						self::affectOperation(operationsSubClasses: $operationsSubClasses, balanceSheetDataCategory: $balanceSheetData['fixedAssets'], eFinancialYear: $eFinancialYear, eOperation: $eOperation);
					}
					break;

				case \account\AccountSetting::STOCK_GENERAL_CLASS:
					self::affectOperation(operationsSubClasses: $operationsSubClasses, balanceSheetDataCategory:  $balanceSheetData['currentAssets'], eFinancialYear: $eFinancialYear, eOperation: $eOperation);
					break;

				case \account\AccountSetting::FINANCIAL_GENERAL_CLASS:
					// On récupère la description du compte bancaire pour le retrouver facilement.
					if(mb_substr($eOperation['class'], 0, 3) === \account\AccountSetting::BANK_ACCOUNT_CLASS) {
						foreach($operationsSubClasses as &$operationSubClass) {
							$trimmedClass = trim($operationSubClass['class'], '0');
							$eBankAccountFound = $cBankAccount->find(fn($e) => $e['accountNumber'] === $trimmedClass, limit: 1, default: new \account\Account());
							if($eBankAccountFound->notEmpty()) {
								$operationSubClass['description'] = $eBankAccountFound['description'];
							} else {
								$operationSubClass['description'] = new \bank\BankAccountUi()->getUnknownName();
							}
						}
					}
					// Pas de break car on utilise aussi ce qui est fait en classe 4

				case \account\AccountSetting::THIRD_PARTY_GENERAL_CLASS:
					// Une dépréciation de créance ou de valeur mobilière (49, 59) diminue l'actif qu'elle couvre.
					if($eOperation['amount'] > 0 or \account\AccountLabelLib::isAmortizationOrDepreciationClass($eOperation['class'])) { // compte débiteur
						self::affectOperation(operationsSubClasses: $operationsSubClasses, balanceSheetDataCategory:  $balanceSheetData['currentAssets'], eFinancialYear: $eFinancialYear, eOperation: $eOperation);
					} else {
						$eOperation['amount'] *= -1; // compte créditeur
						foreach($operationsSubClasses as &$operationSubClass) {
							$operationSubClass['amount'] *= -1;
						}
						self::affectOperation(operationsSubClasses: $operationsSubClasses, balanceSheetDataCategory:  $balanceSheetData['debts'], eFinancialYear: $eFinancialYear, eOperation: $eOperation);
					}
					break;

				case \account\AccountSetting::CAPITAL_GENERAL_CLASS:
					// Pas d'inversion ici : la classe 1 porte déjà le facteur -1 dans le SQL
					// (getOperations ET getDetailData) → solde créditeur déjà positif. Inverser
					// les sous-classes les mettrait à l'opposé de leur ligne de synthèse.

					// Provisions pour risques et charges (15), puis dettes : emprunts (16), dettes rattachées
					// à des participations (17) et comptes de liaison (18). Les capitaux propres (10 à 14)
					// partent dans le else.
					if((int)substr($eOperation['class'], 0, 2) === \account\AccountSetting::PROVISION_CLASS) {

						self::affectOperation(
							operationsSubClasses: $operationsSubClasses,
							balanceSheetDataCategory:  $balanceSheetData['provisions'],
							eFinancialYear: $eFinancialYear,
							eOperation: $eOperation,
						);

					} else if((int)substr($eOperation['class'], 0, 2) > \account\AccountSetting::PROVISION_CLASS) {

						self::affectOperation(
							operationsSubClasses: $operationsSubClasses,
							balanceSheetDataCategory:  $balanceSheetData['debts'],
							eFinancialYear: $eFinancialYear,
							eOperation: $eOperation,
						);

					} else { // Capitaux propres = classes 10 à 14.

						self::affectOperation(
							operationsSubClasses: $operationsSubClasses,
							balanceSheetDataCategory:  $balanceSheetData['equity'],
							eFinancialYear: $eFinancialYear,
							eOperation: $eOperation,
						);

					}
			}
		}

		// Merge des données d'immobilisations depuis les assets (hors bilan d'ouverture qui utilise les écritures OD Bilan)
		if($isOpening === FALSE) {

			$assetData = \asset\AssetLib::getDataForBalanceSheet($eFinancialYear, $eFinancialYearComparison, $isOpening);
			foreach($assetData as $assetClass => $assetLine) {

				if(isset($balanceSheetData['fixedAssets'][$assetClass]) === FALSE) {
					$balanceSheetData['fixedAssets'][$assetClass] = [
						'class'                  => (string)$assetClass,
						'currentBrut'            => 0.0,
						'currentDepreciation'    => 0.0,
						'currentNet'             => 0.0,
						'comparisonBrut'         => 0.0,
						'comparisonDepreciation' => 0.0,
						'comparisonNet'          => 0.0,
					];
				}

				foreach(['currentBrut', 'currentDepreciation', 'currentNet', 'comparisonBrut', 'comparisonDepreciation', 'comparisonNet'] as $key) {
					$balanceSheetData['fixedAssets'][$assetClass][$key] = round(
						$balanceSheetData['fixedAssets'][$assetClass][$key] + $assetLine[$key],
						2
					);
				}
			}

			// Le résultat de l'exercice entre toujours aux capitaux propres (120/129), exercice clos compris.
			// Aucune écriture ne le porte dans son propre exercice : la clôture n'écrit pas de 12, l'ouverture
			// le reporte dans l'exercice suivant (OpeningLib) et l'affectation l'y solde (ResultAllocationLib).
			// Un 12 non soldé dans l'exercice est donc le résultat précédent non affecté, qui s'ajoute à celui-ci.
			// Un FEC dont le cabinet solde les 6 et 7 dans le 120 rend un résultat nul, qui ne double rien.
			$results['current'] = \overview\IncomeStatementLib::computeResult($eFinancialYear);
			self::addResultToEquity($balanceSheetData['equity'], $results['current'], 'current');

			if($eFinancialYearComparison->notEmpty()) {
				$results['comparison'] = \overview\IncomeStatementLib::computeResult($eFinancialYearComparison);
				self::addResultToEquity($balanceSheetData['equity'], $results['comparison'], 'comparison');
			}
		}

		// Recalcule les totaux
		foreach($totals as $category => $values) {

			$categoryBalance = $balanceSheetData[$category];

			foreach(['currentBrut', 'currentDepreciation', 'currentNet', 'comparisonBrut', 'comparisonDepreciation', 'comparisonNet'] as $key) {

				$sum = 0;
				foreach($categoryBalance as $class => $balance) {
					// Cas où c'est du détail + cas où on ne veut pas de comparaison
					if(mb_strlen((string)$class) > 3 or isset($balance[$key]) === FALSE) {
						continue;
					}
					$sum += $balance[$key];
				}
				$totals[$category][$key] = round($sum, 2);

			}
		}

		return [$balanceSheetData, $totals, $results];

	}

	private static function getOperations(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isOpening, \Collection $cOperationSplit): \Collection {

		// On récupère toutes les entrées sur 3 chiffres
		return self::applyOpeningCondition(self::applyFinancialYearsCondition($eFinancialYear, $eFinancialYearComparison), $eFinancialYear, $eFinancialYearComparison, $isOpening)
			->select([
				'financialYear',
				'class' => new \Sql('SUBSTRING(accountLabel, 1, 3)'),
				// Attention pour les classes 4 et 5, calcul ici : débit - crédit (équivalent actif)
				'amount' => new \Sql('SUM(IF(accountLabel LIKE "1%", -1, 1) * IF(type = "debit", amount, -amount))', 'float')
			])
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%"'))
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::PRODUCT_ACCOUNT_CLASS.'%"'))
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::ASSET_AMORTIZATION_GENERAL_CLASS.'%"'))
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::INVESTMENT_GRANT_AMORTIZATION_CLASS.'%"'))
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::THIRD_PARTY_DEPRECIATION_CLASS.'%"'))
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::FINANCIAL_DEPRECIATION_CLASS.'%"'))
			->where(new \Sql('NOT ('.self::getSplitCondition().')'))
			->group(['class', 'financialYear'])
			->having('amount != 0.0')
			->getCollection()
			->mergeCollection(self::getSplitBalances($cOperationSplit, 3))
			// L'ordre du bilan archivé, dont `RejeuLib::checkArchives()` compare l'empreinte
			->sort(['class' => SORT_ASC], binary: TRUE)
			// On récupère également toutes les dépréciations, amortissements et provisions
			->mergeCollection(self::applyOpeningCondition(self::applyFinancialYearsCondition($eFinancialYear, $eFinancialYearComparison), $eFinancialYear, $eFinancialYearComparison, $isOpening)
				->select([
					'financialYear',
					'class' => new \Sql('SUBSTRING(accountLabel, 1, 4)'),
					// Attention pour les classes 4 et 5, calcul ici : débit - crédit (équivalent actif)
					'amount' => new \Sql('SUM(IF(accountLabel LIKE "1%", -1, 1) * IF(type = "debit", amount, -amount))', 'float')
				])
				->or(
					fn() => $this->where(new \Sql('accountLabel LIKE "'.\account\AccountSetting::ASSET_AMORTIZATION_GENERAL_CLASS.'%"')),
					fn() => $this->where(new \Sql('accountLabel LIKE "'.\account\AccountSetting::INVESTMENT_GRANT_AMORTIZATION_CLASS.'%"')),
					fn() => $this->where(new \Sql('accountLabel LIKE "'.\account\AccountSetting::THIRD_PARTY_DEPRECIATION_CLASS.'%"')),
					fn() => $this->where(new \Sql('accountLabel LIKE "'.\account\AccountSetting::FINANCIAL_DEPRECIATION_CLASS.'%"')),
				)
				->group(['class', 'financialYear'])
				->having('amount != 0.0')
				->sort(['class' => SORT_ASC])
				->getCollection()
			);
	}

	/**
	 * Injecte le résultat de l'exercice (bénéfice 120 / perte 129) dans les capitaux propres, sur la
	 * colonne $prefix ('current' ou 'comparison'). Crée la ligne si absente et la replace au bon rang
	 * par numéro de compte.
	 */
	private static function addResultToEquity(array &$equity, float $result, string $prefix): void {

		$class = ($result > 0 ? \account\AccountSetting::PROFIT_RESULT_CLASS : \account\AccountSetting::LOSS_RESULT_CLASS);

		if(isset($equity[$class]) === FALSE) {

			$equity[$class] = [
				'class' => (string)$class,
				'currentBrut' => 0,
				'currentDepreciation' => 0,
				'currentNet' => 0,
				'comparisonBrut' => 0,
				'comparisonDepreciation' => 0,
				'comparisonNet' => 0,
			];

			// Tri par clés pour insérer le résultat au bon endroit
			uasort($equity, function($line1, $line2) {
				$class1 = (int)mb_substr($line1['class'], 0, 3);
				$class2 = (int)mb_substr($line2['class'], 0, 3);
				if($class1 < $class2) {
					return -1;
				}
				if($class1 > $class2) {
					return 1;
				}
				if(mb_strlen($line1['class']) !== mb_strlen($line2['class'])) {
					return mb_strlen($line2['class']) <=> mb_strlen($line1['class']);
				}
				return strcmp($line1['class'], $line2['class']);
			});
		}

		$equity[$class][$prefix.'Brut'] += $result;
		$equity[$class][$prefix.'Net'] = $equity[$class][$prefix.'Brut'] - $equity[$class][$prefix.'Depreciation'];
	}

	private static function affectOperation(array $operationsSubClasses, array &$balanceSheetDataCategory, \financialYear\FinancialYear $eFinancialYear, \journal\Operation $eOperation): void {

		foreach($operationsSubClasses as $eOperationSub) {

			if(\account\AccountLabelLib::isAmortizationOrDepreciationClass($eOperationSub['class'])) { // On ne le visualise pas
				continue;
			}

			if(isset($balanceSheetDataCategory[$eOperationSub['class']]) === FALSE) {
				$balanceSheetDataCategory[$eOperationSub['class']] = [
					'comparisonBrut' => 0,
					'comparisonDepreciation' => 0,
					'comparisonNet' => 0,
					'currentBrut' => 0,
					'currentDepreciation' => 0,
					'currentNet' => 0,
					'class' => $eOperationSub['class'],
					'description' => $eOperationSub['description'],
				];
			}

			if($eOperationSub['financialYear']->is($eFinancialYear)) {
				// Le libellé d'un compte hors du plan est celui de l'exercice affiché, à défaut celui du comparé
				$balanceSheetDataCategory[$eOperationSub['class']]['description'] = $eOperationSub['description'];
				$balanceSheetDataCategory[$eOperationSub['class']]['currentBrut'] = $eOperationSub['amount'];
				$balanceSheetDataCategory[$eOperationSub['class']]['currentNet'] = ($balanceSheetDataCategory[$eOperationSub['class']]['currentBrut'] - $balanceSheetDataCategory[$eOperationSub['class']]['currentDepreciation']);
			} else {
				$balanceSheetDataCategory[$eOperationSub['class']]['comparisonBrut'] = $eOperationSub['amount'];
				$balanceSheetDataCategory[$eOperationSub['class']]['comparisonNet'] = ($balanceSheetDataCategory[$eOperationSub['class']]['comparisonBrut'] - $balanceSheetDataCategory[$eOperationSub['class']]['comparisonDepreciation']);
			}

		}

		if(\account\AccountLabelLib::isAmortizationOrDepreciationClass($eOperation['class'])) {
			$originClass = (int)\account\AccountLabelLib::getClassFromAmortizationOrDepreciationClass($eOperation['class']);
		} else {
			$originClass = $eOperation['class'];
		}

		if(isset($balanceSheetDataCategory[$originClass]) === FALSE) {
			$balanceSheetDataCategory[$originClass] = [
				'comparisonBrut' => 0,
				'comparisonDepreciation' => 0,
				'comparisonNet' => 0,
				'currentBrut' => 0,
				'currentDepreciation' => 0,
				'currentNet' => 0,
				'current' => 0,
				'class' => $originClass,
			];
		}

		if(\account\AccountLabelLib::isAmortizationOrDepreciationClass($eOperation['class'])) {

			// Classe à 3 chiffres
			if($eOperation['financialYear']->is($eFinancialYear)) {

				$balanceSheetDataCategory[$originClass]['currentDepreciation'] = round($balanceSheetDataCategory[$originClass]['currentDepreciation'] + abs($eOperation['amount']), 2);
				$balanceSheetDataCategory[$originClass]['currentNet'] = round($balanceSheetDataCategory[$originClass]['currentBrut'] - $balanceSheetDataCategory[$originClass]['currentDepreciation'], 2);

			} else {

				$balanceSheetDataCategory[$originClass]['comparisonDepreciation'] += abs($eOperation['amount']);
				$balanceSheetDataCategory[$originClass]['comparisonNet'] = round($balanceSheetDataCategory[$originClass]['comparisonBrut'] - $balanceSheetDataCategory[$originClass]['comparisonDepreciation'], 2);


			}

			// Classe complète (si isDetailed)
			$originClassPaded = \account\AccountLabelLib::pad($originClass);

			// Cas où ça n'est pas créé : si les amortissements ont été regroupés et qu'on a perdu les sous-comptes
			if(isset($balanceSheetDataCategory[$originClassPaded])) {

				$prefix = $eOperation['financialYear']->is($eFinancialYear) ? 'current' : 'comparison';

				$balanceSheetDataCategory[$originClassPaded][$prefix.'Depreciation'] += abs($eOperation['amount']);
				$balanceSheetDataCategory[$originClassPaded][$prefix.'Net'] = round($balanceSheetDataCategory[$originClassPaded][$prefix.'Brut'] - $balanceSheetDataCategory[$originClassPaded][$prefix.'Depreciation'], 2);
			}

		} else {

			if($eOperation['financialYear']->is($eFinancialYear)) {

				$balanceSheetDataCategory[$eOperation['class']]['currentBrut'] += $eOperation['amount'];
				$balanceSheetDataCategory[$eOperation['class']]['currentNet'] = round($balanceSheetDataCategory[$eOperation['class']]['currentBrut'] - $balanceSheetDataCategory[$eOperation['class']]['currentDepreciation'], 2);

			} else {

				$balanceSheetDataCategory[$eOperation['class']]['comparisonBrut'] += $eOperation['amount'];
				$balanceSheetDataCategory[$eOperation['class']]['comparisonNet'] = round($balanceSheetDataCategory[$eOperation['class']]['comparisonBrut'] - $balanceSheetDataCategory[$eOperation['class']]['comparisonDepreciation'], 2);
			}

		}

	}

	/**
	 * Les écritures du bilan d'ouverture se reconnaissent de deux façons, et il faut les deux.
	 *
	 * Par la date, pour un bilan d'ouverture venu d'un fichier FEC : l'import date ses à-nouveaux
	 * du premier jour de l'exercice, c'est même à cela qu'il les reconnaît (ImportLib::isANouveau),
	 * et il leur donne un hash de groupe d'import, jamais celui des à-nouveaux.
	 *
	 * Par le groupe, pour un bilan d'ouverture écrit par OpeningLib : celui-ci porte le hash des
	 * à-nouveaux, et jusqu'au 12/10/2026 il reportait sa date au lendemain de la dernière validation
	 * quand le journal était déjà figé. Ces bilans restent en base, et les filtrer sur le premier jour
	 * les rendrait vides.
	 *
	 * Le groupe porte aussi les extournes des journaux choisis à l'ouverture (OpeningLib::getReversableData()).
	 * Ce sont des mouvements du nouvel exercice et non sa position d'ouverture : leur contrepartie en
	 * charges ou en produits n'entre pas au bilan, qui se déséquilibrait de son montant. Seuls les
	 * à-nouveaux (isOpening) et le résultat de l'exercice clos, en classe 12, restent du groupe.
	 *
	 * Le journal OD_BILAN reste commun aux deux branches : les deux jambes de l'affectation du
	 * résultat portent le même dernier caractère de hash mais vivent en OD, et le bilan les exclut.
	 */
	private static function applyOpeningCondition(\journal\OperationModel $mOperation, \financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isOpening): \journal\OperationModel {

		if($isOpening === FALSE) {
			return $mOperation;
		}

		$dates = [$eFinancialYear['startDate']];

		if($eFinancialYearComparison->notEmpty()) {
			$dates[] = $eFinancialYearComparison['startDate'];
		}

		return $mOperation
			->or(
				fn() => $this->whereDate('IN', $dates),
				fn() => $this->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED),
			)
			->where(new \Sql('NOT (isOpening = 0 AND hash LIKE "%'.\journal\JournalSetting::HASH_LETTER_RETAINED.'" AND accountLabel NOT LIKE "'.\account\AccountSetting::RESULT_CLASS.'%")'))
			->whereJournalCode(\journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN));

	}

	private static function getDetailData(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isOpening, \Collection $cOperationSplit): \Collection {

		return self::applyOpeningCondition(self::applyFinancialYearsCondition($eFinancialYear, $eFinancialYearComparison), $eFinancialYear, $eFinancialYearComparison, $isOpening)
			->select([
				'class' => new \Sql('accountLabel'),
				// Attention pour les classes 4 et 5, calcul ici : débit - crédit (équivalent actif)
				'amount' => new \Sql('SUM(IF(accountLabel LIKE "1%", -1, 1) * IF(type = "debit", amount, -amount))', 'float'),
				'descriptionFirst' => self::getDescriptionFirstSql(),
				'financialYear',
			])
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%"'))
			->where(new \Sql('accountLabel NOT LIKE "'.\account\AccountSetting::PRODUCT_ACCOUNT_CLASS.'%"'))
			->where(new \Sql('NOT ('.self::getSplitCondition().')'))
			->group(['class', 'financialYear'])
			->having('amount != 0.0')
			->getCollection()
			->map(fn(\journal\Operation $eOperation) => $eOperation['description'] = self::extractDescription($eOperation['descriptionFirst']))
			->mergeCollection(self::getSplitBalances($cOperationSplit, NULL))
			// L'ordre du bilan archivé, comme dans getOperations()
			->sort(['class' => SORT_ASC], binary: TRUE);

	}

	/**
	 * Un poste d'actif ne se compense pas avec un poste de passif (PCG art. 112-2). Un compte de tiers
	 * ou de trésorerie se solde donc par numéro de compte, et chaque solde va du côté que lui donne son
	 * sens : un 512 à découvert aux dettes même quand un autre 512 est débiteur (PCG art. 1215-51), un
	 * fournisseur débiteur à l'actif (PCG art. 1214-40). Sur les comptes collectifs de tiers, le solde se
	 * juge tiers par tiers (getThirdPartyBalances()).
	 *
	 * La TVA suit la même règle : la TVA collectée est une dette et la TVA déductible une créance, que
	 * seule l'écriture de la période solde en 4455 (PCG art. 1214-44), et aucun texte ne prévoit de les
	 * compenser au bilan (PCG art. 1011-5). Les dépréciations (49, 59) se lisent à part, avec l'actif
	 * qu'elles couvrent.
	 */
	private static function getSplitCondition(): string {

		return '(accountLabel LIKE "'.\account\AccountSetting::THIRD_PARTY_GENERAL_CLASS.'%" OR accountLabel LIKE "'.\account\AccountSetting::FINANCIAL_GENERAL_CLASS.'%")'
			.' AND accountLabel NOT LIKE "'.\account\AccountSetting::THIRD_PARTY_DEPRECIATION_CLASS.'%"'
			.' AND accountLabel NOT LIKE "'.\account\AccountSetting::FINANCIAL_DEPRECIATION_CLASS.'%"';

	}

	private static function isSplitClass(string $class): bool {

		return (
			in_array((int)mb_substr($class, 0, 1), [\account\AccountSetting::THIRD_PARTY_GENERAL_CLASS, \account\AccountSetting::FINANCIAL_GENERAL_CLASS], TRUE) and
			str_starts_with($class, (string)\account\AccountSetting::THIRD_PARTY_DEPRECIATION_CLASS) === FALSE and
			str_starts_with($class, (string)\account\AccountSetting::FINANCIAL_DEPRECIATION_CLASS) === FALSE
		);

	}

	/**
	 * Les soldes des comptes de getSplitCondition(), par numéro de compte, exercice et tiers. Les comptes
	 * collectifs de tiers ne se lisent pas par écriture mais par getThirdPartyBalances().
	 */
	private static function getSplitOperations(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isOpening, \Collection $cOperationThirdParty): \Collection {

		return self::applyOpeningCondition(self::applyFinancialYearsCondition($eFinancialYear, $eFinancialYearComparison), $eFinancialYear, $eFinancialYearComparison, $isOpening)
			->select([
				'financialYear',
				'accountLabel',
				'amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount))', 'float'),
				'descriptionFirst' => self::getDescriptionFirstSql(),
			])
			->where(new \Sql(self::getSplitCondition()))
			->where(new \Sql('NOT '.\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES)))
			->group(['accountLabel', 'financialYear'])
			->getCollection()
			->mergeCollection(self::getThirdPartyBalances($eFinancialYear, $eFinancialYearComparison, $isOpening, $cOperationThirdParty));

	}

	/**
	 * Les soldes de getSplitOperations(), cumulés par classe ($length chiffres, le numéro entier si NULL)
	 * et par sens : une classe peut rendre deux lignes, une débitrice et une créditrice.
	 */
	private static function getSplitBalances(\Collection $cOperationSplit, ?int $length): \Collection {

		$balances = [];

		foreach($cOperationSplit as $eOperation) {

			$amount = round($eOperation['amount'], 2);

			if($amount === 0.0) {
				continue;
			}

			$class = ($length === NULL) ? $eOperation['accountLabel'] : mb_substr($eOperation['accountLabel'], 0, $length);
			$key = $eOperation['financialYear']['id'].'-'.$class.'-'.($amount > 0 ? \journal\Operation::DEBIT : \journal\Operation::CREDIT);

			if(isset($balances[$key]) === FALSE) {
				$balances[$key] = new \journal\Operation([
					'financialYear' => $eOperation['financialYear'],
					'class' => $class,
					'amount' => 0.0,
					'descriptionFirst' => $eOperation['descriptionFirst'],
				]);
			}

			$balances[$key]['descriptionFirst'] = min($balances[$key]['descriptionFirst'], $eOperation['descriptionFirst']);
			$balances[$key]['amount'] = round($balances[$key]['amount'] + $amount, 2);

		}

		foreach($balances as $eOperation) {
			$eOperation['description'] = self::extractDescription($eOperation['descriptionFirst']);
		}

		return new \Collection(array_values($balances));

	}

	/**
	 * Les soldes des comptes fournisseurs (40) et clients (41) à la clôture de l'exercice, tels que le
	 * bilan les juge : par tiers sur les comptes collectifs (getThirdPartyBalances()), par compte
	 * ailleurs (getSplitBalances()). Chaque solde porte son tiers, vide quand il n'en a pas, et se lit
	 * débit moins crédit.
	 *
	 * Le bilan rend sans tiers ce qui reste de plusieurs tiers compensés par offsetImported(). Avec
	 * $isNamed, ces tiers gardent leur nom et leur solde d'avant compensation, et `amountOffset` dit la
	 * part sans tiers compensée sur leur compte, débit moins crédit elle aussi.
	 */
	public static function getSupplierCustomerBalances(\financialYear\FinancialYear $eFinancialYear, bool $isNamed = FALSE): \Collection {

		$cOperation = self::applyFinancialYearsCondition($eFinancialYear, new \financialYear\FinancialYear())
			->select([
				'accountLabel',
				'amount' => new \Sql('SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount))', 'float'),
			])
			->or(
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_CLASS.'%'),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_CUSTOMER_CLASS.'%'),
			)
			->where(new \Sql('NOT '.\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES)))
			->group('accountLabel')
			->getCollection();

		foreach($cOperation as $eOperation) {
			$eOperation['thirdParty'] = new \thirdParty\ThirdParty();
			$eOperation['eFinancialYearLast'] = new \financialYear\FinancialYear();
			$eOperation['amountNamed'] = $eOperation['amount'];
			$eOperation['amountOffset'] = 0.0;
		}

		$cOperation->mergeCollection(self::getThirdPartyBalances($eFinancialYear, new \financialYear\FinancialYear(), FALSE));

		if($isNamed) {
			foreach($cOperation as $eOperation) {
				$eOperation['amount'] = $eOperation['amountNamed'];
			}
		}

		return $cOperation
			->find(fn(\journal\Operation $eOperation) => round($eOperation['amount'], 2) !== 0.0);

	}

	/**
	 * Les soldes des comptes collectifs de tiers (411, 401, 404), un par compte et par tiers, à la
	 * clôture de chaque exercice demandé, ou à son ouverture si $isOpening. Le sens du solde se juge
	 * tiers par tiers : deux tiers de sens opposés ne se compensent pas (PCG art. 112-2), et un
	 * fournisseur débiteur va à l'actif (PCG art. 1214-40).
	 *
	 * Un à-nouveau tenu en trésorerie se passe en une ligne par compte, sans tiers (OpeningLib) : quand
	 * un compte en porte une, chaque tiers y ouvre sur son solde de clôture de l'exercice qui précède,
	 * ce qui oblige à lire les exercices antérieurs dans l'ordre. Le même compte peut aussi porter des
	 * à-nouveaux à son nom, reportés ligne à ligne par l'engagement ou nommés par une reprise : ils font
	 * partie de ce report et ne s'y ajoutent pas, seule la ligne sans tiers fournit ce qui leur manque.
	 * Quand les à-nouveaux du compte égalent son solde de clôture et ne nomment aucun tiers inconnu de
	 * celle-ci, l'ouverture rend ainsi la clôture tiers par tiers, comme le veut le PCG art. 112-2 pour
	 * le bilan d'ouverture. Quand ils s'en écartent, dans la reprise d'un cabinet par exemple, aucun
	 * texte ne dit à quel tiers l'écart revient : il reste un solde sans tiers. Une écriture sans tiers
	 * hors à-nouveau fait de même.
	 *
	 * Une part sans tiers reprise d'un FEC sans compte auxiliaire n'est pas un tiers de plus : le cabinet
	 * tenait un seul compte pour tous, et les noms du compte ont été ajoutés après lui. Elle se compense
	 * donc avec les tiers de sens contraire (offsetImported()), ce qu'aucun texte ne dit expressément : le
	 * choix est du 2026-12-23. Une ligne passée sans tiers dans l'outil, ou reprise d'un FEC qui
	 * nomme ses comptes auxiliaires (LPF art. A47 A-1), ne se compense pas. Le report d'un exercice à l'autre
	 * garde les soldes d'avant compensation, et l'origine de ce que l'à-nouveau reconduit.
	 *
	 * Chaque solde porte aussi l'exercice où il a bougé pour la dernière fois (eFinancialYearLast) : sa
	 * dernière écriture hors à-nouveau, à défaut l'exercice où un à-nouveau par tiers l'a fait entrer.
	 */
	private static function getThirdPartyBalances(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison, bool $isOpening, \Collection $cOperationThirdParty = new \Collection()): \Collection {

		$targets = [$eFinancialYear['id']];
		$eFinancialYearLatest = $eFinancialYear;

		if($eFinancialYearComparison->notEmpty()) {
			$targets[] = $eFinancialYearComparison['id'];
			if($eFinancialYearComparison['startDate'] > $eFinancialYear['startDate']) {
				$eFinancialYearLatest = $eFinancialYearComparison;
			}
		}

		$cFinancialYear = \financialYear\FinancialYearLib::getAllUntil($eFinancialYearLatest);

		// Les écritures lues pour un exercice plus récent portent celles de tous les exercices jugés ici
		if($cOperationThirdParty->empty()) {
			$cOperationThirdParty = self::getThirdPartyOperations($cFinancialYear->last());
		}

		$operations = [];
		$descriptions = [];

		foreach($cOperationThirdParty as $eOperation) {
			$operations[$eOperation['financialYear']['id']][] = $eOperation;
			$descriptions[$eOperation['financialYear']['id']][$eOperation['accountLabel']] = min($descriptions[$eOperation['financialYear']['id']][$eOperation['accountLabel']] ?? $eOperation['descriptionFirst'], $eOperation['descriptionFirst']);
		}

		$cOperationBalance = new \Collection();
		$carried = [];
		$importedCarried = [];
		$moved = [];

		foreach($cFinancialYear as $eFinancialYearRead) {

			$balances = [];
			$imported = [];
			$openingWithoutThirdParty = [];
			$openingImported = [];

			foreach($operations[$eFinancialYearRead['id']] ?? [] as $eOperation) {

				if($eOperation['isOpening'] === FALSE) {
					continue;
				}

				if($eOperation['thirdParty']->empty()) {
					$openingWithoutThirdParty[$eOperation['accountLabel']] = ($openingWithoutThirdParty[$eOperation['accountLabel']] ?? 0.0) + $eOperation['amount'];
					$openingImported[$eOperation['accountLabel']] = ($openingImported[$eOperation['accountLabel']] ?? 0.0) + $eOperation['amountImported'];
				} else {
					$balances[$eOperation['accountLabel']][$eOperation['thirdParty']['id']] = ($balances[$eOperation['accountLabel']][$eOperation['thirdParty']['id']] ?? 0.0) + $eOperation['amount'];
					// Un à-nouveau par tiers date l'entrée du solde, pas un mouvement : l'engagement reporte
					// chaque année les écritures ouvertes avec leur tiers (OpeningLib::applyThirdPartyDetail())
					$moved[$eOperation['accountLabel']][$eOperation['thirdParty']['id']] ??= $eFinancialYearRead;
				}

			}

			foreach($openingWithoutThirdParty as $accountLabel => $amount) {

				$amountTaken = 0.0;

				foreach($carried[$accountLabel] ?? [] as $thirdParty => $amountCarried) {

					// La part sans tiers du report n'est pas un tiers : la ligne sans tiers de l'ouverture la reconduit
					if($thirdParty === '') {
						continue;
					}

					// Un tiers que l'à-nouveau nomme déjà n'en reçoit que ce qui manque à son report
					$amountTaken += $amountCarried - ($balances[$accountLabel][$thirdParty] ?? 0.0);
					$balances[$accountLabel][$thirdParty] = $amountCarried;

				}

				$balances[$accountLabel][''] = $amount - $amountTaken;

				// Un à-nouveau écrit par l'outil garde l'origine de ce qu'il reconduit
				$imported[$accountLabel] = (round($openingImported[$accountLabel], 2) !== 0.0) ?
					$balances[$accountLabel][''] :
					self::boundImported($importedCarried[$accountLabel] ?? 0.0, $balances[$accountLabel]['']);

			}

			if($isOpening and in_array($eFinancialYearRead['id'], $targets)) {
				self::appendThirdPartyBalances($cOperationBalance, $eFinancialYearRead, $balances, $imported, $moved, $descriptions[$eFinancialYearRead['id']] ?? []);
			}

			foreach($operations[$eFinancialYearRead['id']] ?? [] as $eOperation) {

				if($eOperation['isOpening']) {
					continue;
				}

				$thirdParty = $eOperation['thirdParty']->empty() ? '' : $eOperation['thirdParty']['id'];
				$balances[$eOperation['accountLabel']][$thirdParty] = ($balances[$eOperation['accountLabel']][$thirdParty] ?? 0.0) + $eOperation['amount'];
				$moved[$eOperation['accountLabel']][$thirdParty] = $eFinancialYearRead;

				if($thirdParty === '') {
					$imported[$eOperation['accountLabel']] = ($imported[$eOperation['accountLabel']] ?? 0.0) + $eOperation['amountImported'];
				}

			}

			if($isOpening === FALSE and in_array($eFinancialYearRead['id'], $targets)) {
				self::appendThirdPartyBalances($cOperationBalance, $eFinancialYearRead, $balances, $imported, $moved, $descriptions[$eFinancialYearRead['id']] ?? []);
			}

			$carried = $balances;

			// Ce qu'une écriture sans tiers a soldé ne revient pas l'année suivante
			$importedCarried = [];

			foreach($imported as $accountLabel => $amountImported) {
				$importedCarried[$accountLabel] = self::boundImported($amountImported, $balances[$accountLabel][''] ?? 0.0);
			}

		}

		return $cOperationBalance;

	}

	/**
	 * Les écritures des comptes collectifs de tiers, par exercice, compte, tiers et à-nouveau, de tous les
	 * exercices jusqu'à celui-ci : getThirdPartyBalances() les lit dans l'ordre pour reporter les soldes.
	 * Qui juge plusieurs bilans de clôture les lit une fois, pour le plus récent, et les leur passe.
	 *
	 * `amountImported` est la part des écritures sans tiers reprise d'un FEC sans compte auxiliaire.
	 */
	public static function getThirdPartyOperations(\financialYear\FinancialYear $eFinancialYear): \Collection {

		$amount = 'IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount)';

		$cOperation = \journal\Operation::model()
			->select([
				'financialYear',
				'accountLabel',
				'thirdParty',
				'isOpening',
				'amount' => new \Sql('SUM('.$amount.')', 'float'),
				'amountImported' => new \Sql('SUM(IF(thirdParty IS NULL AND hash LIKE "%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT.'", '.$amount.', 0))', 'float'),
				'descriptionFirst' => self::getDescriptionFirstSql(),
			])
			->where(new \Sql(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES)))
			->whereFinancialYear('IN', \financialYear\FinancialYearLib::getAllUntil($eFinancialYear))
			->group(['financialYear', 'accountLabel', 'thirdParty', 'isOpening'])
			->getCollection();

		self::dropImportedWithThirdPartyCodes($cOperation);

		return $cOperation;

	}

	/**
	 * Remet à zéro `amountImported` pour les exercices dont un FEC nomme ses comptes auxiliaires. Les fichiers
	 * ne se lisent que si un compte porte à la fois une part reprise sans tiers et un tiers nommé, le seul cas
	 * où offsetImported() a quelque chose à compenser.
	 */
	private static function dropImportedWithThirdPartyCodes(\Collection $cOperation): void {

		$accountLabelsNamed = [];
		$financialYears = [];

		foreach($cOperation as $eOperation) {

			if($eOperation['thirdParty']->notEmpty()) {
				$accountLabelsNamed[$eOperation['accountLabel']] = TRUE;
			}

		}

		foreach($cOperation as $eOperation) {

			if($eOperation['amountImported'] !== 0.0 and isset($accountLabelsNamed[$eOperation['accountLabel']])) {
				$financialYears[$eOperation['financialYear']['id']] = $eOperation['financialYear'];
			}

		}

		$financialYearIds = ($financialYears === []) ? [] : \financialYear\ImportLib::getFinancialYearsWithoutThirdPartyCode(new \Collection($financialYears));

		foreach($cOperation as $eOperation) {

			if(in_array($eOperation['financialYear']['id'], $financialYearIds) === FALSE) {
				$eOperation['amountImported'] = 0.0;
			}

		}

	}

	/**
	 * Le libellé d'un compte que le plan ne nomme pas est celui que l'écran montrait : sa ligne
	 * d'à-nouveau, à défaut sa première écriture par date puis par identifiant. Chaque groupe rend sa
	 * première ligne précédée de sa clé d'ordre, si bien que min() départage aussi en PHP les groupes
	 * d'un même compte (tiers, à-nouveau), et extractDescription() retire la clé.
	 */
	private static function getDescriptionFirstSql(): \Sql {

		return new \Sql('MIN(CONCAT(IF(isOpening, 0, 1), date, LPAD(id, 10, "0"), description))');

	}

	private static function extractDescription(?string $descriptionFirst): ?string {

		// La clé d'ordre : un chiffre pour l'à-nouveau, la date sur 10 caractères, l'identifiant sur 10
		return ($descriptionFirst === NULL) ? NULL : substr($descriptionFirst, 21);

	}

	private static function appendThirdPartyBalances(\Collection $cOperationBalance, \financialYear\FinancialYear $eFinancialYear, array $balances, array $imported, array $moved, array $descriptions): void {

		foreach($balances as $accountLabel => $amounts) {

			$amountsInitial = $amounts;
			[$amounts, $amountRemaining, $amountOffset, $amountOpposed, $amountsNamed] = self::offsetImported($amounts, $imported[$accountLabel] ?? 0.0);

			foreach($amounts as $thirdParty => $amount) {

				$cOperationBalance->append(new \journal\Operation([
					'financialYear' => $eFinancialYear,
					'accountLabel' => (string)$accountLabel,
					'thirdParty' => ($thirdParty === '') ? new \thirdParty\ThirdParty() : new \thirdParty\ThirdParty(['id' => $thirdParty]),
					'amount' => $amount,
					'amountNamed' => $amountsNamed[$thirdParty],
					'amountInitial' => $amountsInitial[$thirdParty],
					'amountOffset' => $amountOffset,
					'amountOpposed' => $amountOpposed,
					'descriptionFirst' => $descriptions[$accountLabel] ?? NULL,
					// Un solde sans mouvement ni à-nouveau à son nom : la part sans tiers d'un à-nouveau par compte
					'eFinancialYearLast' => $moved[$accountLabel][$thirdParty] ?? new \financialYear\FinancialYear(),
				]));

			}

			if($amountRemaining !== 0.0) {

				$cOperationBalance->append(new \journal\Operation([
					'financialYear' => $eFinancialYear,
					'accountLabel' => (string)$accountLabel,
					'thirdParty' => new \thirdParty\ThirdParty(),
					'amount' => $amountRemaining,
					'amountNamed' => 0.0,
					'amountInitial' => 0.0,
					'amountOffset' => $amountOffset,
					'amountOpposed' => $amountOpposed,
					'descriptionFirst' => $descriptions[$accountLabel] ?? NULL,
					'eFinancialYearLast' => new \financialYear\FinancialYear(),
				]));

			}

		}

	}

	/**
	 * Ce qui reste, dans un solde sans tiers, de la part reprise d'un FEC sans compte auxiliaire : rien quand le
	 * solde a changé de sens, et jamais plus que lui.
	 */
	private static function boundImported(float $amountImported, float $amountWithout): float {

		if(round($amountImported * $amountWithout, 4) <= 0.0) {
			return 0.0;
		}

		return ($amountWithout > 0.0) ? round(min($amountImported, $amountWithout), 2) : round(max($amountImported, $amountWithout), 2);

	}

	/**
	 * Compense la part sans tiers d'un compte reprise d'un FEC sans compte auxiliaire ($amountImported) avec
	 * les tiers de sens contraire, dans la limite de cette part et de ce qu'il en reste au solde sans tiers.
	 * Deux tiers nommés ne se compensent jamais entre eux (PCG art. 112-2).
	 *
	 * Quand plusieurs tiers dépassent ensemble la part compensée, rien ne dit lesquels elle a réglés : ce qui
	 * reste d'eux est rendu à part, sans tiers. Les derniers soldes rendus gardent alors ces tiers et leur montant
	 * d'avant compensation, pour l'écran qui les nomme.
	 *
	 * @param array<string|int, float> $amounts Les soldes du compte par tiers, '' sans tiers
	 * @return array{array<string|int, float>, float, float, float, array<string|int, float>} Les soldes, ce qui
	 * reste des tiers compensés sans qu'on sache duquel, le montant sans tiers compensé (débit moins crédit), celui
	 * qu'une part sans tiers non compensée laisse à l'actif et au passif, et les soldes où les tiers en partie
	 * compensés gardent le leur
	 */
	private static function offsetImported(array $amounts, float $amountImported): array {

		$amountWithout = round($amounts[''] ?? 0.0, 2);

		if($amountWithout === 0.0) {
			return [$amounts, 0.0, 0.0, 0.0, $amounts];
		}

		$sign = ($amountWithout > 0.0) ? 1 : -1;
		$amountImported = self::boundImported($amountImported, $amountWithout);

		$opposed = array_filter($amounts, fn(float $amount, string|int $thirdParty) => $thirdParty !== '' and round($amount * $sign, 2) < 0.0, ARRAY_FILTER_USE_BOTH);
		$amountOpposed = round(-$sign * array_sum($opposed), 2);

		$amountOffset = min(abs($amountImported), $amountOpposed);

		if($amountOffset === 0.0) {
			return [$amounts, 0.0, 0.0, min(abs($amountWithout), $amountOpposed), $amounts];
		}

		$amounts[''] = round($amountWithout - $sign * $amountOffset, 2);
		$amountRemaining = round($amountOpposed - $amountOffset, 2);

		foreach($opposed as $thirdParty => $amount) {
			$amounts[$thirdParty] = 0.0;
		}

		if(count($opposed) === 1) {
			$amounts[array_key_first($opposed)] = -$sign * $amountRemaining;
			$amountRemainingWithout = 0.0;
		} else {
			$amountRemainingWithout = -$sign * $amountRemaining;
		}

		$amountsNamed = ($amountRemaining === 0.0) ? $amounts : array_replace($amounts, $opposed);

		return [$amounts, $amountRemainingWithout, $sign * $amountOffset, min(abs($amounts['']), $amountRemaining), $amountsNamed];

	}

	/**
	 * Les comptes de tiers dont une part sans tiers fait face à des tiers de sens contraire, au bilan de
	 * l'exercice : `offset`, le montant compensé, retiré de l'actif et du passif (offsetImported()), et
	 * `opposed`, celui qui reste des deux côtés. Un compte sans l'un ni l'autre n'y figure pas.
	 *
	 * @param \Collection $cOperationThirdParty les écritures de getThirdPartyOperations(), lues par l'appelant qui rend aussi le bilan
	 * @return array<string, array{offset: float, opposed: float}>
	 */
	public static function getThirdPartyOffsets(\financialYear\FinancialYear $eFinancialYear, bool $isOpening, \Collection $cOperationThirdParty = new \Collection()): array {

		$offsets = [];

		foreach(self::getThirdPartyBalances($eFinancialYear, new \financialYear\FinancialYear(), $isOpening, $cOperationThirdParty) as $eOperation) {

			if($eOperation['amountOffset'] !== 0.0 or $eOperation['amountOpposed'] > 0.0) {
				$offsets[$eOperation['accountLabel']] = ['offset' => abs($eOperation['amountOffset']), 'opposed' => $eOperation['amountOpposed']];
			}

		}

		ksort($offsets, SORT_STRING);

		return $offsets;

	}

	/**
	 * Ce que chaque compte collectif de tiers porte à l'actif et au passif du bilan à la clôture de l'exercice, ou à son
	 * ouverture si $isOpening, avec le solde de chacun de ses tiers d'avant la compensation (offsetImported()) : une
	 * compensation différente à la clôture et à l'ouverture ne fait pas différer le tiers.
	 *
	 * @param \Collection $cOperationThirdParty les écritures de getThirdPartyOperations(), lues par l'appelant qui juge plusieurs bilans
	 * @return array<string, array{debit: float, credit: float, thirdParties: array<int, float>}>
	 */
	public static function getThirdPartySides(\financialYear\FinancialYear $eFinancialYear, bool $isOpening, \Collection $cOperationThirdParty = new \Collection()): array {

		$sides = [];

		foreach(self::getThirdPartyBalances($eFinancialYear, new \financialYear\FinancialYear(), $isOpening, $cOperationThirdParty) as $eOperation) {

			$accountLabel = $eOperation['accountLabel'];

			$sides[$accountLabel] ??= ['debit' => 0.0, 'credit' => 0.0, 'thirdParties' => []];
			$sides[$accountLabel]['debit'] = round($sides[$accountLabel]['debit'] + max(0.0, $eOperation['amount']), 2);
			$sides[$accountLabel]['credit'] = round($sides[$accountLabel]['credit'] + max(0.0, -$eOperation['amount']), 2);

			if($eOperation['thirdParty']->notEmpty() and round($eOperation['amountInitial'], 2) !== 0.0) {
				$sides[$accountLabel]['thirdParties'][$eOperation['thirdParty']['id']] = round($eOperation['amountInitial'], 2);
			}

		}

		return $sides;

	}

	/**
	 * Les écritures sans tiers de ces comptes qui acceptent encore un tiers, par compte, dans la limite de ce que le
	 * livre-journal sait filtrer. Une écriture validée ou rattachée à une déclaration de TVA le refuse. À l'ouverture,
	 * les montants ne viennent que des à-nouveaux : un mouvement de l'année n'y changerait rien. Un à-nouveau dont
	 * l'exercice précédent nomme déjà les tiers n'est pas proposé : getThirdPartyBalances() reprend ces tiers. Une
	 * écriture qui laisse chaque compte inchangé non plus : elle déplace un montant vers un tiers, et la ligne sans
	 * tiers qui l'annule doit le rester.
	 *
	 * @param array<int, string> $accountLabels
	 * @param \Collection $cOperationThirdParty les écritures de getThirdPartyOperations(), lues par l'appelant qui rend aussi le bilan
	 * @return array<string, array<int, string>> les groupes d'écritures de chaque compte qui en a
	 */
	public static function getHashesWithoutThirdParty(\financialYear\FinancialYear $eFinancialYear, bool $isOpening, array $accountLabels, \Collection $cOperationThirdParty = new \Collection()): array {

		if($accountLabels === [] or $eFinancialYear->acceptAdd() === FALSE) {
			return [];
		}

		$cOperation = \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereFinancialYear($eFinancialYear)
			->whereThirdParty(NULL)
			->whereNumber(NULL)
			->whereAccountLabel('IN', $accountLabels)
			->whereIsOpening(TRUE, if: $isOpening)
			->sort(['date' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$openingsWithoutThirdParty = [];

		foreach(self::getThirdPartyBalances($eFinancialYear, new \financialYear\FinancialYear(), TRUE, $cOperationThirdParty) as $eOperation) {

			if($eOperation['thirdParty']->empty() and (round($eOperation['amount'], 2) !== 0.0 or $eOperation['amountOffset'] !== 0.0)) {
				$openingsWithoutThirdParty[$eOperation['accountLabel']] = TRUE;
			}

		}

		$cOperationMovement = \journal\Operation::model()
			->select([
				'hash',
				'accountLabel',
				'balance' => new \Sql('ROUND(SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount)), 2)', 'float'),
			])
			->whereFinancialYear($eFinancialYear)
			->whereHash('IN', array_unique($cOperation->getColumn('hash')))
			->group(['hash', 'accountLabel'])
			->having('balance != 0')
			->getCollection();

		$hashesMoving = array_flip($cOperationMovement->getColumn('hash'));

		$hashes = [];

		foreach($cOperation as $eOperation) {

			if($eOperation['isOpening'] and isset($openingsWithoutThirdParty[$eOperation['accountLabel']]) === FALSE) {
				continue;
			}

			if(isset($hashesMoving[$eOperation['hash']]) and $eOperation->acceptUpdateQuick()) {
				$hashes[$eOperation['accountLabel']][$eOperation['hash']] = $eOperation['hash'];
			}

		}

		return array_map(fn(array $hashesAccount) => array_slice(array_values($hashesAccount), 0, \journal\OperationLib::HASH_LIMIT), $hashes);

	}

	/**
	 * Les écritures sans tiers des comptes où plus aucune n'accepte de tiers, par compte : la nouvelle écriture annule leur
	 * montant, et il faut les retrouver parmi toutes celles du compte. Sur un compte compensé, celles d'un FEC n'y sont
	 * pas : leur part est déjà retirée du bilan (offsetImported()), et l'annuler une seconde fois la ferait revenir.
	 *
	 * @param array<string, array> $offsets les comptes en cause, tels que getThirdPartyOffsets() les rend
	 * @return array<string, array<int, string>> les groupes d'écritures de chaque compte qui en a
	 */
	public static function getHashesLocked(\financialYear\FinancialYear $eFinancialYear, bool $isOpening, array $offsets): array {

		if($offsets === [] or $eFinancialYear->acceptAdd() === FALSE) {
			return [];
		}

		return self::getHashesUnnamed(
			$eFinancialYear,
			$isOpening,
			array_map(strval(...), array_keys($offsets)),
			fn(string $accountLabel, bool $isImported) => ($offsets[$accountLabel]['offset'] > 0.0 and $isImported) === FALSE
		);

	}

	/**
	 * Les écritures sans tiers qui changent le solde de ces comptes, par compte, dans la limite de ce que le livre-journal
	 * sait filtrer.
	 *
	 * @param array<int, string> $accountLabels
	 * @param \Closure(string, bool): bool $accept Le compte, et si l'écriture vient d'un FEC
	 * @return array<string, array<int, string>> les groupes d'écritures de chaque compte qui en a
	 */
	public static function getHashesUnnamed(\financialYear\FinancialYear $eFinancialYear, bool $isOpening, array $accountLabels, \Closure $accept): array {

		if($accountLabels === []) {
			return [];
		}

		$cOperation = \journal\Operation::model()
			->select([
				'hash',
				'accountLabel',
				'balance' => new \Sql('ROUND(SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount)), 2)', 'float'),
			])
			->whereFinancialYear($eFinancialYear)
			->whereThirdParty(NULL)
			->whereAccountLabel('IN', $accountLabels)
			->whereIsOpening(TRUE, if: $isOpening)
			->group(['hash', 'accountLabel'])
			->having('balance != 0')
			->sort(['hash' => SORT_ASC])
			->getCollection();

		$hashes = [];

		foreach($cOperation as $eOperation) {
			if($accept($eOperation['accountLabel'], str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_FEC_IMPORT))) {
				$hashes[$eOperation['accountLabel']][] = $eOperation['hash'];
			}
		}

		return array_map(fn(array $hashesAccount) => array_slice($hashesAccount, 0, \journal\OperationLib::HASH_LIMIT), $hashes);

	}

	// Une écriture appartient à l'exercice qui la porte, même datée hors de ses bornes
	private static function applyFinancialYearsCondition(\financialYear\FinancialYear $eFinancialYear, \financialYear\FinancialYear $eFinancialYearComparison): \journal\OperationModel {

		if($eFinancialYearComparison->empty()) {
			return \journal\Operation::model()->whereFinancialYear($eFinancialYear);
		} else {
			return \journal\Operation::model()->whereFinancialYear('IN', [$eFinancialYear['id'], $eFinancialYearComparison['id']]);
		}

	}

}
