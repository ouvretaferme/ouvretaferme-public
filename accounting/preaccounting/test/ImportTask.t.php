<?php
namespace preaccounting;

/**
 * Les fenêtres qu'ouvrent les lignes « à débloquer » d'un mois de l'import (`page/task.p.php`) : ce que chacune montre, ce
 * que ses gestes écrivent, et l'écran où ils ramènent.
 *
 * Chaque fenêtre s'ouvre par le lien que la grille rend, et chaque geste part du formulaire que la fenêtre rend.
 *
 * Le jour est posé par `FecFixtureTest`, le 20/12/2026. La souscription d'un abonnement réglée depuis une fenêtre est
 * jouée par `\pass\PaymentPanelTest`.
 *
 * Lancement : dev/test package=preaccounting file=ImportTask
 */
class ImportTaskTest extends FecFixtureTest {

	const ACCOUNTING_TYPE = \financialYear\FinancialYear::CASH;

	private const MONTH = '2026-12';
	private const ACCOUNT_WALLET = '4197';

	private ?array $cMemberOnlineInitial;

	/** L'exercice que la page affiche quand ce n'est pas celui du jour. */
	private \financialYear\FinancialYear $eFinancialYearShown;

	public function setUp(): void {

		// Lu avant le décor : un décor interrompu, par un interblocage par exemple, laisse sinon tearDown() sans valeur à rendre
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();

		$this->eFinancialYearShown = new \financialYear\FinancialYear();

		parent::setUp();

	}

	public function tearDown(): void {

		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\FeatureLib::forgetAll();
		\selling\ConfigurationLib::forgetAll();

	}

	/**
	 * La fenêtre d'un cahier ne liste que ses articles sans compte de ce mois, un rang par libellé, et le compte choisi pour
	 * un rang est écrit sur tous ses articles, puis corrigé sur les mêmes.
	 */
	public function testRegisterItems(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$eItemOctober = $this->createItemCashed(20.0);

		$this->setClock('2026-12-20 10:00:00');
		$eItemFirst = $this->createItemCashed(20.0);
		$eItemSecond = $this->createItemCashed(20.0);
		$this->createItemCashed(10.0, withAccount: TRUE);

		$eRegisterOther = $this->createRegisterOpen(0.0, $this->getMethodCheck(), TRUE);
		$eItemOther = $this->createItemCashed(20.0, eRegister: $eRegisterOther);

		$h = $this->renderGrid();
		$links = $this->getLinks($h, 'preaccounting/task:accounts');

		$this->assertEquals([(string)$this->getRegister()['id'], (string)$eRegisterOther['id']], array_column($links, 'register'), 'une ligne par cahier');
		$this->assertEquals([self::MONTH.'-01', self::MONTH.'-01'], array_column($links, 'from'), 'au mois ouvert');

		$data = $this->openTask('accounts', $links[0]);

		$this->assertEquals(1, $data->cItem->count(), 'un seul libellé attend un compte');
		$this->assertEquals(
			['item-'.$eItemFirst['id'], 'item-'.$eItemSecond['id']],
			$this->getCoupleKeys($data->cItem->first()),
			'les deux articles du cahier, ni ceux d\'octobre, ni ceux de l\'autre cahier'
		);
		$this->assertEquals(0, $data->cCash->count(), 'aucune opération sans article');

		$h = $this->renderTask('accounts', $data);

		$this->assertEquals(
			[['register' => (string)$this->getRegister()['id'], 'month' => self::MONTH]],
			$this->getQueries($h, 'cahier-de-caisse'),
			'le cahier s\'ouvre au même mois depuis sa fenêtre'
		);

		$form = $this->getForm($h, 'preaccounting/sale:doChooseAccounts');

		$this->assertEquals(['item-'.$eItemFirst['id']], $this->getAccountKeys($h), 'un seul champ pour le rang, quel que soit son nombre d\'articles');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, $this->chooseAccounts($h, '708')), 'le compte est accepté');
		$this->assertEquals(['708', '708'], [$this->getAccountNumber($eItemFirst), $this->getAccountNumber($eItemSecond)], 'écrit sur tous les articles du rang');
		$this->assertEquals([NULL, NULL], [$this->getAccountNumber($eItemOctober), $this->getAccountNumber($eItemOther)], 'et sur aucun autre de même libellé');

		$this->assertTaskIsOver('accounts', $links[0]);
		$this->assertEquals([(string)$eRegisterOther['id']], array_column($this->getLinks($this->renderGrid(), 'preaccounting/task:accounts'), 'register'), 'il ne reste que l\'autre cahier');

	}

	/** Une opération saisie sans compte n'a aucun article à compléter : elle est dans la fenêtre, avec sa raison. */
	public function testRegisterOperationWithoutItem(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createItemCashed(20.0);
		$eCash = $this->createCash(\cash\Cash::SELL_MANUAL, \cash\Cash::CREDIT, 12.00, ['accountNumber' => NULL] + $this->splitVat(12.00, 20.0));
		\cash\CashLib::validateUntilDate($this->getRegister(), \Clock::date());

		$cash = array_find($this->openSummary()->summary['months'][self::MONTH]['sources'], fn($source) => $source['type'] === 'cash');
		$this->assertEquals(2, $cash['incomplete']['operations'], 'la grille en compte deux');

		$data = $this->openTask('accounts', $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0]);

		$this->assertEquals([1, 1], [$data->cItem->count(), $data->cCash->count()], 'la fenêtre aussi, l\'article et l\'opération');
		$this->assertEquals($eCash['id'], $data->cCash->first()['id'], 'celle qui n\'a pas d\'article');
		$this->assertDiffer(NULL, $data->cCash->first()['ignoredReason'], 'avec sa raison');

		$eCashSecond = $this->createCash(\cash\Cash::SELL_MANUAL, \cash\Cash::CREDIT, 24.00, ['accountNumber' => NULL] + $this->splitVat(24.00, 20.0));
		\cash\CashLib::validateUntilDate($this->getRegister(), \Clock::date());

		$getAccountNumbers = fn() => array_map(fn($e) => \cash\Cash::model()->select('accountNumber')->whereId($e)->getValue('accountNumber'), [$eCash, $eCashSecond]);

		$links = $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts');
		$data = $this->openTask('accounts', $links[0]);
		$this->assertEquals([[$eCash['id'], $eCashSecond['id']], 3], [array_values($data->cCash->getIds()), $data->count], 'les opérations de la plus ancienne à la plus récente, l\'article comptant pour une troisième');

		$h = $this->renderTask('accounts', $data);
		$form = $this->getForm($h, 'preaccounting/sale:doChooseAccounts');

		$this->assertTrue(str_contains($h, 'data-wrapper="accountNumber['.$eCash['id'].']"'), 'elle reçoit son compte dans la fenêtre');
		$this->assertEquals([[$eCash['id'], $eCashSecond['id']], $this->getAccountKeys($h)], [self::sortIds(array_keys($form['input']['accountQuery'])), array_keys($form['input']['privateAccountQuery'])], 'chaque champ envoie son texte');

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.empty', $this->submit($form, []), 'aucun champ rempli');
		$this->assertEquals('privateAccountNumber['.$this->getAccountKeys($h)[0].']', $this->wrapperFailed, 'le refus est sous le premier champ');

		// Le compte du cahier n'est pas une contrepartie : ni l'opération, ni l'article choisi avec elle ne s'écrivent
		$refused = $this->chooseAccounts($h, '708') + ['accountNumber' => [$eCash['id'] => $this->getRegister()['accountNumber']]];
		$this->assertEquals(\FailAction::class.' cash\Cash::accountNumber.register', $this->submit($form, $refused), 'le compte du cahier est refusé');
		$this->assertEquals([NULL, NULL], $getAccountNumbers(), 'rien n\'est écrit sur les opérations');

		// Un compte tapé sans être choisi dans la liste n'est pas un champ vide
		$choice = ['accountNumber' => [$eCash['id'] => '707'], 'accountQuery' => [$eCash['id'] => '707 Ventes', $eCashSecond['id'] => '']];

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.empty', $this->submit($form, array_replace_recursive($choice, ['accountQuery' => [$eCashSecond['id'] => '70']])), 'un compte tapé pour une opération');
		$this->assertEquals('accountNumber['.$eCashSecond['id'].']', $this->wrapperFailed, 'le refus est sous elle');

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.empty', $this->submit($form, $choice + ['privateAccountQuery' => [$this->getAccountKeys($h)[0] => '70']]), 'un compte tapé pour l\'article');
		$this->assertEquals('privateAccountNumber['.$this->getAccountKeys($h)[0].']', $this->wrapperFailed, 'le refus est sous lui');
		$this->assertEquals([NULL, NULL], $getAccountNumbers(), 'le compte choisi à côté n\'est pas écrit');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, $choice), 'un compte choisi, l\'autre laissé vide');
		$this->assertEquals(['707', NULL], $getAccountNumbers(), 'seule l\'opération choisie reçoit son compte');

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::cashGone', $this->submit($form, ['accountNumber' => [$eCash['id'] => '708']]), 'complétée, elle n\'est plus à choisir');
		$this->assertEquals(['707', NULL], $getAccountNumbers(), 'et garde son compte');

		$data = $this->openTask('accounts', $links[0]);
		$this->assertEquals([1, [$eCashSecond['id']]], [$data->cItem->count(), array_values($data->cCash->getIds())], 'il reste l\'article et l\'autre opération');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, $this->chooseAccounts($h, '708')), 'l\'article reçoit son compte');
		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.empty', $this->submit($form, []), 'aucun champ rempli, sans article');
		$this->assertEquals('accountNumber['.$eCashSecond['id'].']', $this->wrapperFailed, 'le refus est sous l\'opération restante');

	}

	/** Le cahier se lit du plus récent au plus ancien, et la fenêtre dans l'autre sens, comme celles des autres sources. */
	public function testRegisterOperationsFromTheOldest(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$cashIds = [];

		foreach(['2026-12-05', '2026-12-12', '2026-12-20'] as $date) {
			$cashIds[] = $this->createCash(\cash\Cash::SELL_MANUAL, \cash\Cash::CREDIT, 12.00, ['date' => $date, 'accountNumber' => NULL] + $this->splitVat(12.00, 20.0))['id'];
		}

		\cash\CashLib::validateUntilDate($this->getRegister(), \Clock::date());

		$data = $this->openTask('accounts', $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0]);

		$this->assertEquals($cashIds, array_values($data->cCash->getIds()), 'de la plus ancienne à la plus récente');

	}

	/** Une opération bancaire plus grande que le règlement montre son montant ; égale, elle n'est qu'un lien à côté du sien. */
	public function testPreviewShowsABankAmountThatDiffers(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		// L'écriture de banque écrit elle aussi les 100,00 € : le montant de l'opération est donc le second
		foreach(['100.00' => 2, '60.00' => 0] as $amount => $expected) {

			$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
			$this->setItemAccounts([$eSale['id']], '707');
			$ePayment = $this->createPayment($eSale, 60.00, $this->getMethodTransfer());
			$this->reconcilePayment(\bank\Reconciliation::SALE, $ePayment, (float)$amount);

			$data = $this->readPreview();
			$source = array_find($data->sources, fn($source) => $source['source']['type'] === 'sale');
			$ePaymentRead = $source['cOperation']->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment());

			if($this->assertTrue($ePaymentRead->notEmpty(), 'le règlement est dans l\'aperçu') === FALSE) {
				continue;
			}

			$h = strip_tags($this->asAuthor(fn() => new SaleUi()->getTableRow($data->eStructure, $ePaymentRead, TRUE)));

			$this->assertEquals([TRUE, $expected], [str_contains($h, '60,00'), substr_count($h, '100,00')], 'une opération bancaire de '.$amount);

		}

	}

	/** La fenêtre annonce des documents : une vente de deux articles sans compte y a deux rangs et compte pour une. */
	public function testAWindowCountsDocuments(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eSale = $this->createSaleWithItems([[60.00, 20.0], [30.00, 10.0]], withPayment: FALSE);
		$this->reconciliateSalePayment($this->createPayment($eSale, 90.00, $this->getMethodTransfer()), 'le règlement de la vente');
		\selling\Item::model()->whereSale($eSale)->update(['accountNumber' => NULL]); // Sans build() : l'état de l'article d'un catalogue sans compte

		$data = $this->openTask('accounts', $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0]);

		$this->assertEquals([2, 1], [$data->cItem->count(), $data->count], 'deux rangs, une vente');

	}

	/** Une vente et un règlement de cagnotte ont leur fenêtre, dont le rang écrit tous ses articles. */
	public function testSaleAndWalletItems(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$settle = [
			'sale' => fn(\selling\Sale $eSale) => $this->reconciliateSalePayment($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 'le règlement de la vente'),
			'wallet' => function(\selling\Sale $eSale) {

				// Le mode cagnotte n'accepte qu'un client dont la cagnotte est ouverte, ce que le règlement lit sur le client de sa vente
				\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 200.00);
				$eSale['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);

				// En deux fois, pour que le nombre de ventes ne soit pas celui des règlements
				$this->createPayment($eSale, 40.00, $this->getMethodWallet());
				$this->createPayment($eSale, 20.00, $this->getMethodWallet());

			},
		];

		$this->setWalletCustomerAccountNumber(self::ACCOUNT_WALLET);
		$this->getStructureFull()->conf(\selling\Configuration::class)['walletCustomerAccountNumber'] = self::ACCOUNT_WALLET;

		foreach($settle as $type => $settleSale) {

			$cItem = new \Collection();

			for($i = 0; $i < 2; $i++) {
				$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
				$settleSale($eSale);
				$cItem[] = $this->removeAccount($eSale);
			}

			$links = array_values(array_filter($this->getLinks($this->renderGrid(), 'preaccounting/task:accounts'), fn($link) => $link['type'] === $type));

			if($this->assertEquals(1, count($links), $type.' : une ligne dans la grille') === FALSE) {
				continue;
			}

			if($type === 'wallet') {
				$incomplete = array_find($this->openSummary()->summary['months'][self::MONTH]['sources'], fn($source) => $source['type'] === 'wallet')['incomplete'];
				$this->assertEquals([2, 4], [$incomplete['documentsPaid'], $incomplete['payments']], 'deux ventes, réglées chacune en deux fois');
			}

			$data = $this->openTask('accounts', $links[0]);

			$this->assertEquals(1, $data->cItem->count(), $type.' : un rang');
			$h = $this->renderTask('accounts', $data);
			$this->assertEquals(\ReloadLayerAction::class, $this->submit($this->getForm($h, 'preaccounting/sale:doChooseAccounts'), $this->chooseAccounts($h, '708')), $type.' : le compte est accepté');
			$this->assertEquals(['708', '708'], [$this->getAccountNumber($cItem[0]), $this->getAccountNumber($cItem[1])], $type.' : les deux articles sont écrits');

			$this->assertTaskIsOver('accounts', $links[0]);

		}

	}

	/**
	 * Les comptes des cagnottes s'écrivent depuis leur fenêtre, et eux seuls : les autres réglages des cagnottes, que cette
	 * fenêtre ne montre pas, restent ceux de la structure.
	 */
	public function testWalletAccountsLeaveTheOtherSettings(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$settings = [
			'walletPublic' => TRUE,
			'walletShopNegative' => TRUE,
			'walletShopAutoCreate' => TRUE,
			'walletShopPaymentStatus' => \selling\Configuration::PAID,
			'walletOnline' => TRUE,
			'walletOnlineMin' => 20,
			'walletOnlineMax' => 300,
			'walletOnlineDefault' => 50,
		];

		$this->storeWalletSettings($settings);
		$link = $this->createWalletPaymentWithoutAccount();

		$data = $this->openTask('walletAccounts', $link);
		$form = $this->getForm($this->renderTask('walletAccounts', $data), 'selling/configuration:doUpdateWalletAccounts');

		$this->assertEquals(['419', '623'], [$form['input']['walletCustomerAccountNumber'], $form['input']['walletGiftVoucherAccountNumber']], 'les comptes habituels sont proposés');
		$this->assertEquals([NULL, NULL], [$this->readWalletSettings()['walletCustomerAccountNumber'], $this->readWalletSettings()['walletGiftVoucherAccountNumber']], 'sans être enregistrés');

		foreach([
			'walletCustomerAccountNumber' => ['walletCustomerAccountNumber' => '4011', 'walletGiftVoucherAccountNumber' => '623'],
			'walletGiftVoucherAccountNumber' => ['walletCustomerAccountNumber' => self::ACCOUNT_WALLET, 'walletGiftVoucherAccountNumber' => '7071'],
		] as $property => $accounts) {
			$this->assertEquals(\FailAction::class.' selling\Configuration::'.$property.'.class', $this->submit($form, $accounts), $property.' : un compte d\'une autre classe est refusé');
			$this->assertEquals($settings + ['walletHasAccounts' => FALSE, 'walletCustomerAccountNumber' => NULL, 'walletGiftVoucherAccountNumber' => NULL], $this->readWalletSettings(), 'et rien n\'est écrit');
		}

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['walletCustomerAccountNumber' => self::ACCOUNT_WALLET, 'walletGiftVoucherAccountNumber' => '623']), 'les comptes sont acceptés et la fenêtre se relit');
		$this->assertEquals($settings + ['walletHasAccounts' => TRUE, 'walletCustomerAccountNumber' => self::ACCOUNT_WALLET, 'walletGiftVoucherAccountNumber' => '623'], $this->readWalletSettings(), 'les deux comptes sont écrits, et aucun autre réglage ne change');

		$this->assertTaskIsOver('walletAccounts', $link);

	}

	/** Seul un compte vide est proposé : celui que la structure a choisi reste, disparu du plan compris. */
	public function testAChosenWalletAccountIsNeverReplaced(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$link = $this->createWalletPaymentWithoutAccount();

		foreach(['un compte du plan' => '623', 'un compte disparu' => '6299'] as $case => $accountNumber) {

			$this->storeWalletSettings(['walletGiftVoucherAccountNumber' => $accountNumber]);

			$data = $this->openTask('walletAccounts', $link);

			$this->assertEquals([['walletCustomerAccountNumber'], '419', $accountNumber], [
				$data->propertiesProposed,
				$data->eSellingConfiguration['walletCustomerAccountNumber'],
				$data->eSellingConfiguration['walletGiftVoucherAccountNumber'],
			], $case);

		}

	}

	/**
	 * Qui gère la comptabilité sans gérer la structure ni accéder aux ventes n'a aucun geste ni aucun lien que ces pages lui
	 * refuseraient.
	 */
	public function testAccountantWithoutSales(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->storeWalletSettings([]);
		$linkWallet = $this->createWalletPaymentWithoutAccount();
		$form = $this->getForm($this->renderTask('walletAccounts', $this->openTask('walletAccounts', $linkWallet)), 'selling/configuration:doUpdateWalletAccounts');

		$this->setClock('2026-10-05 10:00:00');
		$eSaleUnpaid = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$eSalePaid = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$ePaymentSale = $this->createPayment($eSalePaid, 60.00, $this->getMethodTransfer());
		$this->setClock('2026-12-20 10:00:00');

		$eCustomerWallet = \selling\CustomerLib::getById($eSalePaid['customer']['id']);
		$eWallet = $this->createWalletManual($eCustomerWallet);

		$gestures = fn(string $h) => array_values(array_filter(
			['doIgnoreAccounting', 'doIgnoreSaleAccounting', 'doIgnoreCustomerAccounting', 'updateWalletAccount'],
			fn($page) => preg_match('/sale:'.$page.'["?]/', $h) === 1
		));

		$render = fn(string $task) => $this->renderTask($task, $this->openTask($task, ['from' => '2026-10-01', 'type' => 'sale']));

		$this->assertEquals([TRUE, TRUE], [str_contains($render('sales'), \selling\SaleUi::url($eSaleUnpaid).'"'), str_contains($render('payments'), \selling\SaleUi::url($eSalePaid).'"')], 'qui accède aux ventes les ouvre');

		$this->assertTrue(str_contains($this->renderGrid('2026-10'), s("Renseigner le règlement")), 'et la grille leur propose de renseigner le règlement');

		$ignores = function(string $h): array {
			preg_match_all('/data-ignore="([a-z]+)"/', $h, $matches);
			return $matches[1];
		};

		$this->assertEquals(['sale', 'customer'], $ignores($render('sales')), 'une vente et son client s\'écartent depuis leur ligne');
		$this->assertEquals(['payment', 'customer'], $ignores($render('payments')), 'un règlement aussi');

		\payment\Payment::model()->update($ePaymentSale, ['accountingHash' => str_repeat('0', 20)]);

		$this->assertEquals(['customer'], $ignores($render('payments')), 'un règlement déjà en comptabilité ne s\'ignore plus');

		$action = $this->executePageAction('preaccounting/task:doReconciliate', ['from' => '2026-10-01', 'type' => 'sale', 'ignore' => [$ePaymentSale['id'] => 'payment']]);
		$this->assertTrue(str_starts_with($action, \NotExpectedAction::class), 'et son envoi est refusé, rendu : '.$action);
		$this->assertEquals(0, $this->countIgnored([$ePaymentSale['id']]), 'il n\'est pas ignoré');

		\payment\Payment::model()->update($ePaymentSale, ['accountingHash' => NULL]);

		$h = $this->renderTask('walletAccounts', $this->openTask('walletAccounts', $linkWallet));
		$this->assertEquals(['updateWalletAccount'], $gestures($h), 'une opération de cagnotte y choisit son compte');
		$this->assertTrue(str_contains($h, \selling\CustomerUi::url($eCustomerWallet).'"'), 'et mène à son client');

		$renderProfile = fn(int $productsActive = 5) => $this->asAuthor(fn() => new PreaccountingUi()->getMissingProfileAccounts($this->getStructureAccounting(), $productsActive));
		$urlProducts = \structure\StructureUi::urlSellingProductsAll($this->eStructure).'"';
		$this->assertTrue(str_contains($renderProfile(), $urlProducts), 'l\'affiche des comptes à paramétrer mène aux produits');

		$this->assertEquals('', $renderProfile(4), 'en dessous de cinq produits, aucune affiche');

		$this->connectAuthorAs(\structure\Role::FULL);

		$this->assertFalse(str_contains($renderProfile(), $urlProducts), 'sans cet accès, elle n\'y mène pas');

		$h = $this->renderGrid('2026-10');
		$this->assertTrue(in_array('1 vente sans règlement', $this->getRowLabels($h), TRUE), 'sans cet accès, la page nomme le problème');
		$this->assertEquals([], $this->getLinks($h, 'preaccounting/task:sales', '2026-10'), 'sans mener au geste');

		$action = $this->executePageAction('vente/'.$eSaleUnpaid['id'], ['id' => $eSaleUnpaid['id']], 'GET');
		$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), 'la page de la vente est refusée, rendu : '.$action);

		foreach(['sales' => $eSaleUnpaid, 'payments' => $eSalePaid] as $task => $eSale) {

			$h = $render($task);

			$this->assertTrue(str_contains($h, '>'.$eSale['document'].'</td>'), $task.' : le numéro de la vente reste');
			$this->assertFalse(str_contains($h, \selling\SaleUi::url($eSale).'"'), $task.' : sans lien vers elle');
			$this->assertFalse(str_contains($h, 'selling/sale:updatePayment'), $task.' : ni vers son règlement');
			$this->assertEquals([], $ignores($h), $task.' : ni geste qui serait refusé pour l\'écarter');
			$this->assertFalse(str_contains($h, 'type="submit"'), $task.' : ni bouton pour enregistrer');

		}

		foreach([
			'preaccounting/task:doPay' => [[$eSaleUnpaid['id'] => 'sale'], [$eSaleUnpaid['id'] => 'customer']],
			'preaccounting/task:doReconciliate' => [[$ePaymentSale['id'] => 'payment'], [$ePaymentSale['id'] => 'customer']],
		] as $page => $posts) {
			foreach($posts as $ignore) {
				$action = $this->executePageAction($page, ['from' => '2026-10-01', 'type' => 'sale', 'ignore' => $ignore]);
				$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), $page.' : l\'envoi est refusé, rendu : '.$action);
			}
		}

		$this->assertEquals([0, 0], [$this->countSalesIgnored([$eSaleUnpaid['id']]), $this->countIgnored([$ePaymentSale['id']])], 'la vente et le règlement attendent encore');

		foreach(['doIgnoreSaleAccounting' => $eSaleUnpaid, 'doIgnoreCustomerAccounting' => $eCustomerWallet] as $page => $e) {

			$action = $this->executePageAction('preaccounting/sale:'.$page, ['id' => $e['id']], 'POST');
			$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), $page.' : ce que sa page refuse, rendu : '.$action);

		}

		$data = $this->openTask('walletAccounts', $linkWallet);
		$this->assertEquals([$eWallet['id']], $data->cWallet->getIds(), 'l\'opération de cagnotte reste dans la fenêtre');

		$h = $this->renderTask('walletAccounts', $data);
		$this->assertEquals([], $gestures($h), 'sans choix de son compte');
		$this->assertFalse(str_contains($h, \selling\CustomerUi::url($eCustomerWallet).'"'), 'ni lien vers son client');

		$this->assertEquals([], $this->getForms($this->renderTask('walletAccounts', $this->openTask('walletAccounts', $linkWallet)), 'selling/configuration:doUpdateWalletAccounts'), 'la fenêtre des cagnottes n\'a pas de formulaire');

		$action = $this->submit($form, ['walletCustomerAccountNumber' => self::ACCOUNT_WALLET, 'walletGiftVoucherAccountNumber' => '623']);
		$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), 'et son envoi est refusé, rendu : '.$action);
		$this->assertEquals(NULL, $this->readWalletSettings()['walletCustomerAccountNumber'], 'sans rien écrire');

	}

	/** Qui lit la comptabilité sans la tenir ouvre l'écran des règlements sans trace, dont le geste de la liste lui serait refusé. */
	public function testReaderHasNoListGesture(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		for($i = 0; $i < 2; $i++) {
			$this->createPayment($this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE), 60.00, $this->getMethodTransfer());
		}

		$this->createSaleWithItems([[40.00, 20.0]], withPayment: FALSE);

		$this->setClock('2026-12-20 10:00:00');

		$data = $this->openTask('payments', ['from' => '2026-10-01', 'type' => 'sale']);
		$this->assertEquals(2, $data->cPayment->count(), 'deux règlements attendent');

		$render = fn() => $this->asAuthor(fn() => new PreaccountingUi()->getPendingTable($data->eStructure, '2026-10', $data->cPayment, new \Collection(), new \Collection(), new \Collection()));

		$this->connectAuthorAs(\structure\Role::FULL);
		$this->assertTrue(str_contains($render(), 'sale:doIgnoreAccountingAll'), 'qui tient la comptabilité les écarte ensemble');

		$this->connectAuthorAs(\structure\Role::LIMITED);
		$this->assertFalse(str_contains($render(), 'sale:doIgnoreAccountingAll'), 'qui la lit seulement n\'a pas ce geste');

		$action = $this->executePageAction('preaccounting/sale:doIgnoreAccountingAll', ['month' => '2026-10', 'type' => 'sale']);
		$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), 'que sa page refuse, rendu : '.$action);

		// Sans sorte, le geste vient de l'écran du mois, qui montre les ventes et les règlements ensemble
		$this->connectAuthorAs(\structure\Role::FULL);
		$this->assertEquals(\ReloadAction::class, $this->executePageAction('preaccounting/sale:doIgnoreAccountingAll', ['month' => '2026-10']), 'le mois entier s\'écarte');
		$this->assertEquals('Preaccounting::accountingIgnoredAll', $this->fqnReloaded, 'le message parle des ventes et des règlements');

	}

	/** L'affiche des comptes à paramétrer ne vaut que tant qu'un article vendu attend un compte. */
	public function testProfileAdviceNeedsAnItemWithoutAccount(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createItemCashed(20.0, withAccount: TRUE);
		$this->assertFalse($this->openSummary(['month' => self::MONTH])->hasItemMissingAccount, 'une vente au cahier dont l\'article a son compte');

		$this->createCash(\cash\Cash::BUY_MANUAL, \cash\Cash::DEBIT, 12.00, ['accountNumber' => NULL] + $this->splitVat(12.00, 20.0));
		$data = $this->openSummary(['month' => self::MONTH]);
		$this->assertTrue($data->summary['incomplete'] > 0, 'un achat au cahier attend un compte');
		$this->assertFalse($data->hasItemMissingAccount, 'que celui d\'une catégorie de produits ne donne pas');

		$eItem = $this->createItemCashed(20.0);
		$this->assertTrue($this->openSummary(['month' => self::MONTH])->hasItemMissingAccount, 'un article vendu au cahier attend le sien');

		$eItem['accountNumber'] = \account\AccountSetting::PRODUCT_ACCOUNT_CLASS.'01';
		\selling\ItemLib::update($eItem, ['accountNumber']);
		$this->assertFalse($this->openSummary(['month' => self::MONTH])->hasItemMissingAccount, 'plus aucun une fois son compte choisi');

	}

	/** Le compte d'une catégorie n'est proposé que si un article de la fenêtre vient d'un produit. */
	public function testCategoryNeedsAProduct(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createItemCashed(20.0);

		$link = $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0];
		$path = '/company/configuration:updatePreaccounting';

		$this->assertFalse(str_contains($this->renderTask('accounts', $this->openTask('accounts', $link)), $path), 'un article saisi à la main n\'a pas de catégorie');

		// Un panier, dont le compte se choisit avec celui des produits composés
		$eProduct = $this->createProduct('Produit du décor', withAccount: FALSE);
		\product\Product::model()->update($eProduct, ['profile' => \product\Product::BASKET]);
		$this->createItemCashed(20.0, eProduct: $eProduct);

		$data = $this->openTask('accounts', $link);

		$this->assertEquals([\product\Product::COMPOSITION], array_merge(...array_values($data->cItem->getColumn('profiles'))), 'la seule catégorie nommée est celle à configurer');

		$this->assertEquals(2, array_sum(array_map(fn($eItem) => $eItem['cLineCouple']->count(), $data->cItem->getArrayCopy())), 'les deux articles attendent un compte');
		$this->assertTrue(str_contains($this->renderTask('accounts', $data), $path), 'celui d\'un produit en a une');

	}

	/** Un compte refusé n'écrit rien et le dit, puis le même envoi passe avec un compte de vente. */
	public function testAccountRefused(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eItem = $this->createItemCashed(20.0);

		$link = $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0];
		$h = $this->renderTask('accounts', $this->openTask('accounts', $link));
		$form = $this->getForm($h, 'preaccounting/sale:doChooseAccounts');

		foreach([
			'' => 'preaccounting\Sale::accountNumber.empty',
			'512' => 'preaccounting\Sale::accountNumber.class',
			'ventes' => 'preaccounting\Sale::accountNumber.class',
		] as $accountNumber => $fail) {
			$this->assertEquals(\FailAction::class.' '.$fail, $this->submit($form, $this->chooseAccounts($h, (string)$accountNumber)), 'compte « '.$accountNumber.' » refusé');
			$this->assertEquals(NULL, $this->getAccountNumber($eItem), 'et rien n\'est écrit');
		}

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, $this->chooseAccounts($h, '707')), 'un compte de vente est accepté');
		$this->assertEquals('707', $this->getAccountNumber($eItem), 'et écrit');

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::rowGone', $this->submit($form, $this->chooseAccounts($h, '708')), 'le même envoi, une fois le rang réglé');
		$this->assertEquals('707', $this->getAccountNumber($eItem), 'ne change plus rien');

	}

	/**
	 * Un envoi porte un compte par article : chacun reçoit le sien, un article laissé vide reste à traiter, et un seul compte
	 * refusé n'en laisse écrire aucun.
	 */
	public function testSeveralAccounts(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$itemsByKey = [];

		foreach(['Carottes', 'Miel', 'Tisane'] as $name) {
			$eItem = $this->createItemCashed(20.0);
			\selling\Item::model()->update($eItem, ['name' => $name]);
			$itemsByKey['item-'.$eItem['id']] = $eItem;
		}

		$link = $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0];
		$h = $this->renderTask('accounts', $this->openTask('accounts', $link));
		$form = $this->getForm($h, 'preaccounting/sale:doChooseAccounts');

		[$key1, $key2, $key3] = array_keys($itemsByKey);
		$keys = $this->getAccountKeys($h);
		sort($keys);
		$this->assertEquals([$key1, $key2, $key3], $keys, 'un champ par article');

		$getAccountNumbers = fn(): array => array_map(fn($eItem) => $this->getAccountNumber($eItem), array_values($itemsByKey));

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.class', $this->submit($form, ['privateAccountNumber' => [$key1 => '707', $key2 => '512', $key3 => '']]), 'un compte sur deux est refusé');
		$this->assertEquals([NULL, NULL, NULL], $getAccountNumbers(), 'aucun n\'est écrit');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['privateAccountNumber' => [$key1 => '707', $key2 => '708', $key3 => '']]), 'deux comptes, un article laissé vide');
		$this->assertEquals(['707', '708', NULL], $getAccountNumbers(), 'chacun reçoit le sien');
		$this->assertEquals([$key3], $this->getAccountKeys($this->renderTask('accounts', $this->openTask('accounts', $link))), 'il reste celui qui n\'a pas de compte');

	}

	/** L'écran des factures émises n'envoie pas de source : ses gestes gardent leur effet, et repeignent sa liste. */
	public function testIssuedInvoicesScreen(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[$eInvoice] = $this->createInvoiceReconciled([[120.00, 20.0]], 144.00);
		$eItem = $this->removeAccount(\selling\Sale::model()->select('id')->whereInvoice($eInvoice)->get());

		$input = ['row' => 'item-'.$eItem['id'], 'lines' => ['item-'.$eItem['id']], 'from' => self::MONTH.'-01', 'privateAccountNumber' => '708'];

		$data = new \stdClass();
		$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/sale:doChooseAccount', $input, 'POST', $data), 'le compte est accepté');
		$this->assertEquals('708', $this->getAccountNumber($eItem), 'et écrit');
		$this->assertEquals(1, $data->nImportable, 'la liste de l\'écran se repeint avec ce qui est prêt');

	}

	/** Le compte d'une ligne de facture reçue se choisit puis se corrige sans quitter la fenêtre, jusqu'à la dernière ligne. */
	public function testPurchaseLines(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		// Deux taux, donc deux libellés : les lignes de même libellé d'un même fournisseur ne font qu'un rang
		$eLineFirst = $this->createLineWithoutAccount(20.0);
		$eLineLast = $this->createLineWithoutAccount(10.0);

		$link = $this->getLinks($this->renderGrid(), 'preaccounting/task:purchases')[0];
		$data = $this->openTask('purchases', $link);

		$this->assertEquals(self::sortIds([$eLineFirst['id'], $eLineLast['id']]), self::sortIds($data->cLine->getIds()), 'les deux lignes sans compte');

		$h = $this->renderTask('purchases', $data);
		$this->assertAccountsAreFound($h, 2, '606');

		$form = $this->getForm($h, 'preaccounting/purchase:doChooseAccounts');

		$this->assertEquals(self::sortIds([$eLineFirst['id'], $eLineLast['id']]), self::sortIds(array_keys($form['input']['accountQuery'])), 'chaque champ envoie son texte');

		$this->assertEquals(\FailAction::class.' preaccounting\Purchase::accountNumber.empty', $this->submit($form, []), 'aucun champ rempli');
		$this->assertEquals('accountNumber['.$data->cLine->first()['id'].']', $this->wrapperFailed, 'le refus est sous le premier champ');

		$choose = fn(string $first, string $last): array => ['accountNumber' => [$eLineFirst['id'] => $first, $eLineLast['id'] => $last]];
		$getAccountNumbers = fn(): array => [\invoicing\LineLib::getById($eLineFirst['id'])['accountNumber'], \invoicing\LineLib::getById($eLineLast['id'])['accountNumber']];

		foreach([
			'preaccounting\Purchase::accountNumber.empty' => ['', ''],
			'invoicing\Line::accountNumber.classes' => ['606', '108'],
		] as $fail => [$first, $last]) {
			$this->assertEquals(\FailAction::class.' '.$fail, $this->submit($form, $choose($first, $last)), $first.' et '.$last.' : refusé');
			$this->assertEquals([NULL, NULL], $getAccountNumbers(), 'aucun n\'est écrit');
		}

		$this->assertEquals(\FailAction::class.' preaccounting\Purchase::accountNumber.empty', $this->submit($form, $choose('606', '') + ['accountQuery' => [$eLineFirst['id'] => '606 Achats', $eLineLast['id'] => '6061']]), 'un compte tapé sans être choisi dans la liste');
		$this->assertEquals('accountNumber['.$eLineLast['id'].']', $this->wrapperFailed, 'le refus est sous son champ');
		$this->assertEquals([NULL, NULL], $getAccountNumbers(), 'le compte choisi à côté n\'est pas écrit');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, $choose('606', '') + ['accountQuery' => [$eLineFirst['id'] => '606 Achats', $eLineLast['id'] => '']]), 'un seul compte est accepté');
		$this->assertEquals(['606', NULL], $getAccountNumbers(), 'l\'article laissé vide reste à traiter');
		$this->assertEquals([$eLineLast['id']], array_values($this->openTask('purchases', $link)->cLine->getIds()), 'il ne reste que lui');

		$this->assertEquals(\FailAction::class.' preaccounting\Purchase::rowGone', $this->submit($form, $choose('607', '607')), 'le même envoi, une fois un article réglé');
		$this->assertEquals(['606', NULL], $getAccountNumbers(), 'ne change rien');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['accountNumber' => [$eLineLast['id'] => '607']]), 'le dernier compte est accepté');
		$this->assertEquals(['606', '607'], $getAccountNumbers(), 'et écrit');

		$this->assertTaskIsOver('purchases', $link);

	}

	/** Les règlements à traiter ont une fenêtre par sorte, qui n'écarte que ce qu'elle montre. */
	public function testPendingByType(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		$payments = ['invoice' => [], 'sale' => []];
		$unpaid = [];

		for($i = 0; $i < 2; $i++) {
			$payments['invoice'][] = $this->createPayment($this->createInvoiceOfTwoSales(), 30.00, $this->getMethodTransfer())['id'];
			$payments['sale'][] = $this->createPayment($this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE), 60.00, $this->getMethodTransfer())['id'];
			$unpaid[] = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE)['id'];
		}

		$this->setClock('2026-12-20 10:00:00');

		$links = array_column($this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:payments', '2026-10'), NULL, 'type');
		$this->assertEquals(['invoice', 'sale'], array_keys($links), 'une ligne par sorte');

		foreach(['invoice', 'sale'] as $type) {
			$this->assertEquals(self::sortIds($payments[$type]), self::sortIds($this->openTask('payments', $links[$type])->cPayment->getIds()), $type.' : ses seuls règlements');
		}

		$linkSales = $this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:sales', '2026-10')[0];
		$this->assertEquals(self::sortIds($unpaid), self::sortIds($this->openTask('sales', $linkSales)->cSale->getIds()), 'les ventes sans règlement');

		$form = $this->getForm($this->renderTask('payments', $this->openTask('payments', $links['sale'])), 'preaccounting/task:doReconciliate');
		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['ignore' => array_fill_keys($payments['sale'], 'payment')]), 'la fenêtre se relit');
		$this->assertEquals('Payment::accountingIgnoredAll', $this->fqnReloaded, 'le message parle de règlements');
		$this->assertEquals([0, 2, 0], [$this->countIgnored($payments['invoice']), $this->countIgnored($payments['sale']), $this->countSalesIgnored($unpaid)], 'les seuls règlements de ventes');
		$this->assertTaskIsOver('payments', $links['sale'], '2026-10');

		$form = $this->getForm($this->renderTask('sales', $this->openTask('sales', $linkSales)), 'preaccounting/task:doPay');
		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['ignore' => array_fill_keys($unpaid, 'sale')]), 'la fenêtre se relit');
		$this->assertEquals('Sale::accountingIgnoredAll', $this->fqnReloaded, 'le message parle de ventes');
		$this->assertEquals([0, 2], [$this->countIgnored($payments['invoice']), $this->countSalesIgnored($unpaid)], 'les seules ventes sans règlement');
		$this->assertTaskIsOver('sales', $linkSales, '2026-10');

		$this->assertEquals(self::sortIds($payments['invoice']), self::sortIds($this->openTask('payments', $links['invoice'])->cPayment->getIds()), 'les règlements de factures attendent encore');

		$this->assertEquals(\NotExpectedAction::class.' Invalid type', $this->executePageAction('preaccounting/sale:doIgnoreAccountingAll', ['month' => '2026-10', 'type' => 'cash']), 'une sorte inconnue est refusée');
		$this->assertEquals(0, $this->countIgnored($payments['invoice']), 'sans rien écarter');

	}

	/**
	 * Les règlements d'un mois se rapprochent par un seul envoi : l'opération du même montant est proposée quand elle est
	 * seule, plusieurs opérations se partagent un règlement, et une ligne vide reste à traiter.
	 */
	public function testPaymentsReconciled(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		$createPayment = fn(float $amount) => $this->createPayment($this->createSaleWithItems([[$amount, 20.0]], withPayment: FALSE), $amount, $this->getMethodTransfer())['id'];
		$createCashflow = fn(float $amount) => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor')['id'];

		[$alone, $twice, $shared, $ignored] = [$createPayment(61.00), $createPayment(45.00), $createPayment(103.00), $createPayment(17.00)];
		[$cashflowAlone, $cashflowTwice, , $cashflowFirst, $cashflowLast] = [$createCashflow(61.00), $createCashflow(45.00), $createCashflow(45.00), $createCashflow(72.00), $createCashflow(31.00)];

		$this->setClock('2026-12-20 10:00:00');

		$link = $this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:payments', '2026-10')[0];
		$data = $this->openTask('payments', $link);

		$proposed = [];

		foreach($data->cPayment as $ePayment) {
			$proposed[$ePayment['id']] = $ePayment['eCashflowProposed']->empty() ? NULL : $ePayment['eCashflowProposed']['id'];
		}

		$this->assertEquals([$alone => $cashflowAlone, $twice => NULL, $shared => NULL, $ignored => NULL], $proposed, 'seule l\'opération sans rivale est proposée');

		$form = $this->getForm($this->renderTask('payments', $data), 'preaccounting/task:doReconciliate');

		foreach([
			'cashflow.selectedOne' => [$alone => [''], $twice => ['']],
			'concurrent' => [$alone => [$cashflowAlone], $twice => [$cashflowAlone]],
		] as $fail => $cashflows) {
			$this->assertEquals(\FailAction::class.' bank\Reconciliation::'.$fail, $this->submit($form, ['cashflow' => $cashflows]), $fail);
		}

		$this->assertEquals([], $this->getCashflowsOfPayments([$alone, $twice]), 'aucun refus n\'écrit');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, [
			'cashflow' => [$alone => [$cashflowAlone], $twice => [''], $shared => [$cashflowFirst, $cashflowLast]],
			'ignore' => [$ignored => 'payment'],
		]), 'l\'envoi est accepté');

		$this->assertEquals([$alone => $cashflowAlone, $shared => $cashflowFirst], $this->getCashflowsOfPayments([$alone, $twice, $shared, $ignored]), 'chacun à son opération');
		$this->assertEquals([72.00, 31.00], [\payment\PaymentLib::getById($shared)['amountIncludingVat'], \payment\Payment::model()->select('amountIncludingVat')->whereCashflow($cashflowLast)->get()['amountIncludingVat']], 'le règlement partagé entre les deux opérations');
		$this->assertEquals(1, $this->countIgnored([$alone, $twice, $shared, $ignored]), 'un seul est ignoré');

		$this->assertEquals([$twice], array_values($this->openTask('payments', $link)->cPayment->getIds()), 'la ligne vide reste seule à traiter');

		$this->assertEquals(\FailAction::class.' bank\Reconciliation::concurrent', $this->submit($form, ['cashflow' => [$alone => [$cashflowTwice]]]), 'un règlement traité entre-temps est refusé');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['ignore' => [$twice => 'customer']]), 'le client est écarté');
		$this->assertTaskIsOver('payments', $link, '2026-10');

	}

	/**
	 * Une opération n'est proposée que si rien d'autre ne peut y prétendre, y compris ce que la fenêtre ne montre pas : un
	 * règlement d'un autre mois ou d'un autre type, un chèque du cahier, une autre facture que la banque propose.
	 */
	public function testAProposalLooksBeyondTheWindow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$createSale = fn(float $amount) => $this->createSaleWithItems([[$amount, 20.0]], withPayment: FALSE);
		$createCashflow = fn(float $amount) => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor');

		$this->setClock('2026-10-20 10:00:00');

		$payments = [];
		$cashflows = [];

		foreach(['sans rival' => 61.00, 'autre mois' => 45.00, 'autre type' => 30.00, 'chèque' => 52.00, 'espèces' => 53.00, 'trop loin' => 54.00, 'autre facture' => 55.00] as $case => $amount) {
			$payments[$case] = $this->createPayment($createSale($amount), $amount, $this->getMethodTransfer())['id'];
			$cashflows[$case] = $createCashflow($amount);
		}

		$this->createPayment($this->createInvoiceOfTwoSales(), 30.00, $this->getMethodTransfer());
		$this->createPayment($createSale(52.00), 52.00, $this->getMethodCheck());
		$this->createPayment($createSale(53.00), 53.00, \payment\MethodLib::getByFqn($this->getStructureAccounting(), \payment\MethodLib::CASH));

		// Sans SuggestionLib : le calcul choisirait la facture, que le cas désigne
		$eSuggestion = new Suggestion([
			'cashflow' => $cashflows['autre facture'],
			'invoice' => $this->createInvoiceOfTwoSales(),
			'paymentMethod' => $this->getMethodTransfer(),
			'status' => Suggestion::WAITING,
			'reason' => new \Set(Suggestion::AMOUNT),
			'source' => Suggestion::INVOICE,
			'weight' => 1,
		]);

		Suggestion::model()->insert($eSuggestion);

		$this->setClock('2026-11-10 10:00:00');
		$this->createPayment($createSale(45.00), 45.00, $this->getMethodTransfer());

		$this->setClock('2026-11-25 10:00:00');
		$this->createPayment($createSale(54.00), 54.00, $this->getMethodTransfer());

		$this->setClock('2026-12-20 10:00:00');

		$link = array_values(array_filter($this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:payments', '2026-10'), fn($link) => $link['type'] === 'sale'))[0];

		$proposed = [];

		foreach($this->openTask('payments', $link)->cPayment as $ePayment) {
			$proposed[$ePayment['id']] = $ePayment['eCashflowProposed']->empty() ? NULL : $ePayment['eCashflowProposed']['id'];
		}

		foreach($payments as $case => $payment) {
			$isProposed = in_array($case, ['sans rival', 'espèces', 'trop loin'], TRUE);
			$this->assertEquals($isProposed ? $cashflows[$case]['id'] : NULL, $proposed[$payment], $case);
		}

	}

	/** Une facture payée en deux virements : son règlement se partage entre eux, et ce qu'ils ne couvrent pas attend encore. */
	public function testAnInvoicePaidByTwoTransfers(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		$eInvoice = $this->createInvoiceOfTwoSales();
		$payment = $this->createPayment($eInvoice, 120.00, $this->getMethodTransfer())['id'];
		[$cashflowFirst, $cashflowLast] = [
			$this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 70.00, 'Premier virement du décor')['id'],
			$this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 40.00, 'Second virement du décor')['id'],
		];

		$this->setClock('2026-12-20 10:00:00');

		$link = array_values(array_filter($this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:payments', '2026-10'), fn($link) => $link['type'] === 'invoice'))[0];
		$data = $this->openTask('payments', $link);

		$this->assertTrue($data->cPayment->first()['isSplittable'], 'la fenêtre laisse ajouter une opération');

		$form = $this->getForm($this->renderTask('payments', $data), 'preaccounting/task:doReconciliate');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['cashflow' => [$payment => [$cashflowFirst, $cashflowLast]]]), 'l\'envoi est accepté');

		$cPayment = \payment\PaymentTransactionLib::getAll($eInvoice);

		$this->assertEquals([70.00, 40.00, 10.00], array_values($cPayment->getColumn('amountIncludingVat')), 'un règlement par virement, et le reste');
		$this->assertEquals([$cashflowFirst, $cashflowLast, NULL], array_map(fn($eCashflow) => $eCashflow->empty() ? NULL : $eCashflow['id'], array_values($cPayment->getColumn('cashflow'))), 'chacun à son virement');
		$this->assertEquals([\selling\Invoice::PAID, 120.00], array_values(\selling\InvoiceLib::getById($eInvoice['id'])->extracts(['paymentStatus', 'paymentAmount'])), 'la facture reste réglée du même montant');

		$this->assertEquals([10.00], array_values($this->openTask('payments', $link)->cPayment->getColumn('amountIncludingVat')), 'le reste est seul à traiter');

	}

	/** Une opération refusée n'en laisse passer aucune, celle qui la précède comprise. */
	public function testPaymentsReconciledTogether(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		$sale = $this->createPayment($this->createSaleWithItems([[61.00, 20.0]], withPayment: FALSE), 61.00, $this->getMethodTransfer())['id'];
		$saleLast = $this->createPayment($this->createSaleWithItems([[45.00, 20.0]], withPayment: FALSE), 45.00, $this->getMethodTransfer())['id'];
		$cashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 61.00, 'Virement du décor')['id'];
		$cashflowDebit = $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -45.00, 'Achat du décor')['id'];

		$this->setClock('2026-12-20 10:00:00');

		$link = $this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:payments', '2026-10')[0];
		$form = $this->getForm($this->renderTask('payments', $this->openTask('payments', $link)), 'preaccounting/task:doReconciliate');

		$this->assertTrue(str_starts_with($this->submit($form, ['cashflow' => [$sale => [$cashflow], $saleLast => [$cashflowDebit]]]), \FailAction::class), 'un achat ne règle pas une vente');

		// Le refus annule aussi le décor : ce qui se cherche est un rapprochement écrit malgré lui
		$this->assertEquals(0, \bank\Reconciliation::model()->whereCashflow('IN', [$cashflow, $cashflowDebit])->count(), 'rien n\'est rapproché');

	}

	/**
	 * Les ventes sans règlement reçoivent le leur par un seul envoi, chacun à sa date : un moyen pour la vente
	 * entière, ou deux qui se la partagent. Une ligne vide reste à traiter.
	 */
	public function testSalesPaid(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		[$whole, $shared, $empty, $ignored] = array_map(fn(float $amount) => $this->createSaleWithItems([[$amount, 20.0]], withPayment: FALSE)['id'], [61.00, 37.50, 45.00, 17.00]);
		[$transfer, $check] = [$this->getMethodTransfer()['id'], $this->getMethodCheck()['id']];

		$this->setClock('2026-12-20 10:00:00');

		$link = $this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:sales', '2026-10')[0];
		$form = $this->getForm($this->renderTask('sales', $this->openTask('sales', $link)), 'preaccounting/task:doPay');

		foreach([
			'aucun choix' => ['empty', [$whole => [''], $shared => ['']], []],
			'un seul des deux moyens' => ['split', [$whole => [$transfer], $shared => [$transfer, '']], [$shared => '20']],
			'sans le montant du premier' => ['split', [$whole => [$transfer], $shared => [$transfer, $check]], [$shared => '']],
			'un premier montant égal à la vente' => ['split', [$whole => [$transfer], $shared => [$transfer, $check]], [$shared => '37.5']],
		] as $case => [$fail, $methods, $amounts]) {
			$this->assertEquals(\FailAction::class.' preaccounting\Sale::paymentMethod.'.$fail, $this->submit($form, ['method' => $methods, 'amount' => $amounts]), $case.' : refusé');
			$this->assertEquals([], $this->getPaymentsOfSales([$whole, $shared]), $case.' : rien n\'est écrit');
		}

		$this->assertEquals(['2026-10-05', '2026-10-05'], $form['input']['paidAt'][$whole] ?? NULL, 'la livraison est proposée comme date de chaque règlement');

		foreach([
			'sans date' => ['empty', ['', '2026-10-05']],
			'une date qui n\'existe pas' => ['check', ['2026-02-30', '2026-10-05']],
			'une date à venir' => ['future', ['2026-12-21', '2026-10-05']],
			'une date à venir pour le second' => ['future', ['2026-10-05', '2026-12-21']],
			'un seul jour pour deux règlements' => ['empty', ['2026-10-05']],
		] as $case => [$fail, $dates]) {
			$this->assertEquals(\FailAction::class.' payment\Payment::paidAt.'.$fail, $this->submit($form, [
				'method' => [$whole => [$transfer], $shared => [$transfer, $check]],
				'amount' => [$shared => '20'],
				'paidAt' => [$shared => $dates] + $form['input']['paidAt'],
			]), $case.' : refusé');
			$this->assertEquals([], $this->getPaymentsOfSales([$whole, $shared]), $case.' : rien n\'est écrit');
		}

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, [
			'method' => [$whole => [$transfer], $shared => [$transfer, $check], $empty => ['']],
			'amount' => [$shared => '20'],
			'paidAt' => [$shared => ['2026-10-05', '2026-12-20']] + $form['input']['paidAt'],
			'ignore' => [$ignored => 'sale'],
		]), 'l\'envoi est accepté');

		$this->assertEquals([
			[$whole, $transfer, 61.00, '2026-10-05'],
			[$shared, $transfer, 20.00, '2026-10-05'],
			[$shared, $check, 17.50, '2026-12-20'],
		], $this->getPaymentsOfSales([$whole, $shared, $empty, $ignored]), 'chaque vente a son règlement, au jour indiqué');
		$this->assertEquals([\selling\Sale::PAID, \selling\Sale::PAID], [\selling\SaleLib::getById($whole)['paymentStatus'], \selling\SaleLib::getById($shared)['paymentStatus']], 'et se lit payée');
		$this->assertEquals(1, $this->countSalesIgnored([$whole, $shared, $empty, $ignored]), 'une seule est ignorée');

		$this->assertEquals([$empty], array_values($this->openTask('sales', $link)->cSale->getIds()), 'la ligne vide reste seule à traiter');

		$this->assertEquals(\FailAction::class.' payment\Payment::concurrent', $this->submit($form, ['method' => [$whole => [$check]]]), 'une vente réglée entre-temps est refusée');
		$this->assertEquals(1, count($this->getPaymentsOfSales([$whole])), 'sans second règlement');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['ignore' => [$empty => 'customer']]), 'le client est écarté');
		$this->assertTaskIsOver('sales', $link, '2026-10');

	}

	/** Un virement reçu un autre mois que celui de la livraison est à traiter le mois où il a été reçu. */
	public function testSalePaidAnotherMonth(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-30 10:00:00');

		$sale = $this->createSaleWithItems([[61.00, 20.0]], withPayment: FALSE)['id'];
		$transfer = $this->getMethodTransfer()['id'];

		$this->setClock('2026-12-20 10:00:00');

		$link = $this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:sales', '2026-10')[0];
		$form = $this->getForm($this->renderTask('sales', $this->openTask('sales', $link)), 'preaccounting/task:doPay');
		$getMonths = fn(): array => array_map(fn(string $month): int => count($this->getLinks($this->renderGrid($month), 'preaccounting/task:payments', $month)), ['2026-10', '2026-11']);

		$this->assertEquals([0, 0], $getMonths(), 'aucun règlement n\'est à rapprocher');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['method' => [$sale => [$transfer]], 'paidAt' => [$sale => ['2026-11-05']]]), 'l\'envoi est accepté');
		$this->assertEquals([[$sale, $transfer, 61.00, '2026-11-05']], $this->getPaymentsOfSales([$sale]), 'le virement est noté au jour de sa réception');
		$this->assertEquals([0, 1], $getMonths(), 'il est à rapprocher en novembre, pas en octobre');

	}

	/**
	 * Une vente livrée le 30 décembre et payée en espèces le 5 janvier, de la fenêtre à la déclaration. Aucun rapprochement
	 * bancaire ne corrige la date d'un règlement en espèces : celle de la fenêtre décide de l'année de la recette et de la
	 * période de la taxe. 61 € à 20 %, soit 50,83 € hors taxe et 10,17 € de taxe.
	 */
	public function testCashReceivedTheNextYearInTheReceiptsBook(): void {
		$this->playCashAcrossYears(\financialYear\FinancialYear::CASH_RECEIPTS, '2026-01-05');
	}

	public function testCashReceivedTheNextYearInCashAccounting(): void {
		$this->playCashAcrossYears(\financialYear\FinancialYear::ACCOUNTING, '2026-01-05');
	}

	/** La même vente, la date proposée laissée telle quelle. */
	public function testCashReceivedOnDeliveryInTheReceiptsBook(): void {
		$this->playCashAcrossYears(\financialYear\FinancialYear::CASH_RECEIPTS, NULL);
	}

	public function testCashReceivedOnDeliveryInCashAccounting(): void {
		$this->playCashAcrossYears(\financialYear\FinancialYear::ACCOUNTING, NULL);
	}

	/** @param $paidAt la date saisie dans la fenêtre, NULL pour celle qu'elle propose */
	private function playCashAcrossYears(string $accountingMode, ?string $paidAt): void {

		$years = [];

		foreach(['2025-12' => '2025-12-30', '2026-01' => '2026-01-10'] as $month => $day) {

			$this->setClock($day.' 10:00:00');

			if($this->requireFinancialYear() === FALSE) {
				return;
			}

			$this->setAccountingMode($accountingMode);
			$this->setAccountingType(\financialYear\FinancialYear::CASH);
			\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$years[$month] = $this->getFinancialYear();

		}

		$this->assertDiffer($years['2025-12']['id'], $years['2026-01']['id'], 'les deux mois sont dans deux exercices');

		$this->setVatChargeability(\structure\Configuration::CASH);
		$before = $this->readRevenueAndTax($years);
		$this->eFinancialYearShown = new \financialYear\FinancialYear();

		$this->setClock('2025-12-30 10:00:00');

		$eRegister = $this->getRegister();
		$cash = $eRegister['paymentMethod']['id'];
		$sale = $this->createSaleWithItems([[61.00, 20.0]], withPayment: FALSE)['id'];

		$this->setClock('2026-01-10 10:00:00');
		$this->eFinancialYearShown = $years['2025-12'];

		$link = $this->getLinks($this->renderGrid('2025-12'), 'preaccounting/task:sales', '2025-12')[0];
		$form = $this->getForm($this->renderTask('sales', $this->openTask('sales', $link)), 'preaccounting/task:doPay');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['method' => [$sale => [$cash]]] + ($paidAt === NULL ? [] : ['paidAt' => [$sale => [$paidAt]]])), 'le règlement est enregistré');

		$date = $paidAt ?? '2025-12-30';
		$this->assertEquals([[$sale, $cash, 61.00, $date]], $this->getPaymentsOfSales([$sale]), 'il est daté du '.$date);

		$payment = \payment\Payment::model()->select('id')->whereSale($sale)->whereStatus(\payment\Payment::PAID)->get()['id'];

		$this->assertDiffer(\FailAction::class, $this->executePageAction('cash/suggestion:doImport', ['id' => $eRegister['id'], 'source' => \cash\Cash::SELL_SALE, 'reference' => $payment]), 'il entre dans le cahier');

		$cCash = \cash\Cash::model()->select('id', 'date', 'amountIncludingVat')->whereSale($sale)->getCollection();
		$this->assertEquals([[$date, 61.00]], array_values($cCash->makeArray(fn($eCash) => [$eCash['date'], $eCash['amountIncludingVat']])), 'une ligne au cahier, le même jour');

		\cash\CashLib::validateUntilDate($eRegister, '2026-01-10');

		$expected = substr($date, 0, 7);

		foreach($years as $month => $eFinancialYear) {

			$this->eFinancialYearShown = $eFinancialYear;

			$this->executePageAction('preaccounting/sale:doImportMonth', ['month' => $month, 'origin' => 'grid']);

		}

		$written = $this->readRevenueAndTax($years);

		foreach($years as $month => $eFinancialYear) {
			$this->assertEquals(
				($month === $expected) ? [50.83, 10.17] : [0.0, 0.0],
				[round($written[$month][0] - $before[$month][0], 2), round($written[$month][1] - $before[$month][1], 2)],
				$month.' : la recette au journal et la taxe déclarée'
			);
		}

		$hash = \cash\Cash::model()->select('accountingHash')->whereSale($sale)->get()['accountingHash'];
		$this->assertDiffer(NULL, $hash, 'la ligne du cahier est importée');
		$this->assertEquals([$date], array_values(array_unique(\journal\Operation::model()->select('date')->whereHash($hash)->getCollection()->getColumn('date'))), 'ses écritures sont datées du règlement');

	}

	/**
	 * La recette écrite au journal et la taxe déclarée au taux normal, pour chaque mois.
	 *
	 * @param array<string, \financialYear\FinancialYear> $years
	 * @return array<string, array{0: float, 1: float}>
	 */
	private function readRevenueAndTax(array $years): array {

		$values = [];

		foreach($years as $month => $eFinancialYear) {

			$this->eFinancialYearShown = $eFinancialYear;
			$revenue = 0.0;

			foreach(\journal\Operation::model()
				->select('type', 'amount')
				->whereDate('>=', $month.'-01')
				->whereDate('<=', $month.'-31')
				->whereAccountLabel('LIKE', '70%')
				->getCollection() as $eOperation) {
				$revenue += ($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount'];
			}

			$tax = \vat\VatLib::getVatDataDeclaration(
				$this->getStructureAccounting(),
				$eFinancialYear,
				\vat\VatLib::getSearchForPeriod($month.'-01', $month.'-31'),
				precision: 2,
				eFinancialYearCerfa: (clone $eFinancialYear)->merge(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]),
			)['0207'] ?? 0.0;

			$values[$month] = [$revenue, (float)$tax];

		}

		return $values;

	}

	/** La vente qui attendait un chèque n'en garde pas la trace à côté du règlement reçu. */
	public function testExpectedPaymentIsReplaced(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		$eSale = $this->createSaleWithItems([[61.00, 20.0]], withPayment: FALSE);
		\payment\PaymentTransactionLib::updateNotPaidMethod($eSale, $this->getMethodCheck());
		$this->assertEquals(1, \payment\PaymentTransactionLib::getAll($eSale)->count(), 'un règlement est attendu');

		$this->setClock('2026-12-20 10:00:00');

		$link = $this->getLinks($this->renderGrid('2026-10'), 'preaccounting/task:sales', '2026-10')[0];
		$form = $this->getForm($this->renderTask('sales', $this->openTask('sales', $link)), 'preaccounting/task:doPay');

		$this->assertEquals(\ReloadLayerAction::class, $this->submit($form, ['method' => [$eSale['id'] => [$this->getMethodTransfer()['id']]]]), 'l\'envoi est accepté');
		$this->assertEquals([[$eSale['id'], $this->getMethodTransfer()['id'], 61.00, '2026-10-05']], $this->getPaymentsOfSales([$eSale['id']]), 'le virement est noté');
		$this->assertEquals(1, \payment\PaymentTransactionLib::getAll($eSale)->count(), 'à la place du chèque attendu');

	}

	/** @return list<array{0: int, 1: int, 2: float, 3: string}> la vente, le moyen, le montant et la date de chaque règlement payé */
	private function getPaymentsOfSales(array $saleIds): array {

		$payments = [];

		foreach(\payment\Payment::model()
			->select('id', 'sale', 'method', 'amountIncludingVat', 'paidAt')
			->whereSale('IN', $saleIds)
			->whereStatus(\payment\Payment::PAID)
			->sort(['sale' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection() as $ePayment) {
			$payments[] = [$ePayment['sale']['id'], $ePayment['method']['id'], $ePayment['amountIncludingVat'], $ePayment['paidAt']];
		}

		return $payments;

	}

	/** @return array<int, int> l'opération bancaire des règlements qui en ont une */
	private function getCashflowsOfPayments(array $paymentIds): array {

		$cashflowIds = [];

		foreach(\payment\Payment::model()->select('id', 'cashflow')->whereId('IN', $paymentIds)->whereCashflow('!=', NULL)->sort('id')->getCollection() as $ePayment) {
			$cashflowIds[$ePayment['id']] = $ePayment['cashflow']['id'];
		}

		return $cashflowIds;

	}
	/**
	 * À l'engagement, un règlement dont la facture n'est pas importée est à débloquer : la fenêtre mène au mois de la
	 * facture, et la ligne disparait une fois celle-ci importée.
	 */
	public function testPaymentAwaitingItsInvoice(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$monthInvoice = substr($this->getFinancialYear()['startDate'], 0, 7);

		if($this->assertDecorPresent($monthInvoice < self::MONTH, 'un exercice commencé avant décembre, où la facture précède son règlement') === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		[, $ePayment] = $this->createInvoiceReconciled([[120.00, 20.0]], 144.00);

		$links = $this->getLinks($this->renderGrid(), 'preaccounting/task:blocked');

		$this->assertEquals([self::MONTH.'-01'], array_column($links, 'from'), 'une ligne, au mois du règlement');
		$this->assertEquals([], $this->getLinks($this->renderGrid($monthInvoice), 'preaccounting/task:blocked', $monthInvoice), 'aucune au mois de la facture, prête');

		$data = $this->openTask('blocked', $links[0]);

		$this->assertEquals([$ePayment['id']], $data->cElement->getColumn('id'), 'la fenêtre montre ce règlement');
		$this->assertEquals([ImportLib::IGNORED_DOCUMENT_NOT_IMPORTED], $data->cElement->getColumn('ignoredReason'), 'et la raison qui le retient');
		$this->assertTrue(str_contains($this->renderTask('blocked', $data), $monthInvoice), 'avec un lien vers le mois de la facture');

		ImportLib::doMonth($this->getStructureAccounting(), ResumeLib::getImportSummary($this->getStructureAccounting(), $this->getFinancialYear())['months'][$monthInvoice]);

		$this->assertEquals([], $this->getLinks($this->renderGrid(), 'preaccounting/task:blocked'), 'la facture importée, plus rien à débloquer');
		$this->assertTaskIsOver('blocked', $links[0]);

	}


	/** Le mois en cours n'a pas de règlement à traiter : ses ventes peuvent encore être réglées. */
	public function testPendingWaitsForTheEndOfTheMonth(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$this->createSaleWithItems([[60.00, 20.0]], eMethod: $this->getMethodTransfer());
		$this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);

		foreach(['payments', 'sales'] as $task) {

			$link = ['from' => '2026-10-01', 'type' => 'sale'];

			$this->setClock('2026-10-31 10:00:00');
			$this->assertTaskIsOver($task, $link, '2026-10');

			$this->setClock('2026-11-01 10:00:00');
			$this->assertEquals(1, ($task === 'payments' ? $this->openTask($task, $link)->cPayment : $this->openTask($task, $link)->cSale)->count(), $task.' : le mois fini, la fenêtre s\'ouvre');

		}

	}

	/**
	 * Les opérations bancaires ouvertes pour un règlement à rapprocher le gardent d'un compte à l'autre : son opération
	 * peut être sur un autre compte que celui qui s'ouvre.
	 */
	public function testReconciliationKeepsThePaymentAcrossBankAccounts(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$ePayment = $this->createPayment($this->createInvoiceOfTwoSales(), 30.00, $this->getMethodTransfer());
		$this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 30.00, 'Virement du décor');

		$eBankAccountOther = new \bank\BankAccount(['description' => 'Autre compte du décor', 'accountNumber' => '5128']);
		\bank\BankAccountLib::create($eBankAccountOther);

		$this->setClock('2026-12-20 10:00:00');

		$input = ['payment' => (string)$ePayment['id'], 'month' => '2026-10'];

		$tabs = $this->getQueries($this->renderCashflows($input), 'banque/operations', 'bankAccount');
		$this->assertTrue(count($tabs) >= 2, 'un onglet par compte');

		foreach($tabs as $tab) {
			$this->assertEquals([$input['payment'], $input['month']], [$tab['payment'] ?? NULL, $tab['month'] ?? NULL], 'l\'onglet du compte '.$tab['bankAccount'].' garde le règlement et son mois');
		}

		$this->assertEquals([['bankAccount']], array_values(array_unique(array_map(array_keys(...), $this->getQueries($this->renderCashflows([]), 'banque/operations', 'bankAccount')), SORT_REGULAR)), 'sans règlement, un onglet ne garde rien');

	}

	/** Une vente réglée depuis une fenêtre y ramène, depuis sa fiche elle la recharge. */
	public function testSaleSettledReturnsToTheWindow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		foreach(['import' => \BackAction::class, '' => \ReloadAction::class] as $origin => $action) {

			$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);

			$this->assertEquals($action, $this->executePageAction('selling/sale:doUpdatePaymentCollection', [
				'id' => $eSale['id'],
				'payment' => ['', ''],
				'method' => [$this->getMethodCheck()['id']],
				'status' => [\payment\Payment::PAID],
				'amountIncludingVat' => [60.00],
				'paidAt' => [\Clock::date()],
				'origin' => $origin,
			]), 'origine « '.$origin.' »');

			$this->assertEquals(\selling\Sale::PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], 'et la vente est réglée');

		}

	}

	/** Un cahier à valider mène à sa page, au mois de la ligne, relié à un partenaire ou non, et sa flèche ramène à l'import. */
	public function testRegisterToValidate(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createItemCashed(20.0, withAccount: TRUE);

		$eRegister = $this->getRegister();
		$getLinks = fn() => array_values(array_filter($this->getQueries($this->renderGrid(), 'cahier-de-caisse'), fn($link) => $link['month'] === self::MONTH));

		$this->assertEquals([], $getLinks(), 'un cahier validé cette année n\'a rien à valider');

		// Sans validateUntilDate(), qui n'avance qu'avec les opérations validées : la date d'un cahier repris d'une année sur l'autre
		\cash\Register::model()->update($eRegister, ['closedAt' => '2025-12-31']);

		$link = ['register' => (string)$eRegister['id'], 'month' => self::MONTH, 'importOrigin' => self::MONTH];
		$this->assertEquals([$link], $getLinks(), 'la ligne ouvre le cahier au mois à valider');

		$getBack = function(array $input): string {

			$data = new \stdClass();
			$this->assertEquals(\ViewAction::class, $this->executePageAction('@/cahier-de-caisse', $input, 'GET', $data), 'le cahier s\'ouvre');

			return new \cash\HeaderUi()->getHeader($data->eRegisterCurrent, '', $data->eProofOrigin, $data->monthImport, $data->eFinancialYearImport);

		};

		$this->assertEquals([['month' => self::MONTH]], $this->getQueries($getBack($link), 'import/ventes:synthese'), 'sa flèche ramène au mois de l\'import');

		$this->assertEquals([['month' => '2026-11']], $this->getQueries($getBack(['importOrigin' => '2026-11'] + $link), 'import/ventes:synthese'), 'ouvert à un mois plus tardif, le cahier ramène au mois d\'où l\'on vient');
		$this->assertEquals([], $this->getQueries($getBack(['importOrigin' => 'octobre'] + $link), 'import/ventes:synthese'), 'une valeur qui n\'est pas un mois ne mène nulle part');

		unset($link['importOrigin']);
		$this->assertEquals([], $this->getQueries($getBack($link), 'import/ventes:synthese'), 'ouvert d\'ailleurs, elle n\'y mène pas');

		// Sans relier de compte SumUp, que le partenaire devrait confirmer : seul le lien compte ici
		\cash\Register::model()->update($eRegister, ['sumup' => random_int(1000000, 9999999)]);

		$this->assertEquals(1, count($getLinks()), 'relié à un partenaire, la ligne mène à la même page');

	}

	/**
	 * Qui consulte la comptabilité sans la gérer lit les mêmes lignes, qui nomment le problème et n'ouvrent ni fenêtre ni
	 * écran où il n'a rien à faire.
	 */
	public function testReader(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$eItem = $this->createItemCashed(20.0);

		$this->setClock('2026-12-20 10:00:00');

		$h = $this->renderGrid('2026-10');

		$this->assertEquals(1, count($this->getLinks($h, 'preaccounting/task:accounts', '2026-10')), 'qui gère ouvre la fenêtre');

		$labels = $this->getRowLabels($h);
		$this->assertTrue(count($labels) >= 2, 'le cahier et la vente ont leur ligne');

		$this->connectAuthorAs(\structure\Role::LIMITED);

		$h = $this->renderGrid('2026-10');

		$this->assertEquals(count($labels), count($this->getRowLabels($h)), 'qui consulte a les mêmes lignes');
		$this->assertEquals([], array_values(array_filter($this->getRowLabels($h), fn($label) => preg_match('/^(Choisir|Renseigner|Rapprocher)/', $label) === 1)), 'sans geste annoncé');
		$this->assertFalse(str_contains($h, 'preaccounting/task:'), 'aucune fenêtre pour qui consulte');

		foreach(['import/ventes', 'import/ventes:regulariser', 'import/achats', 'import/banque', 'cash/register:update', 'cahier-de-caisse'] as $path) {
			$this->assertEquals([], $this->getQueries($h, $path), 'ni l\'écran '.$path);
		}

		foreach(['accounts' => ['type' => 'cash', 'register' => $this->getRegister()['id']], 'walletAccounts' => [], 'purchases' => [], 'payments' => ['type' => 'sale'], 'sales' => [], 'bank' => []] as $task => $input) {
			$action = $this->executePageAction('preaccounting/task:'.$task, ['from' => '2026-10-01'] + $input, 'GET');
			$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), $task.' est refusée, rendu : '.$action);
		}

		$this->assertEquals(NULL, $this->getAccountNumber($eItem), 'et rien n\'est écrit');

	}

	/** Une adresse et un envoi ne désignent que ce que la structure a, dans l'exercice affiché. */
	public function testForeignKeys(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eItem = $this->createItemCashed(20.0);

		$link = $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0];
		$h = $this->renderTask('accounts', $this->openTask('accounts', $link));
		$form = $this->getForm($h, 'preaccounting/sale:doChooseAccounts');

		$registerId = (string)(\cash\Register::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'] + 1);

		foreach([
			['register' => $registerId] + $link,
			['from' => '2024-12-01'] + $link,
			['from' => 'decembre'] + $link,
		] as $input) {
			$this->assertTrue(str_starts_with($this->executePageAction('preaccounting/task:accounts', $input, 'GET'), \NotExistsAction::class), 'la fenêtre n\'existe pas : '.json_encode($input));
			$this->assertTrue(str_starts_with($this->submit(['input' => array_intersect_key($input, ['register' => TRUE, 'from' => TRUE]) + $form['input']] + $form, $this->chooseAccounts($h, '707')), \NotExistsAction::class), 'le geste non plus');
		}

		$this->assertEquals(\NotExpectedAction::class.' Invalid type', $this->executePageAction('preaccounting/task:accounts', ['type' => 'bank'] + $link, 'GET'), 'une source sans article est refusée');

		$eItemForeign = \selling\Item::model()
			->select(['id', 'accountNumber'])
			->whereStructure('!=', $this->eStructure)
			->whereAccountNumber(NULL)
			->get();

		if($this->assertDecorPresent($eItemForeign->notEmpty(), 'un article sans compte d\'une autre structure') === FALSE) {
			return;
		}

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::rowGone', $this->submit($form, ['privateAccountNumber' => ['item-'.$eItemForeign['id'] => '707'] + $this->chooseAccounts($h, '707')['privateAccountNumber']]), 'il n\'est dans aucun rang');
		$this->assertEquals([NULL, NULL], [$this->getAccountNumber($eItemForeign), $this->getAccountNumber($eItem)], 'et rien n\'est écrit, ni chez l\'autre ni ici');

	}

	/**
	 * Dans l'aperçu d'un mois, le compte d'une vente se change sur ses articles : tous ses règlements le lisent, et ni le
	 * produit, ni une autre vente du même produit ne le prennent.
	 */
	public function testPreviewChangesTheAccountOfASale(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eProduct = $this->createProduct('Produit de l\'aperçu');
		// Sans build() : le compte de départ du cas
		\product\Product::model()->update($eProduct, ['privateAccountNumber' => '707', 'proAccountNumber' => '707']);

		$eSale = $this->createSaleWithItems([[60.00, 20.0, $eProduct]], withPayment: FALSE);
		$this->reconciliateSalePayment($this->createPayment($eSale, 40.00, $this->getMethodTransfer()), 'le premier règlement');
		$this->reconciliateSalePayment($this->createPayment($eSale, 20.00, $this->getMethodTransfer()), 'le second règlement');

		$eSaleOther = $this->createSaleWithItems([[60.00, 20.0, $eProduct]], withPayment: FALSE);
		$this->reconciliateSalePayment($this->createPayment($eSaleOther, 60.00, $this->getMethodTransfer()), 'le règlement de l\'autre vente');

		$key = 'sale-'.$eSale['id'].'-70700000';
		$keyOther = 'sale-'.$eSaleOther['id'].'-70700000';

		[$form, $keys] = $this->openPreview();

		$this->assertEquals([$key => 2, $keyOther => 1], array_intersect_key($keys, [$key => TRUE, $keyOther => TRUE]), 'un compte à changer par règlement');

		foreach([
			'preaccounting\Sale::accountNumber.class' => [$key => '108'],
			'preaccounting\Sale::accountNumber.empty' => [$key => ''],
			'preaccounting\Import::accountGone' => [$key => '708', 'sale-'.$eSale['id'].'-70800000' => '706'],
		] as $fail => $accountNumbers) {
			$this->assertEquals(\FailAction::class.' '.$fail, $this->savePreview($form, ['privateAccountNumber' => $accountNumbers]), 'refusé');
			$this->assertEquals('707', $this->getAccountRead($eSale), $fail.' : rien n\'est écrit');
		}

		$this->assertEquals(\ReloadAction::class, $this->savePreview($form, ['privateAccountNumber' => [$key => '708']]), 'enregistré sans importer');
		$this->assertEquals(['708', '707'], [$this->getAccountRead($eSale), $this->getAccountRead($eSaleOther)], 'sur cette vente seulement');
		$this->assertEquals('707', \product\Product::model()->select('privateAccountNumber')->whereId($eProduct)->get()['privateAccountNumber'], 'le produit garde son compte');

		[, $keys] = $this->openPreview();
		$this->assertEquals([0, 2], [$keys[$key] ?? 0, $keys['sale-'.$eSale['id'].'-70800000'] ?? 0], 'les deux règlements prennent le nouveau compte');

		$this->assertEquals(\FailAction::class.' preaccounting\Import::accountGone', $this->savePreview($form, ['privateAccountNumber' => [$key => '706']]), 'le même envoi depuis une page restée ouverte');

	}

	/** Une facture de deux ventes change les articles des deux ; un document à deux comptes n'en change qu'un. */
	public function testPreviewChangesOneAccountOfTheDocument(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eInvoice = $this->createInvoiceOfTwoSales();
		// Le numéro, posé à la génération du PDF : sans lui, la facture ne s'importe pas
		\selling\InvoiceLib::associateDocument($eInvoice);
		$this->setItemAccounts($eInvoice['sales'], '707');
		$this->reconcilePayment(\bank\Reconciliation::INVOICE, $this->createPayment($eInvoice, 120.00, $this->getMethodTransfer()), 120.00);

		$eSale = $this->createSaleWithItems([[60.00, 20.0], [30.00, 10.0]], withPayment: FALSE);
		$this->setItemAccounts([$eSale['id']], '707');
		\selling\Item::model()->whereSale($eSale)->whereVatRate(10.0)->update(['accountNumber' => '706']);
		$this->reconciliateSalePayment($this->createPayment($eSale, 90.00, $this->getMethodTransfer()), 'le règlement de la vente');

		[$form, $keys] = $this->openPreview();
		ksort($keys);

		$this->assertEquals([
			'invoice-'.$eInvoice['id'].'-70700000' => 1,
			'sale-'.$eSale['id'].'-70600000' => 1,
			'sale-'.$eSale['id'].'-70700000' => 1,
		], $keys, 'un compte pour la facture, deux pour la vente');

		$this->assertEquals(\ReloadAction::class, $this->savePreview($form, ['privateAccountNumber' => [
			'invoice-'.$eInvoice['id'].'-70700000' => '708',
			'sale-'.$eSale['id'].'-70600000' => '7088',
		]]), 'les deux documents');

		$this->assertEquals(['708', '708'], $this->getItemAccounts($eInvoice['sales']), 'les deux ventes de la facture');
		$this->assertEquals(['707', '7088'], $this->getItemAccounts([$eSale['id']]), 'l\'autre compte de la vente reste');

	}

	/** Un achat se change sur la ligne de sa facture, et un compte refusé retient aussi la vente changée avec lui. */
	public function testPreviewChangesTheAccountOfAPurchase(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eLine = $this->createLineWithoutAccount(20.0);
		\invoicing\Line::model()->update($eLine, ['accountNumber' => '606']); // Sans build() : le compte de départ du cas

		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->setItemAccounts([$eSale['id']], '707');
		$this->reconciliateSalePayment($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 'le règlement de la vente');

		$keyPurchase = 'invoicing-'.$eLine['invoicing']['id'].'-60600000';
		$keySale = 'sale-'.$eSale['id'].'-70700000';

		[$form, $keys] = $this->openPreview();
		$this->assertEquals([1, 1], [$keys[$keyPurchase] ?? 0, $keys[$keySale] ?? 0], 'l\'achat et la vente');

		$read = fn(): array => [\invoicing\LineLib::getById($eLine['id'])['accountNumber'], $this->getAccountRead($eSale)];

		$this->assertEquals(\FailAction::class.' invoicing\Line::accountNumber.classes', $this->savePreview($form, ['accountNumber' => [$keyPurchase => '108'], 'privateAccountNumber' => [$keySale => '708']]), 'le compte de l\'achat est refusé');
		$this->assertEquals(['606', '707'], $read(), 'aucun des deux n\'est écrit');

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.empty', $this->savePreview($form, ['accountNumber' => [$keyPurchase => '']]), 'un achat ne perd pas son compte');
		$this->assertEquals(['606', '707'], $read(), 'il le garde');

		$this->assertEquals(\FailAction::class.' preaccounting\Import::accountGone', $this->savePreview($form, ['accountNumber' => [$keySale => '607']]), 'une vente ne se change pas comme un achat');
		$this->assertEquals(['606', '707'], $read(), 'et rien n\'est écrit');

		$this->assertEquals(\ReloadAction::class, $this->savePreview($form, ['accountNumber' => [$keyPurchase => '607']]), 'le compte de l\'achat est accepté');
		$this->assertEquals(['607', '707'], $read(), 'l\'achat seulement');

	}

	/** « Importer » enregistre le compte changé avant d'importer : l'écriture est à ce compte. */
	public function testPreviewImportsTheChangedAccount(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->setItemAccounts([$eSale['id']], '707');
		$this->reconciliateSalePayment($this->createPayment($eSale, 60.00, $this->getMethodTransfer()), 'le règlement de la vente');

		[$form] = $this->openPreview();

		$count = fn(string $accountLabel): int => \journal\Operation::model()->whereAccountLabel($accountLabel)->count();
		$initial = [$count('70700000'), $count('70810000')];

		$this->assertEquals(\FailAction::class.' preaccounting\Sale::accountNumber.class', $this->submit($form, ['privateAccountNumber' => ['sale-'.$eSale['id'].'-70700000' => '108']]), 'un compte refusé');
		$this->assertEquals($initial, [$count('70700000'), $count('70810000')], 'n\'importe rien');

		$this->assertEquals(\JsonAction::class, $this->submit($form, ['privateAccountNumber' => ['sale-'.$eSale['id'].'-70700000' => '7081']]), 'le mois est importé');
		$this->assertEquals([$initial[0], $initial[1] + 1], [$count('70700000'), $count('70810000')], 'l\'écriture est au compte choisi');

	}

	private function readPreview(): \stdClass {

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/importer', ['from' => self::MONTH.'-01'], 'GET', $data), 'l\'aperçu s\'ouvre');

		return $data;

	}

	/** L'aperçu du mois : son formulaire, et le nombre d'écritures dont le compte peut être changé, par clé. */
	private function openPreview(): array {

		$data = $this->readPreview();

		$h = $this->asAuthor(fn() => new ImportUi()->getContent($data->eStructure, $data->month, $data->sources, $data->count));

		preg_match_all('/data-account="([^"]+)"/', $h, $matches);

		return [$this->getForm($h, 'preaccounting/sale:doImportMonth'), array_count_values($matches[1])];

	}

	/** « Enregistrer sans importer » envoie le même formulaire à sa route. */
	private function savePreview(array $form, array $input): string {

		return $this->submit(['path' => 'preaccounting/import:doSaveAccounts'] + $form, $input);

	}

	private function reconcilePayment(string $source, \payment\Payment $ePayment, float $amount): void {

		$fw = new \FailWatch();

		$eReconciliation = new \bank\Reconciliation(['source' => $source, 'payment' => $ePayment]);

		$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
			'source' => $source,
			'cashflow' => self::createCashflow(\bank\Cashflow::CREDIT, $amount, 'Règlement du décor')['id'],
			'payment' => $ePayment['id'],
			'paymentMethod' => $ePayment['method']['id'],
			'amount' => $ePayment['amountIncludingVat'],
		]);

		$this->assertTrue($fw->ok(), 'le règlement se rapproche, refus '.implode(', ', array_column($fw->get(), 1)));

		\bank\ReconciliationLib::create($eReconciliation);

	}

	/** Le compte que l'import lira sur l'unique article de la vente. */
	private function getAccountRead(\selling\Sale $eSale): ?string {

		return \selling\ItemLib::getBySale($eSale)->first()->getAccountNumber();

	}

	/** Sans build() : le compte de départ du cas, que l'article prend sinon du profil de la structure. */
	private function setItemAccounts(array $saleIds, string $accountNumber): void {

		\selling\Item::model()->whereSale('IN', $saleIds)->update(['accountNumber' => $accountNumber]);

	}

	private function getItemAccounts(array $saleIds): array {

		$accountNumbers = \selling\Item::model()
			->select('id', 'accountNumber')
			->whereSale('IN', $saleIds)
			->getCollection()
			->getColumn('accountNumber');

		sort($accountNumbers);

		return $accountNumbers;

	}

	/** Un exercice clos n'ouvre aucune fenêtre, et refuse les gestes d'une fenêtre restée ouverte. */
	public function testClosedYear(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eItem = $this->createItemCashed(20.0);

		$link = $this->getLinks($this->renderGrid(), 'preaccounting/task:accounts')[0];
		$h = $this->renderTask('accounts', $this->openTask('accounts', $link));
		$form = $this->getForm($h, 'preaccounting/sale:doChooseAccounts');

		// Sans le geste de clôture, qui exige des contrôles que ce cas n'éprouve pas
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-12-20']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTaskIsOver('accounts', $link);

		$this->assertEquals(\NotExpectedAction::class.' Financial year is closed', $this->submit($form, $this->chooseAccounts($h, '707')), 'le geste est refusé');
		$this->assertEquals(NULL, $this->getAccountNumber($eItem), 'et rien n\'est écrit');

	}

	/** Ouvrir une fenêtre n'écrit rien. */
	public function testOpeningWritesNothing(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$this->createItemCashed(20.0);
		$this->createSaleWithItems([[60.00, 20.0]], eMethod: $this->getMethodTransfer());
		$this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->createLineWithoutAccount(20.0);
		$this->setClock('2026-12-20 10:00:00');

		$h = $this->renderGrid('2026-10');

		foreach(['accounts', 'payments', 'sales', 'purchases'] as $task) {

			$links = $this->getLinks($h, 'preaccounting/task:'.$task, '2026-10');

			if($this->assertEquals(1, count($links), $task.' : la grille y mène') === FALSE) {
				continue;
			}

			$writes = $this->countWrites();
			$this->openTask($task, $links[0]);
			$this->assertEquals($writes, $this->countWrites(), $task.' : aucune écriture');

		}

		$writes = $this->countWrites();
		$this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->assertTrue($this->countWrites() > $writes, 'une écriture se compte');

	}

	/** L'article d'une vente encaissée au cahier `$eRegister`, à défaut celui du décor. Son libellé vient de son taux. */
	private function createItemCashed(float $vatRate, bool $withAccount = FALSE, \cash\Register $eRegister = new \cash\Register(), \product\Product $eProduct = new \product\Product()): \selling\Item {

		$eSale = $this->createSaleWithItems([[60.00, $vatRate, $eProduct]], withPayment: FALSE);

		$ePayment = $this->createPayment($eSale, 60.00, $eRegister->empty() ? $this->getMethod() : $eRegister['paymentMethod']);

		$this->createCashSelling($eSale, $ePayment, 60.00, $vatRate, $eRegister->empty() ? [] : ['register' => $eRegister]);

		if($eRegister->notEmpty()) {
			\cash\CashLib::validateUntilDate($eRegister, \Clock::date());
		}

		return $withAccount ? new \selling\Item() : $this->removeAccount($eSale);

	}

	/** L'unique article de la vente, rendu à l'état de celui qu'un catalogue sans compte a laissé. */
	private function removeAccount(\selling\Sale $eSale): \selling\Item {

		$eItem = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->get();

		$eItem['accountNumber'] = NULL;
		\selling\ItemLib::update($eItem, ['accountNumber']);

		return $eItem;

	}

	/** Une vente réglée par cagnotte alors que la structure n'a aucun compte de cagnotte, et le lien que la grille lui donne. */
	private function createWalletPaymentWithoutAccount(): array {

		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);

		// Le mode cagnotte n'accepte qu'un client dont la cagnotte est ouverte, ce que le règlement lit sur le client de sa vente
		\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 200.00);
		$eSale['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);

		$this->createPayment($eSale, 60.00, $this->getMethodWallet());

		return $this->getLinks($this->renderGrid(), 'preaccounting/task:walletAccounts')[0] ?? [];

	}

	/** Une opération que la structure saisit elle-même sur la cagnotte d'un client, sans compte tant que les cagnottes n'en ont pas. */
	private function createWalletManual(\selling\Customer $eCustomer): \payment\Wallet {

		$eWallet = new \payment\Wallet([
			'source' => \payment\Wallet::IN_MANUAL,
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'amount' => 30.00,
			'description' => NULL,
		]);

		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	/**
	 * Les réglages des cagnottes avant tout compte. Sans build() : il jugerait les bornes des montants, que ces valeurs
	 * respectent et que le cas n'éprouve pas.
	 */
	private function storeWalletSettings(array $settings): void {

		\selling\Configuration::model()
			->whereStructure($this->eStructure)
			->update($settings + ['walletHasAccounts' => FALSE, 'walletCustomerAccountNumber' => NULL, 'walletGiftVoucherAccountNumber' => NULL]);

		\selling\ConfigurationLib::forgetAll();

	}

	/** Relus en base et non par `ConfigurationLib::getByStructure()`, qui rend l'élément de la première lecture. */
	private function readWalletSettings(): array {

		$properties = [
			'walletPublic', 'walletShopNegative', 'walletShopAutoCreate', 'walletShopPaymentStatus',
			'walletOnline', 'walletOnlineMin', 'walletOnlineMax', 'walletOnlineDefault',
			'walletHasAccounts', 'walletCustomerAccountNumber', 'walletGiftVoucherAccountNumber',
		];

		return \selling\Configuration::model()
			->select($properties)
			->whereStructure($this->eStructure)
			->get()
			->extracts($properties);

	}

	private function getAccountNumber(\selling\Item $eItem): ?string {

		return \selling\Item::model()
			->select('accountNumber')
			->whereId($eItem)
			->get()['accountNumber'];

	}

	/** Une facture de deux ventes : son règlement n'est celui d'aucune des deux. */
	private function createInvoiceOfTwoSales(): \selling\Invoice {

		$cSale = new \Collection([
			\selling\SaleLib::getById($this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE)['id']),
			\selling\SaleLib::getById($this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE)['id']),
		]);

		$eInvoice = \selling\InvoiceLib::getNew($this->getStructureFull(), \selling\Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $cSale->first()['customer'],
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => $cSale,
			'sales' => $cSale->getIds(),
		]);

		\selling\InvoiceLib::create($eInvoice);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** La ligne sans compte d'une facture reçue et payée ce mois-ci. */
	private function createLineWithoutAccount(float $vatRate): \invoicing\Line {

		$eInvoicing = $this->createInvoicingIn(120.00, $vatRate);
		$this->createPaymentOnInvoicing($eInvoicing, 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, -120.00, 'Achat du décor'));

		$eLine = \invoicing\Line::model()
			->select(\invoicing\Line::getSelection())
			->whereInvoicing($eInvoicing)
			->get();

		// Sans build() : le compte d'une ligne ne se vide pas, elle arrive sans lui
		\invoicing\Line::model()->update($eLine, ['accountNumber' => NULL]);

		return $eLine;

	}

	private function openSummary(array $input = []): \stdClass {

		$data = new \stdClass();
		$data->eUserOnline = $this->getAuthor();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/ventes:synthese', $input, 'GET', $data), 'la synthèse s\'ouvre');

		return $data;

	}

	private function renderGrid(string $month = self::MONTH): string {

		$data = $this->openSummary(['month' => $month]);

		return $this->asAuthor(fn() => new ImportGridUi()->get($data->eStructure, $data->summary, $data->grid, $data->month, $data->importRefusal, $data->imported));

	}

	private function openTask(string $task, array $input): \stdClass {

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/task:'.$task, $input, 'GET', $data), 'la fenêtre '.$task.' s\'ouvre');
		$this->assertFalse(property_exists($data, 'url'), 'la fenêtre '.$task.' a quelque chose à montrer');

		return $data;

	}

	/** La fenêtre n'a plus rien à traiter : ouverte par son adresse ou par-dessus la grille, elle rend la grille de son mois. */
	private function assertTaskIsOver(string $task, array $input, string $month = self::MONTH): void {

		$data = new \stdClass();

		$this->assertEquals(\RedirectAction::class, $this->executePageAction('preaccounting/task:'.$task, $input, 'GET', $data), $task.' : plus rien à traiter');
		$this->assertTrue(str_ends_with((string)$this->urlRedirected, '/import/ventes:synthese?month='.$month), $task.' : la grille de '.$month.', rendu : '.$this->urlRedirected);

		$dataPanel = new \stdClass();

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose
		\session\SessionLib::set('userDeletedAt', NULL);

		try {
			$action = $this->withRoute(['requestedWith' => 'ajax'], fn() => $this->executePageAction('preaccounting/task:'.$task, $input, 'GET', $dataPanel));
		} finally {
			if(session_status() === PHP_SESSION_ACTIVE) {
				session_abort();
			}
		}

		$this->assertEquals(\ViewAction::class, $action, $task.' : par-dessus la grille');
		$this->assertEquals($data->url, $dataPanel->url ?? NULL, $task.' : la même grille');

	}

	private function renderTask(string $task, \stdClass $data): string {

		return $this->renderPanel('preaccounting/task', $task, $data);

	}

	/**
	 * Le sous-titre et le corps de la fenêtre.
	 *
	 * @param $input l'adresse de la fenêtre, que sa vue relit
	 */
	private function renderPanel(string $request, string $name, \stdClass $data, array $input = []): string {

		$view = $this->getView($request, $name);

		$getInitial = $_GET;
		$_GET = $input;

		try {
			$panel = $this->asAuthor(fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, new \PanelTemplate()));
			return $panel->subTitle.$panel->body;
		} finally {
			$_GET = $getInitial;
		}

	}

	/** Le HTML que la réponse d'un geste repeint. */
	private function renderResponse(string $request, string $name, \stdClass $data): string {

		$view = $this->getView($request, $name);
		$template = new \AjaxTemplate();

		$this->asAuthor(fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template));

		$h = '';
		$instructions = $template->formatInstructions();
		array_walk_recursive($instructions, function($value) use(&$h) {
			if(is_string($value)) {
				$h .= $value;
			}
		});

		return $h;

	}

	/** @return list<string> ce que disent les lignes du volet, sans leur geste */
	private function getRowLabels(string $h): array {

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="UTF-8"><body>'.$h.'</body>');

		$labels = [];

		foreach(new \DOMXPath($document)->query('//*[contains(concat(" ", @class, " "), " util-deck-row-name ")]') as $node) {
			$labels[] = trim($node->firstChild->textContent);
		}

		return $labels;

	}

	/** @return list<array<string, string>> les critères de chaque lien du mois vers `$path`, dans l'ordre de l'écran */
	private function getLinks(string $h, string $path, string $month = self::MONTH): array {

		// La grille rend le volet de chaque mois, fermé sauf un
		return array_values(array_filter($this->getQueries($h, $path), fn($link) => $link['from'] === $month.'-01'));

	}

	/** @return list<array<string, string>> les critères de chaque lien vers `$path`, de ceux qui commencent par `$first` s'il est donné */
	private function getQueries(string $h, string $path, string $first = ''): array {

		preg_match_all('#href="[^"]*/'.preg_quote($path, '#').'\?('.$first.'[^"]*)"#', $h, $matches);

		return array_map(function(string $query) {
			parse_str(html_entity_decode($query), $link);
			unset($link['structure'], $link['financialYear']);
			return $link;
		}, $matches[1]);

	}

	/** La page des opérations bancaires, ouverte par ces critères. */
	private function renderCashflows(array $input): string {

		$data = new \stdClass();
		$data->eUserOnline = $this->getAuthor();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/banque/operations', $input, 'GET', $data), 'les opérations bancaires s\'ouvrent');

		$view = $this->getView('bank/cashflow', '/@/banque/operations');

		ob_start();

		try {
			$this->asAuthor(fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, new \StructureTemplate()));
		} finally {
			$h = ob_get_clean();
		}

		return $h;

	}

	/** @return string[] les clés des champs de compte d'une fenêtre, une par rang */
	private function getAccountKeys(string $h): array {

		preg_match_all('/data-wrapper="privateAccountNumber\[([a-z]+-[0-9]+)\]"/', $h, $matches);

		return $matches[1];

	}

	/** Le même compte choisi dans chaque champ de la fenêtre. */
	private function chooseAccounts(string $h, string $accountNumber): array {
		return ['privateAccountNumber' => array_fill_keys($this->getAccountKeys($h), $accountNumber)];
	}

	/** La recherche de chaque champ de compte répond, par l'adresse et les critères que le champ porte. */
	private function assertAccountsAreFound(string $h, int $count, string $query): void {

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="UTF-8"><body>'.$h.'</body>');

		$nodes = new \DOMXPath($document)->query('//*[@data-autocomplete-url]');

		$this->assertEquals($count, $nodes->length, 'les champs de compte');

		foreach($nodes as $node) {

			$path = ltrim(strtok($node->getAttribute('data-autocomplete-url'), '?'), '/');
			$data = new \stdClass();

			$this->assertEquals(\ViewAction::class, $this->executePageAction($path, ['query' => $query] + json_decode($node->getAttribute('data-autocomplete-body'), TRUE), 'POST', $data), $path.' répond');
			$this->assertTrue($data->cAccount->contains(fn(\account\Account $eAccount) => str_starts_with($eAccount['class'], $query)), $path.' trouve un compte en '.$query);

		}

	}

	private function getForm(string $h, string $path): array {

		$forms = $this->getForms($h, $path);

		$this->assertEquals(1, count($forms), 'un formulaire vers '.$path);

		return $forms[0] ?? ['path' => $path, 'origin' => NULL, 'input' => []];

	}

	/** @return list<array{path: string, origin: ?string, input: array}> les formulaires vers `$path`, avec leurs champs */
	private function getForms(string $h, string $path): array {

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="UTF-8"><body>'.$h.'</body>');

		$forms = [];

		foreach($document->getElementsByTagName('form') as $nodeForm) {

			if(str_ends_with(strtok($nodeForm->getAttribute('data-ajax-form'), '?'), '/'.$path) === FALSE) {
				continue;
			}

			$query = [];

			foreach($nodeForm->getElementsByTagName('input') as $node) {
				if($node->getAttribute('name') !== '') {
					$query[] = urlencode($node->getAttribute('name')).'='.urlencode($node->getAttribute('value'));
				}
			}

			parse_str(implode('&', $query), $input);

			$forms[] = ['path' => $path, 'origin' => $nodeForm->getAttribute('data-ajax-origin') ?: NULL, 'input' => $input];

		}

		return $forms;

	}

	/** Envoie le formulaire avec ses champs, `$input` étant ce que la personne y a saisi. */
	private function submit(array $form, array $input, \stdClass $data = new \stdClass()): string {

		return $this->withRoute(['requestedOrigin' => $form['origin']], fn() => $this->executePageAction($form['path'], $input + $form['input'], 'POST', $data));

	}

	private function countIgnored(array $paymentIds): int {

		return \payment\Payment::model()
			->whereId('IN', $paymentIds)
			->whereAccountingIgnoredAt('!=', NULL)
			->count();

	}

	private function countSalesIgnored(array $saleIds): int {

		return \selling\Sale::model()
			->whereId('IN', $saleIds)
			->whereAccountingIgnoredAt('!=', NULL)
			->count();

	}

	/** Les écritures de la connexion depuis son ouverture, que chaque base de la structure partage. */
	private function countWrites(): int {

		return array_sum(\selling\Item::model()->pdo()
			->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_insert_select', 'Com_update', 'Com_update_multi', 'Com_delete', 'Com_delete_multi', 'Com_replace')")
			->fetchAll(\PDO::FETCH_KEY_PAIR));

	}

	private function getCoupleKeys(\Element $eItem): array {

		$keys = array_keys($eItem['cLineCouple']->getArrayCopy());
		sort($keys);

		return $keys;

	}

	private static function sortIds(array $ids): array {

		$ids = array_map(intval(...), array_values($ids));
		sort($ids);

		return $ids;

	}

	private function getAuthor(): \user\User {

		return \user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get();

	}

	/** Un rendu lit le droit de la personne connectée. */
	private function asAuthor(\Closure $render): mixed {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getAuthor());

		try {
			return $render();
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	/** Joue `$play` comme une requête dont le navigateur a donné ces en-têtes. */
	private function withRoute(array $values, \Closure $play): mixed {

		$valuesInitial = [];

		foreach($values as $name => $value) {
			$property = new \ReflectionProperty(\Route::class, $name);
			$valuesInitial[$name] = $property->getValue();
			$property->setValue(NULL, $value);
		}

		try {
			return $play();
		} finally {
			foreach($valuesInitial as $name => $value) {
				new \ReflectionProperty(\Route::class, $name)->setValue(NULL, $value);
			}
		}

	}

	protected function getFinancialYear(): \financialYear\FinancialYear {
		return $this->eFinancialYearShown->notEmpty() ? $this->eFinancialYearShown : parent::getFinancialYear();
	}

	/** L'auteur du décor, dont le rôle sur la comptabilité est remplacé dans le cache des membres. */
	private function connectAuthorAs(string $accounting): void {

		$eUser = $this->getAuthor();

		$eMember = new \structure\Member([
			'structure' => $this->eStructure['id'],
			'visitedAt' => \Clock::datetime(),
			'role' => new \structure\Role([
				'admin' => FALSE,
				'accounting' => $accounting,
				'accountingAnalyze' => FALSE,
				'selling' => FALSE,
				'planning' => \structure\Role::DENIED,
				'productionAnalyze' => FALSE,
				'productionObserve' => FALSE,
				'commercialisationAnalyze' => FALSE,
			]),
		]);

		self::getMemberCache()->setValue(NULL, [$eUser['id'] => new \Collection([$this->eStructure['id'] => $eMember])] + ($this->cMemberOnlineInitial ?? []));

	}

	private static function getMemberCache(): \ReflectionProperty {
		return new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
	}

}
?>
