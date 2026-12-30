<?php
namespace pass;

/**
 * Ce qui défait un geste déjà commencé, par `rollBack()` :
 * - « Noter le remboursement » (`PassLib::refundOverpaid()`) sur deux factures d'avoir envoyées à la plateforme agréée,
 *   quand la seconde échoue. Une connexion expirée ne le refuse pas (`RefundCashedTest`) ;
 * - « Résilier » (`PassLib::cancel()`) quand la vente refuse de s'annuler, l'abonnement étant déjà écrit résilié.
 *
 * `rollBack()` laisse le décor du test (`openTestTransaction()`, `framework/core/Module.php`) : chaque cas lit avant le
 * geste, et retrouve la même chose après le refus.
 *
 * Lancement : dev/test package=pass file=RefundCashedRollBack
 */
class RefundCashedRollBackTest extends RefundCashedFixtureTest {

	public function tearDown(): void {

		// La façade relit le prestataire de l'installation à la question suivante
		new \ReflectionProperty(\payment\TerminalLib::class, 'terminal')->setValue(NULL, NULL);

		parent::tearDown();

	}

	/**
	 * La connexion du second avoir ne peut pas être lue, le premier étant déjà remboursé : ce que donnerait une panne de la
	 * base au milieu du geste. Un partenaire propre au second avoir le distingue du premier.
	 */
	public function testSecondCreditNoteFailsInTheRefund(): void {

		[$ePass, $cInvoice] = $this->cancelTwoDeliveries();

		$this->assertEquals(2, $cInvoice->count(), 'témoin : deux avoirs');

		$eInvoicingFirst = $cInvoice->first()['invoicing'];

		// Sans build() : la plateforme pose le partenaire à l'envoi, aucun formulaire
		\invoicing\Invoicing::model()->update($cInvoice->last()['invoicing'], ['partner' => 2]);

		$countRefunds = fn(): int => \payment\Payment::model()->whereInvoicing($eInvoicingFirst)->whereAmountIncludingVat('<', 0)->count();
		$countEvents = fn(): int => \invoicing\OutgoingEvent::model()->whereInvoicing($eInvoicingFirst)->count();

		$before = [$countRefunds(), $countEvents()];
		$overpaid = $this->getOverpaid($ePass);

		$this->assertEquals([0, 0], $before, 'témoin : le premier avoir n\'est pas remboursé avant le geste');
		$this->assertTrue($overpaid > 0.0, 'témoin : un trop-perçu à rembourser');

		$beforeFailure = NULL;

		$property = new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform');

		$property->setValue(NULL, ['isConnectedPartner' => function(int $partner) use($countRefunds, $countEvents, &$beforeFailure): bool {

			if($partner === 2) {
				$beforeFailure = [$countRefunds(), $countEvents()];
				throw new \LogicException('connexion illisible');
			}

			return TRUE;

		}] + $property->getValue());

		$message = NULL;

		try {
			PassLib::refundOverpaid($ePass, $this->getRefund());
		} catch(\LogicException $exception) {
			$message = $exception->getMessage();
		}

		$this->assertEquals('connexion illisible', $message, 'l\'appelant reçoit la panne');
		$this->assertEquals([1, 1], $beforeFailure, 'témoin : le premier avoir était remboursé, et son encaissement en file');

		$this->assertFalse(Pass::model()->inTransaction(), 'plus rien n\'est ouvert, qu\'un appelant validerait');
		$this->assertEquals($before, [$countRefunds(), $countEvents()], 'ni le remboursement du premier avoir ni son encaissement ne restent');
		$this->assertEquals($overpaid, $this->getOverpaid($ePass), 'le trop-perçu reste à rembourser');
		$this->assertEquals([], $this->sent, 'rien ne part');

	}

	private function getOverpaid(Pass $ePass): float {

		$ePass = PassLib::getById($ePass['id']);

		return PaymentLib::getOverpaid($ePass, \selling\SaleLib::getById($ePass['sale']['id']));

	}

	/**
	 * Rien de réglé ni de livré : la résiliation annule la vente de la souscription, qui refuse.
	 */
	public function testSaleRefusedByCancel(): void {
		$this->assertCancelUndone($this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));
	}

	/**
	 * Le même refus en cagnotte, dont la vente s'annule par un autre chemin (`PassLib::cancel()`).
	 */
	public function testSaleRefusedByCancelWallet(): void {
		$this->assertCancelUndone($this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'paymentMode' => Offer::WALLET]), ['startAt' => NULL])));
	}

	/**
	 * La garde de la résiliation passe et la vente refuse : ce que donnerait un envoi au TPE que l'une ne lit pas et que
	 * l'autre lit. Le prestataire de l'installation répond la même chose aux deux, d'où celui-ci. La façade ne vérifie
	 * qu'une classe déclarée, pas celle que le test pose : toute autre question que celles-ci lève.
	 */
	private function assertCancelUndone(Pass $ePass): void {

		$provider = new class {

			public static function isSentByElement(\selling\Sale|\selling\Invoice $eElement): bool {
				return FALSE;
			}

			public static function isSentBySale(\selling\Sale $eSale): bool {
				return TRUE;
			}

			// La lecture des règlements de la vente
			public static function selectCheckout(): array {
				return [];
			}

			public static function __callStatic(string $name, array $arguments): never {
				throw new \LogicException('« Résilier » ne demande pas '.$name.'() au prestataire de TPE');
			}

		};

		new \ReflectionProperty(\payment\TerminalLib::class, 'terminal')->setValue(NULL, [$provider::class]);

		$state = $this->getCancelState($ePass);

		$this->assertEquals(Pass::ACTIVE, $state['status'], 'témoin : l\'abonnement est en cours avant le geste');

		$refusal = NULL;

		try {
			PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => 0]));
		} catch(\FailAction $action) {
			$refusal = $this->describeAction($action);
		}

		$this->assertEquals([\FailAction::class, ['Sale::readerCheckoutSent']], $refusal, 'la vente refuse, et la résiliation lève son refus');
		$this->assertFalse(Pass::model()->inTransaction(), 'plus rien n\'est ouvert, qu\'un appelant validerait');
		$this->assertEquals($state, $this->getCancelState($ePass), 'la résiliation déjà écrite est défaite');

	}

	private function getCancelState(Pass $ePass): array {

		return Pass::model()
			->select(['status', 'canceledAt', 'canceledReason'])
			->whereId($ePass)
			->get()
			->extracts(['status', 'canceledAt', 'canceledReason']);

	}

}
?>
