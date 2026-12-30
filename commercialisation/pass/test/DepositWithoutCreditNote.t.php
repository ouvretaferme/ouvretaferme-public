<?php
namespace pass;

require_once __DIR__.'/../../selling/test/DepositWithoutCreditNoteFixture.php';

/**
 * Une échéance d'abonnement réglée a sa facture d'acompte. La rendre par un règlement négatif noté sur la souscription, à
 * l'écran ou par l'API, demande un avoir, ou se refuse. Sans l'un ni l'autre, la structure a facturé une échéance qu'elle
 * n'a plus encaissée. Le refus mène à la fiche de l'abonnement, d'où il se résilie.
 *
 * Témoin : « Résilier » rend la même échéance et écrit son avoir.
 *
 * L'offre : 30 € pour six livraisons à la demande, en deux échéances de 15 €, la première réglée à la souscription. La
 * vente ordinaire est dans `selling/DepositWithoutCreditNote`.
 *
 * Lancement : dev/test package=pass file=DepositWithoutCreditNote
 */
class DepositWithoutCreditNoteTest extends PassFixtureTest {

	use \selling\DepositWithoutCreditNoteFixture;

	const DEPOSIT = 15.0;

	public function testPaymentRefunded(): void {

		foreach($this->getWays() as $way => $note) {

			$eSale = $this->subscribeDeposited();
			$answer = $note($eSale, -self::DEPOSIT);

			$this->assertDepositsCovered($eSale, 'L\'échéance de 15 € d\'un abonnement est rendue '.$way.', et sa facture d\'acompte reste valide sans avoir.', $answer);

		}

	}

	public function testNextPaymentAfterRefund(): void {

		foreach($this->getWays() as $way => $note) {

			$eSale = $this->subscribeDeposited();

			$note($eSale, -self::DEPOSIT);
			$paid = $this->readDeposits($eSale)['paid'];

			$answer = self::runDepositsWithoutPdf($this->eStructure, fn() => $note($eSale, self::DEPOSIT));

			// Accepté dans les deux issues : la première échéance, rendue avec son avoir, ou la seconde, le négatif refusé
			$this->assertEquals($paid + self::DEPOSIT, $this->readDeposits($eSale)['paid'], 'Le règlement suivant ne se note pas '.$way.'. Réponse : '.$answer);
			$this->assertDepositsCovered($eSale, 'Le règlement qui suit une échéance rendue '.$way.' reçoit une seconde facture d\'acompte, la première restant valide sans avoir.', $answer);

		}

	}

	/** Le refus d'un règlement négatif dit le geste qui rend l'échéance, et mène là où il se fait. */
	public function testRefusalLeadsToTheRecord(): void {

		$eSale = $this->subscribeDeposited();

		$input = $this->readPanelForm($this->renderPanel('selling/sale', 'updatePayment', ['id' => (string)$eSale['id']]));

		$this->assertEquals(
			[['Payment::depositInvoiced', 'Pour rendre une échéance facturée, résiliez l\'abonnement depuis <a href="/abonnement/'.$eSale['pass']['id'].'">sa fiche</a>.']],
			$this->readPanelRefusal($this->postSalePanel($this->addLine($input, -self::DEPOSIT)))
		);

	}

	/** Témoin : l'échéance rendue avec son avoir, que la lecture des deux premiers cas compte. */
	public function testCancelHasItsCreditNote(): void {

		$eSale = $this->subscribeDeposited();

		$answer = $this->postSale('pass/pass', 'doCancel', [
			'id' => (string)$eSale['pass']['id'],
			'end' => '0',
			'canceledReason' => '',
		] + $this->getRefundPosted(self::DEPOSIT));

		$deposits = $this->readDeposits($eSale);

		$this->assertEquals([0.0, 0.0, 1], [$deposits['paid'], $deposits['invoiced'], $deposits['credits']], '« Résilier » n\'écrit plus l\'avoir de l\'acompte. Réponse : '.$answer.'. Relu : '.json_encode($deposits));

	}

	private function subscribeDeposited(): \selling\Sale {

		$ePass = $this->subscribe(
			$this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]),
			['startAt' => NULL, 'payments' => 2] + $this->getPaid(\Clock::date())
		);

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$deposits = $this->readDeposits($eSale);

		if([$deposits['paid'], $deposits['invoiced'], $deposits['deposits']] !== [self::DEPOSIT, self::DEPOSIT, [\selling\Invoice::GENERATED]]) {
			throw new \Exception('Décor : une échéance de 15 € réglée et facturée en acompte. Relu : '.json_encode($deposits));
		}

		return $eSale;

	}

}
?>
