<?php
namespace cash;

/**
 * Deux imports simultanés de la même suggestion n'écrivent qu'une ligne de cahier.
 *
 * `SuggestionLib::import()` lisait la source en attente avant sa transaction, sans verrou : deux requêtes
 * simultanées (deux onglets, deux membres, un second clic) la trouvaient toutes deux en attente et écrivaient
 * chacune leur ligne, la même vente entrant deux fois au cahier. Mesuré en dev le 17/12 par deux processus lancés
 * au même instant sur le même règlement : deux lignes avant, une après (chantier caisse, lot import-sous-verrou).
 *
 * La source se lit désormais dans la transaction qui écrit, en for-update. Un test ne joue pas deux connexions :
 * il tient que cette lecture est le premier verrou du geste, posé sur la table de la source avant toute écriture,
 * et qu'une source consommée ne rend rien en refermant la transaction qu'elle a ouverte.
 *
 * Lancement : dev/test package=cash file=ImportUnderLock
 */
class ImportUnderLockTest extends RegisterFixtureTest {

	const AMOUNT = 42.00;

	protected function getMethod(): \payment\Method {

		return $this->once('method', fn() => $this->createMethod());

	}

	private function createSalePayment(): \payment\Payment {

		$eSale = $this->createSale(self::AMOUNT, CashUi::getFirstDate());

		return \payment\Payment::model()
			->select('id')
			->whereSale($eSale)
			->get();

	}

	private static function getStack(): int {
		return array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
	}

	/**
	 * La vente se verrouille avant son règlement, dans l'ordre de `\payment\PaymentTransactionLib::replaceCollection()`
	 * qui prend la vente puis ses règlements : dans l'ordre inverse, les deux gestes s'interbloquaient (`1213 Deadlock
	 * found` mesuré en dev le 18/12 sur un import et une modification des règlements de la même vente). Le cahier les
	 * précède, comme sous « Importer et valider », qui le verrouille avant les sources (`RegisterLib::importAndClose()`).
	 */
	public function testSalePaymentLockedFirst(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$ePayment = $this->createSalePayment();

		$eCash = new Cash();

		$tables = \pass\LockOrderTest::getLockedTables(function() use($eRegister, $ePayment, &$eCash) {
			$eCash = SuggestionLib::import($eRegister, Cash::SELL_SALE, $ePayment['id']);
		});

		$this->assertTrue($eCash->notEmpty(), 'le règlement entre au cahier');
		$this->assertEquals(Register::model()->getTable(), $tables[0] ?? NULL, 'le cahier est verrouillé en premier, trace '.implode(', ', $tables));
		$this->assertEquals(\selling\Sale::model()->getTable(), $tables[1] ?? NULL, 'la vente ensuite, trace '.implode(', ', $tables));
		$this->assertEquals(\payment\Payment::model()->getTable(), $tables[2] ?? NULL, 'le règlement juste après, trace '.implode(', ', $tables));
		$this->assertTrue(in_array(Cash::model()->getTable(), $tables, TRUE), 'la ligne de cahier s\'écrit après, trace '.implode(', ', $tables));

	}

	/**
	 * Le mouvement se verrouille par sa clé primaire, et ses rapprochements et ses écritures se lisent sans verrou. Lus en
	 * for-update par l'index `cashflow`, non unique, ils verrouilleraient aussi l'intervalle qui suit le mouvement dans
	 * l'index, que partagent tous les mouvements sans rapprochement : deux imports de deux mouvements différents s'y
	 * interbloquaient à l'écriture de leur rapprochement. Mesuré le 18/12 par deux processus lancés au même instant sur
	 * deux mouvements d'une même structure : `1213 Deadlock found` aux trois manches avec ce verrou, deux lignes écrites
	 * sans lui. Un test n'a qu'une connexion : il tient que la lecture verrouillante qui pose cet intervalle n'est plus faite.
	 */
	public function testCashflowLockedFirst(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$eCashflow = $this->createCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, 'Remise du cas sous verrou');

		$eCash = new Cash();

		$tables = \pass\LockOrderTest::getLockedTables(function() use($eRegister, $eCashflow, &$eCash) {
			$eCash = SuggestionLib::import($eRegister, Cash::BANK_CASHFLOW, $eCashflow['id']);
		});

		$this->assertTrue($eCash->notEmpty(), 'le mouvement entre au cahier');
		$this->assertEquals(\bank\Cashflow::model()->getTable(), $tables[0] ?? NULL, 'le mouvement est verrouillé en premier, trace '.implode(', ', $tables));

		$queries = \Database::capture(fn() => SuggestionLib::import($this->createRegisterOpen(eMethod: $this->createMethod()), Cash::BANK_CASHFLOW, $this->createCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, 'Remise du second mouvement')['id']));

		$this->assertTrue($this->findLockOn($queries, \bank\Cashflow::model()) !== NULL, 'le contrôle du contrôle : la trace voit le verrou du mouvement');

		foreach([\bank\Reconciliation::model(), \journal\OperationCashflow::model()] as $model) {
			$this->assertEquals(NULL, $this->findLockOn($queries, $model), 'aucune lecture verrouillante sur '.$model->getTable());
		}

	}

	/**
	 * Un mouvement déjà rapproché en partie s'importe pour son reste. Le cas tient le calcul du reste et passerait sur le
	 * code d'avant le lot. L'instantané d'une transaction appelante ouvert avant un import partiel, que
	 * `SuggestionLib::isWaitingChanged()` arrête, ne se montre qu'à deux connexions. Mesuré le 18/12 sur un mouvement de
	 * 600 € dont une autre requête importait 200 € : sans la comparaison, le cahier en portait 800 €, avec elle 200 € et
	 * un refus.
	 */
	public function testPartialCashflowImportsTheRest(): void {

		$this->setAdminOnline();

		$eCashflow = $this->createCashflow(\bank\Cashflow::CREDIT, 100.00, 'Remise du cas partiel');

		$this->assertTrue(SuggestionLib::import($this->createRegisterOpen(), Cash::BANK_CASHFLOW, $eCashflow['id'], 30.00)->notEmpty(), 'le premier cahier en prend 30 €');

		$eCash = SuggestionLib::import($this->createRegisterOpen(eMethod: $this->createMethod()), Cash::BANK_CASHFLOW, $eCashflow['id']);

		$this->assertTrue($eCash->notEmpty(), 'le second cahier prend le reste');
		$this->assertEquals(70.00, $eCash['amountIncludingVat'], 'le reste est de 70 €');
		$this->assertEquals(100.00, Cash::model()->select('amountIncludingVat')->whereCashflow($eCashflow)->getCollection()->sum(fn($eCash) => $eCash['amountIncludingVat']), 'le cahier ne porte pas plus que le mouvement');

	}

	public function testConsumedSaleWritesNothing(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$ePayment = $this->createSalePayment();

		$this->assertTrue(SuggestionLib::import($eRegister, Cash::SELL_SALE, $ePayment['id'])->notEmpty(), 'le premier import écrit');

		$stack = self::getStack();
		$fw = new \FailWatch();

		$eCash = SuggestionLib::import($eRegister, Cash::SELL_SALE, $ePayment['id']);

		$this->assertTrue($eCash->empty(), 'le second import ne rend rien');
		$this->assertTrue($fw->ok(), 'sans refus');
		$this->assertEquals($stack, self::getStack(), 'la transaction ouverte par le second import est refermée');
		$this->assertEquals(1, Cash::model()->wherePayment($ePayment)->count(), 'une seule ligne porte le règlement');

	}

	public function testConsumedCashflowWritesNothing(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$eCashflow = $this->createCashflow(\bank\Cashflow::CREDIT, self::AMOUNT, 'Remise du cas consommé');

		$this->assertTrue(SuggestionLib::import($eRegister, Cash::BANK_CASHFLOW, $eCashflow['id'])->notEmpty(), 'le premier import écrit');

		$stack = self::getStack();
		$fw = new \FailWatch();

		// Depuis un second cahier, qui lit le même mouvement
		$eCash = SuggestionLib::import($this->createRegisterOpen(eMethod: $this->createMethod()), Cash::BANK_CASHFLOW, $eCashflow['id']);

		$this->assertTrue($eCash->empty(), 'le second import ne rend rien');
		$this->assertTrue($fw->ok(), 'sans refus');
		$this->assertEquals($stack, self::getStack(), 'la transaction ouverte par le second import est refermée');
		$this->assertEquals(1, Cash::model()->whereCashflow($eCashflow)->count(), 'une seule ligne porte le mouvement');

	}

	/**
	 * Un import en masse verrouille toutes ses sources avant sa première signature de ligne de cahier : sinon il
	 * tiendrait la fin de la chaîne en attendant la source suivante, que l'import unitaire tient en attendant la
	 * chaîne (`SuggestionLib::lockSuggestions()`). Les requêtes du geste se lisent une à une, l'ordre des tables
	 * ne suffisant pas : la première source verrouillée précède la signature avec ou sans le verrou du bloc. Chaque
	 * chemin qui importe plusieurs sources a son cas : les blocs des ventes et des mouvements de `importByMethod()`,
	 * `importCollection()` et le règlement groupé d'un marché.
	 */
	public function testBatchLocksAllSourcesBeforeSigning(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$payments = [$this->createSalePayment()['id'], $this->createSalePayment()['id']];

		$queries = \Database::capture(fn() => SuggestionLib::importByMethod($eRegister, CashLib::getInitialByRegister($eRegister)['date'], $eRegister['closedAt'], 'suggestions'));

		$this->assertEquals(2, Cash::model()->wherePayment('IN', $payments)->count(), 'les deux règlements entrent au cahier');
		$this->assertLockedBeforeSigning($queries, \payment\Payment::model(), $payments);

		$positionSale = $this->findLockOn($queries, \selling\Sale::model());
		$positionPayment = $this->findLockOn($queries, \payment\Payment::model());

		$this->assertTrue($positionSale !== NULL and $positionPayment !== NULL and $positionSale < $positionPayment, 'les ventes se verrouillent avant les règlements');

	}

	/**
	 * Le bloc des mouvements, sur deux mouvements différents du même cahier : chacun se verrouille avant la première
	 * signature, et aucun rapprochement ne se lit sous verrou (`testCashflowLockedFirst()`).
	 */
	public function testBatchLocksAllCashflowsBeforeSigning(): void {

		$this->setAdminOnline();

		$eMethodCheck = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CHECK);
		$this->assertTrue($eMethodCheck->notEmpty(), 'la structure '.static::STRUCTURE.' porte un mode « Chèque », dont le cahier se voit proposer les remises');

		$eRegister = $this->createRegisterOpen(eMethod: $eMethodCheck);
		$cashflows = [
			$this->createCashflow(\bank\Cashflow::CREDIT, 20.00, 'REM CHQ')['id'],
			$this->createCashflow(\bank\Cashflow::CREDIT, 30.00, 'REM CHQ')['id'],
		];

		$queries = \Database::capture(fn() => SuggestionLib::importByMethod($eRegister, CashLib::getInitialByRegister($eRegister)['date'], $eRegister['closedAt'], 'suggestions'));

		$this->assertEquals(2, Cash::model()->whereCashflow('IN', $cashflows)->count(), 'les deux mouvements entrent au cahier');
		$this->assertLockedBeforeSigning($queries, \bank\Cashflow::model(), $cashflows);
		$this->assertEquals(NULL, $this->findLockOn($queries, \bank\Reconciliation::model()), 'aucun rapprochement lu sous verrou');

	}

	/** `importCollection()`, appelé dans la transaction de `RegisterLib::importAndClose()`. */
	public function testCollectionLocksAllSourcesBeforeSigning(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$payments = [$this->createSalePayment()['id'], $this->createSalePayment()['id']];

		$cSuggestion = SuggestionLib::getAllForRegister($eRegister, CashLib::getInitialByRegister($eRegister)['date'])[Cash::SELL_SALE];

		// La transaction du test tient lieu de celle de `importAndClose()`
		$queries = \Database::capture(fn() => SuggestionLib::importCollection($eRegister, $cSuggestion));

		$this->assertEquals(2, Cash::model()->wherePayment('IN', $payments)->count(), 'les deux règlements entrent au cahier');
		$this->assertLockedBeforeSigning($queries, \payment\Payment::model(), $payments);

	}

	/**
	 * Le règlement groupé d'un marché déjà éclaté sur son mode s'importe par les règlements de ses ventes de caisse
	 * qui restent : trois ventes, la première rapprochée en banque, le groupé en importe deux.
	 */
	public function testGroupLocksAllPaymentsBeforeSigning(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$eSaleMarket = $this->createMarket([10.00, 11.00, 12.00], \Clock::date());

		[$paymentFirst, $paymentSecond, $paymentThird] = $this->getMarketSalePayments($eSaleMarket);

		$ePaymentFirst = \payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereId($paymentFirst)
			->get();

		$this->assertTrue($this->reconciliateSalePayment($ePaymentFirst, 'la première vente de caisse')->notEmpty(), 'la première vente de caisse se rapproche en banque, ce qui éclate le marché');

		$ePaymentGroup = $this->getMarketPaymentGroup($eSaleMarket);

		$queries = \Database::capture(fn() => SuggestionLib::import($eRegister, Cash::SELL_SALE, $ePaymentGroup['id']));

		$this->assertEquals(2, Cash::model()->wherePayment('IN', [$paymentSecond, $paymentThird])->count(), 'le groupé importe les deux autres');
		$this->assertLockedBeforeSigning($queries, \payment\Payment::model(), [$paymentSecond, $paymentThird]);

	}

	/**
	 * Une source disparue depuis la lecture de la liste a fait poser un verrou sur l'intervalle de la clé primaire où
	 * elle serait, et au-delà du plus grand id, sur tout ce qui le suit : `payment` étant commune au parc, chaque
	 * règlement créé par une autre structure attendrait la fin de l'import (`1205 Lock wait timeout` mesuré en dev le
	 * 18/12). Sans transaction ouverte, un bloc de `importByMethod()` referme la sienne et repart sur ce qui reste,
	 * l'attente tombant de 3,2 s à 0,1 s mesurée le même jour ; un test tourne dans sa transaction et ne voit que
	 * l'autre cas. Sous une transaction déjà ouverte, comme la branche groupe de `import()` dans un bloc, `commit()`
	 * ne rend pas le verrou : l'import s'arrête sur un refus, après avoir refermé le niveau qu'il a ouvert. L'id absent
	 * est celui qui suivrait le plus grand, comme le règlement le plus récent qu'on vient de supprimer.
	 */
	public function testNestedBatchRefusesVanishedSource(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$cSuggestion = self::getSuggestions([$this->createSalePayment()['id'], self::getPaymentAfterLast()]);

		$stack = self::getStack();
		$refused = FALSE;

		try {
			\Closure::bind(fn() => SuggestionLib::beginTransactionLocked($eRegister, $cSuggestion), NULL, SuggestionLib::class)();
		} catch(\FailAction $e) {
			$refused = $e->getFailWatch()->has('Cash::importConcurrent');
		}

		$this->assertTrue($refused, 'la source disparue lève le refus « importConcurrent »');
		$this->assertEquals($stack, self::getStack(), 'le niveau ouvert est refermé');

	}

	/**
	 * Une source qui existe mais qu'un autre geste a prise depuis la lecture de la liste ne refuse rien : « Importer
	 * et valider » importe le reste.
	 */
	public function testCollectionSkipsConsumedSource(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$payments = [$this->createSalePayment()['id'], $this->createSalePayment()['id']];

		$this->assertTrue(SuggestionLib::import($eRegister, Cash::SELL_SALE, $payments[0])->notEmpty(), 'un premier geste prend la première source');

		$fw = new \FailWatch();

		$nSuggestion = SuggestionLib::importCollection($eRegister, self::getSuggestions($payments));

		$this->assertTrue($fw->ok(), 'sans refus');
		$this->assertEquals(1, $nSuggestion, 'la seconde source entre au cahier');
		$this->assertEquals(1, Cash::model()->wherePayment($payments[0])->count(), 'la première reste à une ligne');

	}

	/**
	 * La pièce d'un règlement peut changer entre sa lecture et le verrou du règlement : une facture finale ou d'acompte
	 * s'associe à un règlement de vente, une facture électronique remplace sa facture. La pièce verrouillée n'est alors
	 * plus la sienne, et la source compte comme disparue. Un test n'a qu'une connexion : la pièce lue avant le verrou
	 * se pose à la main, celle d'une autre vente.
	 */
	public function testChangedPieceCountsAsVanished(): void {

		$this->setAdminOnline();

		$eSale = $this->createSale(self::AMOUNT, CashUi::getFirstDate());

		$ePayment = \payment\Payment::model()
			->select('id')
			->whereSale($eSale)
			->get();

		$eSaleOther = $this->createSale(self::AMOUNT, CashUi::getFirstDate());

		$cSuggestion = self::getSuggestions([$ePayment['id']]);
		$lockSuggestions = fn(array $pieces) => \Closure::bind(fn() => SuggestionLib::lockSuggestions($cSuggestion, $pieces), NULL, SuggestionLib::class)();

		$this->assertEquals(1, $lockSuggestions([$ePayment['id'] => ['sale', $eSale['id']]])->count(), 'le contrôle du contrôle : la pièce lue est la sienne, la source tient');
		$this->assertEquals(0, $lockSuggestions([$ePayment['id'] => ['sale', $eSaleOther['id']]])->count(), 'la pièce lue n\'est plus la sienne, la source compte comme disparue');

	}

	/**
	 * Sous la transaction de `importAndClose()`, qui seule rend le verrou, la source disparue lève un refus.
	 * La transaction du test tient lieu de celle de l'appelant.
	 */
	public function testCollectionRefusesVanishedSource(): void {

		$this->setAdminOnline();

		$eRegister = $this->createRegisterOpen();
		$payment = $this->createSalePayment()['id'];

		$stack = self::getStack();
		$refused = FALSE;

		try {
			SuggestionLib::importCollection($eRegister, self::getSuggestions([$payment, self::getPaymentAfterLast()]));
		} catch(\FailAction $e) {
			$refused = $e->getFailWatch()->has('Cash::importConcurrent');
		}

		$this->assertTrue($refused, 'la source disparue lève le refus « importConcurrent »');
		$this->assertEquals($stack, self::getStack(), 'le refus ne laisse aucun niveau ouvert');
		$this->assertEquals(0, Cash::model()->wherePayment($payment)->count(), 'rien ne s\'écrit, pas même la source qui existe');

	}

	private static function getPaymentAfterLast(): int {

		return \payment\Payment::model()
			->sort(['id' => SORT_DESC])
			->getValue('id') + 1;

	}

	private static function getSuggestions(array $payments): \Collection {

		return new \Collection(array_map(fn(int $payment) => new Cash(['source' => Cash::SELL_SALE, 'reference' => $payment]), $payments));

	}

	/**
	 * Un bloc verrouille ses sources d'une seule lecture (`id` IN …) : le verrou d'une source se reconnaît à son
	 * identifiant parmi les autres, et non par `findLock()`, qui attend une ligne seule.
	 */
	private function assertLockedBeforeSigning(array $queries, \ModuleModel $model, array $references): void {

		$signature = $this->findQuery($queries, fn(string $query) => str_contains($query, \securing\Signature::model()->getTable()));

		$this->assertTrue($signature !== NULL, 'la trace porte la signature des lignes');

		foreach($references as $reference) {

			$lock = $this->findQuery(array_slice($queries, 0, $signature), fn(string $query) => (
				preg_match('/\b'.$reference.'\b/', $query) === 1 and
				$this->isLock($query, $model)
			));

			$this->assertTrue($lock !== NULL, $model->getTable().' #'.$reference.' est verrouillé avant la première signature');

		}

	}

}
?>
