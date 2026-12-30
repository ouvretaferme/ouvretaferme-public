<?php
namespace pass;

/**
 * « Facture + », que la liste des ventes, la page d'une vente et la synthèse des ventes portent, et « Facturer », que porte la
 * fiche d'un abonnement : proposé à un abonnement comme à toute vente, le geste se tait pour chaque refus que l'écran de la
 * facture lui opposerait (`PassLib::getInvoiceRefusals()`). Le refus lui-même est dans `InvoiceOrdinary`, `InvoiceCanceled`
 * et `InvoiceCard`, et le nombre de requêtes de la liste dans `SaleListSource`.
 *
 * Lancement : dev/test package=pass file=InvoiceOffered
 */
class InvoiceOfferedTest extends CreditNoteFixtureTest {

	const SCREENS = ['la liste des ventes', 'la page de la vente ou la fiche de l\'abonnement', 'la synthèse des ventes'];

	/** Dès la souscription, rien de réglé ni de livré, jusqu'à la facture. */
	public function testRunning(): void {

		$eSale = $this->getSale($this->subscribeThree());

		$this->assertEquals(self::SCREENS, $this->readOffers($this->createOrdinarySale()), 'témoin : une vente');
		$this->assertEquals(self::SCREENS, $this->readOffers($eSale), 'un abonnement en cours');

		$this->assertInvoiced($eSale, 'la facture créée');
		$this->assertEquals([], $this->readOffers($eSale), 'facturé');

	}

	public function testWallet(): void {

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'paymentMode' => Offer::WALLET]), ['startAt' => NULL]));

		$this->assertSilent($this->getSale($ePass), 'passWallet');

	}

	/** La carte a une échéance à prendre, puis son débit est parti et elle est retirée. */
	public function testCard(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
			$dueAt = PaymentLib::getByPass($ePass)->first()['dueAt'];

			// La veille, pour que la carte prenne la première échéance
			$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');
			$this->saveCard($ePass);

			$this->assertSilent($this->getSale($ePass), 'passCard');

			$this->setClock($dueAt.' 07:00:00');

			CardProviderFixture::$outcome = PassCardLib::WAITING;
			$this->runOpen(fn() => PaymentLib::debitCards());
			$this->assertTrue(PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection())), 'décor : la carte retirée pendant son débit');

			$this->assertSilent($this->getSale($ePass), 'passCardProcessing');

		});

	}

	/** 80 € réglés puis rendus par la résiliation, rien de livré : la vente et son avoir restent, sans rien à facturer. */
	public function testCanceled(): void {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), 80.0);
		$this->assertCanceled($ePass, 80.0, 'décor');

		$this->assertSilent($this->getSale($ePass), 'passCanceled');
		$this->assertSilent($this->getCreditNotes($ePass)->first(), 'passCanceled');

	}

	/** L'avoir attend la facture de l'abonnement, puis se propose jusqu'à la sienne. */
	public function testCreditNote(): void {

		[$ePass, $eSaleCredit] = $this->createRefundable(invoiced: FALSE);

		$this->assertSilent($eSaleCredit, 'passNotInvoiced');
		$this->assertEquals(self::SCREENS, $this->readOffers($this->getSale($ePass)), 'l\'abonnement que cet avoir corrige');

		$this->assertInvoiced($ePass['sale'], 'la facture de l\'abonnement');
		$this->assertEquals(self::SCREENS, $this->readOffers($this->getSale($eSaleCredit)), 'l\'avoir, l\'abonnement facturé');

		$this->assertInvoiced($eSaleCredit, 'la facture d\'avoir');
		$this->assertEquals([], $this->readOffers($this->getSale($eSaleCredit)), 'l\'avoir facturé');

	}

	// Aucun écran ne propose la facture que le refus `$refusal` ferme
	private function assertSilent(\selling\Sale $eSale, string $refusal): void {
		$this->assertEquals([$refusal, []], [PassLib::getInvoiceRefusal($eSale), $this->readOffers($eSale)], $refusal);
	}

	/** @return list<string> Les écrans qui mènent à la facture de la vente, ou à la facture d'avoir d'un avoir */
	private function readOffers(\selling\Sale $eSale): array {

		$screens = array_combine(self::SCREENS, [
			$this->renderSaleList($eSale),
			$this->renderSaleOrRecord($eSale),
			$this->renderPanel('selling/item', 'summary', ['structure' => (string)$this->eStructure['id'], 'ids' => [(string)$eSale['id']]]),
		]);

		$link = '/href="\/selling\/invoice:create\?customer='.$eSale['customer']['id'].'&sale='.$eSale['id'].'["&]/';

		// La fiche encode l'adresse de son geste, les autres écrans non
		return array_keys(array_filter($screens, fn(string $html) => preg_match($link, html_entity_decode($html)) === 1));

	}

}
?>
