<?php
namespace amap;

/**
 * Un produit sans taux de TVA, chez un producteur assujetti, ne se vend pas : la création des ventes saute ses
 * lignes. Ce que le producteur en lit :
 *
 * 1. le panneau annonçait « 2 ventes seront créées pour 7,00 € » quand il n'en créait qu'une : il compte les
 *    ventes et le montant qu'il écrira, et nomme le produit sans taux avec l'adhérent qu'il ne sert pas ;
 * 2. la fiche rechargée disait « 1 vente à créer » sans la raison : elle nomme le produit, avec un lien vers sa
 *    fiche, avant comme après le geste, et jusqu'au taux choisi ;
 * 3. l'accent vert de la carte et de la fiche disait une date faite alors qu'un adhérent n'était pas servi ;
 * 4. quand rien ne peut se vendre, le panneau et le refus nomment le produit et mènent à sa fiche ;
 * 5. un adhérent engagé sur deux produits, dont un sans taux, garde sa vente pour l'autre, au montant de l'autre ;
 * 6. un producteur non assujetti vend sans TVA : le même produit se vend, et rien n'en est dit.
 *
 * Décor : `SaleCreatedFixtureTest`.
 *
 * Lancement : dev/test package=amap file=SaleUntaxed
 */
class SaleUntaxedTest extends SaleCreatedFixtureTest {

	public function testThePanelCountsOnlyTheSalesItWillCreate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, $eProductUntaxed] = $this->untaxedScene();

		$this->setClock($this->opening($eDistribution, -1).' 10:00:00');

		$panel = $this->panel($eProducer, $eDistribution);

		$this->assertTrue(str_contains($this->flatten($panel), '1 vente sera créée, une par adhérent, pour 3,50 €'), 'le panneau compte la vente qu\'il ne créera pas');
		$this->assertTrue(str_contains($this->flatten($panel), '2 adhérents sur 2 engagés n\'ont pas encore de vente'), 'le panneau dit servi l\'adhérent au produit sans taux');

		$rows = $this->rows($panel);

		$this->assertEquals([['Noé ZZTEST G2', '1', '3,50 €', ''], ['Iris ZZTEST G2', '', '', 'non servi, sans taux de TVA']], array_slice($rows, 0, 2), 'un rang du panneau ne dit pas ce que le geste fera');
		$this->assertEquals('3,50 €', $rows[2][2], 'le total du panneau compte la ligne sautée');
		$this->assertEquals([$eProductUntaxed['name']], $this->links($panel, $eProductUntaxed), 'le panneau ne nomme pas le produit sans taux avec un lien vers sa fiche');

	}

	public function testTheRecordNamesTheProductUntilItsRateIsSet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, $eDistribution, $eProductUntaxed, $eContractOther, $cDistribution] = $this->untaxedScene();

		$this->assertEquals(['Sans taux de TVA', $eProductUntaxed['name'].' 1 adhérent non servi'], $this->untaxedItem($eProducer, $eDistribution), 'la fiche ne nomme pas le produit sans taux avant le geste');

		$calls = $this->createSales($eProducer, $eDistribution);

		$record = '#'.DistributionUi::getHeldDeckId($eDistribution);

		$this->assertEquals(
			[['outerHtml', $record], ['closePanel', ''], ['success', '']],
			array_map(fn(array $call) => [$call['name'], $call['selector']], $calls),
			'la réponse ne redessine pas la fiche, laisse le panneau ouvert ou ne dit pas les ventes créées'
		);

		[$callRecord, , $callSuccess] = $calls;

		$this->assertEquals(1, \Dom\HTMLDocument::createFromString($callRecord['arguments'][0], LIBXML_NOERROR)->body->childElementCount, 'le navigateur refuse la réponse, qui remplace un élément par plusieurs');
		$this->assertEquals([$eProductUntaxed['name']], $this->links($callRecord['arguments'][0], $eProductUntaxed), 'la fiche redessinée ne nomme plus le produit sans taux');
		$this->assertTrue(str_contains($callSuccess['arguments'][0], '1 vente'), 'le message compte la vente sautée : '.$callSuccess['arguments'][0]);

		$eDistributionServed = $this->deck($eProducer, $eDistribution);

		$this->assertEquals([1, 0, 1], [$eDistributionServed['salesCount'], $eDistributionServed['pendingCustomers'], $eDistributionServed['cCustomerUntaxed']->count()], 'la fiche compte encore une vente à créer');
		$this->assertEquals('todo', $this->state($eDistributionServed), 'la date passe pour faite quand un adhérent n\'est pas servi');
		$this->assertTrue(str_contains($this->flatten(DistributionUi::getSalesBand($this->card($eProducer, $eDistribution))), '1 adhérent non servi faute de taux de TVA'), 'la carte de la liste ne dit pas l\'adhérent non servi');

		$this->setRate($eProductUntaxed, FALSE);

		$eDistributionRate = $this->deck($eProducer, $eDistribution);

		$this->assertEquals([1, 1, 0], [$eDistributionRate['salesCount'], $eDistributionRate['pendingSalesCreated'], $eDistributionRate['cCustomerUntaxed']->count()], 'le taux choisi ne rend pas la vente à créer');
		$this->assertEquals([], $this->untaxedItem($eProducer, $eDistribution), 'la fiche nomme encore le produit quand il a son taux');

	}

	public function testNothingToSellNamesTheProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution, , , , $eProduct] = $this->served();

		$eDistribution = $this->nth($cDistribution, 1);

		$this->register($eProducer);
		$this->setRate($eProduct, TRUE);

		$said = 'Aucune vente n\'est créée, car le produit '.$eProduct['name'].' n\'a pas de taux de TVA. Paramétrez sa TVA, puis créez de nouveau les ventes.';

		// Le panneau s'ouvre quand les commandes sont closes et le délai d'absence passé
		$this->setClock($this->opening($eDistribution, -1).' 10:00:00');

		$data = $this->viewData('amap/index:createSales', $this->connected($eProducer, $eDistribution));
		$panel = new DistributionUi()->createSales($data->eProducer, $data->eDistribution);

		$this->assertEquals($said, trim($this->flatten($panel->body)), 'le panneau dit qu\'il n\'y a rien à créer sans dire pourquoi');
		$this->assertEquals([$eProduct['name']], $this->links($panel->body, $eProduct), 'le panneau ne mène pas à la fiche du produit');
		$this->assertTrue($panel->footer === NULL, 'le panneau offre un geste qui ne fera rien');

		$fw = new \FailWatch();
		SaleLib::createByDistribution($eProducer, $eDistribution);

		$this->assertTrue($fw->has('Distribution::salesVat'), 'le refus ne nomme pas la TVA');

		[, , $options] = $fw->get()[0];

		$this->assertEquals($said, trim($this->flatten(AlertUi::getError('Distribution::salesVat', $options))), 'le refus ne nomme pas le produit');

	}

	public function testACustomerKeepsTheSaleOfTheirOtherProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution, $eSubscription, $eStructureAmap, $eContract, $eProduct, $ePoint] = $this->served();

		$eProductUntaxed = $this->product(6.0);
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProductUntaxed);

		$this->engage($eStructureAmap, $eContractOther, $eSubscription['customer'], $eProductUntaxed, $ePoint, $cDistribution);

		$this->register($eProducer);
		$this->setRate($eProductUntaxed, TRUE);

		$eDistribution = $this->nth($cDistribution, 1);
		$eDistributionRead = $this->deck($eProducer, $eDistribution);

		$this->assertEquals([1, 1, 3.5, 1], [$eDistributionRead['waitingCustomers'], $eDistributionRead['pendingCustomers'], $eDistributionRead['pendingAmount'], $eDistributionRead['cCustomerUntaxed']->count()], 'le montant annoncé compte le produit que la vente ne portera pas');

		$states = [];

		foreach($eDistributionRead['cProduct'] as $eProductRow) {
			$states[$eProductRow['id']] = $eProductRow['cCustomer']->first()['state'];
		}

		$this->assertEquals([SaleLib::PENDING, SaleLib::UNTAXED], [$states[$eProduct['id']], $states[$eProductUntaxed['id']]], 'l\'état d\'un rang est celui de l\'autre produit de l\'adhérent');

		$this->setClock($this->opening($eDistribution, -1).' 10:00:00');

		$cSale = SaleLib::createByDistribution($eProducer, $eDistribution);

		$this->assertEquals([3.5], array_values($cSale->makeArray(fn(\selling\Sale $eSale) => (float)\selling\SaleLib::getById($eSale['id'])['priceIncludingVat'])), 'la vente créée n\'est pas au montant annoncé');

	}

	public function testAProducerWithoutVatSellsTheProduct(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution, , , , $eProduct] = $this->served();

		$this->setRate($eProduct, TRUE);

		$eDistribution = $this->nth($cDistribution, 1);

		$eDistributionRead = $this->deck($eProducer, $eDistribution);

		$this->assertEquals([1, 0], [$eDistributionRead['pendingSalesCreated'], $eDistributionRead['cCustomerUntaxed']->count()], 'un producteur sans TVA voit son produit refusé');
		$this->assertEquals([], $this->untaxedItem($eProducer, $eDistribution), 'la fiche parle de TVA à un producteur qui n\'y est pas assujetti');

	}

	/**
	 * Un producteur assujetti, Noé engagé sur un produit qui se vend, Iris sur un autre au taux inconnu, et la
	 * deuxième date, dont aucune vente n'est née.
	 */
	private function untaxedScene(): array {

		[$eProducer, , $cDistribution, , $eStructureAmap, $eContract, , $ePoint] = $this->served();

		$eProductUntaxed = $this->product();
		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProductUntaxed);

		$this->engage($eStructureAmap, $eContractOther, $this->customer($eStructureAmap, 'Iris'), $eProductUntaxed, $ePoint, $cDistribution);

		$this->register($eProducer);
		$this->setRate($eProductUntaxed, TRUE);

		return [$eProducer, $this->nth($cDistribution, 1), $eProductUntaxed, $eContractOther, $cDistribution];

	}

	/** L'assujettissement s'écrit en base : posé sur la configuration déjà lue, il ne survit pas à l'ouverture d'une page. */
	private function register(Producer $eProducer): void {

		\structure\Configuration::model()
			->whereStructure($eProducer['producer'])
			->update(['hasVat' => TRUE]);

		$this->forgetSeed();

	}

	/** Sans `build()` : la fiche du produit garde le taux inconnu d'avant l'assujettissement. */
	private function setRate(\product\Product $eProduct, bool $unknown): void {

		$rate = $unknown ? \product\ProductSetting::VAT_UNKNOWN : array_search(0.0, \product\ProductSetting::getVatRates($eProduct['structure']), TRUE);

		$this->inStructure($eProduct['structure'], fn() => \product\Product::model()->update($eProduct, ['vat' => $rate]));

	}

	/** La date comme la fiche la lit. */
	private function deck(Producer $eProducer, Distribution $eDistribution): Distribution {
		return $this->viewData('amap/index:heldDeck', $this->connected($eProducer, $eDistribution))->eDistribution;
	}

	/** La date comme la carte de la liste des AMAP la lit. */
	private function card(Producer $eProducer, Distribution $eDistribution): Distribution {

		$eDistributionRead = DistributionLib::getById($eDistribution['id']);
		$cProducer = new \Collection([$eProducer['id'] => $eProducer]);
		$cDistribution = new \Collection([$eDistribution['id'] => $eDistributionRead]);

		SaleLib::fillSalesByDistributions($eProducer['producer'], $cProducer, $cDistribution);
		DistributionHolderLib::fillSalesOpen($eProducer, $cDistribution);

		$eDistributionRead['salesDueAt'] = NULL;

		return $eDistributionRead;

	}

	private function state(Distribution $eDistribution): ?string {
		return new \ReflectionMethod(DistributionUi::class, 'getHeldDeckState')->invoke(NULL, $eDistribution);
	}

	/** Le libellé et la valeur de la rangée de la fiche qui parle de TVA, vide quand elle n'y est pas. */
	private function untaxedItem(Producer $eProducer, Distribution $eDistribution): array {

		$data = $this->viewData('amap/index:heldDeck', $this->connected($eProducer, $eDistribution));
		$document = \Dom\HTMLDocument::createFromString(new DistributionUi()->getHeldDeck($data->eProducer, $data->eDistribution), LIBXML_NOERROR);

		foreach($document->querySelectorAll('.util-record-item') as $item) {

			$label = trim($item->querySelector('.util-record-label')->textContent);

			if(str_contains($label, 'TVA')) {
				return [$label, trim($this->flatten($item->querySelector('.util-record-value')->innerHTML))];
			}

		}

		return [];

	}

	private function panel(Producer $eProducer, Distribution $eDistribution): string {

		$data = $this->viewData('amap/index:createSales', $this->connected($eProducer, $eDistribution));

		return new DistributionUi()->createSales($data->eProducer, $data->eDistribution)->body;

	}

	/** Les cellules de chaque rang du tableau du panneau, total compris. */
	private function rows(string $html): array {

		$rows = [];

		foreach(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.amap-adherents .util-table-row') as $row) {
			$rows[] = array_map(fn(\Dom\Element $cell) => trim($this->flatten($cell->innerHTML)), iterator_to_array($row->children));
		}

		return $rows;

	}

	/** Le texte de chaque lien vers la fiche de ce produit. */
	private function links(string $html, \product\Product $eProduct): array {

		$links = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('a[href="/produit/'.$eProduct['id'].'"]');

		return array_map(fn(\Dom\Element $link) => trim($link->textContent), iterator_to_array($links));

	}

	/** Chaque appel que la réponse de « Créer les ventes » fait jouer à la page, avec l'élément visé. */
	private function createSales(Producer $eProducer, Distribution $eDistribution): array {

		$now = \Clock::datetime();
		$this->setClock($this->opening($eDistribution, -1).' 10:00:00');

		$action = $this->executePageAction('amap/index:doCreateSales', $this->connected($eProducer, $eDistribution));

		$this->setClock($now);

		$template = new \AjaxTemplate();
		$template->setData(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		$view = $this->getView('amap/index', 'doCreateSales');
		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		$calls = [];

		foreach($template->formatInstructions() as $instruction) {

			[$selector, $instructionCalls] = ($instruction[0] === 'js') ? ['', $instruction[1]] : [$instruction[1], $instruction[2]];

			foreach($instructionCalls as [$name, $arguments]) {
				$calls[] = ['name' => $name, 'selector' => $selector, 'arguments' => $arguments];
			}

		}

		return $calls;

	}

	private function connected(Producer $eProducer, Distribution $eDistribution): array {

		$this->connect($this->userProducer);

		return $this->input($eProducer, $eDistribution);

	}

	private function input(Producer $eProducer, Distribution $eDistribution): array {
		return ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id']];
	}

}
