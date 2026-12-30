<?php
namespace financialYear;

/**
 * Pose la règle de TVA des écritures qu'un FEC a déposées sans elle, avant que l'import la déduise du compte (août 2026) :
 * une déclaration calculée dans OTF laisse ces lignes dehors.
 */
class RepriseVatRuleLib {

	/**
	 * Les comptes où la taxe d'une vente peut attendre son encaissement. Avec une règle, la vente entrerait dans la
	 * déclaration dès son écriture, alors que la taxe d'une vente agricole n'est exigible qu'à l'encaissement
	 * (CGI, art. 298 bis, I, 2°).
	 */
	private const array PENDING_VAT_CLASSES = ['44575', \account\AccountSetting::VAT_CHARGES_TO_COLLECT_CLASS, \account\AccountSetting::VAT_SELL_PENDING_CLASS];

	/** Les comptes de TVA dont un crédit se comprend sans vente à déclarer. */
	private const array KNOWN_VAT_CLASSES = [
		\account\AccountSetting::VAT_BUY_CLASS_PREFIX, \account\AccountSetting::VAT_SELL_CLASS_PREFIX, \account\AccountSetting::VAT_DEPOSIT_CLASS,
		\account\AccountSetting::VAT_REIMBURSE_CLASS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \account\AccountSetting::VAT_BUY_PENDING_CLASS,
	];

	/** Ce que l'import dit taxé à la vente : les ventes, les redevances (751) et l'escompte accordé, qui réduit une vente. */
	private const array SALE_CLASSES = [\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS, '751', \account\AccountSetting::CHARGE_ESCOMPTES_ACCOUNT_CLASS];

	/** Ce que les arrondis d'une écriture peuvent écarter entre la taxe du fichier et celle de la déclaration, en euros. */
	private const float TAX_ROUNDING = 0.05;

	/** Le même écart, additionné sur l'exercice. */
	private const float TAX_ROUNDING_YEAR = 1.0;

	/**
	 * L'exercice reste ouvert et aucune de ses déclarations n'est enregistrée : un montant déjà déclaré ne se recalcule pas.
	 * Les à-nouveaux n'entrent pas, leur TVA est celle d'un exercice antérieur.
	 *
	 * Une écriture est reprise en entier, par la règle de l'import et par ImportLib::matchVatOperations(). Ses liens de TVA
	 * sont refaits aussi : l'appariement d'alors a pu donner la taxe d'un achat à la vente de la même écriture.
	 * Pour un achat, un lien que l'appariement du jour ne retrouve pas est gardé quand il est cohérent (keepPurchaseLinks()).
	 * Une vente sans aucune taxe reste telle quelle et est nommée (restoreSales()).
	 * Une écriture dont une ligne porte déjà une règle a été reprise depuis l'import et reste telle quelle.
	 * La pièce qui solde la TVA d'une période reste sans règle : sa taxe est déjà comptée par les ventes et les achats.
	 * Une vente dont la taxe ne peut pas être reprise arrête tout l'exercice : les achats entreraient sans elle, et la
	 * déclaration demanderait un crédit qui n'est pas dû. C'est une taxe sur un compte d'attente ou absent du plan, une taxe
	 * sans sa base, ou une taxe que la déclaration ne retrouverait pas.
	 */
	public static function run(\structure\Structure $eStructure, FinancialYear $eFinancialYear, bool $write, \Closure $out): void {

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out(str_repeat('=', 78));

		\journal\Operation::model()->beginTransaction();

		try {

			FinancialYear::model()->lockForUpdate($eFinancialYear);

			$refused = self::getRefusals($eFinancialYear);

			if($refused !== []) {
				if(isset($refused['vatDeclarationDraft'])) {
					$out('Une déclaration en brouillon garde les montants d\'avant : la supprimer, relancer, puis la refaire.');
				}
				throw new \Exception('La TVA de l\'exercice #'.$eFinancialYear['id'].' ne se reprend pas ('.implode(', ', array_keys($refused)).') : rien n\'est écrit.');
			}

			$nPiece = self::apply($eStructure, $eFinancialYear, $out);

		} catch(\Exception $e) {

			\journal\Operation::model()->rollBack();
			throw $e;

		}

		if($write === FALSE or $nPiece === 0) {

			\journal\Operation::model()->rollBack();
			$out($nPiece === 0 ?
				'Aucune écriture importée sans règle de TVA à reprendre : rien à faire.' :
				'DRY-RUN : relancer avec write=1 pour poser la règle de TVA de ces '.$nPiece.' écritures.');
			return;

		}

		\journal\Operation::model()->commit();

		FinancialYearLib::deleteCache($eStructure);

		$out('Règle de TVA posée sur '.$nPiece.' écritures.');

	}

	/** @return int le nombre d'écritures reprises */
	private static function apply(\structure\Structure $eStructure, FinancialYear $eFinancialYear, \Closure $out): int {

		$cOperationBefore = self::getOperations($eFinancialYear);
		$hashesSettlement = self::getSettlementHashes($cOperationBefore);
		$hashesPending = self::getPendingHashes($cOperationBefore, $hashesSettlement);
		$rules = array_diff_key(self::getRules($eStructure, $eFinancialYear, $cOperationBefore), array_flip($hashesSettlement));

		self::reportAside('écritures laissées à part, TVA en attente, sans compte au plan ou autoliquidée', $cOperationBefore, $hashesPending, $out);
		self::reportAside('écritures de liquidation de la TVA, laissées sans règle', $cOperationBefore, $hashesSettlement, $out);

		if($hashesPending !== []) {
			throw new \Exception('La TVA de l\'exercice #'.$eFinancialYear['id'].' ne se reprend pas, écritures dont la taxe est sur un compte d\'attente, absente du plan ou autoliquidée : '.count($hashesPending).'. Les achats entreraient sans cette taxe dans la déclaration, rien n\'est écrit.');
		}

		if($rules === []) {
			return 0;
		}

		self::write($eStructure, $eFinancialYear, $cOperationBefore, $rules);

		$hashesSale = self::restoreSales($eStructure, $cOperationBefore, self::getOperations($eFinancialYear, array_keys($rules)));
		$rules = array_diff_key($rules, array_flip($hashesSale));

		self::reportAside('écritures laissées à part, vente sans taxe ou taxe collectée qui ne se retrouve pas', $cOperationBefore, $hashesSale, $out);

		$nSaleTaxed = count(array_filter($hashesSale, fn(string $hash) => self::hasCollectedTax($cOperationBefore[$hash])));

		if($nSaleTaxed > 0) {
			throw new \Exception('La TVA de l\'exercice #'.$eFinancialYear['id'].' ne se reprend pas, écritures dont la taxe collectée ne se retrouve pas : '.$nSaleTaxed.'. Les achats entreraient sans cette taxe dans la déclaration, rien n\'est écrit.');
		}

		if($rules === []) {
			return 0;
		}

		$cOperationAfter = self::getOperations($eFinancialYear, array_keys($rules));

		self::checkTaxGaps($eStructure, $eFinancialYear, $cOperationAfter, $out);

		['links' => $links, 'rates' => $rates] = self::report($cOperationBefore, $cOperationAfter, $out);

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_VAT_RULE, [
			'financialYear' => $eFinancialYear,
			'nPiece' => count($rules),
			'nOperation' => array_sum(array_map(fn(array $rulesHash) => count($rulesHash), $rules)),
			'links' => $links,
			'rates' => $rates,
		]);

		return count($rules);

	}

	/** Ce qui ferme la reprise, relu sous le verrou de l'exercice. */
	private static function getRefusals(FinancialYear $eFinancialYear): array {

		$eFinancialYearRead = FinancialYear::model()
			->select(['id', 'status', 'closeDate'])
			->whereId($eFinancialYear)
			->get();

		return array_filter([
			'closed' => (int)($eFinancialYearRead['status'] !== FinancialYear::OPEN or $eFinancialYearRead['closeDate'] !== NULL),
			'vatDeclarationDraft' => self::getDeclarationModel($eFinancialYear)
				->whereStatus(\vat\Declaration::DRAFT)
				->count(),
			'vatDeclaration' => self::getDeclarationModel($eFinancialYear)
				->whereStatus('!=', \vat\Declaration::DRAFT)
				->count(),
			'vatAttached' => \journal\Operation::model()
				->whereFinancialYear($eFinancialYear)
				->whereVatDeclaration('!=', NULL)
				->count(),
		]);

	}

	/** Une déclaration en année civile couvre deux exercices décalés et n'est rattachée qu'à l'un : ses dates comptent aussi. */
	private static function getDeclarationModel(FinancialYear $eFinancialYear): \vat\DeclarationModel {

		return \vat\Declaration::model()
			->or(
				fn() => $this->whereFinancialYear($eFinancialYear),
				fn() => $this->whereFrom('<=', $eFinancialYear['endDate'])->whereTo('>=', $eFinancialYear['startDate']),
			);

	}

	/** Les lignes importées hors à-nouveaux, par écriture. */
	private static function getOperations(FinancialYear $eFinancialYear, ?array $hashes = NULL): \Collection {

		return \journal\Operation::model()
			->select(['id', 'hash', 'date', 'accountNumber', 'accountLabel', 'type', 'amount', 'vatRule', 'vatRate', 'vatAccountNumber', 'operation'])
			->whereFinancialYear($eFinancialYear)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
			->whereHash('IN', $hashes, if: $hashes !== NULL)
			->whereIsOpening(FALSE)
			->sort(['id' => SORT_ASC])
			->getCollection(index: ['hash', 'id']);

	}

	/**
	 * Les écritures sans règle dont une taxe collectée ne serait pas déclarée, sans que rien le montre :
	 * - elle est sur un compte d'attente, le 4458 sans subdivision compris ;
	 * - elle est au crédit d'un compte de TVA que la déclaration ne lit pas, 44551 ou 445 nu ;
	 * - elle est rattachée au 445 faute de compte au plan (44573, 44576) : la déclaration ne lit pas une taxe au 445, et
	 *   cette étape ne change aucun compte ;
	 * - un achat est autoliquidé : la déduction entrerait sans la taxe due.
	 */
	private static function getPendingHashes(\Collection $ccOperation, array $hashesSettlement): array {

		$hashes = [];
		$pendingLabel = \account\AccountLabelLib::pad(\account\AccountSetting::VAT_TO_REGULATE_CLASS);

		foreach($ccOperation as $hash => $cOperation) {

			if(
				$cOperation->contains(fn(\journal\Operation $e) => $e['vatRule'] !== NULL)
				or in_array($hash, $hashesSettlement, TRUE)
			) {
				continue;
			}

			$isPending = $cOperation->contains(fn(\journal\Operation $e) => (
				$e['accountLabel'] === $pendingLabel
				or self::isUnknownTax($e)
				or array_any(self::PENDING_VAT_CLASSES, fn(string $class) => \account\AccountLabelLib::isFromClass($e['accountLabel'], $class))
				or (
					$e['accountNumber'] === (string)\account\AccountSetting::VAT_CLASS
					and \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_SELL_CLASS_PREFIX)
				)
			));

			$isReverseCharge = (
				$cOperation->contains(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS))
				or (
					$cOperation->contains(fn(\journal\Operation $e) => self::isProduct($e)) === FALSE
					and self::hasLine($cOperation, \account\AccountSetting::VAT_SELL_CLASS_PREFIX, \journal\Operation::CREDIT)
					and self::hasLine($cOperation, \account\AccountSetting::VAT_BUY_CLASS_PREFIX, \journal\Operation::DEBIT)
				)
			);

			if($isPending or $isReverseCharge) {
				$hashes[] = $hash;
			}

		}

		return $hashes;

	}

	private static function isSale(\journal\Operation $eOperation): bool {

		return array_any(self::SALE_CLASSES, fn(int|string $class) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)$class));

	}

	/** Une taxe au crédit d'un compte de TVA qui n'est ni déductible, ni collectée, ni un acompte, un remboursement ou une charge en attente. */
	private static function isUnknownTax(\journal\Operation $eOperation): bool {

		return (
			$eOperation['type'] === \journal\Operation::CREDIT
			and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::VAT_CLASS)
			and array_any(self::KNOWN_VAT_CLASSES, fn(string $class) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $class)) === FALSE
		);

	}

	private static function hasSale(\Collection $cOperation): bool {

		return $cOperation->contains(fn(\journal\Operation $e) => self::isSale($e));

	}

	/** Une taxe qui n'est pas déductible : un FEC la met parfois au 44551 ou au 445 nu. */
	private static function hasCollectedTax(\Collection $cOperation): bool {

		return $cOperation->contains(fn(\journal\Operation $e) => (
			\account\AccountLabelLib::isFromClass($e['accountLabel'], (string)\account\AccountSetting::VAT_CLASS)
			and \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_PREFIX) === FALSE
		));

	}

	private static function hasLine(\Collection $cOperation, string $class, string $type): bool {

		return $cOperation->contains(fn(\journal\Operation $e) => (
			$e['type'] === $type
			and \account\AccountLabelLib::isFromClass($e['accountLabel'], $class)
			and \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_CREDIT_CLASS) === FALSE
		));

	}

	/**
	 * Les écritures sans règle qui soldent la TVA d'une période : la collectée au débit, la déductible au crédit, et face à
	 * elles la taxe à payer, le crédit reporté ou son remboursement. Une période sans vente n'a pas la première, une période
	 * sans achat n'a pas la deuxième.
	 */
	private static function getSettlementHashes(\Collection $ccOperation): array {

		$hashes = [];

		foreach($ccOperation as $hash => $cOperation) {

			$hasCollected = self::hasLine($cOperation, \account\AccountSetting::VAT_SELL_CLASS_PREFIX, \journal\Operation::DEBIT);
			$hasDeductible = self::hasLine($cOperation, \account\AccountSetting::VAT_BUY_CLASS_PREFIX, \journal\Operation::CREDIT);
			$hasBalance = $cOperation->contains(fn(\journal\Operation $e) => array_any(
				[\account\AccountSetting::VAT_SETTLEMENT_CLASS_PREFIX, \account\AccountSetting::VAT_CREDIT_CLASS, \account\AccountSetting::VAT_REIMBURSE_CLASS],
				fn(string $class) => \account\AccountLabelLib::isFromClass($e['accountLabel'], $class),
			));

			if(
				$cOperation->contains(fn(\journal\Operation $e) => $e['vatRule'] !== NULL) === FALSE
				and self::hasSale($cOperation) === FALSE
				and (($hasCollected and $hasDeductible) or (($hasCollected or $hasDeductible) and $hasBalance))
			) {
				$hashes[] = $hash;
			}

		}

		return $hashes;

	}

	private static function reportAside(string $label, \Collection $ccOperation, array $hashes, \Closure $out): void {

		$out($label.'  '.count($hashes));

		foreach($hashes as $hash) {

			$lines = [];

			foreach($ccOperation[$hash] as $eOperation) {
				$lines[] = $eOperation['accountLabel'].' '.$eOperation['type'].' '.number_format($eOperation['amount'], 2, '.', '');
			}

			$out('  '.$hash.' du '.$ccOperation[$hash]->first()['date'].' : '.implode(', ', $lines));

		}

	}

	/** La règle que l'import pose aujourd'hui sur chaque ligne, pour les écritures qui n'en portent aucune. */
	private static function getRules(\structure\Structure $eStructure, FinancialYear $eFinancialYear, \Collection $ccOperation): array {

		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);
		$cConfigurationHistory = \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat');

		$rules = [];

		foreach($ccOperation as $hash => $cOperation) {

			if($cOperation->contains(fn(\journal\Operation $e) => $e['vatRule'] !== NULL)) {
				continue;
			}

			$rulesHash = [];

			foreach($cOperation as $eOperation) {

				$hasVat = \structure\ConfigurationLib::getHasVatByHistory($eStructure, $cConfigurationHistory, [$eOperation['date']])[$eOperation['date']];

				$rulesHash[$eOperation['id']] = ($hasVat === FALSE) ?
					\journal\Operation::VAT_0 :
					\account\AccountLib::getVatRuleByClass($cAccount[$eOperation['accountNumber']] ?? new \account\Account(), $eFinancialYear);

			}

			// Un virement entre banques n'a pas de règle à l'import non plus ; une vente sur un compte absent du plan se nomme
			if(array_filter($rulesHash) !== [] or self::hasSale($cOperation)) {
				$rules[$hash] = $rulesHash;
			}

		}

		return $rules;

	}

	private static function write(\structure\Structure $eStructure, FinancialYear $eFinancialYear, \Collection $ccOperation, array $rules): void {

		foreach($rules as $hash => $rulesHash) {

			foreach($rulesHash as $id => $rule) {

				$values = ['vatRule' => $rule, 'vatRate' => 0.0, 'vatAccountNumber' => NULL];

				if(ImportLib::isVatOperationToMatch($ccOperation[$hash][$id]['accountLabel'])) {
					$values['operation'] = new \journal\Operation();
				}

				self::updateOperation($id, $values);

			}

		}

		ImportLib::matchVatOperations($eStructure, $eFinancialYear, array_keys($rules));

		self::keepPurchaseLinks($ccOperation, self::getOperations($eFinancialYear, array_keys($rules)));
		self::linkOnlyProduct($eStructure, self::getOperations($eFinancialYear, array_keys($rules)));

	}

	/**
	 * L'appariement ne cherche la base d'une taxe que sur un compte qui a une TVA au plan : la taxe d'un 758 reste seule, et
	 * hors de la déclaration. Quand l'écriture a un seul produit, une seule taxe collectée et un taux légal qui la redonne,
	 * c'est sa base, quel que soit le compte. Un autre taux possible ou un sens contraire se voit après (isTaxFound()).
	 */
	private static function linkOnlyProduct(\structure\Structure $eStructure, \Collection $ccOperation): void {

		$vatRates = array_filter(\product\ProductSetting::getVatRates($eStructure));

		foreach($ccOperation as $cOperation) {

			$cOperationTax = $cOperation->find(fn(\journal\Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::VAT_SELL_CLASS_PREFIX));
			$cOperationProduct = $cOperation->find(fn(\journal\Operation $e) => self::isProduct($e));

			if($cOperationTax->count() !== 1 or $cOperationProduct->count() !== 1) {
				continue;
			}

			$eOperationTax = $cOperationTax->first();
			$eOperationProduct = $cOperationProduct->first();

			if(
				$eOperationTax['operation']->notEmpty()
				or $eOperationTax['vatRule'] !== \journal\Operation::VAT_STD_COLLECTED
			) {
				continue;
			}

			$vatRatesFound = array_filter($vatRates, fn(int|float $vatRate) => self::isRounding($eOperationTax['amount'] - $eOperationProduct['amount'] * $vatRate / 100));

			if($vatRatesFound === []) {
				continue;
			}

			self::updateOperation($eOperationTax['id'], ['operation' => $eOperationProduct]);
			self::updateOperation($eOperationProduct['id'], [
				'vatRule' => \journal\Operation::VAT_STD_COLLECTED,
				'vatRate' => (float)array_first($vatRatesFound),
				'vatAccountNumber' => $eOperationTax['accountNumber'],
			]);

		}

	}

	/** Écrit sur une ligne neuve : les lignes lues gardent leurs valeurs, que le compte rendu et la trace comparent. */
	private static function updateOperation(int $id, array $values): void {

		\journal\OperationLib::update(new \journal\Operation(['id' => $id] + $values), array_keys($values));

	}

	/**
	 * Rend sa contrepartie à la taxe d'un achat que l'appariement du jour laisse seule : il ne donne qu'une taxe par ligne HT,
	 * alors qu'un achat peut en avoir deux, et écarte un taux au-dessus du maximum légal. Sans lien, cette taxe sortirait de
	 * la déclaration, qui ne lit que son montant. Le lien d'avant ne vaut que vers une ligne HT de la même écriture, de même
	 * sens, et dont le compte a une TVA. La ligne HT garde alors son taux d'avant, si l'appariement ne lui en a pas donné un.
	 */
	private static function keepPurchaseLinks(\Collection $ccOperationBefore, \Collection $ccOperationAfter): void {

		$vatClasses = \account\AccountLib::getVatClasses();

		foreach($ccOperationAfter as $hash => $cOperation) {

			foreach($cOperation as $eOperation) {

				$eOperationBefore = $ccOperationBefore[$hash][$eOperation['id']];

				if(
					\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_PREFIX) === FALSE
					or $eOperation['operation']->notEmpty()
					or $eOperationBefore['operation']->empty()
					or $cOperation->offsetExists($eOperationBefore['operation']['id']) === FALSE
				) {
					continue;
				}

				$eOperationOrigin = $cOperation[$eOperationBefore['operation']['id']];

				if(
					$eOperationOrigin['type'] !== $eOperation['type']
					or \account\AccountLib::getVatClassForClass((string)$eOperationOrigin['accountNumber'], $vatClasses) === NULL
				) {
					continue;
				}

				self::updateOperation($eOperation['id'], ['operation' => $eOperationOrigin]);

				if($eOperationOrigin['vatAccountNumber'] === NULL) {

					$eOperationOriginBefore = $ccOperationBefore[$hash][$eOperationOrigin['id']];

					self::updateOperation($eOperationOrigin['id'], [
						'vatRate' => $eOperationOriginBefore['vatRate'],
						'vatAccountNumber' => $eOperationOriginBefore['vatAccountNumber'],
					]);

				}

			}

		}

	}

	/**
	 * L'écart entre la taxe du fichier et celle que la déclaration calcule, sur la base au taux légal le plus proche. Une
	 * écriture qui réunit les ventes d'une journée cumule leurs arrondis ; deux taxes pour une ligne, ou deux taux mêlés
	 * dans une ligne, écartent davantage.
	 */
	private static function getTaxGap(\structure\Structure $eStructure, \Collection $cOperation): float {

		$gap = 0.0;

		foreach($cOperation as $eOperation) {

			$amount = ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount'];

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_SELL_CLASS_PREFIX)) {
				$gap += $amount;
			} else if(self::isTaxed($eOperation)) {
				$gap -= $amount * \vat\VatLib::getClosestVatRate($eStructure, $eOperation['vatRate']) / 100;
			}

		}

		return $gap;

	}

	private static function isProduct(\journal\Operation $eOperation): bool {

		return \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::PRODUCT_ACCOUNT_CLASS);

	}

	/** La base d'une taxe collectée : une vente, un autre produit, ou une charge refacturée. */
	private static function isTaxed(\journal\Operation $eOperation): bool {

		return ($eOperation['vatAccountNumber'] !== NULL and \account\AccountLabelLib::isFromClass($eOperation['vatAccountNumber'], \account\AccountSetting::VAT_SELL_CLASS_PREFIX));

	}

	private static function isRounding(float $gap): bool {
		return (round(abs($gap), 2) <= self::TAX_ROUNDING);
	}

	/** Sur une base d'un euro, un autre taux légal redonne aussi la taxe du fichier : rien ne dit lequel est le bon. */
	private static function hasOtherRate(\structure\Structure $eStructure, \Collection $cOperation, float $gap): bool {

		$vatRates = array_filter(\product\ProductSetting::getVatRates($eStructure));

		foreach($cOperation as $eOperation) {

			if(self::isTaxed($eOperation) === FALSE) {
				continue;
			}

			$amount = ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount'];
			$vatRateFound = (float)\vat\VatLib::getClosestVatRate($eStructure, $eOperation['vatRate']);

			foreach($vatRates as $vatRate) {

				if((float)$vatRate !== $vatRateFound and self::isRounding($gap + $amount * ($vatRateFound - $vatRate) / 100)) {
					return TRUE;
				}

			}

		}

		return FALSE;

	}

	private static function isTaxFound(\structure\Structure $eStructure, \Collection $cOperation): bool {

		// La taxe d'un achat ou d'un avoir de frais n'est pas celle de la vente
		if($cOperation->contains(fn(\journal\Operation $e) => self::isSale($e) and $e['vatAccountNumber'] !== NULL and self::isTaxed($e) === FALSE)) {
			return FALSE;
		}

		// Avant l'assujettissement, une taxe facturée serait reliée à 0
		if($cOperation->contains(fn(\journal\Operation $e) => self::isTaxed($e) and $e['vatRule'] === \journal\Operation::VAT_0)) {
			return FALSE;
		}

		// La taxe d'un produit reliée à une charge de la même écriture : le produit reste sans la sienne
		if(
			$cOperation->contains(fn(\journal\Operation $e) => self::isTaxed($e) and self::isProduct($e) === FALSE and self::isSale($e) === FALSE)
			and $cOperation->contains(fn(\journal\Operation $e) => self::isProduct($e) and $e['vatAccountNumber'] === NULL)
		) {
			return FALSE;
		}

		$gap = self::getTaxGap($eStructure, $cOperation);

		return (self::isRounding($gap) and self::hasOtherRate($eStructure, $cOperation, $gap) === FALSE);

	}

	/** Chaque écart d'arrondi est petit ; leur somme sur l'exercice le reste, sinon un taux est faux. */
	private static function checkTaxGaps(\structure\Structure $eStructure, FinancialYear $eFinancialYear, \Collection $ccOperation, \Closure $out): void {

		$gaps = 0.0;

		foreach($ccOperation as $cOperation) {

			$gaps += abs(self::getTaxGap($eStructure, $cOperation));

		}

		$out('écarts d\'arrondi entre la taxe du fichier et celle de la déclaration  '.number_format($gaps, 2, '.', ''));

		if(round($gaps, 2) > self::TAX_ROUNDING_YEAR) {
			throw new \Exception('La TVA de l\'exercice #'.$eFinancialYear['id'].' ne se reprend pas, les écarts entre la taxe du fichier et celle de la déclaration font '.number_format($gaps, 2, '.', '').' : rien n\'est écrit.');
		}

	}

	/**
	 * Remet comme avant l'écriture dont une vente reste sans taxe, ou dont la taxe du fichier ne se retrouve pas
	 * (isTaxFound()) : sans taxe, la vente serait déclarée non imposable, ce qu'aucune ligne du FEC ne dit.
	 *
	 * @return array les hash de ces écritures
	 */
	private static function restoreSales(\structure\Structure $eStructure, \Collection $ccOperationBefore, \Collection $ccOperationAfter): array {

		$hashes = [];

		foreach($ccOperationAfter as $hash => $cOperation) {

			$hasSaleUntaxed = $cOperation->contains(fn(\journal\Operation $e) => (
				self::isSale($e)
				and $e['vatRule'] !== \journal\Operation::VAT_0
				and $e['vatAccountNumber'] === NULL
			));

			// Une subvention ou un stock sans taxe n'est pas une vente : il n'est pas nommé
			if($hasSaleUntaxed === FALSE and self::isTaxFound($eStructure, $cOperation)) {
				continue;
			}

			foreach($cOperation as $eOperation) {
				self::updateOperation($eOperation['id'], $ccOperationBefore[$hash][$eOperation['id']]->extracts(['vatRule', 'vatRate', 'vatAccountNumber', 'operation']));
			}

			$hashes[] = $hash;

		}

		return $hashes;

	}

	/**
	 * Dit ce qui change.
	 *
	 * @return array{links: array, rates: array} chaque lien changé, avec l'id de la ligne de TVA et ceux de ses deux
	 * contreparties, puis le taux et le compte de TVA d'avant de chaque ligne qui en change
	 */
	private static function report(\Collection $ccOperationBefore, \Collection $ccOperationAfter, \Closure $out): array {

		$groups = [];
		$links = [];
		$lines = [];
		$rates = [];
		$rateLines = [];
		$missing = [];

		foreach($ccOperationAfter as $hash => $cOperation) {

			foreach($cOperation as $eOperation) {

				$eOperationBefore = $ccOperationBefore[$hash][$eOperation['id']];

				$key = substr($eOperation['accountLabel'], 0, 3).' '.$eOperation['type'].' '.($eOperation['vatRule'] ?? 'sans règle');
				$groups[$key] ??= ['lines' => 0, 'amount' => 0.0];
				$groups[$key]['lines']++;
				$groups[$key]['amount'] += $eOperation['amount'];

				$name = '#'.$eOperation['id'].' '.$eOperation['accountLabel'].' '.number_format($eOperation['amount'], 2, '.', '');

				if(
					$eOperationBefore['vatRate'] !== $eOperation['vatRate']
					or $eOperationBefore['vatAccountNumber'] !== $eOperation['vatAccountNumber']
				) {
					$rates[] = ['id' => $eOperation['id'], 'vatRate' => $eOperationBefore['vatRate'], 'vatAccountNumber' => $eOperationBefore['vatAccountNumber']];
					$rateLines[] = $name.' : '.($eOperationBefore['vatAccountNumber'] ?? 'aucun').' à '.$eOperationBefore['vatRate'].' -> '.($eOperation['vatAccountNumber'] ?? 'aucun').' à '.$eOperation['vatRate'];
				}

				if(ImportLib::isVatOperationToMatch($eOperation['accountLabel']) === FALSE) {
					continue;
				}

				$before = $eOperationBefore['operation']->empty() ? NULL : $eOperationBefore['operation']['id'];
				$after = $eOperation['operation']->empty() ? NULL : $eOperation['operation']['id'];

				if($after === NULL) {
					$missing[] = $name;
				}

				if($after !== $before) {
					$links[] = ['id' => $eOperation['id'], 'before' => $before, 'after' => $after];
					$lines[] = $name.' : '.($before === NULL ? 'aucune' : '#'.$before).' -> '.($after === NULL ? 'aucune' : '#'.$after.' '.$cOperation[$after]['accountLabel']);
				}

			}

		}

		ksort($groups);

		$out('règles posées, par compte');
		foreach($groups as $key => ['lines' => $nLine, 'amount' => $amount]) {
			$out('  '.str_pad($key, 34).str_pad((string)$nLine, 6, ' ', STR_PAD_LEFT).' lignes  '.number_format($amount, 2, '.', ''));
		}

		$out('lignes de TVA qui changent de contrepartie  '.count($links));
		foreach($lines as $line) {
			$out('  '.$line);
		}

		$out('lignes de TVA sans contrepartie             '.count($missing));
		foreach($missing as $line) {
			$out('  '.$line);
		}

		$out('lignes qui changent de taux ou de compte de TVA  '.count($rates));
		foreach($rateLines as $line) {
			$out('  '.$line);
		}

		return ['links' => $links, 'rates' => $rates];

	}

}
?>
