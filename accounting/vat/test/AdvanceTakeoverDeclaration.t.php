<?php
namespace vat;

/**
 * Une vente de biens de 100 € hors taxe à 20 %, réglée 120 € le 15 décembre, facturée et livrée le 10 février de
 * l'exercice suivant, déclarée en CA3 mensuelle. L'acompte rend la taxe exigible à son encaissement, à concurrence de
 * son montant (CGI, art. 269, 2, a ; repris au 1er janvier 2027 par CIBS, art. L214-2 ; BOI-TVA-BASE-20-10 du
 * 21/12/2022, § 10 et § 65) : décembre déclare 100 € de base et 20 € de taxe, et février, qui reprend l'acompte par la
 * pièce de la facture (\preaccounting\FecLib::generateAdvanceTakeover()), ne les déclare pas une seconde fois. Janvier,
 * qui porte les à-nouveaux de l'exercice clos, ne déclare rien.
 *
 * La scène se joue dans les trois tenues de la comptabilité et au livre des recettes, l'exercice du règlement encore
 * ouvert à l'import de la facture, puis clos entre les deux. En trésorerie et au livre des recettes, le règlement
 * porte le produit et la taxe, et la facture n'écrit rien : décembre déclare la vente, février rien. Une structure
 * non assujettie ne déclare aucune base taxée.
 *
 * La pièce de la facture garde sa taxe entière, et la reprise la retire au taux de la vente : le 4191 repris entre
 * dans la base de février en négatif, et le 44571 de la reprise, rattaché à lui, dans la taxe de février.
 *
 * Le décor emprunte les exercices 2026 et 2027 de la structure hôte, tenus et ouverts dans la transaction du test.
 *
 * Lancement : dev/test package=vat file=AdvanceTakeoverDeclaration
 */
class AdvanceTakeoverDeclarationTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const DATE_PAYMENT = '2026-12-15';
	private const DATE_INVOICE = '2027-02-10';
	private const DATE_OPENING = '2027-01-20';
	private const DATE_INVOICE_SAME_MONTH = '2026-12-10';
	private const DATE_INVOICE_AFTER_SAME_MONTH = '2026-12-20';

	private const YEAR_SAME = 'un seul exercice';
	private const YEAR_OPEN = 'deux exercices ouverts';
	private const YEAR_CLOSED = 'le premier exercice clos avant la facture';

	private const FIELD_BASE = '0207-base';
	private const FIELD_TAX = '0207';

	private bool $hasVat;

	public function setUp(): void {
		parent::setUp();
		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];
	}

	public function tearDown(): void {
		parent::tearDown();
		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;
	}

	public function testSameYear(): void {
		$this->play(self::YEAR_SAME);
	}

	/** Le même acompte réglé par carte, rapproché de son mouvement bancaire comme le virement. */
	public function testSameYearCard(): void {
		$this->play(self::YEAR_SAME, \payment\MethodLib::CARD);
	}

	/**
	 * Le même acompte débité de la cagnotte du client : la structure a encaissé l'argent à la recharge, et le débit
	 * n'est pas lu comme l'encaissement d'un acompte (FecPaymentLib::isDebitAdvancePayment()). Il attend sa facture
	 * dans toutes les tenues, quand le virement du même jour entre en acompte aux débits.
	 */
	public function testSameYearWallet(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping;

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat, TRUE) === FALSE) {
					return;
				}

				$this->setClock(self::DATE_PAYMENT.' 12:00:00');

				$eSale = $this->createSaleWithItems([[120.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat, 'deliveredAt' => self::DATE_INVOICE], withPayment: FALSE);
				$eInvoice = $this->createInvoice($eSale);
				\selling\Invoice::model()->update($eInvoice, ['date' => self::DATE_INVOICE]);

				\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 500.00);
				$eInvoice['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);

				$ePaymentWallet = $this->createPayment($eInvoice, 60.00, $this->getMethodWallet());
				$ePaymentTransfer = $this->createPayment($eInvoice, 60.00, $this->getMethodTransfer());
				$this->reconcile($eInvoice, $ePaymentTransfer, 60.00);

				$isDebitAdvance = ($accountingType === \financialYear\FinancialYear::ACCRUAL and $hasVat and $vatChargeability === \structure\Configuration::DEBIT);

				$this->assertEquals(
					[FALSE, $isDebitAdvance],
					[\preaccounting\FecPaymentLib::isAdvancePayment($this->getPaymentForAdvance($ePaymentWallet)), \preaccounting\FecPaymentLib::isAdvancePayment($this->getPaymentForAdvance($ePaymentTransfer))],
					$label.' : le débit de la cagnotte attend sa facture, le virement entre en acompte aux débits'
				);

			}

		});

	}

	/**
	 * La facture du 20 décembre, après le règlement du 15 mais dans son mois : la taxe tombe dans le même mois, et le
	 * règlement attend sa facture dans toutes les tenues, sans acompte à écrire.
	 */
	public function testSameYearSameMonth(): void {
		$this->play(self::YEAR_SAME, invoiceDate: self::DATE_INVOICE_AFTER_SAME_MONTH);
	}

	public function testOpenYear(): void {
		$this->play(self::YEAR_OPEN);
	}

	public function testClosedYear(): void {
		$this->play(self::YEAR_CLOSED);
	}

	/**
	 * Le règlement du 15 décembre jamais importé, l'exercice 2026 clos : l'import n'écrit plus dans cet exercice
	 * (\preaccounting\ImportLib::getFinancialYearForImport()), et l'écran du mois de décembre le dit sur sa ligne, avec
	 * la marche à suivre : une écriture de correction au premier jour de l'exercice ouvert (PCG, art. 122-6), puis le
	 * rapprochement du mouvement bancaire avec elle. La ligne attend une étape menée ailleurs, elle n'a rien à corriger
	 * sur l'écran, et rien du mois ne s'importe.
	 */
	public function testClosedYearPaymentNotImported(): void {
		$this->playNotImported(self::DATE_INVOICE, 'acompte');
	}

	/**
	 * Le même règlement, pour une facture du 10 décembre jamais importée elle non plus. À l'engagement, rien d'autre
	 * que l'exercice clos ne l'écarte de la synthèse : le règlement d'une facture du mois est prêt
	 * (\preaccounting\ResumeLib::filterAccrualReadyPayments()), et seul le filtre des mouvements d'un exercice clos
	 * (\preaccounting\ResumeLib::getClosedCashflowIds()) le retire, comme l'écran.
	 */
	public function testClosedYearPaymentOfInvoiceSameMonthNotImported(): void {
		$this->playNotImported(self::DATE_INVOICE_SAME_MONTH, 'facture du mois');
	}

	private function playNotImported(string $invoiceDate, string $case): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($invoiceDate, $case) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping.', '.$case.', règlement jamais importé';

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat, FALSE) === FALSE) {
					return;
				}

				$this->setClock(self::DATE_PAYMENT.' 12:00:00');

				$eSale = $this->createSaleWithItems([[120.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat, 'deliveredAt' => $invoiceDate], withPayment: FALSE);
				$eInvoice = $this->createInvoice($eSale);

				// Décor : une facture datée d'un autre jour que celui de sa création, que le formulaire ne propose pas
				\selling\Invoice::model()->update($eInvoice, ['date' => $invoiceDate]);

				$ePayment = $this->createPayment($eInvoice, 120.00, $this->getMethodTransfer());
				$this->reconcile($eInvoice, $ePayment, 120.00);

				// À l'engagement, le règlement d'une facture du mois attend qu'elle parte avec lui dans le lot du mois
				$this->assertTrue(in_array($this->getScreenPayment($ePayment)['ignoredReason'], [\preaccounting\ImportLib::IGNORED_FINANCIAL_YEAR_CLOSED, 'absent de l\'écran'], TRUE) === FALSE, $label.' : l\'exercice ouvert, l\'écran montre le règlement et ne le dit pas clos');
				$this->assertEquals(1, $this->countReadyPayments($accountingType), $label.' : l\'exercice ouvert, la synthèse le compte prêt');

				$this->close();

				$this->setClock(self::DATE_PAYMENT.' 12:00:00');

				$ePaymentScreen = $this->getScreenPayment($ePayment);

				$this->assertEquals(\preaccounting\ImportLib::IGNORED_FINANCIAL_YEAR_CLOSED, $ePaymentScreen['ignoredReason'], $label.' : l\'écran dit que l\'exercice est clos');
				$this->assertEquals('2027-01-01', $ePaymentScreen['correctionDate'], $label.' : la correction au premier jour de l\'exercice ouvert');

				$this->assertEquals(
					'L\'exercice 2026 est clos. Passez une écriture de correction au 01/01/2027 et indiquez la date du règlement dans son libellé. Rapprochez ensuite le mouvement bancaire de cette écriture.',
					new \preaccounting\SaleUi()->getIgnoredReasonText($ePaymentScreen['ignoredReason'], $ePaymentScreen, $this->getStructureAccounting()),
					$label.' : le texte de la ligne'
				);

				$sections = \preaccounting\ImportLib::getSectionsBlocked(new \Collection(), new \Collection([$ePaymentScreen]));
				$this->assertEquals([1, 0], [$sections['nAwaiting'], $sections['nFixable']], $label.' : la ligne attend une étape, elle n\'a rien à corriger');
				$this->assertEquals(0, \preaccounting\ImportLib::countImportable(new \Collection([$ePaymentScreen])), $label.' : rien ne s\'importe');
				$this->assertEquals(0, $this->countReadyPayments($accountingType), $label.' : la synthèse ne le compte plus prêt, comme l\'écran');

			}

		});

	}

	/** Les règlements que la synthèse compte prêts au mois du paiement (\preaccounting\ResumeLib::countNotImportedPayments()). */
	private function countReadyPayments(string $accountingType): int {

		$month = substr(self::DATE_PAYMENT, 0, 7);

		$cPayment = \preaccounting\ResumeLib::countNotImportedPayments($this->getStructureAccounting(), [$month], 'invoice', \invoicing\Invoicing::OUT, accrual: $accountingType === \financialYear\FinancialYear::ACCRUAL);

		return $cPayment->offsetExists($month) ? $cPayment[$month]['count'] : 0;

	}

	/** Le règlement tel que l'écran du mois de son paiement le montre, sa raison d'écart posée. */
	private function getScreenPayment(\payment\Payment $ePayment): \payment\Payment {

		$this->setAdminOnline();

		$from = substr($ePayment['paidAt'], 0, 7).'-01';

		$cPayment = \preaccounting\ResumeLib::getPayments($this->getStructureAccounting(), 'invoice', $from, date('Y-m-t', strtotime($from)), \invoicing\Invoicing::OUT);

		\preaccounting\ImportLib::applyIgnoredReasons($cPayment);

		return $cPayment->find(fn($e) => $e->is($ePayment), limit: 1, default: new \payment\Payment(['ignoredReason' => 'absent de l\'écran']));

	}

	private function play(string $year, string $method = \payment\MethodLib::TRANSFER, string $invoiceDate = self::DATE_INVOICE): void {

		$isClosed = ($year === self::YEAR_CLOSED);
		$isSameMonth = (substr($invoiceDate, 0, 7) === substr(self::DATE_PAYMENT, 0, 7));

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($year, $method, $invoiceDate, $isClosed, $isSameMonth) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping.', '.$year;

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat, $year === self::YEAR_SAME) === FALSE) {
					return;
				}

				$dates = [self::DATE_PAYMENT, self::DATE_OPENING, self::DATE_INVOICE];
				$before = $hasVat ? $this->getDeclarations($dates) : $this->getTaxedSales($dates);

				$this->setClock(self::DATE_PAYMENT.' 12:00:00');

				$eSale = $this->createSaleWithItems([[120.00, $hasVat ? 20.0 : 0.0]], ['hasVat' => $hasVat, 'deliveredAt' => $invoiceDate], withPayment: FALSE);
				$eInvoice = $this->createInvoice($eSale);

				// Décor : une facture datée après le jour, que le formulaire ne propose pas
				\selling\Invoice::model()->update($eInvoice, ['date' => $invoiceDate]);

				$ePayment = $this->createPayment($eInvoice, 120.00, $this->getMethodFor($method));
				$this->reconcile($eInvoice, $ePayment, 120.00);

				$isAccrual = ($accountingType === \financialYear\FinancialYear::ACCRUAL);
				$isDebitAdvance = ($year === self::YEAR_SAME and $isSameMonth === FALSE and $isAccrual and $hasVat and $vatChargeability === \structure\Configuration::DEBIT);
				$isWaiting = ($year === self::YEAR_SAME and $isSameMonth === FALSE and $isAccrual and $isDebitAdvance === FALSE);

				// La synthèse des mois le compte prêt en décembre quand l'écran l'importe (ResumeLib::filterAccrualReadyPayments())
				$this->assertEquals($isWaiting ? 0 : 1, $this->countReadyPayments($accountingType), $label.' : la synthèse compte le règlement prêt en décembre, sauf à attendre sa facture');

				// L'écran du mois dit pourquoi le règlement entre au 4191 (SaleUi::getAdvanceText())
				if($isDebitAdvance) {
					$row = html_entity_decode(strip_tags(new \preaccounting\SaleUi()->getTableRow($this->getStructureAccounting(), $this->getScreenPayment($ePayment), TRUE)), ENT_QUOTES);
					$this->assertTrue(str_contains($row, 'Ce règlement entre en acompte au compte 4191, car la facture du '.\util\DateUi::numeric($invoiceDate).' est datée après le mois de ce règlement.'), $label.' : l\'écran dit l\'acompte');
				}

				$this->import();

				// Dans un seul exercice, le règlement à l'engagement attend sa facture d'un mois suivant
				// (ImportLib::isDocumentPending()), sauf aux débits, où il entre en acompte (FecPaymentLib::isAdvancePayment())
				$this->assertEquals($isWaiting, \payment\PaymentLib::getById($ePayment['id'])['accountingHash'] === NULL, $label.' : le règlement entre en décembre, sauf à attendre sa facture');

				if($isClosed) {
					$this->close();
				}

				$this->setClock($invoiceDate.' 12:00:00');
				$this->import();

				$paymentHash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];
				$this->assertDiffer(NULL, $paymentHash, $label.' : le règlement est au journal');

				if($isAccrual) {
					$this->assertPieces((string)$paymentHash, (string)\selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'], $hasVat, $vatChargeability, $year === self::YEAR_SAME and $isDebitAdvance === FALSE, $label);
				}

				if($hasVat === FALSE) {
					$this->assertEquals($before, $this->getTaxedSales($dates), $label.' : aucune base taxée');
					continue;
				}

				$after = $this->getDeclarations($dates);

				$this->assertEquals($isAccrual, \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'] !== NULL, $label.' : la facture n\'entre qu\'à l\'engagement');

				$declared = [$this->getDeclared($before[self::DATE_PAYMENT], $after[self::DATE_PAYMENT]), $this->getDeclared($before[self::DATE_INVOICE], $after[self::DATE_INVOICE])];
				$this->assertEquals([100.00, 20.00], [round($declared[0][0] + $declared[1][0], 2), round($declared[0][1] + $declared[1][1], 2)], $label.' : la vente est déclarée une seule fois');

				$this->assertEquals([100.00, 20.00], $this->getDeclared($before[self::DATE_PAYMENT], $after[self::DATE_PAYMENT]), $label.', décembre : la taxe de l\'acompte, exigible à son encaissement');
				$this->assertEquals([0.0, 0.0], $this->getDeclared($before[self::DATE_OPENING], $after[self::DATE_OPENING]), $label.', janvier : rien');
				$this->assertEquals([0.0, 0.0], $this->getDeclared($before[self::DATE_INVOICE], $after[self::DATE_INVOICE]), $label.', février : l\'acompte n\'est pas déclaré une seconde fois');

			}

		});

	}

	/**
	 * Les pièces à l'engagement : la facture garde sa taxe entière, et sa reprise de l'acompte, quand elle existe, retire
	 * le 4191 au taux de la vente avec sa TVA rattachée ; les deux pièces soldent le 4191, le 44587 et le client.
	 */
	private function assertPieces(string $paymentHash, string $invoiceHash, bool $hasVat, string $vatChargeability, bool $isSameYear, string $label): void {

		$vatClass = ($vatChargeability === \structure\Configuration::CASH) ? \account\AccountSetting::VAT_SELL_PENDING_CLASS : \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT;

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'type', 'amount', 'vatRate', 'operation'])
			->whereHash('IN', [$paymentHash, $invoiceHash])
			->sort(['id' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		$balances = [];
		$vatInvoice = 0.0;
		$takeover = [];

		foreach($cOperation as $eOperation) {

			$amount = ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];
			$class = substr($eOperation['accountLabel'], 0, (\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], '411')) ? 3 : 5);
			$balances[$class] = round(($balances[$class] ?? 0.0) + $amount, 2);

			if($eOperation['hash'] !== $invoiceHash) {
				continue;
			}

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $vatClass) and $eOperation['type'] === \journal\Operation::CREDIT) {
				$vatInvoice = round($vatInvoice + $eOperation['amount'], 2);
			}

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)) {
				$takeover[] = '4191 '.$eOperation['type'].' '.$eOperation['amount'].' taux '.(float)$eOperation['vatRate'];
			} else if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS)) {
				$takeover[] = '44587 '.$eOperation['type'].' '.$eOperation['amount'];
			} else if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $vatClass) and $eOperation['type'] === \journal\Operation::DEBIT) {
				$eOperationOrigin = $eOperation['operation']->empty() ? new \journal\Operation() : $cOperation[$eOperation['operation']['id']] ?? new \journal\Operation();
				$takeover[] = $vatClass.' '.$eOperation['type'].' '.$eOperation['amount'].' rattachée à '.($eOperationOrigin->empty() ? 'rien' : substr($eOperationOrigin['accountLabel'], 0, 4).' '.$eOperationOrigin['type']);
			}

		}

		$this->assertEquals($hasVat ? 20.00 : 0.0, $vatInvoice, $label.' : la facture garde sa taxe entière');

		foreach([\account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS, \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS, '411'] as $class) {
			$this->assertEquals(0.0, $balances[$class] ?? 0.0, $label.' : le '.$class.' est soldé');
		}

		// Dans un seul exercice, hors des débits, le règlement n'est pas un acompte et la facture n'a rien à reprendre
		if($isSameYear) {
			$expected = [];
		} else if($hasVat) {
			$expected = ['4191 debit 120 taux 20', '44587 credit 20', $vatClass.' debit 20 rattachée à 4191 debit'];
		} else {
			$expected = ['4191 debit 120 taux 0'];
		}

		$this->assertEquals($expected, $takeover, $label.' : la reprise de l\'acompte');

	}

	/** Le règlement relu comme la synthèse le lit (ResumeLib::getPaymentSelection()), avec son document et son mouvement. */
	private function getPaymentForAdvance(\payment\Payment $ePayment): \payment\Payment {

		return \payment\Payment::model()
			->select(\preaccounting\ResumeLib::getPaymentSelection())
			->whereId($ePayment['id'])
			->get();

	}

	/** Le moyen du règlement, d'après son `fqn`. */
	private function getMethodFor(string $method): \payment\Method {

		if($method === \payment\MethodLib::TRANSFER) {
			return $this->getMethodTransfer();
		}

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $method);

		if($eMethod->empty()) {

			$eMethod = new \payment\Method([
				'structure' => $this->eStructure,
				'fqn' => $method,
				'name' => 'Carte',
				'online' => FALSE,
				'status' => \payment\Method::ACTIVE,
			]);

			\payment\MethodLib::create($eMethod);

		}

		return $eMethod;

	}

	/** Les tenues d'un régime : `[type de comptabilité, exigibilité de la TVA]`. */
	private function getKeepings(string $accountingMode): array {

		return match($accountingMode) {
			\financialYear\FinancialYear::ACCOUNTING => [
				'engagement, débits' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
				'engagement, encaissements' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH],
				'trésorerie' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			],
			\financialYear\FinancialYear::CASH_RECEIPTS => [
				'livre des recettes' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			],
		};

	}

	/** Les exercices du règlement et de la facture, ouverts, sous le même régime et la CA3 mensuelle. */
	private function prepare(string $accountingMode, string $accountingType, string $vatChargeability, bool $hasVat, bool $isSameYear): bool {

		foreach([self::DATE_PAYMENT, self::DATE_INVOICE] as $date) {

			$this->setClock($date.' 12:00:00');

			if($this->requireFinancialYear() === FALSE) {
				return FALSE;
			}

			// Sans build() : le décor pose la tenue et rouvre un exercice que le formulaire ne rouvre pas
			\financialYear\FinancialYear::model()
				->whereId($this->getFinancialYear()['id'])
				->update([
					'accountingMode' => $accountingMode,
					'accountingType' => $accountingType,
					'status' => \financialYear\FinancialYear::OPEN,
					'vatSystem' => \financialYear\FinancialYear::REEL_NORMAL,
					'vatFrequency' => \financialYear\FinancialYear::MONTHLY,
				]);

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		}

		if($this->assertDecorPresent(
			$this->getFinancialYear()['startDate'] === '2027-01-01' and \financialYear\FinancialYearLib::getFinancialYearForDate(self::DATE_PAYMENT, \financialYear\FinancialYearLib::getAll())['endDate'] === '2026-12-31',
			'deux exercices contigus de la structure '.static::STRUCTURE.', 2026 et 2027'
		) === FALSE) {
			return FALSE;
		}

		if($isSameYear) {

			// Sans build() : le décor pose un exercice de dix-huit mois qui porte le règlement et la facture
			\financialYear\FinancialYear::model()->whereId($this->getFinancialYear()['id'])->update(['startDate' => '2027-07-01']);
			\financialYear\FinancialYear::model()->whereEndDate('2026-12-31')->update(['endDate' => '2027-06-30']);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		}

		$this->setAdminOnline();
		$this->setHasVat($hasVat);
		$this->setVatChargeability($vatChargeability);

		return TRUE;

	}

	/** 2026 clos, et 2027 ouvert de ses à-nouveaux hors livre des recettes, comme `ClosingAccrualPassDepositTest::closeAndOpen()`. */
	private function close(): void {

		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getFinancialYearForDate(self::DATE_PAYMENT, \financialYear\FinancialYearLib::getAll());

		\journal\OperationLib::setNumbers($eFinancialYearPrevious);

		// Sans build() ni la clôture entière : la scène ne regarde que l'import qui suit un exercice clos
		\financialYear\FinancialYear::model()->whereId($eFinancialYearPrevious['id'])->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-01-05']);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::DATE_INVOICE, \financialYear\FinancialYearLib::getAll());

		// Un livre des recettes n'a pas d'à-nouveaux (OpeningLib::open())
		if($eFinancialYear->isCashReceipts()) {
			return;
		}

		$this->setAdminOnline();

		\financialYear\FinancialYearLib::openFinancialYear(\financialYear\FinancialYearLib::getFinancialYearForDate(self::DATE_INVOICE, \financialYear\FinancialYearLib::getAll()), [(string)\journal\JournalCodeLib::askReversable()['id']]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function import(): void {

		$this->setAdminOnline();

		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoice', substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);

	}

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor FEC'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	/** La CA3 de chaque mois, par les appels de l'écran (`accounting/vat/page/vat.p.php`, onglet `cerfa`). */
	private function getDeclarations(array $dates): array {

		$declarations = [];

		foreach($dates as $date) {

			$this->setClock($date.' 12:00:00');

			$eStructure = $this->getStructureAccounting();

			$allPeriods = VatLib::getAllPeriodForDeclaration($eStructure, $eStructure['eFinancialYear']);
			$period = array_find($allPeriods, fn(array $period) => $period['from'] <= $date and $period['to'] >= $date);

			if($period === NULL) {
				throw new \Exception('No period for '.$date.', '.count($allPeriods).' found');
			}

			$vatParameters = VatLib::extractCurrentPeriod($allPeriods, $period['from']);
			$search = VatLib::getSearchForPeriod($vatParameters['from'], $vatParameters['to']);
			$eFinancialYearCerfa = VatLib::getFinancialYearForCerfa($vatParameters);

			$declarations[$date] = VatLib::getVatDataDeclaration($eStructure, $vatParameters['financialYear'], $search, precision: 2, eFinancialYearCerfa: $eFinancialYearCerfa);

		}

		return $declarations;

	}

	/** Sans TVA, aucune déclaration : le chiffre d'affaires du contrôle, par taux taxé, de chaque mois. */
	private function getTaxedSales(array $dates): array {

		$sales = [];

		foreach($dates as $date) {

			$this->setClock($date.' 12:00:00');
			$sales[$date] = [];

			foreach(VatLib::getForCheck($this->getStructureAccounting(), VatLib::getSearchForPeriod(substr($date, 0, 7).'-01', date('Y-m-t', strtotime($date))))['sales'] as $vatRate => $sale) {
				if((float)$vatRate > 0.0) {
					$sales[$date][$vatRate] = round($sale['amount'], 2);
				}
			}

		}

		return $sales;

	}

	/** La base et la taxe à 20 % que la scène ajoute au mois. */
	private function getDeclared(array $before, array $after): array {

		return [
			round(($after[self::FIELD_BASE] ?? 0.0) - ($before[self::FIELD_BASE] ?? 0.0), 2),
			round(($after[self::FIELD_TAX] ?? 0.0) - ($before[self::FIELD_TAX] ?? 0.0), 2),
		];

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		// Sans build() : le décor pose un booléen déjà typé, il n'y a ni saisie ni borne à valider
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

}
?>
