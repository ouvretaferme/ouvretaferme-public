<?php
namespace proof;

/**
 * Planche 14, G1-6 et G1-8. L'attribution montre les justificatifs de l'opération même quand aucun
 * ne remplit la grille.
 *
 * Lancement : dev/test package=proof file=AllocateProof
 */
class AllocateProofTest extends ProofFixtureTest {

	public function testCashflowsCarryTheirProofs(): void {

		$this->connectAs(\structure\Role::FULL);

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -42.0, 'Achat du décor');
		$eCashflowOther = $this->createBankCashflow(\bank\Cashflow::DEBIT, -18.0, 'Autre achat du décor');

		$eProof = $this->depositOk();
		$eProofOther = $this->depositOk(self::getImage('png'), 'ticket.png');

		$this->attachCashflow($eProof, $eCashflow)->validate();
		$this->attachCashflow($eProofOther, $eCashflowOther)->validate();

		$this->assertEquals([$eProof['id']], WritingLib::getByCashflows(new \Collection([$eCashflow]))->getIds(), 'l\'opération montre son justificatif, lu ou non');
		$this->assertEquals([$eProof['id'], $eProofOther['id']], WritingLib::getByCashflows(new \Collection([$eCashflow, $eCashflowOther]))->getIds(), 'une attribution groupée montre ceux de chaque opération');

		$h = new ProofUi()->getProofsField(new \util\FormUi(), WritingLib::getByCashflows(new \Collection([$eCashflow])));

		$this->assertTrue(str_contains($h, 'href="'.ProofUi::urlPreview($eProof).'"'), 'le nom ouvre le document');

	}

}
?>
