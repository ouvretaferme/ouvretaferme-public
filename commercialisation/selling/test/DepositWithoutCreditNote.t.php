<?php
namespace selling;

require_once __DIR__.'/DepositWithoutCreditNoteFixture.php';

/**
 * Une facture d'acompte constate de l'argent reçu, que seul un avoir rend (`DepositCreditNote`). Un règlement négatif noté
 * à côté de l'acompte facturé, du même montant ou d'une partie, se refuse, à l'écran comme par l'API.
 *
 * Témoins, qui doivent rester permis : le même geste sur une vente dont l'acompte n'est pas facturé, et le remboursement
 * d'un trop-perçu, qui laisse à la vente plus que son acompte, et celui d'une vente négative. L'abonnement est dans `pass/DepositWithoutCreditNote`.
 *
 * Lancement : dev/test package=selling file=DepositWithoutCreditNote
 */
class DepositWithoutCreditNoteTest extends \pass\PassFixtureTest {

	use DepositWithoutCreditNoteFixture;
	use DepositSaleFixture;

	public function testDepositFullyRefunded(): void {

		foreach($this->getWays() as $way => $note) {

			$eSale = $this->createSaleDeposited();
			$answer = $note($eSale, -self::DEPOSIT);

			$this->assertDepositsCovered($eSale, 'L\'acompte de 40 € est rendu en entier '.$way.', et sa facture reste valide sans avoir.', $answer);

		}

	}

	public function testDepositPartlyRefunded(): void {

		foreach($this->getWays() as $way => $note) {

			$eSale = $this->createSaleDeposited();
			$answer = $note($eSale, -15.0);

			$this->assertDepositsCovered($eSale, 'De l\'acompte de 40 €, 15 € sont rendus '.$way.', et sa facture reste valide pour 40 € sans avoir.', $answer);

		}

	}

	/** Témoin : sans facture d'acompte, aucun avoir n'est dû, et le règlement se rend en tout ou en partie. */
	public function testRefundWithoutInvoicedDeposit(): void {

		foreach($this->getWays() as $way => $note) {

			foreach([
				'en entier' => [-self::DEPOSIT, [Sale::NOT_PAID, NULL]],
				'en partie' => [-15.0, [Sale::PARTIAL_PAID, 25.0]],
			] as $part => [$amount, $expected]) {

				$eSale = $this->createSalePaid();
				$answer = $note($eSale, $amount);

				$this->assertEquals($expected, $this->readState($eSale), 'Un règlement sans facture d\'acompte ne se rend plus '.$part.' '.$way.'. Réponse : '.$answer);

			}

		}

	}

	/**
	 * Témoin : 10 € de trop, puis rendus. L'acompte facturé reste couvert par ce que la vente garde. Le règlement qui fait
	 * le trop-perçu se note par le même chemin, à côté du seul acompte : le chemin est bon, le montant négatif seul change.
	 */
	public function testOverpaidRefund(): void {

		foreach($this->getWays() as $way => $note) {

			foreach([
				'sans facture d\'acompte' => $this->createSalePaid(...),
				'avec un acompte facturé' => $this->createSaleDeposited(...),
			] as $case => $create) {

				$eSale = $create();
				$answer = $note($eSale, self::PRICE - self::DEPOSIT + 10.0);

				$this->assertEquals([Sale::OVERPAID, self::PRICE + 10.0], $this->readState($eSale), 'Un règlement ne s\'ajoute plus '.$way.', '.$case.'. Réponse : '.$answer);

				$answer = $note($eSale, -10.0);

				$this->assertEquals([Sale::PAID, self::PRICE], $this->readState($eSale), 'Un trop-perçu ne se rend plus '.$way.', '.$case.'. Réponse : '.$answer);

			}

		}

	}

	/** Témoin : une vente négative, comme l'est l'avoir d'une vente, se rembourse par ce même règlement, en deux fois. */
	public function testNegativeSaleRefund(): void {

		$eSale = $this->createSale($this->getCustomerInvoiced(), [
			'preparationStatus' => Sale::DELIVERED,
			'taxes' => Sale::EXCLUDING,
		]);

		$this->createItem($eSale, unitPrice: -100.0);
		$eSale = SaleLib::getById($eSale['id']);

		$answer = $this->noteByApi($eSale, -50.0);
		$this->assertEquals([Sale::PARTIAL_PAID, -50.0], $this->readState($eSale), 'Une vente négative ne se rembourse plus par l\'API. Réponse : '.$answer);

		$answer = $this->noteOnScreen($eSale, 50.0 - self::PRICE);
		$this->assertEquals([Sale::PAID, -self::PRICE], $this->readState($eSale), 'Une vente négative ne se rembourse plus à l\'écran. Réponse : '.$answer);

	}

}
?>
