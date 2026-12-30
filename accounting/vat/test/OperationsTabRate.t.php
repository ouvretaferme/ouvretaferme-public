<?php
namespace vat;

/**
 * Taux calculé de l'onglet des écritures de TVA : une ligne de TVA rapportée au HT de son
 * écriture d'origine. La saisie accepte une écriture de 0 € HT qui porte une ligne de TVA, et
 * l'onglet doit s'ouvrir sur elle en la signalant comme un écart.
 *
 * L'onglet et le journal de TVA lisent tous deux ce que pose `\journal\OperationLib::fillVatJournal()`.
 *
 * Lancement : dev/test package=vat file=OperationsTabRate
 */
class OperationsTabRateTest extends \Test {

	private function rate(float $vat, float $amount, float $vatRate): ?float {
		return $this->getVatJournal($vat, $amount, $vatRate)['vatRate'];
	}

	private function difference(float $vat, float $amount, float $vatRate): bool {
		return $this->getVatJournal($vat, $amount, $vatRate)['isVatRateGap'];
	}

	private function getVatJournal(float $vat, float $amount, float $vatRate): array {

		$eOperation = new \journal\Operation([
			'id' => 2,
			'accountLabel' => '44571000',
			'vatRule' => NULL,
			'amount' => $vat,
			'operation' => new \journal\Operation(['id' => 1, 'hash' => 'decor', 'accountLabel' => '70100000', 'amount' => $amount, 'vatRate' => $vatRate, 'vatRule' => NULL]),
		]);

		\journal\OperationLib::fillVatJournal(new \Collection([$eOperation]));

		return $eOperation['vatJournal'];

	}

	public function testRateOfAnOrdinaryLine(): void {

		$this->assertEquals(5.5, $this->rate(2.67, 48.58, 5.5));
		$this->assertFalse($this->difference(2.67, 48.58, 5.5), '2,67 € sur 48,58 € HT font 5,5 %');
		$this->assertTrue($this->difference(2.67, 48.58, 20.0), '5,5 % calculés contre 20 % déclarés');

	}

	public function testVatOnZeroAmountIsADifference(): void {

		$this->assertTrue($this->rate(2.0, 0.0, 20.0) === NULL, 'aucun taux sur 0 € HT');
		$this->assertTrue($this->difference(2.0, 0.0, 20.0), '2 € de TVA sur 0 € HT ne correspondent à aucun taux');

	}

	public function testNothingOnZeroAmountIsNoDifference(): void {

		$this->assertTrue($this->rate(0.0, 0.0, 0.0) === NULL, 'aucun taux sur 0 € HT');
		$this->assertFalse($this->difference(0.0, 0.0, 0.0), 'une ligne de 0 € sur 0 € HT, au taux de 0 %, n\'est pas un écart');

	}

}
