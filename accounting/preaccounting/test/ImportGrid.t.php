<?php
namespace preaccounting;

/**
 * La grille de la synthèse de l'import : le mois qui s'ouvre, les mois et les colonnes montrés, ce que chaque case
 * compte, la liste que son lien ouvre, et ce que le bouton d'un mois répond selon l'écran d'où il part.
 *
 * Le jour est posé par `FecFixtureTest`, le 20/12/2026, et reculé par les cas qui ont besoin d'un mois à venir.
 *
 * Lancement : dev/test package=preaccounting file=ImportGrid
 */
class ImportGridTest extends FecFixtureTest {

	const ACCOUNTING_TYPE = \financialYear\FinancialYear::CASH;

	private const ITEMS_VAT = [[120.00, 20.0]];

	private ?array $cMemberOnlineInitial;

	public function setUp(): void {

		// Lu avant le décor : un décor interrompu, par un interblocage par exemple, laisse sinon tearDown() sans valeur à rendre
		$this->cMemberOnlineInitial = self::getMemberCache()->getValue();

		parent::setUp();

	}

	public function tearDown(): void {

		self::getMemberCache()->setValue(NULL, $this->cMemberOnlineInitial);

		parent::tearDown();

		// Des cas changent des réglages mémorisés, que l'annulation de la transaction ne rend pas
		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\FeatureLib::forgetAll();

	}

	/** Le mois que l'adresse demande est celui où la page amène ; sans mois, ou hors de l'exercice, elle reste en tête. */
	public function testMonthAsked(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$isBrought = fn(\stdClass $data) => str_contains($this->render($data), 'id="preaccounting-import" data-month=');

		foreach(['2026-12' => ['2026-12', TRUE], '2026-01' => ['2026-01', FALSE], '1999-01' => [NULL, FALSE], 'mars' => [NULL, FALSE]] as $asked => [$month, $brought]) {
			$data = $this->openSummary(['month' => $asked]);
			$this->assertEquals([$month, $brought], [$data->month, $isBrought($data)], 'mois demandé : '.$asked);
		}

		$data = $this->openSummary();
		$this->assertEquals([NULL, FALSE], [$data->month, $isBrought($data)], 'aucun mois demandé');

		$this->assertFalse($isBrought($this->openSummary(['month' => '2026-12', 'imported' => 0])), 'après un import, le compte rendu reste à l\'écran');

	}

	/** Les mois s'empilent au fil de l'année, le plus récent en tête, et une opération datée d'avance montre le sien. */
	public function testMonthsShown(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$this->setClock('2026-03-10 10:00:00');

		$this->assertEquals(['2026-10', '2026-03', '2026-02', '2026-01'], array_keys($this->openSummary()->grid['months']), 'les mois échus, le mois en cours et le mois à venir qui a une opération');

	}

	/**
	 * Un règlement sans trace compte dans la colonne de sa vente ou de sa facture, une vente sans règlement dans celle
	 * des ventes. Le mois en cours n'en compte aucun : ses ventes peuvent encore être réglées.
	 */
	public function testPendingCountsInItsColumn(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');

		$this->createSaleWithItems(self::ITEMS_VAT);
		$grid = $this->openSummary()->grid;
		$this->assertEquals(0, $grid['toFix'], 'et rien à débloquer');

		$this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE);
		$this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE);

		$this->createPayment($this->createInvoiceOfTwoSales(), 50.00);

		$this->setClock('2026-12-20 10:00:00');
		$grid = $this->openSummary()->grid;

		$this->assertEquals(1, $grid['months']['2026-10']['cells']['invoice']['toFix'], 'le règlement de la facture');
		$this->assertEquals(3, $grid['months']['2026-10']['cells']['sale']['toFix'], 'le règlement de la vente et les deux ventes sans règlement');
		$this->assertEquals(4, $grid['months']['2026-10']['toFix'], 'le mois en fait la somme');
		$this->assertEquals(4, $grid['toFix'], 'et la tuile aussi');
		$this->assertEquals(['2026-10'], $grid['monthsToFix'], 'octobre est le mois à débloquer');
		$this->assertEquals(0, $grid['ready'], 'rien n\'est prêt');

	}

	/** Un règlement par cagnotte sans trace a sa colonne, même quand aucune cagnotte n'est à importer. */
	public function testPendingWalletHasItsColumn(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$summary = $this->getSummary();
		$month = $summary['months']['2026-10'];
		$month['pending'] = ['count' => 1, 'payments' => ['invoice' => 0, 'sale' => 0, 'wallet' => 1], 'sales' => 0, 'registers' => []];
		$summary['months']['2026-10'] = $month;

		$grid = ResumeLib::getImportGrid($summary, FALSE);

		$this->assertEquals(1, $grid['months']['2026-10']['cells']['wallet']['toFix'], 'et son règlement');

	}

	/** Une facture prête et une facture dont l'article n'a pas de compte partagent la case, chacune sous son nombre. */
	public function testCellSeparatesWhatIsReady(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->removeAccount($this->createInvoiceReconciled(self::ITEMS_VAT, 144.00)[0]);

		$data = $this->openSummary();
		$cell = $data->grid['months']['2026-12']['cells']['invoice'];

		$this->assertEquals(1, $cell['toFix'], 'une à débloquer');
		$this->assertEquals(2, $cell['ready'], 'deux prêtes');
		$this->assertEquals(1, $data->grid['toFix'], 'la tuile à débloquer');
		$this->assertEquals(2, $data->grid['ready'], 'la tuile prête');
		$this->assertEquals($data->summary['ready'], $data->grid['ready'], 'la grille et la synthèse comptent la même chose');

	}

	/** Deux cahiers font une colonne, qui additionne leurs opérations. */
	public function testRegistersShareTheirColumn(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->createCashSelling($eSale, $this->createPayment($eSale, 60.00), 60.00, 20.0);

		$grid = $this->openSummary()->grid;
		$cell = $grid['months']['2026-12']['cells']['cash'];
		$count = $cell['toFix'] + $cell['ready'];

		$this->assertTrue($count > 0, 'le premier cahier a une opération');

		// Le second cahier est copié de la source du premier : la grille ne lit que ses nombres
		$summary = $this->getSummary();
		$source = array_find($summary['months']['2026-12']['sources'], fn($source) => $source['type'] === 'cash');
		$summary['months']['2026-12']['sources'][] = $source;

		$grid = ResumeLib::getImportGrid($summary, FALSE);

		$this->assertEquals($count * 2, $grid['months']['2026-12']['cells']['cash']['toFix'] + $grid['months']['2026-12']['cells']['cash']['ready'], 'la somme des deux');

	}

	/** Depuis la grille, un mois importé renvoie à la grille, ouverte sur ce mois avec son compte rendu. */
	public function testImportReturnsToTheMonth(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$data = $this->openSummary();
		$ready = $data->grid['months']['2026-12']['ready'];
		$h = $this->render($data);

		$this->assertTrue($ready > 0, 'le mois a de quoi importer');
		$this->assertEquals(1, substr_count($h, 'sale:doImportMonth'), 'un seul bouton importe');
		$this->assertFalse(str_contains($h, 'data-confirm'), 'sans confirmation');

		$this->assertEquals(\JsonAction::class, $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => '2026-12', 'origin' => 'grid']), 'le bouton renvoie à la grille');
		$this->assertTrue(str_ends_with((string)$this->urlRedirected, '/import/ventes:synthese?month=2026-12'), 'sur le mois, rendu : '.$this->urlRedirected);
		$this->assertEquals(1, $ready, 'une seule opération était prête');
		$this->assertEquals('1 opération a été importée.', $this->messageRedirected, 'et le message la compte');

		$data = $this->openSummary(['month' => '2026-12']);

		$this->assertEquals('2026-12', $data->month, 'le mois reste ouvert');
		$this->assertFalse(str_contains($this->render($data), 'sale:doImportMonth'), 'et n\'a plus de bouton');

	}

	/** Un import refusé repeint l'écran d'où il part : la grille, ou la page du mois. */
	public function testFailureRepaintsItsScreen(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createSaleOutOfTheYear();

		foreach(['grid' => '#preaccounting-import', '' => '#preaccounting-import-month'] as $origin => $selector) {

			$data = new \stdClass();

			$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => '2026-12', 'origin' => $origin], data: $data), 'l\'écran reste en place');
			$this->assertEquals(0, $data->imported, 'rien n\'est entré');

			$instructions = $this->renderInstructions($data);

			$this->assertEquals([$selector], array_column(array_filter($instructions, fn($instruction) => $instruction[0] === 'qs'), 1), 'la réponse repeint '.$selector.' et lui seul');
			$this->assertTrue(str_contains(json_encode($instructions), 'sale:doImportMonth'), 'le bouton est encore là');

		}

	}

	/**
	 * Une partie du mois entre, une autre échoue : l'écran repeint dit combien sont entrées, à côté de l'erreur, et garde
	 * le bouton pour ce qui reste.
	 */
	public function testPartialFailureCountsWhatEntered(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->movePayment($ePayment, '2026-12-05');

		$this->createSaleOutOfTheYear();

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => '2026-12', 'origin' => 'grid'], data: $data), 'l\'écran reste en place');
		$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'le règlement de la facture est entré');
		$this->assertTrue($data->imported > 0, 'le compte rendu le compte');
		$this->assertTrue($data->fw->ko(), 'l\'erreur est rendue avec lui');
		$this->assertTrue($data->grid['months']['2026-12']['ready'] > 0, 'l\'opération refusée reste prête');
		$this->assertTrue(str_contains(json_encode($this->renderInstructions($data)), 'sale:doImportMonth'), 'et son bouton est encore là');

	}

	/**
	 * Un virement noté en novembre et reçu en décembre se compte et se liste au mois de la banque, et sa ligne en donne le
	 * jour. Un chèque garde la date où il est noté.
	 */
	public function testAReconciledTransferIsShownInTheMonthOfTheBank(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->movePayment($ePayment, '2026-12-05');
		\payment\Payment::model()->update($ePayment, ['paidAt' => '2026-11-28']);

		foreach([
			'virement' => [$this->getMethodTransfer(), '2026-12', '2026-12-05'],
			'chèque' => [$this->getMethodCheck(), '2026-11', '2026-11-28'],
		] as $label => [$eMethod, $month, $date]) {

			\payment\Payment::model()->update($ePayment, ['method' => $eMethod]);

			$grid = $this->openSummary()->grid;
			$this->assertEquals([[$month], 1], [$grid['monthsReady'], $grid['months'][$month]['cells']['invoice']['ready']], $label.' : le mois prêt');

			foreach(['2026-11', '2026-12'] as $monthListed) {

				$data = new \stdClass();
				$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/ventes', ['type' => 'invoice', 'from' => $monthListed.'-01'], 'GET', $data), $label.' : la liste de '.$monthListed.' s\'ouvre');

				$lines = [];

				foreach($data->cOperation as $eOperation) {
					$lines[] = [$eOperation['id'], new SaleUi()->computeReferenceAmountDateCustomer($eOperation, 0.0, FALSE, TRUE)[2]];
				}

				$this->assertEquals(($monthListed === $month) ? [[$ePayment['id'], $date]] : [], $lines, $label.' : la liste de '.$monthListed.', et le jour de sa ligne');

			}

		}

	}

	/** « Tout importer » : le panneau montre ce qui est prêt sur tous les mois, et son bouton l'importe d'un geste. */
	public function testImportAllMonths(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[, $ePaymentNovember] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->movePayment($ePaymentNovember, '2026-11-05');

		[, $ePaymentDecember] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$dataSummary = $this->openSummary();

		$this->assertEquals(['2026-11', '2026-12'], $dataSummary->grid['monthsReady'], 'deux mois sont prêts');
		$this->assertEquals((string)$this->getFinancialYear()['id'], $this->getQuery(new ImportGridUi()->getHeader($dataSummary->eStructure, $dataSummary->grid, $dataSummary->importRefusal), 'preaccounting/import:all')['financialYear'] ?? NULL, 'la tuile ouvre le panneau de l\'exercice affiché');

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/import:all', [], 'GET', $data), 'le panneau s\'ouvre');
		$this->assertEquals($dataSummary->grid['ready'], $data->grid['ready'], 'sur ce que la tuile compte');

		$body = new ImportUi()->getAll($data->eStructure, $data->summary, $data->grid)->body;
		$this->assertEquals((string)$this->getFinancialYear()['id'], $this->getQuery($body, 'preaccounting/sale:doImportAll')['financialYear'] ?? NULL, 'et son bouton l\'importe, même si un autre onglet a ouvert un autre exercice');

		$this->assertEquals(\JsonAction::class, $this->executePageAction('preaccounting/sale:doImportAll', []), 'le bouton renvoie à la grille');
		$this->assertTrue(str_ends_with((string)$this->urlRedirected, '/import/ventes:synthese?month=2026-12'), 'sur le dernier mois, rendu : '.$this->urlRedirected);
		$this->assertEquals('2 opérations ont été importées.', $this->messageRedirected, 'et le message compte les deux mois');

		foreach(['novembre' => $ePaymentNovember, 'décembre' => $ePaymentDecember] as $label => $ePayment) {
			$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], $label.' est entré');
		}

		$this->assertEquals(0, $this->openSummary()->grid['ready'], 'plus rien n\'est prêt');
		$this->assertEquals(\RedirectAction::class, $this->executePageAction('preaccounting/import:all', [], 'GET'), 'et le panneau renvoie à la grille');

	}

	/** « Tout importer » s'arrête au premier mois qui échoue : ceux d'avant sont entrés, et la grille s'ouvre sur lui. */
	public function testImportAllStopsAtTheFirstFailure(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		[, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->movePayment($ePayment, '2026-11-05');

		$this->createSaleOutOfTheYear();

		// Une facture dont l'article n'a pas de compte, que l'import laisse de côté
		[$eInvoiceBlocked] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->removeAccount($eInvoiceBlocked);

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('preaccounting/sale:doImportAll', [], data: $data), 'l\'écran reste en place');
		$this->assertDiffer(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'novembre est entré');
		$this->assertTrue($data->fw->ko(), 'l\'erreur est rendue');
		$this->assertEquals('2026-12', $data->month, 'la grille s\'ouvre sur le mois refusé');
		$this->assertTrue($data->grid['months']['2026-12']['ready'] > 0, 'qui reste prêt');
		$this->assertEquals(1, $data->imported, 'et compte ce qui est entré avant lui');

		// L'affiche ne se propose qu'à partir de cinq produits, que la structure hôte n'a pas
		$data->productsActive = max(\preaccounting\PreaccountingUi::PRODUCTS_MIN_PROFILE, $data->productsActive);

		$instructions = $this->renderInstructions($data, 'doImportAll');
		$this->assertTrue(str_contains(json_encode($instructions), 'configuration:updatePreaccounting'), 'l\'affiche des comptes à paramétrer reste à l\'écran');

		$this->assertEquals(['#preaccounting-import'], array_column(array_filter($instructions, fn($instruction) => $instruction[0] === 'qs'), 1), 'la réponse repeint la grille');
		$this->assertEquals(['purgeLayers'], $instructions[0][1][0] ?? NULL, 'une fois le panneau fermé, qui emporterait sinon le message d\'erreur');
		$this->assertTrue(str_contains(json_encode($instructions, JSON_UNESCAPED_UNICODE), 'Décembre 2026'), 'et nomme le mois où l\'import s\'est arrêté');

	}

	/**
	 * Une facture de janvier réglée en novembre, sous chaque régime : au livre des recettes elle compte au mois de son
	 * règlement, à l'engagement au mois de sa date, chaque fois une seule fois.
	 */
	public function testEachRegimeCountsOnce(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-11-20 10:00:00');
		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->setClock('2026-12-20 10:00:00');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->setRegime($accountingMode);
			\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
			\structure\ConfigurationLib::forget($this->eStructure);

			$data = $this->openSummary();

			$counts = array_filter(array_map(fn($month) => array_sum(array_intersect_key($month['cells']['invoice'] ?? [], ['toFix' => TRUE, 'ready' => TRUE, 'imported' => TRUE])), $data->grid['months']));

			$month = match($accountingMode) {
				\financialYear\FinancialYear::CASH_RECEIPTS => '2026-11',
				\financialYear\FinancialYear::ACCOUNTING => '2026-01',
			};

			$this->assertEquals([$month => 1], $counts, $regime.' : une seule case, celle du bon mois');

		});

	}

	/** Un exercice clos montre ses mois sans rien proposer. */
	public function testClosedYear(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-10-05 10:00:00');
		$this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE);

		$this->setClock('2026-12-20 10:00:00');
		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);
		$this->importMonth('2026-12');
		[, $ePayment] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$data = $this->openSummary();
		$this->assertEquals(NULL, $data->importRefusal, 'l\'exercice ouvert importe');
		$this->assertTrue($data->grid['ready'] > 0, 'a de quoi importer');
		$this->assertTrue($data->grid['toFix'] > 0, 'et de quoi débloquer');

		// Sans le geste de clôture, qui exige des contrôles que ce cas n'éprouve pas : l'écran ne lit que l'état
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-12-20']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$data = $this->openSummary();
		$h = $this->render($data);

		$this->assertEquals(ResumeLib::REFUSAL_CLOSED, $data->importRefusal, 'l\'exercice clos n\'importe plus');
		$this->assertEquals([0, 0], [$data->grid['toFix'], $data->grid['ready']], 'rien à débloquer ni à importer');
		$this->assertEquals(NULL, $data->month, 'aucun mois ouvert');
		$this->assertTrue($data->grid['months']['2026-12']['cells']['invoice']['imported'] > 0, 'ce qui est importé reste montré');
		$this->assertFalse(str_contains($h, 'sale:doImportMonth'), 'aucun bouton');
		$this->assertFalse(str_contains($h, 'import:all'), 'ni panneau');

		// Le panneau affiché avant la clôture, puis son bouton
		$this->assertEquals(\RedirectAction::class, $this->executePageAction('preaccounting/import:all', [], 'GET'), 'le panneau renvoie à la synthèse');
		$this->assertTrue(str_starts_with($this->executePageAction('preaccounting/sale:doImportAll', []), \NotExpectedAction::class), 'son bouton est refusé');
		$this->assertEquals(NULL, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'], 'et rien n\'entre');

	}

	/**
	 * Clos avant tout import, l'exercice n'a aucune source à montrer : l'état, sans une liste de mois vide de cases. À
	 * l'engagement, où une facture jamais importée compte encore après la clôture.
	 */
	public function testClosedYearNeverImported(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setClock('2026-12-20 10:00:00');
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);
		[$eInvoice] = $this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$this->assertFalse($this->openSummary()->hasItemMissingAccount, 'aucun compte à paramétrer quand chaque article a le sien');

		$this->removeAccount($eInvoice);

		$data = $this->openSummary();
		$this->assertTrue(str_contains($this->render($data), 'data-month="2026-'), 'ouvert, l\'exercice montre ses mois');
		$this->assertTrue($data->hasItemMissingAccount, 'et propose de paramétrer les comptes de l\'article qui n\'en a pas');

		// Sans le geste de clôture, comme testClosedYear()
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-12-20']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$data = $this->openSummary();
		$h = $this->render($data);

		$this->assertTrue($data->summary['total'] > 0, 'la facture compte encore, l\'écran n\'est pas celui d\'une structure sans opération');
		$this->assertEquals([], array_filter($data->grid['months'], fn($month) => $month['cells'] !== []), 'aucune opération comptée');
		$this->assertFalse($data->hasItemMissingAccount, 'aucun compte à paramétrer pour un import qui n\'aura pas lieu');
		$this->assertFalse(str_contains($h, 'data-month='), 'aucun mois listé');
		$this->assertTrue(str_contains($h, 'id="preaccounting-import"'), 'l\'écran dit seulement que l\'exercice est clos');

	}

	/** Qui lit la comptabilité sans la tenir voit la grille sans bouton, et son envoi est refusé. */
	public function testReaderCannotImport(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$this->connectAuthorAs(\structure\Role::LIMITED);

		$data = $this->openSummary();
		$ready = $data->grid['ready'];

		$this->assertTrue($ready > 0, 'la personne voit ce qui est prêt');
		$this->assertEquals(ResumeLib::REFUSAL_RIGHT, $data->importRefusal, 'sans pouvoir l\'importer');
		$this->assertFalse(str_contains($this->render($data), 'sale:doImportMonth'), 'aucun bouton');

		$action = $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => '2026-12', 'origin' => 'grid']);
		$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), 'l\'envoi est refusé, rendu : '.$action);

		$this->assertFalse(str_contains($this->render($data), 'preaccounting/import:all'), 'la tuile n\'ouvre rien');

		foreach(['preaccounting/import:all' => 'GET', 'preaccounting/sale:doImportAll' => 'POST'] as $page => $method) {
			$action = $this->executePageAction($page, [], $method);
			$this->assertTrue(str_starts_with($action, \NotAllowedAction::class), $page.' est refusée, rendu : '.$action);
		}

		$this->connectAuthorAs(\structure\Role::FULL);

		$this->assertEquals($ready, $this->openSummary()->grid['ready'], 'et rien n\'est entré');

		$this->assertEquals(\JsonAction::class, $this->executePageAction('preaccounting/sale:doImportMonth', ['month' => '2026-12', 'origin' => 'grid']), 'qui tient la comptabilité importe');
		$this->assertEquals(0, $this->openSummary()->grid['ready'], 'le mois est entré');

	}

	/** Avant la réponse à la question sur la TVA, aucun mois ne propose d'importer. */
	public function testVatGateClosesTheImport(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->createInvoiceReconciled(self::ITEMS_VAT, 144.00);

		$this->assertEquals(NULL, $this->openSummary()->importRefusal, 'la question a sa réponse');

		// Aucun geste du produit ne retire une réponse donnée : l'état est celui d'une structure qui n'a jamais répondu
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => NULL]);
		\structure\ConfigurationLib::forget($this->eStructure);

		$data = $this->openSummary();

		$this->assertEquals(ResumeLib::REFUSAL_VAT, $data->importRefusal, 'la question attend');
		$this->assertTrue($data->grid['ready'] > 0, 'ce qui est prêt reste compté');
		$this->assertFalse(str_contains($this->render($data), 'sale:doImportMonth'), 'aucun bouton');
		$this->assertFalse(str_contains($this->render($data), 'preaccounting/import:all'), 'la tuile n\'ouvre rien');
		$this->assertEquals(\RedirectAction::class, $this->executePageAction('preaccounting/import:all', [], 'GET'), 'le panneau renvoie à la question');

		$this->executePageAction('preaccounting/sale:doImportAll', []);

		$this->assertEquals($data->grid['ready'], $this->openSummary()->grid['ready'], 'l\'envoi n\'importe rien');

	}

	/** La synthèse, ouverte comme par le navigateur. */
	private function openSummary(array $input = []): \stdClass {

		$data = new \stdClass();
		$data->eUserOnline = \user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/ventes:synthese', $input, 'GET', $data), 'la synthèse s\'ouvre');

		return $data;

	}

	/** Les critères de l'adresse vers `$path` dans un écran. Vide quand il n'y mène pas. */
	private function getQuery(string $h, string $path): array {

		preg_match('#'.preg_quote($path, '#').'\?([^"]*)"#', $h, $match);
		parse_str(html_entity_decode($match[1] ?? ''), $query);

		return $query;

	}

	private function render(\stdClass $data): string {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($data->eUserOnline);

		try {
			return new ImportGridUi()->get($data->eStructure, $data->summary, $data->grid, $data->month, $data->importRefusal, $data->imported);
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	/** Les instructions que le navigateur reçoit d'un import refusé, dont les messages se lisent sur la structure de la page. */
	private function renderInstructions(\stdClass $data, string $name = 'doImportMonth'): array {

		$view = $this->getView('preaccounting/sale', $name);
		$template = new \AjaxTemplate();
		$eStructureInitial = \structure\Structure::getConnected();

		\structure\Structure::setConnected($data->eStructure);

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
			return $template->formatInstructions();
		} finally {
			\structure\Structure::setConnected($eStructureInitial);
		}

	}

	private function getSummary(): array {

		return ResumeLib::getImportSummary($this->getStructureAccounting(), $this->getFinancialYear());

	}

	private function importMonth(string $month): void {

		ImportLib::doMonth($this->getStructureAccounting(), $this->getSummary()['months'][$month]);

	}

	/** Une facture de deux ventes, comme celle du mois d'un client : son règlement ne désigne aucune des deux. */
	private function createInvoiceOfTwoSales(): \selling\Invoice {

		$cSale = new \Collection([
			\selling\SaleLib::getById($this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE)['id']),
			\selling\SaleLib::getById($this->createSaleWithItems(self::ITEMS_VAT, withPayment: FALSE)['id']),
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

	/** Le règlement et son opération bancaire passent au même jour : un virement compte au jour de la banque. */
	private function movePayment(\payment\Payment $ePayment, string $date): void {

		\payment\Payment::model()->update($ePayment, ['paidAt' => $date]);
		\bank\Cashflow::model()->update($ePayment['cashflow'], ['date' => $date]);

	}

	private function removeAccount(\selling\Invoice $eInvoice): void {

		$cItem = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale('IN', \selling\Sale::model()->select('id')->whereInvoice($eInvoice)->getCollection())
			->getCollection();

		foreach($cItem as $eItem) {
			$eItem['accountNumber'] = NULL;
			\selling\ItemLib::update($eItem, ['accountNumber']);
		}

	}

	/** Une opération de caisse du 20, dans un exercice ramené au 10 : son import échoue, et elle reste prête. */
	private function createSaleOutOfTheYear(): void {

		$eSale = $this->createSaleWithItems([[60.00, 20.0]], withPayment: FALSE);
		$this->createCashSelling($eSale, $this->createPayment($eSale, 60.00), 60.00, 20.0);

		// Sans build() : l'écran de l'exercice refuse de le raccourcir, et c'est cette fin au milieu du mois qui fait échouer l'import
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['endDate' => '2026-12-10']);

	}

	/** L'auteur du décor, dont le rôle sur la comptabilité est remplacé dans le cache des membres. */
	private function connectAuthorAs(string $accounting): void {

		$eUser = \user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get();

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
