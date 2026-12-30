<?php
namespace proof;

/**
 * Les justificatifs de deux groupes d'écritures que `\journal\OperationMergeLib` réunit sous un seul hash. Un justificatif,
 * une proposition et une marque « justificatif manquant » n'y sont qu'une fois par groupe.
 */
class OperationMergeLib {

	/** Avant que les groupes changent de hash : ne laisse qu'une fois ce que les deux portent. */
	public static function prepare(array $hashes): void {

		$cProofOperation = Operation::model()
			->select(['id', 'proof', 'hash'])
			->whereHash('IN', $hashes)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$proofIds = [];

		foreach($cProofOperation as $eProofOperation) {

			$proofId = $eProofOperation['proof']['id'];

			// Le justificatif reste rattaché au groupe réuni par l'autre ligne : ce n'est pas un détachement, que
			// `OperationLib::delete()` tracerait et dont il tirerait un rejet
			if(isset($proofIds[$proofId])) {
				OperationCrud::delete($eProofOperation);
			}

			$proofIds[$proofId] = TRUE;

		}

		self::prepareSuggestions($hashes);
		self::prepareMissing($hashes, $proofIds !== []);

	}

	/** Le groupe réuni a son hash et ses opérations bancaires : sa marque et ses propositions se recalculent sur lui. */
	public static function synchronize(string $hash, \bank\Cashflow $eCashflow): void {

		$hasProof = OperationLib::getByHash($hash)->notEmpty();

		if($eCashflow->notEmpty()) {

			OperationMissingLib::moveToCashflow($hash, $hash, $eCashflow);

			$eCashflow = \bank\CashflowLib::getById($eCashflow, ['id', 'proofStatus']);

			if(
				$eCashflow['proofStatus'] === \bank\Cashflow::MISSING and
				($hasProof or self::hasInvoicing([$hash]))
			) {

				// Ce groupe a sa pièce, même quand l'opération attend encore celle d'un autre
				\journal\OperationLib::unmarkWithoutProof($hash);

				if(self::isJustified($eCashflow)) {

					$eCashflow['proofStatus'] = NULL;

					\bank\CashflowLib::update($eCashflow, ['proofStatus']);

				}

			}

		} else if(OperationMissingLib::getByHash($hash)->notEmpty()) {
			OperationMissingLib::synchronizeTrace($hash);
		}

		if($hasProof or $eCashflow->notEmpty()) {
			SuggestionLib::deleteByHash($hash, Suggestion::PROPOSED);
		}

		MatchLib::push(\structure\Structure::getConnected());

	}

	/** D'un justificatif proposé aux deux groupes, reste ce que la structure en a décidé : l'accord, sinon le rejet. */
	private static function prepareSuggestions(array $hashes): void {

		$ranks = [Suggestion::ACCEPTED => 0, Suggestion::REJECTED => 1, Suggestion::PROPOSED => 2];

		$cSuggestion = Suggestion::model()
			->select(['id', 'proof', 'status'])
			->whereSource(Suggestion::OPERATION)
			->whereHash('IN', $hashes)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->sort(fn(Suggestion $eSuggestion1, Suggestion $eSuggestion2) => $ranks[$eSuggestion1['status']] <=> $ranks[$eSuggestion2['status']]);

		$proofIds = [];

		foreach($cSuggestion as $eSuggestion) {

			$proofId = $eSuggestion['proof']['id'];

			if(isset($proofIds[$proofId])) {
				SuggestionLib::delete($eSuggestion);
			}

			$proofIds[$proofId] = TRUE;

		}

	}

	/**
	 * La marque tombe quand l'autre groupe apporte la pièce (`OperationMissingLib::isMarkable()`). De deux marques, celle
	 * qui attend encore son justificatif reste : « Justificatif perdu » dispenserait l'autre groupe de le fournir.
	 */
	private static function prepareMissing(array $hashes, bool $hasProof): void {

		$cOperationMissing = OperationMissing::model()
			->select(OperationMissing::getSelection())
			->whereHash('IN', $hashes)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->sort(fn(OperationMissing $eOperationMissing1, OperationMissing $eOperationMissing2) => ($eOperationMissing1['reason'] === OperationMissing::LOST) <=> ($eOperationMissing2['reason'] === OperationMissing::LOST));

		if($cOperationMissing->empty()) {
			return;
		}

		$isJustified = (
			$hasProof or
			self::hasInvoicing($hashes) or
			OperationLib::isNumbered($hashes)
		);

		foreach($cOperationMissing->slice($isJustified ? 0 : 1) as $eOperationMissing) {
			OperationMissingLib::delete($eOperationMissing);
		}

	}

	/** Chaque groupe de cette opération bancaire a-t-il sa pièce ? Elle peut en régler plusieurs, et n'a qu'une marque pour tous. */
	private static function isJustified(\bank\Cashflow $eCashflow): bool {

		$hashes = \journal\OperationCashflow::model()
			->whereCashflow($eCashflow)
			->getColumn('hash');

		$hashesJustified = [
			...Operation::model()->whereHash('IN', $hashes)->getColumn('hash'),
			...\invoicing\Invoicing::model()->whereAccountingHash('IN', $hashes)->getColumn('accountingHash'),
		];

		return (array_diff($hashes, $hashesJustified) === []);

	}

	/** Une facture électronique reçue est la pièce du groupe qu'elle désigne. */
	private static function hasInvoicing(array $hashes): bool {
		return \invoicing\Invoicing::model()->whereAccountingHash('IN', $hashes)->exists();
	}

}
?>
