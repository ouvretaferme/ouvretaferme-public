<?php
namespace selling;

/**
 * La copie d'une vente suit la TVA du jour où elle est faite, comme une vente neuve : la structure ou le client ont pu en
 * changer depuis la vente d'origine. L'avoir, construit sur la même base, garde celle de la vente qu'il corrige.
 *
 * L'article n'est tiré d'aucun produit et le panneau poste le taux de la vente d'origine : seule la TVA de la copie peut
 * l'écarter. Le taux d'un article tiré d'un produit s'éprouve dans `SaleDuplicateVatRate`.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=SaleDuplicateVatRegime
 */
class SaleDuplicateVatRegimeTest extends MarketDeviceFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testStructureNoLongerLiable(): void {

		$this->setHasVat(TRUE);
		$eSale = $this->createSaleWithItem();

		$this->assertEquals([TRUE, 20.0], [$eSale['hasVat'], $eSale['vat']], 'prémisse : la vente d\'origine porte 20,00 de TVA');

		$this->setHasVat(FALSE);

		$this->assertEquals([FALSE, 0.0, 100.0], $this->readVat($this->duplicate($eSale)), 'la copie n\'en porte plus');
		$this->assertEquals([TRUE, 20.0, 120.0], $this->readVat($eSale), 'la vente d\'origine garde la sienne');

	}

	// Un marché n'a pas de client, son régime ne tient qu'à la structure, et ses ventes reprennent le taux de ses articles
	public function testMarketOfStructureNoLongerLiable(): void {

		$this->setHasVat(TRUE);
		$eSaleMarket = $this->createMarket();

		$getVatRates = fn(Sale $eSale) => Item::model()
			->whereSale($eSale)
			->getColumn('vatRate');

		$this->assertEquals(TRUE, $eSaleMarket['hasVat'], 'prémisse : le marché d\'origine porte de la TVA');
		$this->assertTrue($getVatRates($eSaleMarket)[0] > 0.0, 'prémisse : son article a un taux');

		$this->setHasVat(FALSE);

		$eSaleCopy = $this->duplicate($eSaleMarket, $eSaleMarket['preparationStatus']);

		$this->assertEquals(TRUE, $eSaleCopy->isMarket(), 'la copie est un marché');
		$this->assertEquals([FALSE, [0.0]], [$eSaleCopy['hasVat'], $getVatRates($eSaleCopy)], 'la copie n\'en porte plus');

	}

	public function testStructureBecomesLiable(): void {

		$this->setHasVat(FALSE);
		$eSale = $this->createSaleWithItem();

		$this->assertEquals([FALSE, 0.0, 100.0], $this->readVat($eSale), 'prémisse : la vente d\'origine est hors TVA');

		$this->setHasVat(TRUE);

		$this->assertEquals([TRUE, 20.0, 120.0], $this->readVat($this->duplicate($eSale)));

	}

	public function testCustomerBecomesIntracommunity(): void {

		$this->setHasVat(TRUE);
		$eSale = $this->createSaleWithItem();

		// Sans build() : le test pose la situation du client, dont il éprouve la lecture, pas sa saisie
		Customer::model()->update($eSale['customer'], ['vatApplication' => Customer::INTRACOM]);

		$eSaleCopy = $this->duplicate($eSale);

		$this->assertEquals([FALSE, 0.0, 100.0], $this->readVat($eSaleCopy));
		$this->assertEquals(Sale::INTRACOM, $eSaleCopy['vatApplication'], 'la mention de la facture suit le client');

	}

	/** Une structure sortie de la TVA n'enregistre plus de vente à autoliquidation ni d'exportation, même pour le même client. */
	public function testForeignCustomerOfStructureNoLongerLiable(): void {

		foreach([Customer::INTRACOM, Customer::EXTRACOM] as $vatApplication) {

			$this->setHasVat(TRUE);

			// Sans build() : le test pose la situation du client, dont il éprouve la lecture, pas sa saisie. Le décor garde son
			// client en mémoire, et la vente y lit son régime
			$eCustomer = $this->getCustomerPro();
			$eCustomer['vatApplication'] = $vatApplication;

			Customer::model()->update($eCustomer, ['vatApplication' => $vatApplication]);

			$eSale = $this->createSaleWithItem();

			$this->assertEquals([$vatApplication, TRUE], $this->readRegime($eSale), 'prémisse : la vente d\'origine est celle d\'un redevable');

			$this->setHasVat(FALSE);

			$eSaleCopy = $this->duplicate($eSale);

			$this->assertEquals([Sale::NORMAL, FALSE], $this->readRegime($eSaleCopy), 'la copie n\'est plus celle d\'un redevable');
			$this->assertEquals([FALSE, 0.0, 100.0], $this->readVat($eSaleCopy), 'et ne porte pas de TVA');
			$this->assertEquals([$vatApplication, TRUE], $this->readRegime($eSale), 'la vente d\'origine garde son régime');

		}

	}

	public function testCreditNoteKeepsTheVatOfItsSale(): void {

		$this->setHasVat(TRUE);
		$eSale = $this->createSaleWithItem();

		$this->setHasVat(FALSE);

		$eSale['cItem'] = ItemLib::getBySaleForCreditNote($eSale);

		$fw = new \FailWatch();

		$eSaleCredit = SaleLib::buildCreditNote($eSale, $this->getInput($eSale['cItem']->first()));
		SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));
		$this->assertEquals([TRUE, -20.0, -120.0], $this->readVat($eSaleCredit));

	}

	// Sans build() : le test pose la situation de la structure, dont il éprouve la lecture, pas sa saisie
	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	// Une vente à un professionnel, d'un article à 100,00 hors taxes au taux de 20 %
	private function createSaleWithItem(): Sale {

		$eSale = $this->createSale($this->getCustomerPro(), ['taxes' => Sale::EXCLUDING]);

		$fw = new \FailWatch();

		$cItem = ItemLib::buildFromInput($eSale, $this->getItemInput(0, 100.0), TRUE);
		$this->assertTrue($fw->ok(), 'article de la vente refusé : '.json_encode($fw->get()));

		ItemLib::createCollection($eSale, $cItem);

		return SaleLib::getById($eSale['id']);

	}

	// La copie que fait le panneau « Dupliquer »
	private function duplicate(Sale $eSale, string $preparationStatus = Sale::DELIVERED): Sale {

		$eSale = SaleLib::getById($eSale['id']);
		$eSale['cItem'] = ItemLib::getBySaleForDuplicate($eSale);

		$fw = new \FailWatch();

		$eSaleCopy = SaleLib::buildDuplicate($eSale, $this->getInput($eSale['cItem']->first(), $preparationStatus));
		SaleLib::duplicate($eSaleCopy);

		$this->assertTrue($fw->ok(), 'la vente se copie : '.json_encode($fw->get()));

		return SaleLib::getById($eSaleCopy['id']);

	}

	private function getInput(Item $eItem, string $preparationStatus = Sale::DELIVERED): array {

		return [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => $preparationStatus,
			'source' => 'sale-direct',
		] + $this->getItemInput($eItem['id'], $eItem['unitPrice']);

	}

	// Le taux posté reste 20 %, que la vente porte de la TVA ou non
	private function getItemInput(int $key, float $unitPrice): array {

		return array_map(fn(mixed $value): array => [$key => $value], [
			'product' => '',
			'nature' => Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => 'Article du décor',
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => $unitPrice,
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => 20,
		]);

	}

	/** @return array{0: string, 1: bool} le régime de la vente, et si elle est celle d'un redevable */
	private function readRegime(Sale $eSale): array {

		$eSale = SaleLib::getById($eSale['id']);

		return [$eSale['vatApplication'], $eSale->isVatLiable()];

	}

	/** @return array{0: bool, 1: float, 2: float} la TVA appliquée, son montant et le total */
	private function readVat(Sale $eSale): array {

		$eSale = SaleLib::getById($eSale['id']);

		return [$eSale['hasVat'], $eSale['vat'], $eSale['priceIncludingVat']];

	}

}
