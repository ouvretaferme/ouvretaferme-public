<?php
namespace amap;

require_once __DIR__.'/SubscriptionFixture.t.php';

/**
 * L'unité d'un produit suit sa quantité partout où elle se prépare ou se reçoit.
 *
 * Bogues tenus :
 * 1. la feuille de distribution écrit « Tomme × 1,5 » pour 1,5 kg, au rang comme au compte du point ;
 * 2. la feuille imprimée fait de même ;
 * 3. la fiche d'une date et le panneau de ses ventes écrivent « · 3 » pour 3 kg ;
 * 4. le total des ventes additionne des kilos et des pièces ;
 * 5. le total disparait alors que toutes les lignes ont la même unité, ou n'en ont aucune ;
 * 6. la fiche de la souscription et l'accueil de l'adhérent taisent l'unité ;
 * 7. une commande par date tait l'unité de ses produits, sur la fiche comme à l'accueil ;
 * 8. un produit sans unité perd son « × 2 » ;
 * 9. le tableau des adhérents d'un contrat tait l'unité, ou additionne des kilos et des pièces, dans
 *    une case comme au compte d'un mois ;
 * 10. le refus d'une quantité hors des bornes du contrat les écrit sans leur unité ;
 * 11. l'e-mail qui rappelle une distribution écrit « × 1,5 » pour un kilo et demi ;
 * 12. la date que le contrat a perdue compte « 1,5 panier déduit » pour des kilos, ou un nombre qui
 *     réunit des kilos et des pièces ;
 * 13. le total des ventes disparait à cause d'un produit au kilo dont la seule vente est annulée.
 *
 * Lancement : dev/test package=amap file=ProductQuantity
 */
class ProductQuantityTest extends SubscriptionFixtureTest {

	public function testTheSheetWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eProducer, $eDistribution, $eProduct, $eProductSecond] = $this->quantityScene();

		$document = \Dom\HTMLDocument::createFromString($this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille'), LIBXML_NOERROR);

		foreach(['.amap-sheet' => 'le rang de la feuille', '.amap-sheet-total-products' => 'le compte du point'] as $selector => $place) {

			$html = $this->text($document->querySelector($selector)->innerHTML);

			$this->assertTrue(str_contains($html, '1,5 kg '.$eProduct['name']), $place.' n\'écrit pas les kilos');
			$this->assertTrue(str_contains($html, '2 × '.$eProductSecond['name']), $place.' ne compte plus à la pièce un produit sans unité');

		}

	}

	public function testThePdfWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eProducer, $eDistribution, $eProduct, $eProductSecond] = $this->quantityScene();

		$data = $this->pdfData($eStructureAmap, $eDistribution);
		$html = new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected);

		$this->assertEquals(1, substr_count($this->text($html), '1,5 kg '.$eProduct['name']), 'le résumé imprimé n\'écrit pas les kilos');
		$this->assertEquals(1, preg_match('/amap-sheet-pdf-quantity">(<[^>]+>)?1,5(\x{A0}|&nbsp;| )kg</u', $html), 'la colonne des quantités imprimée n\'écrit pas les kilos');
		$this->assertEquals(1, preg_match('/amap-sheet-pdf-quantity">(<[^>]+>)?2</', $html), 'la colonne des quantités imprimée perd les pièces');

	}

	public function testTheSalesOfTheDateWriteTheUnitAndTotalNoMix(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eProducer, $eDistribution, $eProduct, $eProductSecond] = $this->quantityScene();

		$data = $this->deckData($eProducer, $eDistribution);

		$deck = $this->text(new DistributionUi()->getHeldDeck($data->eProducer, $data->eDistribution));

		$this->assertTrue(str_contains($deck, $eProduct['name'].' · 1,5 kg'), 'la fiche de la date n\'écrit pas les kilos à préparer');
		$this->assertTrue(str_contains($deck, $eProductSecond['name'].' · 2'), 'la fiche de la date perd les pièces à préparer');

		$sales = new DistributionUi()->getHeldSales($data->eProducer, $data->eDistribution)->body;

		$this->assertEquals([['1,5 kg', '2'], ''], $this->salesQuantities($sales), 'le panneau des ventes n\'écrit pas l\'unité de chaque rang, ou totalise des kilos et des pièces');

	}

	public function testTheSalesTotalTheSameUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();

		$this->tuneQuantity($eContract, $eProduct, 1.5, \product\UnitLib::getByFqn('kg'));

		foreach(['Noé', 'Zoé'] as $firstName) {
			$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $firstName), $eProduct, $ePoint, $cDistribution);
		}

		$data = $this->deckData($this->producer($eContract), $this->nth($cDistribution, 1));

		$this->assertEquals(
			[['1,5 kg', '1,5 kg'], '3 kg'],
			$this->salesQuantities(new DistributionUi()->getHeldSales($data->eProducer, $data->eDistribution)->body),
			'le total de ventes au kilo n\'est pas en kilos'
		);

	}

	public function testTheSalesTotalWithoutUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();

		$eProductSecond = $this->formula($eContract, 5.0);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $eProductSecond, $ePoint, $cDistribution);

		$data = $this->deckData($this->producer($eContract), $this->nth($cDistribution, 1));

		$this->assertEquals(
			[['1', '1'], '2'],
			$this->salesQuantities(new DistributionUi()->getHeldSales($data->eProducer, $data->eDistribution)->body),
			'deux produits sans unité ne se totalisent plus'
		);

	}

	public function testTheSalesTotalIgnoresAProductNobodyReceives(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eProductSecond = $this->formula($eContract, 5.0);
		$this->tuneQuantity($eContract, $eProduct, 1.5, \product\UnitLib::getByFqn('kg'));

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $eProductSecond, $ePoint, $cDistribution);

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 0);

		$fw = new \FailWatch();

		SaleLib::createByDistribution($eProducer, $eDistribution);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('ventes refusées : '.json_encode($fw->get())));

		$this->connect($this->userProducer);

		$total = function() use ($eProducer, $eDistribution): string {
			$data = $this->deckData($eProducer, $eDistribution);
			return $this->salesQuantities(new DistributionUi()->getHeldSales($data->eProducer, $data->eDistribution)->body)[1];
		};

		$this->assertEquals('', $total(), 'témoin : des kilos et des pièces se totalisent');

		$eItem = \selling\Item::model()
			->select('sale')
			->whereSubscription($eSubscription)
			->whereShopDate($eDistribution['shopDate'])
			->get();

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eItem['sale'])
			->get();

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$eSale]), \selling\Sale::CANCELED);

		$this->assertEquals('1', $total(), 'le total se tait pour un produit que personne ne reçoit ce jour-là');

	}

	public function testTheSubscriptionWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eProducer, , $eProduct, , $eSubscription] = $this->quantityScene();

		$html = $this->text($this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/souscriptions/'.$eSubscription['id']));

		$this->assertTrue(str_contains($html, $eProduct['name'].' 1,5 kg'), 'la fiche du producteur tait les kilos');
		$this->assertFalse(str_contains($html, '× 1,5'), 'la fiche du producteur écrit encore des kilos comme des pièces');

		$this->connect($this->userEmployee);

		$html = $this->text($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id']));

		$this->assertTrue(str_contains($html, $eProduct['name'].' 1,5 kg'), 'la fiche de l\'adhérent tait les kilos');
		$this->assertFalse(str_contains($html, '× 1,5'), 'la fiche de l\'adhérent écrit encore des kilos comme des pièces');

	}

	public function testTheMemberHomeWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap] = $this->quantityScene();

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$html = $this->text($this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'home'), '/')));

		$this->assertTrue(str_contains($html, '1,5 kg'), 'l\'accueil de l\'adhérent tait les kilos');
		$this->assertFalse(str_contains($html, '× 1,5'), 'l\'accueil de l\'adhérent écrit encore des kilos comme des pièces');

	}

	public function testTheOrderByDateWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();
		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$this->tuneQuantity($eContract, $eProduct, 1.0, \product\UnitLib::getByFqn('kg'));

		$number = [];

		foreach($cDistribution as $eDistribution) {
			$number[$eDistribution['id'].'_'.$eProduct['id']] = '1.5';
			$number[$eDistribution['id'].'_'.$eProductSecond['id']] = '2';
		}

		$eCustomer = $this->customer($eStructureAmap, 'Noé', $this->getUser($this->userEmployee));
		$eSubscription = $this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, $number);

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$record = $this->text($this->renderRoute('amap/'.$this->amap.'/souscriptions/'.$eSubscription['id']));
		$home = $this->text($this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'home'), '/')));

		// Les huit dates de la saison, produit par produit : l'ordre des deux colonnes suit leur nom.
		$this->assertEquals(1, preg_match('/Total(12 kg16|1612 kg)/', $record), 'le total d\'une commande par date n\'écrit pas les kilos, ou perd les pièces');
		$this->assertTrue(str_contains($home, '1,5 kg'), 'l\'accueil tait les kilos d\'une commande par date');
		$this->assertTrue(str_contains($home, '× 2'), 'l\'accueil perd les pièces d\'une commande par date');

	}

	public function testTheRefusedQuantityWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();
		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$this->tuneQuantity($eContract, $eProduct, 1.0, \product\UnitLib::getByFqn('kg'));

		ContractProduct::model()
			->whereContract($eContract)
			->whereProduct('IN', [$eProduct, $eProductSecond])
			->update(['orderMin' => 0.5, 'orderMax' => 2.0]);

		$distributionId = $cDistribution->first()['id'];
		$distributionIdLast = $cDistribution->last()['id'];

		[, $fails] = $this->subscribeGrid($eStructureAmap, $eContract, $this->postGrid($eContract, $this->customer($eStructureAmap, 'Noé'), $ePoint, [
			$distributionId.'_'.$eProduct['id'] => '0.25',
			$distributionIdLast.'_'.$eProduct['id'] => '3',
			$distributionId.'_'.$eProductSecond['id'] => '3',
			$distributionIdLast.'_'.$eProductSecond['id'] => '1'
		]));

		$messages = array_map(fn(array $fail) => $this->text($fail[1]), $fails);
		sort($messages);

		$expected = [
			'Pour '.$eProduct['name'].', commandez au moins 0,5 kg, ou laissez la case vide.',
			'Pour '.$eProduct['name'].', commandez au plus 2 kg.',
			'Pour '.$eProductSecond['name'].', commandez au plus 2.'
		];
		sort($expected);

		$this->assertEquals($expected, $messages, 'le refus d\'une quantité écrit sa borne sans unité');

	}

	public function testTheContractGridWritesTheUnitAndTotalsNoMix(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();

		$this->tuneQuantity($eContract, $eProduct, 1.5, \product\UnitLib::getByFqn('kg'));
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		[$cells, $months] = $this->contractGrid($eContract);

		$this->assertEquals(['1,5 kg'], array_values(array_unique($cells)), 'une case du tableau tait les kilos');
		$this->assertTrue($months !== [] and preg_grep('/^\d+(,5)? kg$/', $months) === $months, 'le compte d\'un mois au kilo n\'est pas en kilos');

		$eProductSecond = $this->formula($eContract, 5.0);

		$this->tuneQuantity($eContract, $eProductSecond, 2.0, new \product\Unit());
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $eProductSecond, $ePoint, $cDistribution);

		[$cells, $months] = $this->contractGrid($eContract);

		$units = array_values(array_unique($cells));
		sort($units);

		$this->assertEquals(['1,5 kg', '2'], $units, 'les cases de deux produits n\'ont pas chacune leur unité');
		$this->assertTrue($months !== [] and preg_grep('/^\d+ €$/', $months) === $months, 'le compte d\'un mois additionne des kilos et des pièces');

	}

	public function testTheContractGridOfOrdersTotalsNoMix(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();
		[$eProductSecond] = $this->orderByDate($eStructureAmap, $eContract);

		$this->tuneQuantity($eContract, $eProduct, 1.0, \product\UnitLib::getByFqn('kg'));

		$number = [];

		foreach($cDistribution as $eDistribution) {
			$number[$eDistribution['id'].'_'.$eProduct['id']] = '1.5';
		}

		$this->engageGrid($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $ePoint, $number);

		$this->assertEquals(['1,5 kg'], array_values(array_unique($this->contractGrid($eContract)[0])), 'une commande d\'un seul produit tait ses kilos');

		foreach($cDistribution as $eDistribution) {
			$number[$eDistribution['id'].'_'.$eProductSecond['id']] = '2';
		}

		$this->engageGrid($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $ePoint, $number);

		$cells = array_values(array_unique($this->contractGrid($eContract)[0]));
		sort($cells);

		$this->assertEquals(['', '1,5 kg'], $cells, 'une case additionne des kilos et des pièces');

	}

	public function testTheReminderEmailWritesTheUnit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();
		$eProductSecond = $this->formula($eContract, 5.0);

		$this->tuneQuantity($eContract, $eProduct, 1.5, \product\UnitLib::getByFqn('kg'));
		$this->tuneQuantity($eContract, $eProductSecond, 2.0, new \product\Unit());

		// Une adresse d'exemple, qui ne fait partir aucun e-mail en dev.
		$eCustomer = $this->customer($eStructureAmap, 'Noé', email: 'zztest-unit-'.uniqid().'@example.org');

		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProductSecond, $ePoint, $cDistribution);

		$eConfiguration = Configuration::model()
			->select(['amap' => \structure\StructureElement::getSelection(), 'remindDistributionDays'])
			->whereAmap($eStructureAmap)
			->get();

		$recipients = RemindLib::getDistributionRecipients($eConfiguration, $this->nth($cDistribution, 1));

		if($this->assertDecorPresent(array_key_exists($eCustomer['id'], $recipients), 'l\'adhérent parmi les destinataires du rappel') === FALSE) {
			return;
		}

		[, $text, $html] = MailUi::getDistributionRemindMail($recipients[$eCustomer['id']], new \mail\Customize());

		foreach(['texte' => $text, 'page' => $html] as $label => $content) {

			$content = $this->text($content);

			$this->assertTrue(str_contains($content, '1,5 kg'), 'l\'e-mail en '.$label.' tait les kilos');
			$this->assertFalse(str_contains($content, '× 1,5'), 'l\'e-mail en '.$label.' écrit encore des kilos comme des pièces');
			$this->assertTrue(str_contains($content, '× 2'), 'l\'e-mail en '.$label.' perd le « × 2 » d\'un produit sans unité');

		}

	}

	public function testTheDateTheContractLostWritesTheUnitAndTotalsNoMix(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();
		$eProductSecond = $this->formula($eContract, 5.0);

		$this->tuneQuantity($eContract, $eProduct, 1.5, \product\UnitLib::getByFqn('kg'));
		$this->tuneQuantity($eContract, $eProductSecond, 2.0, new \product\Unit());

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $eProductSecond, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 1);

		$this->connect(self::USER);

		$cDistributionCanceled = new \Collection([$eDistribution['id'] => DistributionLib::getById($eDistribution['id'])]);

		DistributionLib::prepareCancelCollection($cDistributionCanceled);
		DistributionLib::cancelCollection($cDistributionCanceled);

		$this->connect($this->userProducer);

		$eContractRead = $this->viewData('ferme/'.$this->structureFirst.'/amap/'.$eContract['producer']['id'].'/contrats/'.$eContract['id'].'/distributions')->eContract;
		$eDistributionWithdrawn = $eContractRead['cDistributionSeason'][$eDistribution['id']];

		$withdrawn = fn(Contract $eContract): string => $this->text(new \ReflectionMethod(ContractUi::class, 'getSalesWithdrawn')->invoke(NULL, $eContract, $eDistributionWithdrawn));

		$this->assertEquals(3.5, $eDistributionWithdrawn['basketsWithdrawn'], 'témoin : la date perdue ne compte pas les deux souscriptions');
		$this->assertFalse(str_contains($withdrawn($eContractRead), 'déduit'), 'la date perdue additionne des kilos et des pièces');

		// La seule souscription au kilo : la date perdue a alors une somme, dans son unité.
		$eDistributionWithdrawn['basketsWithdrawn'] = 1.5;
		$eContractRead['cSubscription'] = $eContractRead['cSubscription']->find(fn(Subscription $eSubscriptionRead) => $eSubscriptionRead->is($eSubscription));

		$this->assertTrue(str_contains($withdrawn($eContractRead), '1,5 kg déduit'), 'la date perdue compte des kilos comme des paniers');

	}

	/** `scene()`, montée au nom du propriétaire de l'AMAP comme elle le demande. */
	private function sceneByUser(): array {

		$this->connect(self::USER);

		return $this->scene();

	}

	/**
	 * Les cases des dates du tableau des adhérents, puis les comptes des mois.
	 *
	 * @return array{0: list<string>, 1: list<string>}
	 */
	private function contractGrid(Contract $eContract): array {

		$eProducer = $this->producer($eContract);

		$dom = new \DOMDocument();
		@$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/contrats/'.$eContract['id']));

		$xpath = new \DOMXPath($dom);
		$read = fn(string $query) => array_map(fn(\DOMNode $node) => trim(str_replace("\u{A0}", ' ', $node->textContent)), iterator_to_array($xpath->query($query), FALSE));

		return [
			$read('//div[contains(@class, "util-table-dates")]//div[contains(@class, "util-table-row")]/*[@data-label and not(contains(@class, "text-end"))]'),
			$read('//a[contains(@class, "util-timeline-month")]/b')
		];

	}

	/**
	 * Un contrat de deux produits, l'un d'1,5 kg par part et l'autre de deux pièces, et un adhérent pour
	 * chacun. Le premier a un compte, `userEmployee`.
	 *
	 * @return array [AMAP, producteur, date, produit au kilo, produit sans unité, souscription au kilo, souscription sans unité]
	 */
	private function quantityScene(): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->sceneByUser();

		$eProductSecond = $this->formula($eContract, 5.0);

		$this->tuneQuantity($eContract, $eProduct, 1.5, \product\UnitLib::getByFqn('kg'));
		$this->tuneQuantity($eContract, $eProductSecond, 2.0, new \product\Unit());

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé', $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);
		$eSubscriptionSecond = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $eProductSecond, $ePoint, $cDistribution);

		return [$eStructureAmap, $this->producer($eContract), $this->nth($cDistribution, 1), $eProduct, $eProductSecond, $eSubscription, $eSubscriptionSecond];

	}

	/** L'unité du produit et la quantité de sa part, écrites en direct : le décor n'éprouve pas leur saisie. */
	private function tuneQuantity(Contract $eContract, \product\Product $eProduct, float $number, \product\Unit $eUnit): void {

		\product\Product::model()->update($eProduct, ['unit' => $eUnit]);

		ContractProduct::model()
			->whereContract($eContract)
			->whereProduct($eProduct)
			->update(['number' => $number]);

	}

	private function deckData(Producer $eProducer, Distribution $eDistribution): \stdClass {

		return $this->viewData('amap/index:heldDeck', [
			'id' => $eProducer['producer']['id'],
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id']
		]);

	}

	/**
	 * La colonne « Quantité » du tableau des ventes : celles des rangs, triées parce que l'ordre des
	 * produits suit leur nom tiré au hasard, puis celle du total.
	 *
	 * @return array{0: list<string>, 1: string}
	 */
	private function salesQuantities(string $html): array {

		$dom = new \DOMDocument();
		@$dom->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>');

		$quantities = [];

		foreach(new \DOMXPath($dom)->query('//div[@class="util-table-row"]/div[2]') as $cell) {
			$quantities[] = trim(str_replace("\u{A0}", ' ', $cell->textContent));
		}

		$total = array_pop($quantities);
		sort($quantities);

		return [$quantities, $total];

	}

	private function text(string $html): string {

		$text = str_replace("\u{A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));

		return preg_replace('/\s+/', ' ', $text);

	}

}
