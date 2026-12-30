<?php
namespace proof;

/**
 * Un relevé de versements peut porter son versé sans son montant brut, qui reste à compléter (`Proof::acceptComplete()`,
 * `isPaidWithin()`) : ce que la plateforme retient ne se calcule pas encore (`Proof::getPayoutRetained()` rend NULL),
 * et la fiche de la comptabilité comme celle du déposant s'ouvrent quand même.
 *
 * Le versé se pose par `proof/proof:doComplete`, comme dans le produit. Le décor vit dans la transaction du test.
 *
 * Lancement : dev/test package=proof file=PayoutWithoutAmount
 */
class PayoutWithoutAmountTest extends ProofFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

	}

	public function testReadWithoutAmount(): void {

		$eProof = $this->depositOk();

		$this->runPage('doComplete', 'POST', [
			'id' => (string)$eProof['id'],
			'origin' => 'proof',
			'nature' => Proof::PAYOUT_STATEMENT,
			'amount' => '',
			'amountDueForPayment' => '549.05',
			'currency' => 'EUR',
		], 'proof/proof');

		$eProof = $this->reload($eProof);

		$this->assertEquals(Proof::PAYOUT_STATEMENT, $eProof['nature'], 'contrôle du décor : la pièce est un relevé de versements');
		$this->assertTrue($eProof['amount'] === NULL, 'contrôle du décor : le montant reste vide');
		$this->assertEquals(549.05, $eProof['amountDueForPayment'], 'contrôle du décor : le versé est posé sans le montant');
		$this->assertTrue($eProof->getPayoutRetained() === NULL, 'sans montant, ce que la plateforme retient ne se calcule pas');

		$action = $this->runPage('index', 'GET', ['id' => (string)$eProof['id']], 'proof/proof');

		$this->assertTrue($action instanceof \ViewAction, 'la fiche du justificatif se prépare');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		// Les deux fiches se rendent sans erreur : la ligne des frais et retenues ne passe pas un NULL à `TextUi::money()`
		$this->assertTrue(new ProofUi()->getRead($data->e, $data->acceptStorage, $data->acceptRead, $data->links, $data->cCashflow, $data->cCash, $data->cOperation) !== '', 'la fiche de la comptabilité se rend');
		$this->assertTrue(new ProofUi()->getMineRead($data->e) !== '', 'la fiche du déposant se rend');

	}

}
?>
