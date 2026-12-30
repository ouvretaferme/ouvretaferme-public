<?php
namespace pass;

/**
 * « Noter le règlement » de la fiche d'un abonnement : un seul, au pied du bloc « Règlements », et il ouvre le panneau de
 * règlement de la vente sur une ligne neuve à Payé (`selling/sale:updatePayment` avec `new`). Sans `new`, le panneau reste
 * celui de tous ses autres appelants. Marqué « Ne sera pas payé », l'abonnement garde ce lien : un règlement noté lève la
 * marque.
 * Ouvert par-dessus la fiche, le panneau la laisse se recharger avec son adresse, donc avec la vue et la recherche où son
 * retour ramène ; rendu seul, il mène à elle.
 * Le champ « Règlement » rendu de nouveau par `pass/pass:payments` sait s'il sert l'ajout de plusieurs abonnés.
 *
 * Le rendu n'est lu que pour ce qui se suit ou se poste : l'adresse du lien, et l'état et le montant de chaque ligne
 * du formulaire des règlements.
 *
 * Lancement : dev/test package=pass file=PaymentNote
 */
class PaymentNoteTest extends PassFixtureTest {

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		// Le lien et le panneau demandent qui écrit dans les ventes de la structure
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testNoteOnUpcoming(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$ePass = $this->getPass($ePass);

		$this->assertTrue($ePass['cPayment'][1]['paid'], 'prémisse : la 1re échéance est réglée');
		$this->assertFalse($ePass['cPayment'][2]['late'], 'prémisse : la 2e est à venir');

		$this->assertEquals(1, $this->countNotes($ePass), 'un lien au pied des règlements, la 2e échéance à venir');

	}

	public function testSingleNote(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$cPayment = PaymentLib::getByPass($ePass);

		$this->setClock(date('Y-m-d', strtotime($cPayment[2]['dueAt'].' + 1 day')));

		$ePass = $this->getPass($ePass);

		$this->assertTrue($ePass['cPayment'][1]['late'] and $ePass['cPayment'][2]['late'], 'prémisse : deux échéances en retard');
		$this->assertFalse($ePass['cPayment'][3]['late'], 'prémisse : la 3e à venir');

		[, $html] = $this->renderRecordHead($ePass);

		$this->assertEquals([1, 1], [count($this->getRecordUrls($ePass)), $this->countNotes($ePass)], 'un seul lien sur la fiche, pour les deux échéances en retard');
		$this->assertEquals(1, substr_count($html, 'pass/payment:doRemind'), 'et une seule relance, celle de la plus ancienne');
		$this->assertEquals((string)$cPayment[1]['id'], $this->findRendered($html, '[data-ajax="/pass/payment:doRemind"]')->getAttribute('post-id'), 'la 1re échéance');

	}

	/**
	 * En une fois, la fiche porte un seul lien vers le règlement de la vente (`new`, `origin`), l'échéance à venir comme le
	 * jour de la première livraison. Il ouvre le panneau à Payé, au prix de l'abonnement ; un moyen choisi sans règlement n'y
	 * change rien, ni un règlement en plusieurs fois. Marquée « Ne sera pas payée », la vente garde le lien. Une vente
	 * annulée par la résiliation et une vente facturée n'en ont pas. « Changer le règlement » ouvre le même panneau sans
	 * `new` (`RecordSettle`).
	 */
	public function testNoteOnRecord(): void {

		// Un samedi : la première livraison de l'offre, et l'échéance de ce jour, tombent le mardi qui vient
		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribe($this->createOffer());
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$url = '/selling/sale:updatePayment?id='.$eSale['id'].'&new=1&origin=pass';

		$this->assertEquals([$url], $this->getRecordUrls($ePass), 'en une fois, un seul lien');
		$this->assertEquals(1, $this->countNotes($ePass), 'au pied des règlements');

		$this->setClock('2026-12-08 12:00:00');

		$this->assertEquals([$url], $this->getRecordUrls($ePass), 'le jour de la première livraison, un seul lien aussi');
		$this->assertEquals(1, $this->countNotes($ePass), 'à la même place');

		$this->setClock('2026-12-05 12:00:00');

		$this->assertEquals([[\payment\Payment::PAID, '30.00']], $this->getLines($eSale, TRUE), 'le panneau s\'ouvre à Payé, au prix de l\'abonnement');

		\payment\PaymentTransactionLib::updateNeverPaid($eSale);

		$this->assertEquals(\selling\Sale::NEVER_PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], 'décor : la vente ne sera pas payée');
		$this->assertEquals([$url], $this->getRecordUrls($ePass), 'un règlement noté lève la marque : le lien reste');
		$this->assertEquals(1, $this->countNotes($ePass), 'à la même place, plus aucune échéance n\'y étant réclamée');

		$ePassPending = $this->subscribe($this->createOffer());
		\payment\PaymentTransactionLib::updateNotPaidMethod(\selling\SaleLib::getById($ePassPending['sale']['id']), \payment\MethodLib::getById($this->getPaid(\Clock::date())['method']));

		$this->assertEquals([\payment\Payment::NOT_PAID], \selling\SaleLib::getById($ePassPending['sale']['id'])['cPayment']->getColumn('status'), 'décor : un moyen choisi, rien de réglé');
		$this->assertEquals(['/selling/sale:updatePayment?id='.$ePassPending['sale']['id'].'&new=1&origin=pass'], $this->getRecordUrls($ePassPending), 'un moyen choisi, le même lien, et lui seul');

		$ePassCanceled = $this->subscribe($this->createOffer());

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePassCanceled['id'], 'canceledReason' => NULL, 'cancelEnd' => 0])), 'décor : résilié sans livraison prise');
		$this->assertEquals(\selling\Sale::CANCELED, \selling\SaleLib::getById($ePassCanceled['sale']['id'])['preparationStatus'], 'décor : la vente est annulée');
		$this->assertEquals([], $this->getRecordUrls($ePassCanceled), 'la vente annulée ne reçoit plus de règlement');

		$ePassSeveral = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$this->assertEquals(['/selling/sale:updatePayment?id='.$ePassSeveral['sale']['id'].'&new=1&origin=pass'], $this->getRecordUrls($ePassSeveral), 'en plusieurs fois, un seul lien');
		$this->assertEquals(1, $this->countNotes($ePassSeveral), 'au pied des règlements');

		$ePassPaid = $this->subscribe($this->createOffer(), $this->getPaid(\Clock::date()));

		$this->assertTrue(\selling\SaleLib::getById($ePassPaid['sale']['id'])['invoice']->notEmpty(), 'décor : réglé, l\'abonnement est facturé');
		$this->assertEquals([], $this->getRecordUrls($ePassPaid), 'la vente facturée ne reçoit plus de règlement');

	}

	/**
	 * La fiche d'une ferme école se lit de tout compte connecté, qui n'écrit pas dans ses ventes : le lien ne se rend qu'à
	 * qui note un règlement. Jugé sur le lien seul : la structure du décor n'est pas une ferme école.
	 */
	public function testNoteReaderOnly(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer())['sale']['id']);
		$getNoteLink = fn(): string => new \ReflectionMethod(PassUi::class, 'getNoteLink')->invoke(NULL, $eSale);

		$this->assertTrue($eSale->acceptUpdatePayment(), 'décor : la vente reçoit un règlement');
		$this->assertTrue(str_contains($getNoteLink(), '/selling/sale:updatePayment?id='.$eSale['id'].'&new=1&origin=pass"'), 'témoin : qui écrit dans les ventes a le lien');

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());
		\structure\MemberLib::clearCache();

		try {
			$this->assertEquals('', $getNoteLink(), 'un compte sans la structure ne l\'a pas');
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
		}

	}

	public function testPanelNewWithoutPayment(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer(), ['payments' => 3])['sale']['id']);

		$this->assertEquals([[\payment\Payment::PAID, '10.00']], $this->getLines($eSale, TRUE), 'la ligne unique s\'ouvre à Payé, au montant de la 1re échéance');
		$this->assertEquals([[\payment\Payment::NOT_PAID, '10.00']], $this->getLines($eSale, FALSE), 'sans new, elle reste à Non payé');

	}

	public function testPanelNewAfterPayment(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()))['sale']['id']);

		$this->assertEquals([[NULL, '10'], [\payment\Payment::PAID, '10.00']], $this->getLines($eSale, TRUE), 'la ligne neuve à Payé suit le règlement noté, au montant de la 2e échéance');
		$this->assertEquals([[NULL, '10']], $this->getLines($eSale, FALSE), 'sans new, le panneau n\'a que le règlement noté');

	}

	// Ouvert par « Noter le règlement », le panneau reçoit l'échéance qu'il note, dont il tire son titre ; ouvert
	// d'ailleurs, il garde celui de la vente
	public function testPanelNamesThePayment(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$ePayment = PaymentLib::getByPass($ePass)[2];

		$ePassPayment = $this->getPanelData($eSale, TRUE)->ePassPayment;

		$this->assertEquals([2, $ePayment['dueAt'], 10.0, 10.0], [$ePassPayment['position'], $ePassPayment['dueAt'], $ePassPayment['amount'], $ePassPayment['amountLeft']], 'le panneau note la 2e échéance, la première non réglée');
		$this->assertTrue($this->getPanelData($eSale, FALSE)->ePassPayment->empty(), 'sans new, le panneau est celui de la vente');

		// « Ne sera pas payée » marque la vente entière et laisse l'échéancier dû : le panneau d'une échéance ne poste pas
		// vers cette route, celui de la vente si
		$eSaleNew = \selling\SaleLib::getById($this->subscribe($this->createOffer(['name' => 'Panier sans règlement']), ['payments' => 3], $this->getCustomerOther())['sale']['id']);

		$getPanel = function(bool $new) use ($eSaleNew): string {
			$data = $this->getPanelData($eSaleNew, $new);
			return new \selling\SaleUi()->updatePayment($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentSteps, $data->paymentNew, $data->ePassPayment)->body;
		};

		$this->assertTrue(str_contains($getPanel(FALSE), ':doUpdateNeverPaid'), 'témoin : le panneau de la vente garde le geste');
		$this->assertFalse(str_contains($getPanel(TRUE), ':doUpdateNeverPaid'), 'le panneau de l\'échéance ne le propose pas');

	}

	/**
	 * Un moyen choisi sans règlement (« Choisir » de la fiche, ligne Non payé) : la ligne notée est celle-là, à Payé au
	 * montant de l'échéance. Une ligne neuve après elle ferait poster deux lignes, que l'enregistrement passe toutes deux
	 * à Payé, la Non payé valant le prix entier.
	 */
	public function testPanelNewOnPending(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer(), ['payments' => 3])['sale']['id']);
		\payment\PaymentTransactionLib::updateNotPaidMethod($eSale, \payment\MethodLib::getById($this->getPaid(\Clock::date())['method']));
		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals([[\payment\Payment::NOT_PAID, '30.00']], $this->getLines($eSale, FALSE), 'prémisse : sans new, la ligne Non payé au prix entier');
		$this->assertEquals([[\payment\Payment::PAID, '10.00']], $this->getLines($eSale, TRUE), 'avec new, cette ligne seule, à Payé, au montant de la 1re échéance');

	}

	/** Les autres appelants du formulaire, sans le paramètre, rendent ce qu'ils rendaient. */
	public function testOtherCallersUnchanged(): void {

		$eSale = \selling\SaleLib::getById($this->subscribe($this->createOffer(), ['payments' => 3])['sale']['id']);
		$data = $this->getPanelData($eSale, FALSE);

		$this->assertFalse($data->paymentNew, 'sans new dans l\'adresse, le panneau ne l\'est pas');

		$this->assertEquals(
			$this->normalize(new \payment\PaymentTransactionUi()->getPaymentForm($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentSteps)),
			$this->normalize(new \selling\SaleUi()->updatePayment($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentSteps)->body),
			'le panneau de la vente sans le 5e argument est le formulaire à 4 arguments'
		);

		$this->assertEquals(
			$this->normalize(new \payment\PaymentTransactionUi()->update($data->e, $data->e['cPayment'], $data->e['cPaymentMethod'])),
			$this->normalize(new \payment\PaymentTransactionUi()->update($data->e, $data->e['cPayment'], $data->e['cPaymentMethod'], NULL, [], FALSE)),
			'update() à 3 arguments, comme la caisse SumUp et les tests l\'appellent, n\'ouvre pas de ligne à Payé'
		);

		$this->assertEquals([[\payment\Payment::NOT_PAID, '30.00']], $this->getLinesOf(new \payment\PaymentTransactionUi()->update($data->e, $data->e['cPayment'], $data->e['cPaymentMethod'])), 'à 3 arguments, la ligne unique reste à Non payé, au montant de la vente');

	}

	/**
	 * Une fiche ouverte depuis « Reste dû » et un nom cherchés ensemble, où le règlement se note par le panneau que son lien
	 * ouvre par-dessus elle : le retour de la fiche où l'on arrive mène encore à cette recherche.
	 */
	public function testNoteKeepsView(): void {

		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribe($this->createOffer());

		$this->setClock('2026-12-08 12:00:00');

		[, $html] = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'search' => $ePass['customer']->getName(), 'due' => 'owed']);

		$url = $this->findRendered($html, 'a[href^="'.PassUi::url($ePass).'?"]')->getAttribute('href');
		$back = '/ferme/'.$this->eStructure['id'].'/abonnements?'.http_build_query(['tab' => 'passes', 'search' => $ePass['customer']->getName(), 'due' => 'owed']);

		[$data, $html] = $this->openRecord($ePass, $url);

		$this->assertEquals($back, $data->back, 'témoin : ouverte depuis la vue, la fiche y ramène');

		parse_str(explode('?', $this->findRendered($html, 'a[href^="/selling/sale:updatePayment?"]')->getAttribute('href'))[1], $get);

		// Vendu un autre jour, l'abonnement laisse la date du règlement à choisir
		$input = $this->payFirstLine($this->readPanelForm($this->renderPanel('selling/sale', 'updatePayment', $get, 'ajax')), 30.0);
		$input['paidAt'][0] = \Clock::date();

		$action = $this->postSalePanel($input);

		$this->assertEquals(\selling\Sale::PAID, \selling\SaleLib::getById($ePass['sale']['id'])['paymentStatus'], 'le règlement est noté');

		// Rechargée, la fiche garde son adresse ; une redirection porte la sienne
		$urlAfter = ($action instanceof \RedirectAction) ? $this->describeAction($action)[1] : $url;

		$this->assertEquals([$url, $back], [$urlAfter, $this->openRecord($ePass, $urlAfter)[0]->back], 'la fiche garde son adresse, et son retour la vue et la recherche');

	}

	/**
	 * Rendu seul, le panneau de la vente poste l'origine que porte le lien de la fiche et mène à elle, comme celui de la
	 * facture (`testNoteOnInvoicedDebt()`) : rechargé sur sa propre adresse, il proposerait un second règlement, vide. Ouvert
	 * par-dessus la fiche ou depuis la vente, il recharge la page, et l'origine postée pour une vente ordinaire ne mène à
	 * aucune fiche. Réglée en entier, la souscription n'est pas facturée.
	 */
	public function testReloadOrigin(): void {

		$settle = function(\selling\Sale $eSale, float $amount, string $origin): array {

			$action = $this->runOpen(fn() => $this->runPage('selling/sale', 'doUpdatePaymentCollection', 'POST', [
				'id' => (string)$eSale['id'],
				'origin' => $origin,
				'payment' => ['', ''],
				'method' => [$this->getPaid(\Clock::date())['method'], ''],
				'status' => [\payment\Payment::PAID, ''],
				'amountIncludingVat' => [(string)$amount, ''],
				'paidAt' => [\Clock::date(), '']
			]));

			$eSale = \selling\SaleLib::getById($eSale['id']);

			return [$this->describeAction($action), $eSale['paymentStatus'], $eSale['invoice']->empty()];

		};

		$ePass = $this->subscribe($this->createOffer());

		$this->assertEquals(['pass', ''], $this->readOrigins('selling/sale', $ePass['sale']), 'le formulaire poste l\'origine du lien, rendu seul et pas par-dessus la fiche');
		$this->assertEquals('', $this->readPanelForm($this->renderSalePanel($ePass['sale']))['origin'], 'ouvert depuis la vente, aucune');

		$reloaded = [[\ReloadAction::class, 'Sale::updatedPayment'], \selling\Sale::PAID, TRUE];

		$this->assertEquals([[\RedirectAction::class, PassUi::url($ePass).'?success=selling\\Sale::updatedPayment', 'HTTP/1.1 302 Found'], \selling\Sale::PAID, TRUE], $settle($ePass['sale'], 30.0, 'pass'), 'rendu seul, il mène à la fiche, la vente réglée et sans facture');
		$this->assertEquals($reloaded, $settle($this->subscribe($this->createOffer())['sale'], 30.0, ''), 'par-dessus la fiche ou depuis la vente, la page se recharge');
		$this->assertEquals($reloaded, $settle($this->createOrdinarySale(), 12.0, 'pass'), 'une vente ordinaire n\'a pas de fiche, la page se recharge');

	}

	/**
	 * Facturé après une livraison faite et sans rien réglé, puis résilié : la facture porte la souscription entière, l'avoir
	 * de la résiliation en déduit les livraisons annulées, et l'échéance qui reste dit ce que le client doit. La vente
	 * facturée ne reçoit plus de règlement (`\selling\Sale::acceptUpdatePayment()`) : « Noter le règlement » ouvre le
	 * panneau de la finale, au montant de l'échéance et non au net de la facture, et l'enregistrement ramène à la fiche, où
	 * l'échéance est réglée. Tant que la finale attend sa génération, elle ne reçoit pas de règlement : le bouton est
	 * éteint, et la fiche dit qu'elle est en cours de création.
	 */
	public function testNoteOnInvoicedDebt(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3]);

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === 1)->first();
		$this->assertTrue(DeliveryLib::done($eDelivery), 'prémisse : la 1re livraison est faite');
		self::createInvoices($ePass['sale']);

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $eDelivery['id']])), 'prémisse : résilié après la livraison faite');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$this->assertEquals([\selling\Invoice::FINAL, \selling\Invoice::CONFIRMED], [$eInvoice['profile'], $eInvoice['status']], 'prémisse : la finale émise attend sa génération');

		$ePassRead = $this->getPass($ePass);
		$due = PaymentLib::getDue($ePassRead, $eSale);

		$this->assertTrue($due > 0.0 and $due < $eInvoice['netPriceIncludingVat'], 'prémisse : le dû est sous le net de la finale, l\'avoir en déduit une part');

		$creation = s("Facture en cours de création");
		$block = $this->getPaymentsBlock($ePass);

		$this->assertEquals([FALSE, TRUE, TRUE], [str_contains($block, 'updatePayment?id='), str_contains($block, 'disabled">'.s("Noter le règlement").'<'), str_contains($block, $creation)], 'finale en attente de génération : le geste est éteint, avec sa cause');

		PassFixtureTest::setGenerated($eInvoice);

		$url = '/selling/invoice:updatePayment?id='.$eInvoice['id'].'&new=1&origin=pass';

		$block = $this->getPaymentsBlock($ePass);

		$this->assertEquals([1, FALSE], [substr_count($block, $url), str_contains($block, $creation)], 'finale générée : le bouton ouvre le panneau de la finale');
		$this->assertEquals(1, substr_count($this->renderRecordHead($ePass)[1], 'updatePayment?id='), 'et la fiche ne le répète pas');

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePayment', 'GET', ['id' => $eInvoice['id'], 'new' => 1])));

		$this->assertEquals($due, $data->paymentNext, 'le panneau propose le montant de l\'échéance');
		$this->assertEquals([1, $due], [$data->ePassPayment['position'], $data->ePassPayment['amountLeft']], 'et porte son nom');
		$this->assertEquals([[\payment\Payment::PAID, number_format($due, 2, '.', '')]], $this->getLinesOf(new \selling\InvoiceUi()->updatePayment($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentNew)->body), 'une ligne à Payé, au montant de l\'échéance');
		$this->assertEquals(['pass', ''], $this->readOrigins('selling/invoice', $eInvoice), 'rendu seul, il poste l\'origine du lien, et pas par-dessus la fiche');

		$action = $this->runOpen(fn() => $this->runPage('selling/invoice', 'doUpdatePaymentCollection', 'POST', [
			'id' => $eInvoice['id'],
			'origin' => 'pass',
			'payment' => ['', ''],
			'method' => [$this->getPaid(\Clock::date())['method'], ''],
			'status' => [\payment\Payment::PAID, ''],
			'amountIncludingVat' => [(string)$due, ''],
			'paidAt' => [\Clock::date(), '']
		]));

		$this->assertEquals(\RedirectAction::class, get_class($action), 'l\'enregistrement ouvre une page');
		$this->assertEquals(PassUi::url($ePass).'?success=selling\\Invoice::updatedPayment', new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action), 'depuis la fiche de l\'abonnement, la fiche');

		$this->assertEquals(1, \payment\Payment::model()->whereSale($eSale)->whereStatus(\payment\Payment::PAID)->count(), 'un seul règlement, sur la vente de la souscription');

		$ePassRead = $this->getPass($ePass);

		$this->assertEquals([TRUE], array_values($ePassRead['cPayment']->getColumn('paid')), 'l\'échéance est réglée');

		$html = $this->renderRecordHead($ePass)[1];

		$this->assertEquals([FALSE, TRUE], [str_contains($html, '&new=1'), str_contains($html, '/selling/invoice:updatePayment?id='.$eInvoice['id'].'&origin=pass"')], 'plus rien à noter, le règlement noté se change');

		// L'avoir et le règlement de l'échéance soldent la finale : son panneau corrige ce règlement
		// (`\selling\Invoice::acceptCorrectPayment()`), sans en proposer un autre
		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePayment', 'GET', ['id' => $eInvoice['id'], 'new' => 1])));

		$this->assertFalse($data->paymentNew, 'rouvert par la même adresse, le panneau de la finale soldée n\'ajoute pas de ligne');
		$this->assertEquals([[\payment\Payment::PAID, number_format($due, 2, '.', '')]], $this->getLinesOf(new \selling\InvoiceUi()->updatePayment($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentNew)->body), 'il ne montre que le règlement noté');

	}

	public function testPaymentsCollection(): void {

		$eOffer = $this->createOffer();
		$input = [
			'offer' => $eOffer['id'],
			'startAt' => OfferLib::getStarts($eOffer)[0],
			'price' => $eOffer['price'],
			'payments' => 3,
		];

		// La fonctionnalité Abonnements, que `acceptSubscribe()` exige
		$this->setContracts();

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'payments', 'POST', $input + ['collection' => 1]));
		$this->assertTrue($this->getViewData($action)->collection, 'le panneau de plusieurs abonnés le dit à la route');
		$this->assertFalse($this->getViewData($this->runOpen(fn() => $this->runPage('pass/pass', 'payments', 'POST', $input)))->collection, 'celui d\'un abonné, non');

	}

	// La fiche de l'abonnement, ouverte à une adresse que le produit rend
	private function openRecord(Pass $ePass, string $url): array {

		parse_str((string)parse_url($url, PHP_URL_QUERY), $input);

		return $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']] + $input);

	}

	/**
	 * L'origine que poste le panneau ouvert à l'adresse de « Noter le règlement », rendu seul puis par-dessus la fiche.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function readOrigins(string $page, \selling\Sale|\selling\Invoice $e): array {

		$get = ['id' => (string)$e['id'], 'new' => '1', 'origin' => 'pass'];

		return array_map(fn(string $requestedWith) => $this->readPanelForm($this->renderPanel($page, 'updatePayment', $get, $requestedWith))['origin'], ['http', 'ajax']);

	}

	// Le nombre de liens « Noter le règlement » du bloc « Règlements », qui ouvrent le panneau à Payé
	private function countNotes(Pass $ePass): int {
		return substr_count($this->getPaymentsBlock($ePass), '/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass');
	}

	// Les adresses que « Noter le règlement » ouvre sur la vente, dans toute la fiche de l'abonnement
	private function getRecordUrls(Pass $ePass): array {

		[, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		preg_match_all('/href="(\/selling\/sale:updatePayment\?id='.$ePass['sale']['id'].'&new=1[^"]*)"/', $html, $matches);

		return $matches[1];

	}

	private function getPaymentsBlock(Pass $ePass): string {
		return $this->getRecordBlock($this->renderRecordHead($ePass)[1], s("Règlements"));
	}

	private function getPass(Pass $ePass): Pass {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillPayment($ePass);
		PaymentLib::fill($ePass);

		return $ePass;

	}

	private function getPanelData(\selling\Sale $eSale, bool $new): \stdClass {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('selling/sale', 'updatePayment', 'GET', ['id' => $eSale['id']] + ($new ? ['new' => 1] : []))));
	}

	// Chaque ligne du formulaire des règlements telle qu'elle se poste : son état (NULL sur une ligne close) et son montant
	private function getLines(\selling\Sale $eSale, bool $new): array {

		$data = $this->getPanelData($eSale, $new);

		return $this->getLinesOf(new \selling\SaleUi()->updatePayment($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentSteps, $data->paymentNew)->body);

	}

	private function getLinesOf(string $html): array {

		// Le gabarit de « Ajouter un autre paiement » porte des noms en [] sans rang
		preg_match_all('/<input[^>]*name="amountIncludingVat\[(\d+)\]"[^>]*>/', $html, $amounts, PREG_SET_ORDER);
		preg_match_all('/<input[^>]*name="status\[(\d+)\]"[^>]*>/', $html, $statuses, PREG_SET_ORDER);

		$value = fn(string $input) => preg_match('/ value="([^"]*)"/', $input, $match) ? $match[1] : '';

		$status = [];

		foreach($statuses as $input) {
			$status[$input[1]] = $value($input[0]);
		}

		$lines = [];

		foreach($amounts as $input) {
			$lines[] = [$status[$input[1]] ?? NULL, $value($input[0])];
		}

		return $lines;

	}

	// Les identifiants de champ changent à chaque rendu
	private function normalize(string $html): string {
		return preg_replace('/field-[0-9a-f]+/', 'field', $html);
	}

}
?>
