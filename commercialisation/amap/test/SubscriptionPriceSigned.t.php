<?php
namespace amap;

/**
 * « Changer de produit » garde le prix signé tant que le produit ne change pas.
 *
 * Le panneau poste le produit et les parts à chaque enregistrement. Validé sans rien changer, il
 * remplaçait le prix figé à la signature par celui du jour, et relevait les échéances d'un adhérent
 * qui n'avait rien demandé.
 *
 * Ce qui s'y prouve, une fois le tarif et la quantité du produit relevés sur le contrat :
 * 1. le panneau validé sans rien changer n'écrit rien, ni prix, ni quantité, ni échéance, et le
 *    producteur ne reçoit pas d'e-mail pour un geste du bureau qui n'a rien fait ;
 * 2. des parts en plus se prennent au prix et à la quantité signés, et les échéances suivent ;
 * 3. un autre produit se prend au prix et à la quantité du jour, et revenir au premier aussi ;
 * 4. le produit gardé se juge sur la base au moment du geste, pas sur ce que le panneau avait lu ;
 * 5. un brouillon suit la même règle, son prix étant figé à la création ;
 * 6. un produit que le producteur ne tarife plus se garde, et un autre sans tarif reste refusé ;
 * 7. le panneau s'ouvre sur la carte actuelle au prix signé, le montant et les échéances tels quels ;
 * 8. l'aperçu annonce ce que l'enregistrement écrit, au prix signé pour le produit gardé et au prix
 *    du jour pour un autre, sans rien écrire lui-même ;
 * 9. l'aperçu annonce aussi l'échéance que l'enregistrement ajoute quand toutes sont réglées ;
 * 10. une saisie refusée n'annonce aucun montant ;
 * 11. un contrat réglé à la distribution annonce son montant, sans échéancier ;
 * 12. une échéance à zéro avant comme après ne parait pas dans l'aperçu ;
 * 13. sans rien changer, l'aperçu garde les échéances écrites, même si le partage du jour en rendrait
 *     d'autres ;
 * 14. l'aperçu refuse ce que l'enregistrement refuse, une part de plus sur un contrat complet, et
 *     n'annonce aucun refus sur ce qu'il accepte, le produit gardé sans tarif.
 *
 * Lancement : dev/test package=amap file=SubscriptionPriceSigned
 */
class SubscriptionPriceSignedTest extends SubscriptionFixtureTest {

	/** Huit distributions de 2 × 3,50 €. */
	private const float AMOUNT = 56.0;

	public function testThePanelSavedAsIsWritesNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();

		$payments = $this->paymentsOf($eSubscription);

		$this->assertEquals(self::AMOUNT, array_sum(array_column($payments, 'amount')), 'témoin : les échéances ne portent pas le montant signé');

		$this->raise($eContract, $eProduct, $eOffer);

		$result = NULL;

		$queries = \Database::capture(function() use($eSubscription, $eProduct, &$result) {
			$result = $this->save($eSubscription, $eProduct, '1');
		});

		$this->assertEquals([\ReloadAction::class, NULL], $result, 'le panneau validé sans rien changer est refusé');
		$this->assertTrue($queries !== [], 'témoin : aucune requête du panneau n\'est relevée');
		$this->assertEquals([], array_values(preg_grep('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $queries)), 'le panneau validé sans rien changer écrit en base');

		$this->assertFormula($eSubscription, 3.5, 2.0, 1.0, 'le panneau validé sans rien changer');
		$this->assertEquals($payments, $this->paymentsOf($eSubscription), 'le panneau validé sans rien changer réécrit les échéances');

		$this->connect($this->userEmployee);

		$this->assertEquals(0, $this->updateByAmap($eSubscription, $eProduct, 1.0), 'le producteur reçoit un e-mail pour un geste du bureau qui n\'a rien changé');
		$this->assertFormula($eSubscription, 3.5, 2.0, 1.0, 'le panneau du bureau validé sans rien changer');

	}

	public function testMorePartsAreTakenAtTheSignedPrice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();

		$this->raise($eContract, $eProduct, $eOffer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProduct, '3'), 'une part de plus est refusée');

		$this->assertFormula($eSubscription, 3.5, 6.0, 3.0, 'le produit gardé avec trois parts');
		$this->assertEquals(3 * self::AMOUNT, array_sum(array_column($this->paymentsOf($eSubscription), 'amount')), 'les échéances ne suivent pas les parts au prix signé');

	}

	public function testAnotherProductTakesThePriceOfTheDay(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();
		[$eProductPear, $eOfferPear] = $this->formulaOf($eContract, 2.0, 1.0);

		$this->raise($eContract, $eProduct, $eOffer);
		$this->raise($eContract, $eProductPear, $eOfferPear);

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProductPear, '1'), 'un autre produit est refusé');
		$this->assertFormula($eSubscription, 2.5, 3.0, 1.0, 'un autre produit');

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProduct, '1'), 'le premier produit repris est refusé');
		$this->assertFormula($eSubscription, 4.0, 3.0, 1.0, 'le premier produit repris après un autre');

	}

	public function testTheProductKeptIsTheOneInBase(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription] = $this->signedScene();
		[$eProductPear, $eOfferPear] = $this->formulaOf($eContract, 2.0, 1.0);

		// Lue avant qu'un autre enregistrement passe la souscription aux poires.
		$eSubscriptionRead = $this->readForUpdate($eSubscription);

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProductPear, '1'), 'un autre produit est refusé');
		$this->raise($eContract, $eProductPear, $eOfferPear);

		$eSubscriptionRead['product'] = $eProductPear;
		$eSubscriptionRead['number'] = 2.0;

		SubscriptionLib::update($eSubscriptionRead, ['product', 'number']);

		$this->assertFormula($eSubscription, 2.0, 2.0, 2.0, 'le produit pris entre-temps');

	}

	public function testADraftKeepsItsPrice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();

		// Sans `build()` : le geste qui rend un brouillon est la création, et ce cas n'en lit que l'état.
		Subscription::model()->update($eSubscription, ['status' => Subscription::DRAFT, 'signedAt' => NULL]);

		$this->raise($eContract, $eProduct, $eOffer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProduct, '1'), 'le panneau d\'un brouillon validé sans rien changer est refusé');
		$this->assertFormula($eSubscription, 3.5, 2.0, 1.0, 'le brouillon enregistré sans rien changer');

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProduct, '2'), 'une part de plus est refusée sur un brouillon');
		$this->assertFormula($eSubscription, 3.5, 4.0, 2.0, 'le brouillon à deux parts');

	}

	public function testAProductWithoutPriceIsKeptAndNotTaken(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();
		[$eProductPear, $eOfferPear] = $this->formulaOf($eContract, 2.0, 1.0);

		$this->unprice($eProduct, $eOffer);
		$this->unprice($eProductPear, $eOfferPear);

		[$changes, , $errors] = $this->preview($eSubscription, $eProduct, '1');

		$this->assertEquals([], $errors, 'l\'aperçu refuse le produit gardé que l\'enregistrement accepte');
		$this->assertTrue($changes !== [], 'l\'aperçu n\'annonce pas le montant du produit gardé sans tarif');
		$this->assertEquals(['Subscription::product.priced'], $this->preview($eSubscription, $eProductPear, '2')[2], 'l\'aperçu accepte un autre produit sans tarif');

		$this->assertEquals([\ReloadAction::class, NULL], $this->save($eSubscription, $eProduct, '2'), 'le produit gardé est refusé faute de tarif du jour');
		$this->assertFormula($eSubscription, 3.5, 4.0, 2.0, 'le produit gardé sans tarif du jour');

		$this->assertEquals([\FailAction::class, 'Subscription::product.priced'], $this->save($eSubscription, $eProductPear, '2'), 'un autre produit sans tarif se prend');
		$this->assertFormula($eSubscription, 3.5, 4.0, 2.0, 'le produit après le refus d\'un autre');

	}

	public function testThePreviewRefusesThePartThatDoesNotFit(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct] = $this->signedScene();

		$this->tune($eContract, ['places' => 1]);

		[$changes, $html, $errors] = $this->preview($eSubscription, $eProduct, '2');

		$this->assertEquals([[], ['Subscription::number.full']], [$changes, $errors], 'l\'aperçu annonce une part que le contrat complet n\'a plus');
		$this->assertFalse(str_contains($html, '€'), 'l\'aperçu écrit encore un montant à côté du refus');
		$this->assertEquals([\FailAction::class, 'Subscription::number.full'], $this->save($eSubscription, $eProduct, '2'), 'l\'enregistrement ne refuse pas la part de trop');
		$this->assertEquals([], $this->preview($eSubscription, $eProduct, '1')[2], 'l\'aperçu refuse la part que la souscription tient déjà');

	}

	public function testThePanelOpensOnTheSignedTerms(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();
		[$eProductPear, $eOfferPear] = $this->formulaOf($eContract, 2.0, 1.0);

		$this->raise($eContract, $eProduct, $eOffer);
		$this->raise($eContract, $eProductPear, $eOfferPear);

		$eSubscriptionRead = $this->viewData('amap/subscription:updateProduct', ['id' => $eSubscription['id']])->e;

		$eContractProduct = $eSubscriptionRead['cContractProductOffered'][$eProduct['id']];
		$eContractProductPear = $eSubscriptionRead['cContractProductOffered'][$eProductPear['id']];

		$this->assertEquals([2.0, 7.0], [$eContractProduct['number'], $eContractProduct['pricePartShown']], 'la carte actuelle n\'est pas au prix signé');
		$this->assertEquals([3.0, 7.5], [$eContractProductPear['number'], $eContractProductPear['pricePartShown']], 'la carte d\'un autre produit n\'est pas au prix du jour');

		$this->assertChanges($eSubscriptionRead['productChanges'], self::AMOUNT, self::AMOUNT, 'le panneau à son ouverture');
		$this->assertEquals([[28.0, 28.0], [28.0, 28.0]], $this->plannedOf($eSubscriptionRead['productChanges']), 'le panneau s\'ouvre sur des échéances changées');

		$h = new SubscriptionUi()->updateProduct($eSubscriptionRead)->body;

		$this->assertTrue(str_contains($h, \util\TextUi::money(self::AMOUNT)), 'le panneau ne donne pas le montant du contrat');
		$this->assertFalse(str_contains($h, 'util-strikethrough'), 'le panneau barre un montant qui ne change pas');

	}

	public function testThePreviewSaysWhatTheSaveWrites(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription, $eProduct, $eOffer] = $this->signedScene();
		[$eProductPear, $eOfferPear] = $this->formulaOf($eContract, 1.0, 1.0);

		$this->raise($eContract, $eProduct, $eOffer);
		$this->raise($eContract, $eProductPear, $eOfferPear);

		// Une part de poires : 3 × 1,50 € sur huit distributions, donc une baisse.
		[$changes, $h] = $this->preview($eSubscription, $eProductPear, '1');

		$this->assertChanges($changes, self::AMOUNT, 36.0, 'l\'aperçu d\'un autre produit');
		$this->assertEquals([[28.0, 18.0], [28.0, 18.0]], $this->plannedOf($changes), 'l\'aperçu d\'un autre produit donne d\'autres échéances');
		$this->assertTrue(str_contains($h, \util\TextUi::money(-20.0)), 'l\'aperçu ne donne pas l\'écart d\'une baisse');

		// Trois parts de pommes au prix signé, donc une hausse.
		[$changes, $h] = $this->preview($eSubscription, $eProduct, '3');

		$this->assertChanges($changes, self::AMOUNT, 3 * self::AMOUNT, 'l\'aperçu du produit gardé');
		$this->assertEquals([[28.0, 84.0], [28.0, 84.0]], $this->plannedOf($changes), 'l\'aperçu du produit gardé donne d\'autres échéances');
		$this->assertEquals(3, substr_count($h, 'util-strikethrough'), 'une hausse ne montre pas les anciens montants du contrat et des échéances');

		$this->assertFormula($eSubscription, 3.5, 2.0, 1.0, 'l\'aperçu a écrit : la souscription');

		$this->save($eSubscription, $eProduct, '3');

		$this->assertEquals(array_column($this->plannedOf($changes), 1), array_column($this->paymentsOf($eSubscription), 'amount'), 'l\'enregistrement écrit d\'autres échéances que l\'aperçu');

	}

	public function testThePreviewAnnouncesThePaymentAdded(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription, $eProduct] = $this->signedScene();

		foreach($this->paymentsOf($eSubscription) as $payment) {
			SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay($payment['id']), $this->methodCash());
		}

		[$changes] = $this->preview($eSubscription, $eProduct, '2');

		$cSubscriptionPayment = $changes['cSubscriptionPayment']->find(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['paidAt'] === NULL);

		$this->assertEquals([[\Clock::date(), self::AMOUNT]], $cSubscriptionPayment->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => [$eSubscriptionPayment['dueAt'], $eSubscriptionPayment['amount']]), 'l\'aperçu tait l\'échéance du reste dû');

		$this->save($eSubscription, $eProduct, '2');

		$this->assertEquals(
			$changes['cSubscriptionPayment']->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => [$eSubscriptionPayment['dueAt'], $eSubscriptionPayment['amount']]),
			array_map(fn(array $payment) => [$payment['dueAt'], $payment['amount']], array_values($this->paymentsOf($eSubscription))),
			'l\'enregistrement écrit d\'autres échéances que l\'aperçu'
		);

	}

	public function testThePreviewLeavesTheWrittenPayments(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription, $eProduct] = $this->signedScene();

		// En direct : aucun geste n'écrit un partage que le code du jour ne rendrait pas, une
		// souscription signée sous une règle de partage plus ancienne le porte.
		[$paymentFirst, $paymentSecond] = $this->paymentsOf($eSubscription);

		SubscriptionPayment::model()->update(new SubscriptionPayment(['id' => $paymentFirst['id']]), ['amount' => 30.0, 'amountCalled' => 30.0]);
		SubscriptionPayment::model()->update(new SubscriptionPayment(['id' => $paymentSecond['id']]), ['amount' => 26.0, 'amountCalled' => 26.0]);

		$written = [[30.0, 30.0], [26.0, 26.0]];

		$this->assertEquals($written, $this->plannedOf($this->viewData('amap/subscription:updateProduct', ['id' => $eSubscription['id']])->e['productChanges']), 'le panneau s\'ouvre sur des échéances que rien n\'a changées');

		[$changes] = $this->preview($eSubscription, $eProduct, '1');

		$this->assertEquals($written, $this->plannedOf($changes), 'l\'aperçu change des échéances que l\'enregistrement laisserait');

		[$changes] = $this->preview($eSubscription, $eProduct, '2');

		$this->assertEquals([[30.0, 56.0], [26.0, 56.0]], $this->plannedOf($changes), 'témoin : des parts en plus ne repartagent pas les échéances');

	}

	public function testAPaymentLeftAtZeroIsNotAnnounced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $eSubscription] = $this->signedScene();
		[$eProductPear] = $this->formulaOf($eContract, 1.0, 1.0);

		SubscriptionPaymentLib::pay(SubscriptionPaymentLib::getForPay(array_first($this->paymentsOf($eSubscription))['id']), $this->methodCash());

		// Huit euros pour un contrat dont vingt-huit sont réglés : la seconde échéance tombe à zéro.
		[$changes] = $this->preview($eSubscription, $eProductPear, '1');

		$this->assertEquals([[28.0, 28.0], [28.0, 0.0]], $this->plannedOf($changes), 'l\'aperçu tait une échéance qui tombe à zéro');

		$this->save($eSubscription, $eProductPear, '1');

		[$changes] = $this->preview($eSubscription, $eProductPear, '1');

		$this->assertEquals([[28.0, 28.0]], $this->plannedOf($changes), 'l\'aperçu montre une échéance restée à zéro');

	}

	public function testARefusedInputHasNoAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription, $eProduct] = $this->signedScene();

		[$changes, $h, $errors] = $this->preview($eSubscription, $eProduct, '');

		$this->assertEquals([], $changes, 'une saisie refusée annonce un montant');
		$this->assertEquals('', $h, 'une saisie refusée laisse un montant à l\'écran');
		$this->assertEquals(['Subscription::number.check'], $errors, 'la saisie refusée ne dit pas son refus');

	}

	public function testAContractWithoutScheduleHasNoPayments(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $eSubscription, $eProduct] = $this->signedScene(Contract::SALE);

		[$changes] = $this->preview($eSubscription, $eProduct, '2');

		$this->assertChanges($changes, self::AMOUNT, 2 * self::AMOUNT, 'l\'aperçu d\'un contrat réglé à la distribution');
		$this->assertTrue($changes['cSubscriptionPayment']->empty(), 'un contrat réglé à la distribution annonce un échéancier');

	}

	/**
	 * Une souscription signée à une part d'une formule « × 2 » à 3,50 €, réglée en deux échéances, sous
	 * le compte du producteur.
	 *
	 * @return array{\structure\Structure, Contract, Subscription, \product\Product, \catalog\Offer}
	 */
	private function signedScene(string $paymentMode = Contract::SCHEDULE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePoint, $cDistribution] = $this->scene();

		[$eProduct, $eOffer] = $this->formulaOf($eContract, 3.5, 2.0);

		$this->tune($eContract, [
			'paymentMode' => $paymentMode,
			'paymentDates' => ($paymentMode !== Contract::SCHEDULE) ? [] : [$this->getDeliveryDate($this->nth($cDistribution, 0)), $this->getDeliveryDate($this->nth($cDistribution, 4))]
		]);

		$this->connect($this->userProducer);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		return [$eStructureAmap, $eContract, $eSubscription, $eProduct, $eOffer];

	}

	/** @return array{\product\Product, \catalog\Offer} */
	private function formulaOf(Contract $eContract, float $price, float $number): array {

		$eCatalog = ContractProductLib::getByContract($eContract)->first()['catalog'];
		$eProduct = $this->product($price);

		$eOffer = $this->offer($eCatalog, $eProduct);
		$this->line($eContract, $eProduct, $eCatalog, $number);

		return [$eProduct, $eOffer];

	}

	/** Le producteur relève le tarif de 0,50 € et passe la formule à « × 3 ». */
	private function raise(Contract $eContract, \product\Product $eProduct, \catalog\Offer $eOffer): void {

		// Sans `build()` : le prix du jour est la donnée de ces cas, pas la saisie d'un tarif.
		$this->inStructure($eOffer['structure'], fn() => \catalog\Offer::model()->update($eOffer, ['price' => $eOffer['price'] + 0.5]));

		$eContractProduct = ContractProduct::model()
			->select(ContractProduct::getSelection())
			->whereContract($eContract)
			->whereProduct($eProduct)
			->get();

		$eContractProduct['number'] = 3.0;

		ContractProductLib::update($eContractProduct, ['number']);

	}

	/** Le produit sort du catalogue et perd son tarif : le contrat n'a plus de prix du jour à lire. */
	private function unprice(\product\Product $eProduct, \catalog\Offer $eOffer): void {

		// Sans `build()` : ces cas lisent l'absence de tarif, pas les gestes qui le retirent.
		$this->inStructure($eOffer['structure'], function() use ($eProduct, $eOffer) {
			\catalog\Offer::model()->update($eOffer, ['status' => \catalog\Offer::INACTIVE]);
			\product\Product::model()->update($eProduct, ['privatePrice' => NULL]);
		});

	}

	/** Le panneau « Changer de produit », enregistré par la page. */
	private function save(Subscription $eSubscription, \product\Product $eProduct, string $parts): array {

		return $this->executePage('amap/subscription:doUpdateProduct', [
			'id' => $eSubscription['id'],
			'product' => $eProduct['id'],
			'number' => $parts
		]);

	}

	/**
	 * L'aperçu que le panneau redemande à chaque geste, par sa route et sa vue.
	 *
	 * @return array{array, string, string[]} les montants, ce que l'écran en montre, les refus
	 */
	private function preview(Subscription $eSubscription, \product\Product $eProduct, string $parts): array {

		$data = new \stdClass();

		$this->executePageAction('amap/subscription:plannedProduct', [
			'id' => $eSubscription['id'],
			'product' => $eProduct['id'],
			'number' => $parts
		], data: $data);

		$view = $this->getView('amap/subscription', 'plannedProduct');
		$template = new \AjaxTemplate();
		$template->setData($data);

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		$instruction = array_find($template->formatInstructions(), fn(array $instruction) => $instruction[1] === '#subscription-product-changes');
		$errors = ($data->fw === NULL) ? [] : array_column($data->fw->get(), 1);

		return [$data->e['productChanges'], $instruction[2][0][1][0], $errors];

	}

	private function assertChanges(array $changes, float $amountBefore, float $amount, string $message): void {

		$this->assertEquals([$amountBefore, $amount, $amount - $amountBefore], [$changes['amountBefore'], $changes['amount'], $changes['amountGap']], $message.' ne donne pas le bon montant avant, après, ou l\'écart');

	}

	/** @return list<array{float, float}> le montant d'avant et celui d'après, par échéance */
	private function plannedOf(array $changes): array {

		return $changes['cSubscriptionPayment']->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => [$eSubscriptionPayment['amountBefore'], $eSubscriptionPayment['amount']]);

	}

	/** L'enregistrement du bureau, et le nombre de personnes prévenues chez le producteur. */
	private function updateByAmap(Subscription $eSubscription, \product\Product $eProduct, float $parts): int {

		$eSubscriptionRead = $this->readForUpdate($eSubscription);

		$eSubscriptionRead->merge([
			'product' => $eProduct,
			'number' => $parts,
			'side' => Subscription::AMAP,
			'notify' => TRUE
		]);

		SubscriptionLib::update($eSubscriptionRead, ['product', 'number', 'side', 'notify']);

		return $eSubscriptionRead['notified'];

	}

	private function readForUpdate(Subscription $eSubscription): Subscription {

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection());

		SubscriptionLib::prepareUpdate($eSubscriptionRead);

		return $eSubscriptionRead;

	}

	private function assertFormula(Subscription $eSubscription, float $unitPrice, float $number, float $parts, string $message): void {

		$eSubscriptionRead = SubscriptionLib::getById($eSubscription['id'], ['unitPrice', 'number', 'parts']);

		$this->assertEquals([$unitPrice, $number, $parts], [$eSubscriptionRead['unitPrice'], $eSubscriptionRead['number'], $eSubscriptionRead['parts']], $message.' ne garde pas le bon prix, la bonne quantité ou les bonnes parts');

	}

	private function paymentsOf(Subscription $eSubscription): array {

		return SubscriptionPayment::model()
			->select(['id', 'dueAt', 'amount', 'amountCalled'])
			->whereSubscription($eSubscription)
			->sort(['dueAt' => SORT_ASC])
			->getCollection()
			->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment->extracts(['id', 'dueAt', 'amount', 'amountCalled']));

	}

}
