<?php
namespace amap;

/**
 * Ce qui est en retard, dit de la même somme partout : la fiche d'un adhérent au bureau, contrat par contrat
 * (`PaymentDueLib::fillLate()`), la tête des règlements du producteur (`SubscriptionPaymentLib::getLateByModes()`) et les
 * échéances d'une souscription, rangées par état (`SubscriptionPaymentUi::getDueGroups()`).
 *
 * Ce qui s'y prouve :
 * 1. la somme de la fiche est celle de ses lignes, une échéance du jour n'y compte pas, et une vente livrée y compte dès
 *    le lendemain ;
 * 2. un contrat résilié qui doit encore garde sa ligne et son montant ;
 * 3. sans retard, ni ligne en tête ni colonne ;
 * 4. un chèque reçu sort du retard partout : la fiche, la tête du producteur, le compte de son mode, les jours de retard
 *    de sa date, le rang de l'adhérent ; annulé, il y revient ;
 * 5. la tête du producteur réunit les modes, et y compte une fois l'adhérent qui doit sous deux modes ; ce que doit une
 *    cagnotte et une facture échue y entrent aussi ;
 * 6. une échéance notée réglée redessine cette tête, qui part avec le dernier retard ;
 * 7. la fiche d'une souscription range ses échéances par état et ne redit pas la somme d'un rang seul ; le producteur y
 *    note les chèques, le bureau lit qui les note.
 *
 * Lancement : dev/test package=amap file=PaymentLate
 */
class PaymentLateTest extends SubscriptionFixtureTest {

	private const float PRICE = 10.0;

	/** Même raison que `SheetTest::tearDown()` : les moyens se mémoïsent par processus. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache(new \structure\Structure(['id' => $this->structureFirst]));

	}

	public function testTheSheetAddsUpWhatEachContractOwes(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $eCustomer, $eSubscription, $eSubscriptionSale] = $this->lateScene();

		// Le jour de la deuxième échéance, la première et la vente du premier jour sont en retard.
		$this->deliver($eContract, $this->nth($cDistribution, 0));

		$owed = $this->owedOf($eSubscriptionSale);
		$this->assertTrue($owed > 0.0, 'témoin : la vente livrée ne doit rien');

		$sheet = $this->sheet($eCustomer);
		$this->assertEquals([NULL, []], $sheet, 'une échéance ou une vente du jour est en retard');

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		$this->assertEquals(
			[$this->amount(self::PRICE + $owed), $this->lines([$eSubscription, $eSubscriptionSale], [self::PRICE, $owed], $this->getDeliveryDate($this->nth($cDistribution, 0)))],
			$this->sheet($eCustomer),
			'la tête de la fiche ne vaut pas la somme de ses lignes'
		);

		// Une semaine plus tard, la deuxième échéance s'ajoute à la première, dont la date reste celle du retard.
		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$this->assertEquals(
			[$this->amount(2 * self::PRICE + $owed), $this->lines([$eSubscription, $eSubscriptionSale], [2 * self::PRICE, $owed], $this->getDeliveryDate($this->nth($cDistribution, 0)))],
			$this->sheet($eCustomer),
			'deux échéances en retard ne s\'ajoutent pas, ou ne datent pas de la première'
		);
		$this->assertEquals([$this->amount(2 * self::PRICE + $owed), '1'], $this->head($this->payments($eContract)), 'la tête du producteur ne dit pas la somme de la fiche');

	}

	/** Un retard d'une autre année dit son année, celui de l'année ne la dit pas. */
	public function testALateDateOfAnotherYearSaysItsYear(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $cDistribution, $eCustomer, $eSubscription] = $this->lateScene();

		$since = $this->getDeliveryDate($this->nth($cDistribution, 0));
		$year = (int)substr($since, 0, 4);

		foreach([$year.'-12-31' => FALSE, ($year + 1).'-12-31' => TRUE] as $today => $withYear) {

			$this->setClock($today.' 08:00:00');

			$this->assertEquals($withYear, str_ends_with($this->sheet($eCustomer)[1][$eSubscription['id']], ' '.$year), 'au '.$today.', un retard du '.$since.' '.($withYear ? 'ne dit pas' : 'dit').' son année');

		}

	}

	public function testACanceledContractThatStillOwesKeepsItsLine(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eContract, $cDistribution, $eCustomer, , $eSubscriptionSale] = $this->lateScene();

		$this->deliver($eContract, $this->nth($cDistribution, 0));
		$owed = $this->owedOf($eSubscriptionSale);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscriptionSale['id'], Subscription::getSelection()), [
			'endAt' => $this->getDeliveryDate($this->nth($cDistribution, 0)),
			'canceledReason' => 'zzTest retard',
			'canceledBy' => Subscription::PRODUCER,
			'notify' => '0'
		]);

		$this->assertEquals(Subscription::CANCELED, SubscriptionLib::getById($eSubscriptionSale['id'])['status'], 'témoin : la souscription n\'est pas résiliée');

		[$total, $lines] = $this->sheet($eCustomer);

		$this->assertEquals($this->amount(self::PRICE + $owed), $total, 'la somme perd ce que doit le contrat résilié');
		$this->assertTrue(str_starts_with($lines[$eSubscriptionSale['id']] ?? '', $this->amount($owed)), 'le contrat résilié qui doit encore a perdu son montant');

	}

	public function testAReceivedCheckIsNoLongerLate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, $eCustomer, $eSubscription] = $this->lateScene();

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		$id = $this->duesOf($eSubscription)->first()['id'];

		// À venir chez l'adhérent : ses trois autres échéances, et la prochaine vente du second contrat.
		$late = [
			'fiche' => $this->amount(self::PRICE),
			'tête' => [$this->amount(self::PRICE), '1'],
			'rail' => 1,
			'jours' => TRUE,
			'date' => TRUE,
			'demande' => 7,
			'adhérent' => ['En retard' => 1, 'À venir' => 4]
		];

		$this->assertEquals($late, $this->readLate($eStructureAmap, $eContract, $eCustomer), 'témoin : l\'échéance passée n\'est pas en retard partout');

		$this->connect($this->userProducer);
		$this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $id]);

		$this->assertEquals(
			['fiche' => NULL, 'tête' => [], 'rail' => 0, 'jours' => FALSE, 'date' => FALSE, 'demande' => NULL, 'adhérent' => ['À venir' => 4, 'Chèques remis' => 1]],
			$this->readLate($eStructureAmap, $eContract, $eCustomer),
			'un chèque reçu reste en retard quelque part'
		);

		$this->connect($this->userProducer);
		$this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]);

		$this->assertEquals($late, $this->readLate($eStructureAmap, $eContract, $eCustomer), 'l\'annulation du chèque ne rend pas le retard');

	}

	public function testTheProducerHeadGathersEveryModeAndCountsAMemberOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $cDistribution, , $eSubscription, $eSubscriptionSale, $eProduct, $ePoint] = $this->lateScene();

		$eSubscriptionSecond = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Basile'), $eProduct, $ePoint, $cDistribution);

		$this->deliver($eContract, $this->nth($cDistribution, 0));
		$owed = $this->owedOf($eSubscriptionSale);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		$this->assertEquals([$this->amount(2 * self::PRICE + $owed), '2'], $this->head($this->payments($eContract)), 'la tête ne réunit pas les deux modes, ou compte deux fois l\'adhérent des deux');

		// Un règlement noté redessine la tête, jusqu'à la faire partir avec le dernier retard.
		$this->connect($this->userProducer);

		$html = $this->headAfter(['id' => $this->duesOf($eSubscriptionSecond)->first()['id']]);
		$this->assertEquals([$this->amount(self::PRICE + $owed), '1'], $this->head($html), 'la tête garde l\'adhérent qui vient de régler');

		$html = $this->headAfter(['id' => $this->duesOf($eSubscription)->first()['id']]);
		$this->assertEquals([$this->amount($owed), '1'], $this->head($html), 'la tête perd la vente du même adhérent');

		\payment\PaymentTransactionLib::addCollection($this->saleOf($eSubscriptionSale, $this->nth($cDistribution, 0)), new \Collection([new \payment\Payment([
			'method' => \payment\MethodLib::getById($this->methodCash()),
			'amountIncludingVat' => $owed,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		])]));

		$this->assertEquals([], $this->head($this->payments($eContract)), 'la tête reste sans aucun retard');

	}

	public function testAnInvoiceCountsInTheHead(): void {

		if(($scene = $this->besideScene(Contract::INVOICE)) === NULL) {
			return;
		}

		[$eContract, $eDistributionNext, $eSale] = $scene;

		$this->invoice($eSale);
		$this->setClock($this->getDeliveryDate($eDistributionNext).' 08:00:00');

		$this->assertEquals([$this->amount($eSale['priceIncludingVat']), '1'], $this->head($this->payments($eContract)), 'la tête ne dit pas ce que doivent la vente et la facture');

	}

	/**
	 * La vente livrée porte aussi la part d'une cagnotte vide : la tête dit les deux parts, sans ce qui manque à la
	 * cagnotte pour la distribution du jour, que rien ne met en retard.
	 */
	public function testAWalletCountsInTheHead(): void {

		if(($scene = $this->besideScene(Contract::WALLET)) === NULL) {
			return;
		}

		[$eContract, $eDistributionNext, $eSale] = $scene;

		$this->setClock($this->getDeliveryDate($eDistributionNext).' 08:00:00');

		$this->assertEquals([$this->amount($eSale['priceIncludingVat']), '1'], $this->head($this->payments($eContract)), 'la tête oublie la part de la cagnotte, ou compte la distribution à venir');

	}

	public function testTheRecordRangesItsDuesByState(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, , $cDistribution, , $eSubscription] = $this->lateScene(onlyCheck: TRUE);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 2)).' 08:00:00');

		$eProducer = $eSubscription['contract']['producer'];
		$path = 'ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/souscriptions/'.$eSubscription['id'];

		$this->connect($this->userProducer);
		$this->forgetSeed();
		$html = $this->renderRoute($path);

		$this->assertEquals(['En retard' => 2, 'À venir' => 2], array_map(count(...), $this->dueGroups($html)), 'les échéances ne se rangent pas par état chez le producteur');
		$this->assertEquals(['En retard' => $this->amount(2 * self::PRICE), 'À venir' => $this->amount(2 * self::PRICE)], $this->totals($html), 'un groupe ne dit pas la somme de ses rangs');
		$this->assertTrue(str_contains($html, 'subscriptionPayment:doReceiveChecks'), 'le producteur ne note pas les chèques depuis la fiche');
		$this->assertFalse(str_contains($html, 'note les chèques'), 'le producteur lit qui note les chèques');

		$this->executePage('amap/subscriptionPayment:doPay', ['id' => $this->duesOf($eSubscription)->first()['id'], 'method' => $this->methodCheck()]);
		$this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $this->duesOf($eSubscription)->last()['id']]);

		// Le bureau, qui ne note pas les règlements du producteur, lit les quatre états et qui note les chèques.
		$this->connect(self::USER);
		$this->forgetSeed();
		$html = $this->renderRoute('ferme/'.$this->amap.'/producteurs/'.$eProducer['id'].'/souscriptions/'.$eSubscription['id']);

		$this->assertEquals(['En retard' => 1, 'À venir' => 1, 'Chèques reçus' => 1, 'Réglé' => 1], array_map(count(...), $this->dueGroups($html)), 'les quatre états ne se lisent pas au bureau');
		$this->assertEquals([], $this->totals($html), 'un groupe d\'un seul rang redit sa somme');
		$this->assertFalse(str_contains($html, 'subscriptionPayment:doReceiveChecks'), 'le bureau note les chèques du producteur');
		$this->assertTrue(str_contains($html, 'note les chèques à leur réception.'), 'le bureau ne lit pas qui note les chèques');

	}

	/**
	 * Quatre distributions, un contrat à l'échéancier d'une échéance par distribution et un second réglé à chaque
	 * distribution, tous deux souscrits par Agathe, dont le compte ouvre l'espace.
	 *
	 * @return array{\structure\Structure, Contract, \Collection, \selling\Customer, Subscription, Subscription, \product\Product, \shop\Point}
	 */
	private function lateScene(bool $onlyCheck = FALSE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, self::PRICE);

		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => array_values($cDistribution->makeArray(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution))),
			'paymentMethods' => $onlyCheck ? [$this->methodCheck()] : [$this->methodCash(), $this->methodCheck()],
			'paymentMethodDefault' => new \payment\Method(['id' => $onlyCheck ? $this->methodCheck() : $this->methodCash()])
		]);

		$eContractSale = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractSale, ['paymentMode' => Contract::SALE]);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);
		$eSubscriptionSale = $this->engage($eStructureAmap, $eContractSale, $eCustomer, $eProduct, $ePoint, $cDistribution);

		return [$eStructureAmap, $eContract, $cDistribution, $eCustomer, SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $eSubscriptionSale, $eProduct, $ePoint];

	}

	/**
	 * Les deux contrats de `lateScene()`, l'un réglé à chaque distribution et l'autre par `$paymentMode`, avec leur
	 * vente commune livrée à la première distribution.
	 *
	 * @return array{Contract, Distribution, \selling\Sale}|null
	 */
	private function besideScene(string $paymentMode): ?array {

		if($this->assertFixtures() === FALSE) {
			return NULL;
		}

		[, $eContract, $cDistribution, , , $eSubscriptionSale] = $this->lateScene();

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);
		$this->tune(SubscriptionLib::getById($eSubscriptionSale['id'], Subscription::getSelection())['contract'], ['paymentMode' => $paymentMode]);

		$this->deliver($eContract, $this->nth($cDistribution, 0));

		return [$eContract, $this->nth($cDistribution, 1), $this->saleOf($eSubscriptionSale, $this->nth($cDistribution, 0))];

	}

	private function methodCheck(): int {
		return \payment\MethodLib::getByFqn(new \structure\Structure(['id' => $this->structureFirst]), \payment\MethodLib::CHECK)['id'];
	}

	/** Les ventes d'une distribution, livrées le jour même. */
	private function deliver(Contract $eContract, Distribution $eDistribution): void {

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		$this->connect($this->userProducer);

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		foreach($this->salesOn($eDistribution) as $eSale) {
			$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);
		}

	}

	private function salesOn(Distribution $eDistribution): \Collection {

		return \selling\Sale::model()
			->select(['id', 'preparationStatus', 'customer'])
			->whereShopDate($eDistribution['shopDate'])
			->getCollection();

	}

	private function saleOf(Subscription $eSubscription, Distribution $eDistribution): \selling\Sale {

		$customer = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['customerProducer']['id'];

		return \selling\SaleLib::getById($this->salesOn($eDistribution)->find(fn(\selling\Sale $eSale) => $eSale['customer']['id'] === $customer)->first()['id']);

	}

	private function invoice(\selling\Sale $eSale): void {

		\structure\Structure::model()->update($this->getStructure($this->structureFirst), [
			'legalName' => 'zzTest Fournil du Chemin creux',
			'legalCity' => 'Auch',
			'siret' => '00000000000000'
		]);

		$this->connect($this->userProducer);

		$this->assertEquals(\RedirectAction::class, $this->executePage('selling/invoice:doCreateMonthly', [
			'structure' => $this->structureFirst,
			'sales' => [(string)$eSale['id']],
			'date' => \Clock::date(),
			'dueDate' => '',
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
			'status' => \selling\Invoice::CONFIRMED
		])[0], 'témoin : la facture de la vente est refusée');

	}

	private function owedOf(Subscription $eSubscription): float {
		return SubscriptionLib::getAmountSum(...array_values(SaleLib::getOwedBySubscriptions(new \Collection([$eSubscription['id'] => $eSubscription]), untilToday: FALSE)->getColumn('owed')));
	}

	private function duesOf(Subscription $eSubscription): \Collection {
		return SubscriptionPaymentLib::getBySubscription($eSubscription);
	}

	private function dom(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
	}

	private function text(\Dom\Node $node): string {
		return trim(preg_replace('/\s+/u', ' ', $node->textContent));
	}

	/** La fiche d'un adhérent au bureau : la somme en retard, puis la cellule de chaque souscription qui doit. */
	private function sheet(\selling\Customer $eCustomer): array {

		$this->connect(self::USER);
		$this->forgetSeed();

		$document = $this->dom($this->renderRoute('adherent/'.$eCustomer['id']));

		$total = NULL;

		foreach($document->querySelectorAll('.util-record-list > li') as $node) {
			if(str_starts_with($this->text($node), 'En retard')) {
				$total = $this->money(substr($this->text($node), strlen('En retard')));
			}
		}

		$lines = [];

		foreach($document->querySelectorAll('.amap-customer-subscriptions-late') as $node) {
			preg_match('#/souscriptions/(\d+)#', $node->parentElement->outerHTML, $matches);
			$lines[(int)$matches[1]] = $this->money($this->text($node));
		}

		ksort($lines);

		return [$total, $lines];

	}

	private function lines(array $subscriptions, array $amounts, string $since): array {

		$lines = [];

		foreach($subscriptions as $position => $eSubscription) {
			$lines[$eSubscription['id']] = $this->money($this->amount($amounts[$position]).' depuis le '.\util\DateUi::textual($since, str_starts_with($since, (string)\Clock::year()) ? \util\DateUi::DAY_MONTH : \util\DateUi::DATE));
		}

		ksort($lines);

		return $lines;

	}

	/** Un montant tel que `text()` le lit, ses espaces insécables ramenées à des espaces simples. */
	private function amount(float $amount): string {
		return $this->money(\util\TextUi::money($amount));
	}

	private function money(string $text): string {
		return trim(preg_replace('/\s+/u', ' ', $text));
	}

	private function payments(Contract $eContract, string $mode = 'scheduled'): string {

		$this->connect($this->userProducer);
		$this->forgetSeed();

		return $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$this->producer($eContract)['id'].'/reglements?mode='.$mode);

	}

	/** Les chiffres de la tête des règlements du producteur, vide quand rien n'est en retard. */
	private function head(string $html): array {

		$values = [];

		foreach($this->dom($html)->querySelectorAll('#amap-payment-head .util-figures-line-item') as $node) {
			$values[] = $this->text($node->firstElementChild);
		}

		return $values;

	}

	/** La tête que rend une échéance notée réglée depuis le tableau, comme l'interrupteur la note. */
	private function headAfter(array $input): string {

		$action = $this->executePageAction('amap/subscriptionPayment:doPay', $input + ['method' => $this->methodCash(), 'origin' => 'scheduled']);

		if(($action instanceof \ViewAction) === FALSE) {
			return '';
		}

		$view = $this->getView('amap/subscriptionPayment', 'doRow');
		$template = new \AjaxTemplate();
		$template->setData(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		foreach($template->formatInstructions() as $instruction) {
			if(($instruction[1] ?? NULL) === '#amap-payment-head') {
				return $instruction[2][0][1][0];
			}
		}

		return '';

	}

	/** Ce que chaque écran dit d'un retard d'échéance : la fiche au bureau, l'onglet du producteur, l'espace de l'adhérent. */
	private function readLate(\structure\Structure $eStructureAmap, Contract $eContract, \selling\Customer $eCustomer): array {

		$sheet = $this->sheet($eCustomer)[0];
		$html = $this->payments($eContract);
		$eProducer = $this->producer($eContract);
		$dueAt = $eContract['paymentDates'][0];

		$page = $this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements/echeances/'.$dueAt);
		WalletLib::fillByProducer($eProducer);
		$ask = SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)->first()['askLate'];

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$space = $this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'payment'), '/'));

		return [
			'fiche' => $sheet,
			'tête' => $this->head($html),
			'rail' => (int)preg_replace('/\D/', '', $this->text($this->dom($html)->querySelector('#amap-payment-head a[href$="mode=scheduled"]'))),
			'jours' => str_contains($html, 'amap-payment-remise-late'),
			'date' => str_contains($page, 'jours de retard'),
			'demande' => $ask,
			'adhérent' => array_map(count(...), $this->dueGroups($space))
		];

	}

	/** La somme dite à côté du titre de chaque groupe d'échéances. */
	private function totals(string $html): array {

		$totals = [];

		foreach($this->dom($html)->querySelectorAll('.amap-payment-dues > .util-table-title') as $node) {

			$total = $node->querySelector('.amap-payment-remise-total');

			if($total !== NULL) {
				$totals[$this->text($node->querySelector('h3'))] = $this->text($total);
			}

		}

		return $totals;

	}

}
