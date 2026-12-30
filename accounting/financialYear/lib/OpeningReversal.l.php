<?php
namespace financialYear;

/**
 * Les extournes que `OpeningLib::getReversableData()` prépare : leur écriture, et celles que la structure peut garder
 * parce que rien ne les remplace.
 */
class OpeningReversalLib {

	/**
	 * Les comptes dont une déclaration lit la taxe sur sa base : ceux en attente (4458) n'y entrent qu'à leur bascule. La
	 * TVA déduite à reverser (44552) n'y est pas, alors qu'une déclaration la lit : elle n'a pas de base, et seuls ses
	 * crédits sont comptés (`RawLib::getVatReversalCredits()`), donc l'extourne d'un débit, jamais celle d'un crédit.
	 */
	const TAX_CLASSES = [
		\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS,
		\account\AccountSetting::VAT_BUY_CLASS_PREFIX,
		\account\AccountSetting::VAT_SELL_CLASS_PREFIX,
	];

	/**
	 * Écrit les extournes, chaque taxe reliée à la ligne de base écrite avec elle : une déclaration ne lit une taxe
	 * que par ce lien (`VatLib::getForCheck()`), et relue sur la base de l'exercice clos, elle ne serait pas extournée.
	 *
	 * Une insertion en lot ne rend pas les id : dès qu'un lien est à poser, les lignes s'écrivent une par une. Les liens
	 * viennent ensuite, une taxe pouvant précéder sa base. Une base que l'ouverture n'extourne pas laisse la taxe sans lien.
	 */
	public static function create(\Collection $cOperation): void {

		$reversedIds = $cOperation->makeArray(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['id']);

		$cOperationLinked = $cOperation->find(fn(\journal\Operation $eOperation) => (
			$eOperation['eOperationReversed']['operation']->notEmpty() and
			in_array($eOperation['eOperationReversed']['operation']['id'], $reversedIds, TRUE)
		), clone: FALSE);

		if($cOperationLinked->empty()) {
			\journal\OperationLib::createCollection($cOperation);
			return;
		}

		$cOperationWritten = new \Collection();

		foreach($cOperation as $eOperation) {
			\journal\OperationLib::create($eOperation);
			$cOperationWritten[$eOperation['eOperationReversed']['id']] = $eOperation;
		}

		foreach($cOperationLinked as $eOperation) {
			$eOperation['operation'] = $cOperationWritten[$eOperation['eOperationReversed']['operation']['id']];
			\journal\OperationLib::update($eOperation, ['operation']);
		}

	}

	/**
	 * Les écritures dont l'ouverture demande si elles s'extournent : celles qui ont une taxe, par empreinte, tous journaux
	 * confondus. L'extourne reprend cette taxe dans la première déclaration de l'exercice, ce qui n'est juste que si une
	 * facture ou un règlement la remplace : la TVA d'un achat se déduit une fois, au titre du mois où le droit à déduction
	 * a pris naissance (CGI, art. 271, I, 3, encore applicable en 2027 ; CIBS, art. L224-2), et celle d'une vente reste due.
	 *
	 * Déclarée ou non : l'exercice s'ouvre souvent avant le dépôt de sa dernière déclaration, qui prendra l'écriture.
	 *
	 * Ce que la clôture a constaté s'extourne sans question : ses pièces partagent une seule empreinte, et leur facture
	 * ou leur règlement suppose l'extourne écrite.
	 *
	 * @param \Collection $ccOperationReversed `OpeningLib::getReversableData()`
	 * @return array<string, array{eOperation: \journal\Operation, amount: float}> `eOperation`, la première taxe d'origine ;
	 *   `amount`, le total au débit de l'écriture
	 */
	public static function getEntriesToAnswer(\Collection $ccOperationReversed): array {

		$entries = [];
		$amounts = [];

		foreach($ccOperationReversed as $cOperation) {

			foreach($cOperation as ['eOperationReversed' => $eOperation]) {

				$hash = $eOperation['hash'];

				if($hash === NULL or \journal\OperationLib::isAccrualHash($hash)) {
					continue;
				}

				$amounts[$hash] = ($amounts[$hash] ?? 0.0) + ($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : 0.0);

				if(\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], [...self::TAX_CLASSES, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS])) {
					$entries[$hash] ??= $eOperation;
				}

			}

		}

		uasort($entries, fn(\journal\Operation $eOperation1, \journal\Operation $eOperation2) => [$eOperation1['date'], $eOperation1['id']] <=> [$eOperation2['date'], $eOperation2['id']]);

		return array_map(fn(\journal\Operation $eOperation) => [
			'eOperation' => $eOperation,
			'amount' => round($amounts[$eOperation['hash']], 2),
		], $entries);

	}

	/**
	 * Les empreintes que les réponses gardent, donc à ne pas extourner. Une réponse sur une écriture que
	 * `getEntriesToAnswer()` ne rend pas est ignorée ; une écriture d'un journal retenu sans réponse est refusée sur sa ligne.
	 *
	 * @param array $journalCodes les journaux à extourner
	 * @param array $kept par empreinte, `'1'` pour garder l'écriture et `'0'` pour l'extourner
	 */
	public static function getHashesKept(\Collection $ccOperationReversed, array $journalCodes, array $kept): array {

		$hashes = [];

		foreach(self::getEntriesToAnswer($ccOperationReversed) as $hash => ['eOperation' => $eOperation]) {

			if(in_array((string)$eOperation['journalCode']['id'], $journalCodes, TRUE) === FALSE) {
				continue;
			}

			match($kept[$hash] ?? NULL) {
				'0' => NULL,
				'1' => $hashes[] = $hash,
				default => \Fail::log('financialYear\\OpeningReversal::kept.empty', wrapper: 'kept['.$hash.']'),
			};

		}

		return $hashes;

	}

	/** Le libellé de l'extourne : celui de l'écriture, coupé s'il ne laisse pas la place à ce que l'ouverture y ajoute. */
	public static function getDescription(string $description, FinancialYear $eFinancialYearPrevious): string {
		return \journal\OperationLib::cutDescription($description, self::getDescriptionSuffix($eFinancialYearPrevious));
	}

	/**
	 * Ce libellé est-il celui de l'extourne d'une écriture ? Rien en base ne relie les deux, et le libellé coupé ne rend
	 * pas celui de l'écriture : il se recompose depuis elle. Deux libellés au même début ont donc la même extourne, que
	 * seuls le compte, le tiers et le montant départagent.
	 */
	public static function isDescriptionOf(string $descriptionReversal, string $description, FinancialYear $eFinancialYearPrevious): bool {
		return (str_trim($descriptionReversal) === self::getDescription($description, $eFinancialYearPrevious));
	}

	/** Ce que l'ouverture ajoute au libellé de l'écriture qu'elle extourne. */
	public static function getDescriptionSuffix(FinancialYear $eFinancialYearPrevious): string {
		return ' - '.new FinancialYearUi()->getOpeningDescription($eFinancialYearPrevious);
	}

}
