<?php
namespace selling;

/**
 * Ce que le vendeur lit d'une souscription d'abonnement résiliée et de son avoir, sur leur fiche et dans les listes, et
 * le nom d'un avoir quelle que soit la vente qu'il corrige.
 *
 * - La souscription que l'avoir de la résiliation corrige en partie se dit Corrigé par un avoir, celle qu'il annule en
 *   entier Annulé par un avoir (`SaleUi::getStatusBadge()`, `getPreparationStatusForUpdate()`), et non Souscrit, qui
 *   la ferait croire entière. La première garde la teinte de Livré, la seconde prend celle d'Annulé. Son historique et
 *   ses exports gardent Souscrit (`getPreparationStatusLabel()`), et une souscription sans avoir aussi.
 * - Deux avoirs partiels se lisent par leur somme, et un avoir annulé ne corrige plus rien.
 * - L'état que rend au client `SaleUi::getPreparationStatusForCustomer()` est le même que celui de la fiche, teinte
 *   comprise.
 * - La page de l'avoir (`/vente/{id}`) le nomme par son propre numéro et par celui de la vente qu'il corrige
 *   (`SaleUi::getTitle()`), et une liste, qui ne lit pas la vente d'origine, par son seul numéro, jamais par
 *   « Avoir sur vente » suivi du numéro de l'avoir, qui le donnait pour celui de la vente. Le lien que la caisse, le
 *   rapprochement bancaire et la facture posent vers lui (`SaleUi::link()`) de même.
 * - La copie d'un avoir, l'avoir dont la vente a été supprimée et un marché au total négatif ne nomment aucune vente :
 *   le lien vers l'original (`Sale.duplicateOf`) ne dit pas qu'une vente est corrigée.
 * - Les écritures comptables gardent « Avoir sur vente n° » (`SaleUi::getName()`), que
 *   `preaccounting/test/CreditNoteEntryLabel.t.php` éprouve sur l'export.
 *
 * Le décor est celui des tests d'abonnement, sur la structure du décor du catalogue. La forme de chaque écran se juge
 * dans Chrome.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=selling file=SubscriptionCreditNoteName
 */
class SubscriptionCreditNoteNameTest extends \pass\PassFixtureTest {

	public function testPartialCreditNoteCorrectsSubscription(): void {

		[$eSale] = $this->cancel(2);

		if($this->assertDecorPresent($eSale['credited'] > 0.0 and $eSale->getCreditNoteRemaining() > 0.0, 'l\'avoir de la résiliation couvre une part de la souscription') === FALSE) {
			return;
		}

		$this->assertTrue(str_contains(SaleUi::getStatusBadge($eSale), 'Corrigé par un avoir'), 'la fiche dit que l\'avoir corrige la souscription');
		$this->assertTrue(str_contains(new SaleUi()->getPreparationStatusForUpdate($eSale), 'Corrigé par un avoir'), 'la liste des ventes aussi');
		$this->assertFalse(str_contains(SaleUi::getStatusBadge($eSale), 'Souscrit'), 'et ne la dit plus Souscrit');
		$this->assertTrue(str_contains(SaleUi::getPreparationStatusForCustomer($eSale), 'Corrigé par un avoir'), 'le client lit le même état dans ses commandes');

		$this->assertEquals([
			'fiche' => 'badge-delivered',
			'liste' => 'badge-delivered',
			'client' => 'badge-success',
		], $this->getTints($eSale, 'Corrigé par un avoir'), 'une souscription corrigée garde la teinte d\'une vente livrée');

		$this->assertEquals('Souscrit', SaleUi::getPreparationStatusLabel($eSale), 'l\'export garde l\'état de la souscription');

	}

	public function testFullCreditNoteCancelsSubscription(): void {

		[$eSale] = $this->cancel(0);

		if($this->assertDecorPresent($eSale['credited'] > 0.0 and $eSale->getCreditNoteRemaining() <= 0.0, 'l\'avoir de la résiliation couvre toute la souscription') === FALSE) {
			return;
		}

		$this->assertTrue(str_contains(SaleUi::getStatusBadge($eSale), 'Annulé par un avoir'), 'la fiche dit que l\'avoir annule la souscription');
		$this->assertTrue(str_contains(new SaleUi()->getPreparationStatusForUpdate($eSale), 'Annulé par un avoir'), 'la liste des ventes aussi');
		$this->assertTrue(str_contains(SaleUi::getPreparationStatusForCustomer($eSale), 'Annulé par un avoir'), 'le client lit le même état dans ses commandes');

		$this->assertEquals([
			'fiche' => 'badge-canceled',
			'liste' => 'badge-canceled',
			'client' => 'badge-neutral',
		], $this->getTints($eSale, 'Annulé par un avoir'), 'une souscription annulée en entier prend la teinte d\'une vente annulée');

	}

	/**
	 * Deux avoirs partiels sur la même souscription : l'état lit leur somme, pas le dernier. Le second avoir est la copie
	 * du premier, deux livraisons sur six chacun.
	 */
	public function testTwoPartialCreditNotes(): void {

		[$eSale, $eSaleCreditNote] = $this->cancel(4);

		if($this->assertDecorPresent($eSaleCreditNote->notEmpty() and $eSale->getCreditNoteRemaining() > 0.0, 'l\'avoir de la résiliation couvre une part de la souscription') === FALSE) {
			return;
		}

		$this->copyCreditNote($eSaleCreditNote);
		$eSale = SaleLib::getById($eSale['id']);

		$this->assertTrue($eSale['credited'] > -$eSaleCreditNote['priceIncludingVat'] and $eSale->getCreditNoteRemaining() > 0.0, 'témoin : deux avoirs qui couvrent encore une part');
		$this->assertTrue(str_contains(SaleUi::getStatusBadge($eSale), 'Corrigé par un avoir'), 'deux avoirs partiels corrigent la souscription');

		$this->copyCreditNote($eSaleCreditNote);
		$eSale = SaleLib::getById($eSale['id']);

		$this->assertTrue($eSale->getCreditNoteRemaining() <= 0.0, 'témoin : trois avoirs couvrent toute la souscription');
		$this->assertTrue(str_contains(SaleUi::getStatusBadge($eSale), 'Annulé par un avoir'), 'leur somme l\'annule, quand aucun ne l\'annule seul');

	}

	// Un avoir annulé ne corrige plus rien : la souscription redevient Souscrit
	public function testCanceledCreditNote(): void {

		[$eSale, $eSaleCreditNote] = $this->cancel(2);

		if($this->assertDecorPresent($eSaleCreditNote->notEmpty() and $eSale['credited'] > 0.0, 'l\'avoir de la résiliation') === FALSE) {
			return;
		}

		// Sans SaleLib::update() : le cas pose l'état annulé de l'avoir, que la souscription ne lit que par son montant
		Sale::model()->update($eSaleCreditNote, ['preparationStatus' => Sale::CANCELED]);

		$eSale = SaleLib::getById($eSale['id']);

		$this->assertEquals(0.0, $eSale['credited'], 'témoin : l\'avoir annulé ne couvre plus rien');
		$this->assertTrue(str_contains(SaleUi::getStatusBadge($eSale), 'Souscrit'), 'la souscription redevient Souscrit');
		$this->assertFalse(str_contains(SaleUi::getStatusBadge($eSale), 'par un avoir'), 'et ne se dit plus corrigée');

	}

	public function testSubscriptionWithoutCreditNote(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => \pass\Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$eSale = SaleLib::getById($ePass['sale']['id']);

		$this->assertEquals(0.0, $eSale['credited'], 'témoin : aucun avoir');
		$this->assertTrue(str_contains(SaleUi::getStatusBadge($eSale), 'Souscrit'), 'une souscription sans avoir reste Souscrit');
		$this->assertTrue(str_contains(SaleUi::getPreparationStatusForCustomer($eSale), 'Souscrit'), 'pour son client aussi');

	}

	public function testCreditNotePageNamesItsSale(): void {

		[$eSale, $eSaleCreditNote] = $this->cancel(2);

		if($this->assertDecorPresent($eSaleCreditNote->notEmpty(), 'la résiliation écrit un avoir') === FALSE) {
			return;
		}

		$this->assertTrue($eSale['document'] !== $eSaleCreditNote['document'], 'témoin : la vente et son avoir ont deux numéros');

		$data = $this->getViewData($this->runPageAs('http', 'selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSaleCreditNote['id']]));

		$this->assertTrue($data->e['eSaleOrigin']->is($eSale), 'la page lit la vente que l\'avoir corrige');

		$this->assertEquals(
			'Avoir n°'.$eSaleCreditNote['document'].' de l\'abonnement n°'.$eSale['document'],
			SaleUi::getTitle($data->e, $data->e['eSaleOrigin']),
			'la page de l\'avoir le nomme par son numéro et par celui de l\'abonnement'
		);

		// Une liste ne lit pas la vente d'origine : l'avoir s'y nomme par son seul numéro
		$this->assertEquals('Avoir n°'.$eSaleCreditNote['document'], SaleUi::getTitle($eSaleCreditNote), 'une liste le nomme par son numéro');

		$this->assertEquals('Avoir sur vente n°'.$eSaleCreditNote['document'], SaleUi::getName($eSaleCreditNote), 'le libellé des écritures ne change pas');

		$this->assertTrue(str_contains(SaleUi::link($eSaleCreditNote, content: 'name'), '>Avoir n°'.$eSaleCreditNote['document'].'</a>'), 'le lien vers l\'avoir le nomme comme une liste');
		$this->assertTrue(str_contains(SaleUi::link($eSale, content: 'name'), '>Vente n°'.$eSale['document'].'</a>'), 'le lien vers une vente ne change pas');

	}

	// La copie d'un avoir porte le lien de l'avoir copié, qui n'est pas une vente qu'elle corrige
	public function testCopiedCreditNoteTitle(): void {

		[$eSale, $eSaleCreditNote] = $this->createOrdinaryCreditNote();

		$this->assertEquals('Avoir n°'.$eSaleCreditNote['document'].' de la vente n°'.$eSale['document'], $this->getPageTitle($eSaleCreditNote), 'témoin : l\'avoir copié nomme sa vente');

		$fw = new \FailWatch();

		$eSaleCopy = SaleLib::buildDuplicate($eSaleCreditNote, ['source' => 'sale-direct'] + $this->getInput(-2.0));
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Copie refusée : '.json_encode($fw->get())));

		SaleLib::duplicate($eSaleCopy);

		$eSaleCopy = SaleLib::getById($eSaleCopy['id']);

		$this->assertTrue($eSaleCopy->isCreditNote() and $eSaleCopy['duplicateOf']->is($eSaleCreditNote), 'témoin : la copie est un avoir, liée à l\'avoir copié');
		$this->assertEquals('Avoir n°'.$eSaleCopy['document'], $this->getPageTitle($eSaleCopy), 'elle garde son seul numéro');

	}

	public function testCreditNoteOfDeletedSaleTitle(): void {

		[$eSale, $eSaleCreditNote] = $this->createOrdinaryCreditNote();

		// Sans SaleLib::delete(), qui refuse aujourd'hui une vente livrée : la base porte des avoirs dont la vente n'est plus là
		Sale::model()->delete($eSale);

		$this->assertTrue(SaleLib::getById($eSaleCreditNote['id'])['duplicateOf']->notEmpty(), 'témoin : l\'avoir garde le lien vers la vente supprimée');
		$this->assertEquals('Avoir n°'.$eSaleCreditNote['document'], $this->getPageTitle($eSaleCreditNote), 'il garde son seul numéro');

	}

	public function testNegativeMarketTitle(): void {

		$eSaleMarket = $this->createMarket();
		$eSaleCopy = $this->createMarket();

		// Sans SaleLib::duplicate() : le total d'un marché est la somme de ses ventes de caisse, et le cas ne lit de lui que
		// son signe et le marché dont il est la copie
		Sale::model()->update($eSaleCopy, [
			'duplicateOf' => $eSaleMarket,
			'priceIncludingVat' => -12.0,
			'priceExcludingVat' => -10.0,
		]);

		$eSaleCopy = SaleLib::getById($eSaleCopy['id']);

		$this->assertTrue($eSaleCopy->isMarket() and $eSaleCopy->isCreditNote() and $eSaleCopy['duplicateOf']->is($eSaleMarket), 'témoin : un marché au total négatif, copié d\'un autre');
		$this->assertEquals('Avoir n°'.$eSaleCopy['document'], $this->getPageTitle($eSaleCopy), 'il ne corrige pas le marché dont il est la copie');

	}

	/** Le titre que la page de la vente donne, sur ce qu'elle a lu, et qu'elle lit sans avertissement */
	private function getPageTitle(Sale $eSale): string {

		$warnings = [];
		set_error_handler(function(int $level, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$data = $this->getViewData($this->runPageAs('http', 'selling/sale', '/vente/{id}', 'GET', ['id' => (string)$eSale['id']]));
			$title = SaleUi::getTitle($data->e, $data->e['eSaleOrigin']);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'la page de l\'avoir se lit sans avertissement');

		return $title;

	}

	// La teinte de l'état `$label` sur la fiche, dans la liste des ventes et chez le client
	private function getTints(Sale $eSale, string $label): array {

		return [
			'fiche' => $this->getTint(SaleUi::getStatusBadge($eSale), $label),
			'liste' => $this->getTint(new SaleUi()->getPreparationStatusForUpdate($eSale), $label),
			'client' => $this->getTint(SaleUi::getPreparationStatusForCustomer($eSale), $label),
		];

	}

	// La teinte de la pastille qui porte `$label`, ou NULL si aucune ne le porte
	private function getTint(string $h, string $label): ?string {
		return preg_match('/class="[^"]*\bbadge (badge-[a-z]+)[^"]*"[^>]*>'.$label.'</', $h, $matches) ? $matches[1] : NULL;
	}

	/**
	 * Une vente livrée de deux paniers à 15 €, et l'avoir qui la rembourse en entier.
	 */
	private function createOrdinaryCreditNote(): array {

		$eSale = $this->createSale();
		$this->createItem($eSale, number: 2.0, unitPrice: 15.0);

		$eSale = SaleLib::getById($eSale['id']);

		$fw = new \FailWatch();

		$eSaleCreditNote = SaleLib::buildCreditNote($eSale, $this->getInput(2.0));
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Avoir refusé : '.json_encode($fw->get())));

		SaleLib::creditNote($eSaleCreditNote);

		return [$eSale, SaleLib::getById($eSaleCreditNote['id'])];

	}

	// Ce que postent les panneaux de l'avoir et de la copie pour `$number` paniers à 15 €
	private function getInput(float $number): array {

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::DELIVERED,
		];

		foreach([
			'product' => '',
			'nature' => Item::GOOD,
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => 'Panier du décor',
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => 15.0,
			'unitPriceDiscount' => '',
			'number' => $number,
			'price' => '',
			'vatRate' => \product\ProductSetting::getVatRate($this->eStructure, $this->getVat()),
		] as $property => $value) {
			$input[$property][0] = $value;
		}

		return $input;

	}

	/**
	 * Une copie de l'avoir, du même montant et sur la même souscription, sous un autre numéro.
	 */
	private function copyCreditNote(Sale $eSaleCreditNote): void {

		$eSaleCopy = Sale::model()
			->select(Sale::model()->getProperties())
			->whereId($eSaleCreditNote['id'])
			->get();

		unset($eSaleCopy['id']);
		// Le numéro est unique par structure : la copie prend le suivant du plus grand
		$eSaleCopy['document'] = Sale::model()
			->whereStructure($eSaleCreditNote['structure'])
			->getValue(new \Sql('MAX(document)', 'int')) + 1;

		// Sans build() ni SaleLib::create() : la résiliation n'écrit qu'un avoir, et le cas en veut un second sur la même
		// souscription, dont celle-ci ne lit que le lien et le montant
		Sale::model()->insert($eSaleCopy);

	}

	/**
	 * La souscription d'un abonnement réglé de six livraisons, résilié après `$done` livraisons faites, relue avec ce que
	 * ses avoirs couvrent, et l'avoir de la résiliation. `$done` à 0 annule toutes les livraisons.
	 */
	private function cancel(int $done): array {

		$ePass = $this->subscribe($this->createOffer(['type' => \pass\Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		$cDelivery = $this->getDeliveries($ePass);

		foreach($cDelivery->find(fn(\pass\Delivery $e) => $e['position'] <= $done and $e['status'] === \pass\Delivery::PLANNED) as $eDelivery) {
			$this->assertTrue(\pass\DeliveryLib::done($eDelivery), 'livraison faite');
		}

		$cDeliveryDone = \pass\DeliveryLib::getByPass($ePass)->find(fn(\pass\Delivery $e) => $e['status'] === \pass\Delivery::DONE);

		$this->assertTrue(\pass\PassLib::cancel(new \pass\Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDeliveryDone->empty() ? 0 : $cDeliveryDone->last()['id']
		])), 'résilié');

		$eSaleCreditNote = Sale::model()
			->select(Sale::getSelection())
			->whereDuplicateOf($ePass['sale'])
			->get();

		return [SaleLib::getById($ePass['sale']['id']), $eSaleCreditNote];

	}

}
?>
