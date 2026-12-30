<?php
namespace journal;

/**
 * Une vente saisie à la main « Avec TVA » sans taux est refusée (`Operation::vatRate.missing`), dans chaque régime.
 *
 * Elle serait déclarée sans TVA alors que sa règle dit le contraire : la taxe due ne serait pas demandée. Une vente
 * exonérée, à l'export ou hors champ a sa propre règle, et passe. Passent aussi les écritures dont la taxe est ailleurs :
 * une ligne au 4457, 44587 ou 44588 dans le groupe, un changement de compte de vente, la reprise d'un produit constaté
 * d'avance (487) ou d'un acompte reçu (4191), et une ligne déjà enregistrée ainsi dont seul le libellé change. Un achat
 * sans taux passe : aucune taxe due n'y manque.
 *
 * Le décor est l'exercice 2026 de F1, dans la transaction du test. Une écriture qui ne vient pas d'une saisie, sans
 * `manualFrom`, n'est jamais refusée.
 *
 * Lancement : dev/test package=journal file=SaleWithoutVatRate
 */
class SaleWithoutVatRateTest extends \account\AccountingTest {

	private const DATE = '2026-03-12';

	public function testSaleWithoutRateIsRefused(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);

			foreach([['70110000', Operation::VAT_STD_COLLECTED], ['70110000', Operation::VAT_STD], ['75100000', Operation::VAT_STD_COLLECTED]] as [$accountLabel, $vatRule]) {

				foreach(['', '0'] as $vatRate) {

					$case = $regime.', '.$accountLabel.' '.$vatRule.' au taux « '.$vatRate.' »';
					$input = $this->getInput([[$accountLabel, Operation::CREDIT, 50.0, $vatRule, $vatRate], ['51200000', Operation::DEBIT, 50.0, '', '0']]);

					// Sans TVA, toute ligne est exonérée quoi qu'on poste
					$this->assertEquals($hasVat, in_array('Operation::vatRate.missing', $this->save($input), TRUE), $case);

				}

			}

		});

	}

	public function testRightSalesAreAccepted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);

			$sale = ['70110000', Operation::CREDIT, 50.0, Operation::VAT_STD_COLLECTED, '0'];

			foreach([
				'un taux' => [['70110000', Operation::CREDIT, 50.0, Operation::VAT_STD_COLLECTED, '5.5'], ['51200000', Operation::DEBIT, 52.75, '', '0']],
				'exonérée' => [['70110000', Operation::CREDIT, 50.0, Operation::VAT_0, '0'], ['51200000', Operation::DEBIT, 50.0, '', '0']],
				'à l\'export' => [['70110000', Operation::CREDIT, 50.0, Operation::VAT_0_EXPORT, '0'], ['51200000', Operation::DEBIT, 50.0, '', '0']],
				'hors champ' => [['70110000', Operation::CREDIT, 50.0, Operation::VAT_HC, '0'], ['51200000', Operation::DEBIT, 50.0, '', '0']],
				'TVA au 44571 sur une autre ligne' => [$sale, ['44571000', Operation::CREDIT, 2.75, '', '0'], ['51200000', Operation::DEBIT, 52.75, '', '0']],
				'TVA au 44587 sur une autre ligne' => [$sale, ['44587000', Operation::CREDIT, 2.75, '', '0'], ['41810000', Operation::DEBIT, 52.75, '', '0']],
				'TVA au 44588 sur une autre ligne' => [$sale, ['44588000', Operation::CREDIT, 2.75, '', '0'], ['51200000', Operation::DEBIT, 52.75, '', '0']],
				'changement de compte' => [$sale, ['70700000', Operation::DEBIT, 50.0, '', '0']],
				'produit constaté d\'avance repris' => [$sale, ['48700000', Operation::DEBIT, 50.0, '', '0']],
				'acompte repris' => [$sale, ['41910000', Operation::DEBIT, 50.0, '', '0']],
				'vente au débit' => [['70110000', Operation::DEBIT, 50.0, Operation::VAT_STD_COLLECTED, '0'], ['51200000', Operation::CREDIT, 50.0, '', '0']],
				'achat sans taux' => [['60110000', Operation::DEBIT, 50.0, Operation::VAT_STD_DEDUCTIBLE, '0'], ['51200000', Operation::CREDIT, 50.0, '', '0']],
			] as $case => $lines) {
				$this->assertFalse(in_array('Operation::vatRate.missing', $this->save($this->getInput($lines)), TRUE), $regime.', '.$case);
			}

			// La facture à établir ne dispense pas : sa taxe va au 44587
			$this->assertEquals($hasVat, in_array('Operation::vatRate.missing', $this->save($this->getInput([$sale, ['41810000', Operation::DEBIT, 50.0, '', '0']])), TRUE), $regime.', facture à établir sans 44587');

			// Ce que le produit écrit lui-même n'est pas une saisie
			$this->assertFalse(in_array('Operation::vatRate.missing', $this->save($this->getInput([$sale, ['51200000', Operation::DEBIT, 50.0, '', '0']]), manualFrom: NULL), TRUE), $regime.', sans saisie');

		});

	}

	/** Une vente enregistrée sans taux avant ce refus garde son libellé modifiable, mais ni son montant ni son sens. */
	public function testRecordedSaleKeepsItsDescriptionEditable(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $this->setRegime($accountingMode, $hasVat);

			$input = $this->getInput([['70110000', Operation::CREDIT, 50.0, Operation::VAT_STD_COLLECTED, '0'], ['51200000', Operation::DEBIT, 50.0, '', '0']]);
			$cOperation = OperationLib::prepareOperations($this->eStructure, $input);

			$this->assertEquals(2, $cOperation->count(), $regime.' : la vente déjà enregistrée');

			$input['hash'] = $cOperation->first()['hash'];
			$input['id'] = array_values($cOperation->getIds());
			$input['description'][0] = 'Vente du 12 mars, libellé corrigé';

			$this->assertEquals([], $this->save($input, 'update'), $regime.' : le libellé se corrige');

			$inputReversed = $this->getInput([['70110000', Operation::DEBIT, 50.0, Operation::VAT_STD_COLLECTED, '0'], ['51200000', Operation::CREDIT, 50.0, '', '0']]);
			$cOperationReversed = OperationLib::prepareOperations($this->eStructure, $inputReversed);
			$inputReversed['hash'] = $cOperationReversed->first()['hash'];
			$inputReversed['id'] = array_values($cOperationReversed->getIds());
			$inputReversed['type'] = [Operation::CREDIT, Operation::DEBIT];

			$this->assertEquals($hasVat, in_array('Operation::vatRate.missing', $this->save($inputReversed, 'update'), TRUE), $regime.' : le sens change');

			$input['amount'] = [60.0, 60.0];

			$this->assertEquals($hasVat, in_array('Operation::vatRate.missing', $this->save($input, 'update'), TRUE), $regime.' : le montant change');

		});

	}

	/** @return list<string> les refus de l'enregistrement, vide quand l'écriture passe */
	private function save(array $input, string $for = 'create', ?string $manualFrom = CashReceiptsBookLib::FROM_JOURNAL): array {

		$fw = new \FailWatch();

		try {
			OperationLib::prepareOperations($this->eStructure, $input, $for, manualFrom: $manualFrom);
		} catch(\FailAction) {
		}

		return array_column($fw->get(), 1);

	}

	/** @param list<array{0: string, 1: string, 2: float, 3: string, 4: string}> $lines le compte, le sens, le montant, la règle et le taux de chaque ligne */
	private function getInput(array $lines): array {

		$eFinancialYear = $this->findFinancialYearByYear('2026');
		$input = ['financialYear' => $eFinancialYear['id']];

		foreach($lines as $index => [$accountLabel, $type, $amount, $vatRule, $vatRate]) {

			$input['date'][$index] = self::DATE;
			$input['accountNumber'][$index] = \account\AccountLib::getLongestPrefix($accountLabel, $eFinancialYear)['class'];

			// Le formulaire du livre des recettes n'a pas ce champ
			if($eFinancialYear->isCashReceipts() === FALSE) {
				$input['accountLabel'][$index] = $accountLabel;
			}

			$input['description'][$index] = 'Vente du 12 mars';
			$input['document'][$index] = 'V-12';
			$input['thirdParty'][$index] = '';
			$input['type'][$index] = $type;
			$input['amount'][$index] = $amount;
			$input['vatRate'][$index] = $vatRate;
			$input['vatValue'][$index] = round($amount * (float)$vatRate / 100, 2);
			$input['vatRule'][$index] = $vatRule;

		}

		return $input;

	}

	private function setRegime(string $accountingMode, bool $hasVat): string {

		$this->setClock(self::DATE.' 10:00:00');
		$this->applyRegime($this->findFinancialYearByYear('2026'), $accountingMode, $hasVat);

		return $accountingMode.' / '.($hasVat ? 'assujettie' : 'non assujettie');

	}

}
?>
