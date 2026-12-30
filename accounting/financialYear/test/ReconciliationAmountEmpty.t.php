<?php
namespace financialYear;

/**
 * La page écarte le champ vidé avant la construction : un montant que le cast rend NULL, comme des espaces seuls, se
 * refuse donc par l'étape du signe, au lieu de lever sur son paramètre typé ou d'effacer le montant enregistré. Un
 * montant négatif reste refusé hors du relevé bancaire.
 *
 * Lancement : dev/test package=financialYear file=ReconciliationAmountEmpty
 */
class ReconciliationAmountEmptyTest extends \Test {

	public function testEmptyAmountIsRefused(): void {

		foreach([
			['', FALSE, 'le montant vidé'],
			['   ', FALSE, 'un montant fait d\'espaces'],
			['-12', FALSE, 'un montant négatif sur une pièce qui n\'est pas un relevé'],
			['12', TRUE, 'un montant positif'],
		] as [$value, $accepted, $label]) {

			$eReconciliation = new Reconciliation(['checkKey' => ReconciliationLib::CHECK_LOAN]);

			$fw = new \FailWatch();

			try {
				$eReconciliation->build(['amount'], ['amount' => $value]);
			} catch(\TypeError $e) {
				$this->assertFail($label.' lève une erreur de type : '.$e->getMessage());
				continue;
			}

			$this->assertEquals($accepted, $fw->ok(), $label);

		}

	}

}
?>
