<?php
namespace proof;

/**
 * Les dépenses passées en charge sans justificatif (R-63, second traitement), et leur cumul par
 * exercice, comparé au seuil de la structure (R-65, R-79).
 *
 * La trace est `isWithoutProof`, posée sur les écritures à leur création et portée par une ligne de
 * caisse jusqu'à son import (R-93). La structure déduit ou non la TVA de la dépense, rien ne l'en empêche
 * (décidé le 2026-12-26) : le cumul compte ce qui est en charge, donc hors la TVA qu'elle déduit. La trace
 * suit les modifications d'un groupe par `synchronizeTrace()`, pour que le traitement se relise à l'édition.
 */
class WithoutProofLib {

	/**
	 * Les deux traitements d'une dépense sans justificatif (R-63), postés par le champ
	 * `missingTreatment` : hors des charges, au compte de l'exploitant ou d'un associé, ou en charge.
	 * Aucun n'est choisi d'office.
	 */
	const NOT_CHARGE = 'not-charge';
	const CHARGE = 'charge';

	/**
	 * Ce que la catégorie juridique dit du compte qui reçoit une dépense hors des charges (R-64,
	 * R-92, CL-63) : le 108 en entreprise individuelle, le compte courant d'un associé en société,
	 * les deux au choix quand la catégorie ne permet pas de trancher (vide, autre forme, qui peut être
	 * une association). Les sociétés sont celles de la liste des formes juridiques
	 * (`\cash\CashSetting::SOCIETY_LEGAL_CATEGORIES`), la société créée de fait et la société en
	 * participation comprises (Code civil, art. 1871 et 1873).
	 */
	const INDIVIDUAL = 'individual';
	const COMPANY = 'company';
	const UNKNOWN = 'unknown';

	/**
	 * Le cumul de l'exercice : ses écritures marquées, et les lignes de caisse marquées pas encore
	 * importées, qui sont pour l'utilisateur des dépenses de l'année dès qu'il les a saisies. À
	 * l'import, la ligne cède la place à ses écritures (`accountingHash` posé) : elle se compte à son montant
	 * hors TVA, celui de la charge qui la remplace, et le cumul ne bouge pas.
	 *
	 * Une dépense dont la pièce est retrouvée en sort. Son écriture garde sa trace, et y revient si la pièce
	 * est détachée. Une ligne de caisse pas encore importée la perd à l'arrivée de la pièce
	 * (`CashLib::create()`) : détachée, elle est de nouveau à justifier.
	 */
	public static function getCumul(\financialYear\FinancialYear $eFinancialYear): float {

		$eFinancialYear->expects(['id', 'startDate', 'endDate']);

		$eOperation = \journal\Operation::model()
			->select([
				'total' => new \Sql('COALESCE(SUM(IF(m1.type = "debit", m1.amount, -m1.amount)), 0)', 'float')
			])
			->whereFinancialYear($eFinancialYear)
			->whereIsWithoutProof(TRUE)
			->whereAccountLabel('LIKE', \account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%')
			->where('NOT '.OperationLib::getProofSql())
			->get();

		// Une opération d'un cahier désactivé qui n'est pas en comptabilité n'y entrera plus (`CashLib::whereForAccounting()`)
		$eCash = \cash\CashLib::whereForAccounting(\cash\Cash::model())
			->select([
				'total' => new \Sql('COALESCE(SUM(COALESCE(m1.amountExcludingVat, m1.amountIncludingVat)), 0)', 'float')
			])
			->whereIsWithoutProof(TRUE)
			->whereAccountingHash(NULL)
			->whereStatus('!=', \cash\Cash::DELETED)
			->whereType(\cash\Cash::DEBIT)
			->whereDate('>=', $eFinancialYear['startDate'])
			->whereDate('<=', $eFinancialYear['endDate'])
			->whereAccountNumber('LIKE', \account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%')
			->where('NOT '.CashLib::getProofSql('m1.id', 's'))
			->get();

		return round($eOperation['total'] + $eCash['total'], 2);

	}

	/**
	 * La forme qui décide est celle de l'exercice où la dépense s'écrit : après un changement de forme, une
	 * dépense d'un exercice ancien garde le 108 de l'exploitant individuel (PCG, art. 1211-10) ou le compte
	 * courant de l'associé (PCG, art. 1214-45) de cet exercice, comme un apport au cahier de caisse
	 * (`\cash\Cash::getPrivateAccountByDate()`). Avec la structure, c'est la forme du jour qui décide, même
	 * pour une pièce datée d'un exercice ancien.
	 */
	public static function getKind(\structure\Structure|\financialYear\FinancialYear $e): string {

		$e->expects(['legalCategory']);

		$category = $e['legalCategory'];

		if($category === \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL) {
			return self::INDIVIDUAL;
		} else if(in_array($category, \cash\CashSetting::SOCIETY_LEGAL_CATEGORIES, TRUE)) {
			return self::COMPANY;
		} else {
			return self::UNKNOWN;
		}

	}

	/**
	 * Les comptes qui peuvent recevoir une dépense hors des charges, dans l'ordre où l'écran les
	 * propose : le 108 d'abord quand il en fait partie, puis les associés.
	 */
	public static function getAccounts(string $kind, \financialYear\FinancialYear $eFinancialYear): \Collection {

		$cAccount = new \Collection();

		if($kind !== self::COMPANY) {
			$eAccount = \account\AccountLib::askByClass((string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS, $eFinancialYear);
			$cAccount[$eAccount['class']] = $eAccount;
		}

		if($kind !== self::INDIVIDUAL) {
			foreach(\account\AccountLib::getAssociates($eFinancialYear) as $eAccount) {
				$cAccount[$eAccount['class']] = $eAccount;
			}
		}

		return $cAccount;

	}

	/**
	 * Un compte sur lequel le traitement se choisit : une charge, le 108 ou un 455 (R-100b). Ailleurs,
	 * la dépense a déjà trouvé sa place hors des deux traitements et garde sa marque telle quelle.
	 */
	public static function isTreatableAccount(string $accountNumber): bool {

		return (
			\account\AccountLabelLib::isChargeClass($accountNumber) or
			\account\AccountLabelLib::isFromClass($accountNumber, (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS) or
			\account\AccountLabelLib::isFromClass($accountNumber, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS)
		);

	}

	/**
	 * Un compte qui reçoit une dépense hors des charges : le 108 ou un compte de la classe 455 ouvert à
	 * quelqu'un. Aucun 455 n'est une charge, quel que soit le plan, donc la classe suffit. Il n'appelle
	 * jamais de TVA.
	 */
	public static function isNotChargeAccount(string $accountNumber): bool {

		return (
			\account\AccountLabelLib::isFromClass($accountNumber, (string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS) or
			self::isAssociateSubAccount($accountNumber)
		);

	}

	/** Un compte de la classe 455 sous le 455 : le 4551 seul, compte collectif, ne désigne personne. */
	private static function isAssociateSubAccount(string $accountNumber): bool {

		$accountNumber = rtrim($accountNumber, '0');

		return (
			\account\AccountLabelLib::isFromClass($accountNumber, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS) and
			mb_strlen($accountNumber) > mb_strlen(\account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS) and
			$accountNumber !== \account\AccountSetting::ASSOCIATE_ACCOUNT_PRINCIPAL_CLASS
		);

	}

	/**
	 * Ce dont le groupe « Sans justificatif » a besoin pour s'afficher : le cumul de l'exercice tel qu'il
	 * est enregistré et sa couleur, la période nommée selon que l'exercice suit l'année civile ou non
	 * (R-89), et les comptes du premier traitement. La dépense en cours n'y est pas ajoutée : sa part en
	 * charge dépend de la TVA, qui se saisit après le choix.
	 */
	public static function prepare(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear): array {

		$eFinancialYear->expects(['id', 'startDate', 'endDate', 'legalCategory']);

		$threshold = $eStructure->conf(\account\Configuration::class)['proofMissingThreshold'];
		$cumul = self::getCumul($eFinancialYear);
		$kind = self::getKind($eFinancialYear);

		return [
			'cumul' => $cumul,
			'level' => self::getLevel($cumul, $threshold),
			'isCivil' => (substr($eFinancialYear['startDate'], 5) === '01-01' and substr($eFinancialYear['endDate'], 5) === '12-31'),
			'kind' => $kind,
			'cAccount' => self::getAccounts($kind, $eFinancialYear),
		];

	}

	/**
	 * L'écriture que le choix d'un traitement pose dans la grille, comme une trame la poserait
	 * (`PatternLib::toOperation()`) : la dépense entière au compte choisi, hors TVA, ou en charge.
	 * Elle est marquée `fromPattern` pour qu'un autre choix, ou une trame, la remplace au lieu de s'y
	 * ajouter. La charge prend le compte que la suggestion bancaire aurait proposé, et reste vide sans
	 * suggestion : c'est à l'utilisateur de dire ce qu'il a acheté. Elle porte la règle de TVA de son
	 * compte, à 0 % : l'utilisateur qui déduit la TVA tape son taux.
	 */
	public static function getOperation(string $treatment, string $accountNumber, ?string $accountLabelSuggested, string $type, float $amount, string $description, string $date, \financialYear\FinancialYear $eFinancialYear): \journal\Operation {

		$eOperation = new \journal\Operation([
			'fromPattern' => TRUE,
			'account' => new \account\Account(),
			'accountNumber' => NULL,
			'accountLabel' => NULL,
			'description' => $description,
			'type' => $type,
			'amount' => $amount,
			'amountIncludingVAT' => $amount,
			'date' => $date,
			'financialYear' => $eFinancialYear,
			'thirdParty' => new \thirdParty\ThirdParty(),
			'vatRate' => 0.0,
			'vatAmount' => 0.0,
			'vatKept' => \journal\Operation::VAT_KEPT_ALL,
		]);

		if($treatment === self::CHARGE) {

			// Le compte choisi ensuite pose sa règle, et laisse le taux à celui qui est tapé
			$eOperation['vatKept'] = \journal\Operation::VAT_KEPT_RATE;

			if($accountLabelSuggested !== NULL) {
				$eAccount = \account\AccountLib::getLongestPrefix($accountLabelSuggested, $eFinancialYear);
				if($eAccount->notEmpty()) {
					$eOperation['vatRule'] = \account\AccountLib::getVatRule(\structure\Structure::getConnected(), $eAccount, $eFinancialYear, $date);
					$eOperation['account'] = $eAccount;
					$eOperation['accountNumber'] = $eAccount['class'];
					$eOperation['accountLabel'] = $accountLabelSuggested;
				}
			}

		} else if($accountNumber !== '') {

			$eAccount = \account\AccountLib::askByClass($accountNumber, $eFinancialYear);
			$eOperation['account'] = $eAccount;
			$eOperation['accountNumber'] = $eAccount['class'];
			$eOperation['accountLabel'] = \account\AccountLabelLib::pad($eAccount['class']);

		}

		return $eOperation;

	}

	/**
	 * La règle « Avec TVA (non déductible) » que l'attribution posait d'office sur une charge sans justificatif jusqu'au
	 * 2026-12-26, et sous laquelle l'enregistrement refuse toute TVA : à la modification, une charge sans TVA prend celle de son
	 * compte, comme dans une grille vide. Seule la règle déductible la remplace : les autres refuseraient aussi la TVA, et
	 * celle du 665, collectée, retirerait la charge des ventes à 0 % de la déclaration.
	 */
	public static function fillVatRule(\Collection $cOperation, \structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear): void {

		foreach($cOperation as $eOperation) {

			if(
				$eOperation['isWithoutProof'] === FALSE or
				$eOperation['vatRule'] !== \journal\Operation::VAT_NON_DEDUCTIBLE or
				$eOperation['vatRate'] !== 0.0
			) {
				continue;
			}

			$eAccount = \account\AccountLib::askByClass($eOperation['accountNumber'], $eFinancialYear);

			if(\account\AccountLib::getVatRule($eStructure, $eAccount, $eFinancialYear, $eOperation['date']) === \journal\Operation::VAT_STD_DEDUCTIBLE) {
				$eOperation['vatRule'] = \journal\Operation::VAT_STD_DEDUCTIBLE;
			}

		}

	}

	/**
	 * Le traitement que porte déjà un groupe d'écritures, pour le rouvrir à l'édition (C4) ou proposer
	 * d'y revenir quand un justificatif est retrouvé (R-98) : la charge se reconnaît à sa trace, tant
	 * qu'elle reste une charge ; le passage au 108 ou au 455 d'un associé ne laisse pas de
	 * trace et se reconnaît à son compte, ce qui le confond avec une dépense personnelle passée là sans
	 * le groupe « Sans justificatif » (précision du 08/10 sous R-98).
	 */
	public static function getTreatment(\Collection $cOperation): ?string {

		foreach($cOperation as $eOperation) {

			if(
				$eOperation['isWithoutProof'] and
				\account\AccountLabelLib::isChargeClass($eOperation['accountLabel'])
			) {
				return self::CHARGE;
			}

		}

		foreach($cOperation as $eOperation) {

			if(self::isNotChargeAccount($eOperation['accountLabel'])) {
				return self::NOT_CHARGE;
			}

		}

		return NULL;

	}

	/**
	 * La TVA qu'un groupe d'écritures déduit, en positif (R-103, CL-75).
	 */
	public static function getDeductibleVat(\Collection $cOperation): float {

		$vat = 0.0;

		foreach($cOperation as $eOperation) {

			if(self::isDeductibleVat($eOperation)) {
				$vat += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
			}

		}

		return round($vat, 2);

	}

	/** Le 44567 reporte un crédit de TVA d'une déclaration à l'autre : il ne déduit rien de la pièce. */
	private static function isDeductibleVat(\journal\Operation $eOperation): bool {

		return (
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_BUY_CLASS_PREFIX) and
			\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_CREDIT_CLASS) === FALSE
		);

	}

	public static function hasTrace(string $hash): bool {

		return \journal\Operation::model()
			->whereHash($hash)
			->whereIsWithoutProof(TRUE)
			->exists();

	}

	/**
	 * Repose la trace d'un groupe modifié (R-98b). La correction d'un groupe peut le supprimer puis le
	 * recréer, et ses écritures naissent alors sans trace : elle suit le traitement choisi à l'édition,
	 * et à défaut celle que le groupe portait avant. Seules ses charges la reprennent, donc un compte sorti
	 * des charges la fait tomber. Un groupe marqué justificatif manquant est saisi à la main, aucune
	 * opération bancaire ne lui offre de traitement : sa marque décide seule (R-103, CL-71).
	 */
	public static function synchronizeTrace(string $hash, ?string $treatment, bool $hadTrace): void {

		if(OperationMissing::model()->whereHash($hash)->exists()) {
			OperationMissingLib::synchronizeTrace($hash);
		} else if($treatment === self::NOT_CHARGE) {
			\journal\OperationLib::unmarkWithoutProof($hash);
		} else if($treatment === self::CHARGE or $hadTrace) {

			// Une ligne réécrite en place garde sa trace : celle qui quitte les charges la perd ici
			\journal\OperationLib::unmarkWithoutProof($hash);
			\journal\OperationLib::markWithoutProof($hash);

		}

	}

	/**
	 * La charge passée sans TVA déduite par l'opération bancaire ou la ligne de caisse que porte le
	 * justificatif (G3-15). Un rattachement à un groupe d'écritures n'en cherche pas : seules l'opération
	 * et la ligne de caisse offrent le traitement « sans justificatif ».
	 */
	public static function getChargeOperation(Proof $eProof): \journal\Operation {

		$eProof->expects(['cProofCashflow', 'cProofCash']);

		$cOperation = new \Collection();

		if($eProof['cProofCashflow']->notEmpty()) {
			$cOperation->mergeCollection(\journal\OperationCashflowLib::getOperationsByCashflows($eProof['cProofCashflow']->getColumnCollection('cashflow')->getIds()));
		}

		if($eProof['cProofCash']->notEmpty()) {

			$mCash = new \cash\CashModel()
				->select('accountingHash')
				->whereId('IN', $eProof['cProofCash']->getColumnCollection('cash')->getIds());

			$cOperation->mergeCollection(\journal\Operation::model()
				->select(\journal\Operation::getSelection())
				->whereHash('IN', $mCash->getSql())
				->getCollection());

		}

		return $cOperation->find(fn(\journal\Operation $eOperation) => (
			$eOperation['vatRate'] === 0.0 and
			self::getTreatment(new \Collection([$eOperation])) === self::CHARGE
		), limit: 1, default: new \journal\Operation());

	}

	/** Un justificatif est rattaché à l'opération bancaire ou au groupe d'écritures (R-98). */
	public static function isProofFound(\bank\Cashflow $eCashflow, string $hash): bool {

		return (
			Cashflow::model()->whereCashflow($eCashflow)->exists() or
			Operation::model()->whereHash($hash)->exists()
		);

	}

	/**
	 * L'écriture qu'un changement de traitement réécrit à l'édition, si elle appartient bien à un groupe
	 * de l'opération bancaire : son identifiant vient du formulaire, donc du client.
	 */
	public static function getOperationForUpdate(\bank\Cashflow $eCashflow, int $id): \journal\Operation {

		return \journal\Operation::model()
			->select(['id', 'hash', 'date', 'description', 'document', 'thirdParty' => \thirdParty\ThirdParty::getSelection(), 'financialYear' => \financialYear\FinancialYear::getSelection()])
			->whereId($id)
			->whereHash('IN', new \journal\OperationModel()
				->select('hash')
				->whereId('IN', new \journal\OperationCashflowModel()->select('operation')->whereCashflow($eCashflow)->getSql('t'))
				->getSql())
			->get();

	}

	/**
	 * La couleur du cumul (R-88) : courante sous la moitié du seuil, orange
	 * à partir de la moitié, rouge à partir des trois quarts. Le seuil ne bloque jamais rien (R-65), et à 0
	 * il ne signale rien.
	 */
	public static function getLevel(float $cumul, int $threshold): string {

		if($threshold === 0) {
			return 'normal';
		} else if($cumul >= $threshold * ProofSetting::MISSING_DANGER) {
			return 'danger';
		} else if($cumul >= $threshold * ProofSetting::MISSING_WARNING) {
			return 'warning';
		} else {
			return 'normal';
		}

	}

}
?>
