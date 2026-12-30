<?php
namespace selling;

/**
 * Annuler une vente ou la remettre à livrer est un changement d'avancement comme les autres : il se refuse là où
 * `Sale::acceptUpdatePreparationStatus()` ferme l'avancement, comme livrer ou préparer. Les deux transitions sont
 * jugées par la liste des ventes et par l'API (`sale/{id}/cancel` et `sale/{id}/confirm`), qui écrivent sans
 * `build()`, donc sans la règle de `preparationStatus` qui lit déjà cette garde.
 *
 * Éprouvé sur des ventes en mémoire, sans base :
 * 1. un avoir dont le remboursement par carte est parti ne s'annule pas, ne se remet pas à livrer ;
 * 2. une vente dont l'année est passée depuis plus d'un an, en lecture seule, ne s'annule pas, ne se rouvre pas ;
 * 3. la même vente sans ces deux états s'annule et se remet à livrer, ce qui prouve que le refus vient d'eux.
 */
class SaleStatusLockedTest extends \Test {

	private function newSale(string $deliveredAt, \Collection $cPayment): Sale {

		return new Sale([
			'structure' => new \structure\Structure(['id' => 1, 'type' => \structure\Structure::PRODUCER]),
			'profile' => Sale::SALE,
			'preparationStatus' => Sale::DELIVERED,
			'closed' => FALSE,
			'statusAt' => $deliveredAt.' 10:00:00',
			'deliveredAt' => $deliveredAt,
			'pass' => new \pass\Pass(),
			'shopDate' => new \shop\Date(),
			'invoice' => new Invoice(),
			'marketSales' => 0,
			'cPayment' => $cPayment,
		]);

	}

	public function testRefundedCreditNoteIsLocked(): void {

		$this->setClock('2026-12-19 12:00:00');

		$cPayment = new \Collection([
			new \payment\Payment(['onlineCheckoutId' => \payment\Payment::REFUND_KEY_PREFIX.'123'])
		]);

		$eSale = $this->newSale('2026-12-01', $cPayment);

		$this->assertFalse($eSale->acceptStatusCanceled(), 'un avoir remboursé par carte s\'annule');
		$this->assertFalse($eSale->acceptStatusConfirmed(), 'un avoir remboursé par carte se remet à livrer');

	}

	public function testReadonlySaleIsLocked(): void {

		$this->setClock('2026-12-19 12:00:00');

		$eSale = $this->newSale('2024-06-01', new \Collection());

		$this->assertTrue($eSale->isReadonly());
		$this->assertFalse($eSale->acceptStatusCanceled(), 'une vente en lecture seule s\'annule');
		$this->assertFalse($eSale->acceptStatusConfirmed(), 'une vente en lecture seule se rouvre');

	}

	public function testOpenSaleMoves(): void {

		$this->setClock('2026-12-19 12:00:00');

		$eSale = $this->newSale('2026-12-01', new \Collection());

		$this->assertTrue($eSale->acceptStatusCanceled());
		$this->assertTrue($eSale->acceptStatusConfirmed());

	}

}
?>
