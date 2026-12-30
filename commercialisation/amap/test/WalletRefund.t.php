<?php
namespace amap;

/**
 * « Rendre », le geste par lequel le producteur rend à un adhérent ce que l'onglet Règlements range à rendre.
 *
 * Ce qui est tenu ici, un cas par bug :
 * 1. la somme rendue ne se lit plus à rendre, et l'argent versé à côté des échéances garde un rang à part ;
 * 2. rendre une partie laisse le reste à rendre ;
 * 3. rendre le solde d'un contrat en cagnotte n'entame pas ce qu'un échéancier verse en trop plus tard ;
 * 4. le trop-versé rendu ne se relit pas dans la cagnotte d'un autre contrat fini ;
 * 5. un montant au-dessus de ce qui est à rendre, un double envoi et une somme déjà rendue se refusent sur le
 *    montant, sans rien écrire, et le reste à rendre se relit sous le verrou de la fiche ;
 * 6. la ligne de cagnotte dit le moyen, le jour et que la somme est rendue ;
 * 7. un moyen que l'AMAP n'accepte pas se refuse ;
 * 8. le producteur seul rend, jamais le bureau, et une fiche étrangère au rattachement n'est pas trouvée ;
 * 9. la page Règlements mène au panneau, qui propose tout ce qui est à rendre ;
 * 10. l'historique du producteur montre la somme rendue à un adhérent sans cagnotte, et rien d'autre de sa
 *     cagnotte ;
 * 11. « Résilier » compte ce qui est déjà rendu.
 *
 * Lancement : dev/test package=amap file=WalletRefund
 */
class WalletRefundTest extends WalletOverpaidFixtureTest {

	public function testWhatIsReturnedIsNoLongerToReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();
		$this->credit($eSubscription, 15.0);

		$this->assertEquals([self::DUE, [['toReturn', self::DUE]]], $this->toReturn($eContract, $eSubscription), 'témoin : le trop-versé n\'est pas à rendre');

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '40.00'), 'le producteur ne rend pas ce qui est à rendre');

		$this->assertEquals([0.0, [['unused', NULL]]], $this->toReturn($eContract, $eSubscription), 'les 15 € versés à côté se lisent à rendre, ou plus du tout, une fois le trop-versé rendu');
		$this->assertEquals([15.0, 0.0, 15.0], $this->shares($eSubscription), 'la somme rendue ne sort pas de la cagnotte');

	}

	public function testAPartLeavesTheRestToReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '15.00'), 'le producteur ne peut pas rendre une partie');
		$this->assertEquals([25.0, [['toReturn', 25.0]]], $this->toReturn($eContract, $eSubscription), 'rendre 15 € sur 40 € ne laisse pas 25 € à rendre');

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '25.00'), 'le reste ne se rend pas');
		$this->assertEquals([NULL, []], $this->toReturn($eContract, $eSubscription), 'deux parties rendues laissent encore à rendre');

	}

	public function testAReturnedWalletLeavesALaterOverpaymentToReturn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();
		$paymentDates = $eContract['paymentDates'];
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 50.0);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '50.00'), 'le solde d\'un contrat en cagnotte résilié ne se rend pas');

		$eContractSchedule = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractSchedule, ['paymentMode' => Contract::SCHEDULE, 'paymentDates' => $paymentDates]);
		$eSubscriptionSchedule = $this->engage($eStructureAmap, $eContractSchedule, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscriptionSchedule);

		$this->assertEquals([
			['Déjà réglé', $this->money(self::DUE)],
			['À rendre à l\'adhérent', $this->money(20.0)]
		], array_slice($this->panelCanceled($eSubscriptionSchedule, $this->getDeliveryDate($this->nth($cDistribution, 1))), 2), 'le solde rendu d\'un contrat en cagnotte se déduit du trop-versé d\'un échéancier');

		$this->cancelBefore($eSubscriptionSchedule, $this->nth($cDistribution, 2));

		$this->assertEquals(20.0, $this->coverage($eSubscriptionSchedule)['overpaid'], 'le solde rendu d\'un contrat en cagnotte cache ce qu\'un échéancier verse en trop plus tard');

	}

	public function testWhatIsReturnedIsNotReadInAFinishedWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		$eContractWallet = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->tune($eContractWallet, ['paymentMode' => Contract::WALLET]);
		$this->engage($eStructureAmap, $eContractWallet, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->credit($eSubscription, 100.0);
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 7)))->modify('+10 days')->format('Y-m-d').' 08:00:00');

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '40.00'), 'le trop-versé ne se rend pas à côté d\'un contrat en cagnotte fini');
		$this->assertEquals([0.0, [['nothing', NULL]]], $this->toReturn($eContract, $eSubscription), 'les 100 € versés dans la cagnotte se lisent à rendre une fois le trop-versé rendu');

	}

	public function testMoreThanWhatIsToReturnIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();
		$this->credit($eSubscription, 15.0);

		foreach([
			'40.01' => 'WalletRefund::amount.tooMuch',
			'55.00' => 'WalletRefund::amount.tooMuch',
			'0' => 'Wallet::amount.positive',
			'-5.00' => 'Wallet::amount.positive',
			'' => 'Wallet::amount.check'
		] as $amount => $refusal) {
			$this->assertEquals([\FailAction::class, $refusal], $this->refund($eContract, $eSubscription, (string)$amount), 'le montant « '.$amount.' » n\'est pas refusé');
		}

		$this->assertEquals([55.0, 0.0, 55.0], $this->shares($eSubscription), 'un montant refusé sort de la cagnotte');

	}

	public function testASecondSendIsRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();
		$this->credit($eSubscription, 15.0);

		// La fiche lue par la page avant le premier envoi, comme deux envois partis ensemble.
		$eProducer = $this->producer($eContract);

		$this->connect($this->userProducer);

		$eCustomer = WalletLib::getForRefund($eProducer, $this->customerProducer($eSubscription)['id']);
		$queries = \Database::capture(fn() => WalletLib::refund($eProducer, $eCustomer, $this->refundInput('40.00'), 'zzTest rendu'));

		$this->assertEquals([15.0, 0.0, 15.0], $this->shares($eSubscription), 'témoin : le premier envoi ne sort pas de la cagnotte');

		$lock = $this->findLock($queries, $eCustomer);
		$read = $this->findQuery($queries, fn(string $query) => str_contains($query, 'amapSubscriptionPayment'));

		$this->assertTrue($lock !== NULL and $read !== NULL and $lock < $read, 'ce qui est à rendre se lit avant le verrou de la fiche');

		$fail = NULL;

		try {
			WalletLib::refund($eProducer, $eCustomer, $this->refundInput('40.00'), 'zzTest rendu');
		} catch(\FailAction $action) {
			$fail = array_map(fn(array $entry) => [$entry[1], $entry[3]], $action->getFailWatch()->get());
		}

		$this->connect(self::USER);

		// Les 15 € versés à côté des échéances se rendent encore, pas les 40 € déjà rendus.
		$this->assertEquals([['WalletRefund::amount.tooMuch', 'amount']], $fail, 'une somme déjà rendue se rend une seconde fois');
		$this->assertEquals([15.0, 0.0, 15.0], $this->shares($eSubscription), 'le second envoi a changé la cagnotte');

	}

	public function testTheLineSaysHowTheMoneyIsReturned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();
		$this->credit($eSubscription, 15.0);

		$paidAt = new \DateTimeImmutable(\Clock::date())->modify('-2 days')->format('Y-m-d');
		$eMethodOther = \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), \payment\MethodLib::BILL_EXCHANGE);

		$this->assertTrue($eMethodOther->notEmpty(), 'témoin : le producteur n\'a pas le moyen que l\'AMAP n\'accepte pas');
		$this->assertEquals([\FailAction::class, 'SubscriptionPayment::method.check'], $this->refund($eContract, $eSubscription, '40.00', ['method' => $eMethodOther['id']]), 'un moyen que l\'AMAP n\'accepte pas passe');
		$this->assertEquals([\FailAction::class, 'SubscriptionPayment::method.check'], $this->refund($eContract, $eSubscription, '40.00', ['method' => '']), 'la somme se rend sans moyen');
		$this->assertEquals([\FailAction::class, 'Payment::paidAt.future'], $this->refund($eContract, $eSubscription, '40.00', ['paidAt' => new \DateTimeImmutable(\Clock::date())->modify('+1 day')->format('Y-m-d')]), 'la somme se rend demain');

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '40.00', ['paidAt' => $paidAt]), 'témoin : la somme ne se rend pas');

		$eCustomer = $this->customerProducer($eSubscription);

		$eWallet = \payment\Wallet::model()
			->select(['id', 'source', 'amount', 'balance', 'description', 'createdBy', 'payment' => ['method', 'paidAt', 'amountIncludingVat']])
			->whereCustomer($eCustomer)
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertEquals(
			[\payment\Wallet::OUT_PAYMENT, -40.0, 15.0, 'Somme rendue', $this->userProducer, $this->methodCash(), $paidAt, -40.0],
			[$eWallet['source'], $eWallet['amount'], $eWallet['balance'], $eWallet['description'], $eWallet['createdBy']['id'], $eWallet['payment']['method']['id'], $eWallet['payment']['paidAt'], $eWallet['payment']['amountIncludingVat']],
			'la ligne de cagnotte ne dit pas ce qui est rendu, comment ni quel jour'
		);

	}

	public function testOnlyTheProducerReturns(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();

		$eProducer = $this->producer($eContract);
		$customer = $this->customerProducer($eSubscription)['id'];
		$input = ['id' => $eProducer['id'], 'customer' => $customer];

		// Le bureau, qui crédite la même cagnotte.
		$this->connect(self::USER);
		$this->assertTrue($eProducer->canCredit(), 'témoin : le bureau ne crédite pas non plus');
		$this->assertEquals(\NotAllowedAction::class, $this->executePage('amap/wallet:refund', $input, 'GET')[0], 'le panneau s\'ouvre au bureau');
		$this->assertEquals(\NotAllowedAction::class, $this->executePage('amap/wallet:doRefund', $input + $this->refundInput('40.00'))[0], 'le bureau rend l\'argent du producteur');

		$this->connect($this->userProducer);

		foreach([
			'du bureau' => $eSubscription['customer']['id'],
			'inconnue' => 0
		] as $name => $id) {
			$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/wallet:refund', ['customer' => $id] + $input, 'GET')[0], 'le panneau s\'ouvre sur une fiche '.$name);
			$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/wallet:doRefund', ['customer' => $id] + $input + $this->refundInput('40.00'))[0], 'le geste passe sur une fiche '.$name);
		}

		$this->connect(self::USER);

		$this->assertEquals([self::DUE, [['toReturn', self::DUE]]], $this->toReturn($eContract, $eSubscription), 'un envoi refusé rend de l\'argent');

	}

	public function testThePaymentsPageLeadsToThePanel(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();

		$eProducer = $this->producer($eContract);
		$customer = $this->customerProducer($eSubscription)['id'];
		$url = '/amap/wallet:refund?id='.$eProducer['id'].'&customer='.$customer;
		$input = ['id' => $eProducer['id'], 'customer' => $customer];

		$this->connect($this->userProducer);

		$page = $this->renderRoute('ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/reglements?mode=wallet');
		$panel = $this->panelRefund($input);

		$this->connect(self::USER);

		$this->assertTrue(str_contains(html_entity_decode($page), $url), 'le rang à rendre ne mène pas au panneau');
		$this->assertEquals(1, preg_match('#<input[^>]*name="amount"[^>]*>#', $panel, $field), 'témoin : le panneau ne demande pas le montant');
		$this->assertTrue(str_contains($field[0], 'value="40"') and str_contains($field[0], 'max="40"'), 'le panneau ne propose pas tout ce qui est à rendre, ou laisse saisir davantage');

		$this->refund($eContract, $eSubscription, '40.00');

		$this->connect($this->userProducer);
		$this->assertEquals([\FailAction::class, 'amap\WalletRefund::amount.empty'], $this->executePage('amap/wallet:refund', $input, 'GET'), 'le panneau s\'ouvre quand plus rien n\'est à rendre');
		$this->connect(self::USER);

	}

	public function testTheHistoryShowsWhatIsReturned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eContract, $eSubscription] = $this->refundScene();
		$this->credit($eSubscription, 15.0);

		$this->assertEquals([], $this->walletLines($eContract, $eSubscription), 'témoin : l\'historique montre la cagnotte d\'un adhérent qui n\'en règle aucun contrat');

		$this->refund($eContract, $eSubscription, '40.00');

		$this->assertEquals([[-40.0, NULL, $this->userProducer]], $this->walletLines($eContract, $eSubscription), 'la somme rendue n\'est pas seule dans l\'historique, ou donne le solde de la cagnotte');

	}

	public function testTheCancelPanelSaysWhatIsAlreadyReturned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->payFirst($eSubscription);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/distribution:doCancelCollection', ['ids' => [$this->nth($cDistribution, 6)['id'], $this->nth($cDistribution, 7)['id']]]), 'témoin : le bureau n\'annule pas les deux dernières dates');
		$this->assertEquals([20.0, [['toReturn', 20.0]]], $this->toReturn($eContract, $eSubscription), 'témoin : les deux dates annulées ne sont pas à rendre');

		$this->assertEquals([\ReloadAction::class, NULL], $this->refund($eContract, $eSubscription, '20.00'), 'témoin : le trop-versé d\'une souscription en cours ne se rend pas');

		$this->assertEquals([
			['Déjà réglé', $this->money(80.0)],
			['Déjà rendu', $this->money(20.0)],
			['À rendre à l\'adhérent', $this->money(30.0)]
		], array_slice($this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 2))), 2), 'la résiliation rend une seconde fois ce qui est déjà rendu');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 3));

		$this->assertEquals([30.0, [['toReturn', 30.0]]], $this->toReturn($eContract, $eSubscription), 'l\'onglet Règlements ne dit pas le montant que « Résilier » annonçait');

	}

	/** Une souscription résiliée avant tout panier, dont la première échéance, réglée, est à rendre. */
	private function refundScene(): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->payFirst($eSubscription);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));

		return [$eContract, $eSubscription];

	}

	/** « Rendre » posté par le producteur, et ce que la page répond. */
	private function refund(Contract $eContract, Subscription $eSubscription, string $amount, array $values = []): array {

		$input = $values + [
			'id' => $this->producer($eContract)['id'],
			'customer' => $this->customerProducer($eSubscription)['id']
		] + $this->refundInput($amount);

		$this->connect($this->userProducer);
		$response = $this->executePage('amap/wallet:doRefund', $input);
		$this->connect(self::USER);

		return $response;

	}

	private function refundInput(string $amount): array {

		return [
			'amount' => $amount,
			'method' => $this->methodCash(),
			'paidAt' => \Clock::date()
		];

	}

	private function panelRefund(array $input): string {

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('amap/wallet:refund', $input, 'GET'));

		return new WalletUi()->refund($data->e, $data->eCustomer, $data->eWallet)->body;

	}

	/** Les lignes de cagnotte de l'historique du producteur, chacune par son montant, son solde et qui l'a notée. */
	private function walletLines(Contract $eContract, Subscription $eSubscription): array {

		$eProducer = $this->producer($eContract);
		WalletLib::fillByProducer($eProducer);

		$eCustomer = PaymentHistoryLib::getCustomer($eProducer, $this->customerProducer($eSubscription)['id'], FALSE);
		$lines = array_filter(PaymentHistoryLib::getByCustomer($eProducer, $eCustomer, FALSE)['lines'], fn(array $line) => $line['kind'] === PaymentHistoryLib::WALLET);

		return array_values(array_map(fn(array $line) => [$line['amount'], $line['balance'], $line['eElementAuthor']['id']], $lines));

	}

	private function money(float $amount): string {
		return trim(preg_replace('#\s+#u', ' ', html_entity_decode(strip_tags(\util\TextUi::money($amount)))));
	}

}
?>
