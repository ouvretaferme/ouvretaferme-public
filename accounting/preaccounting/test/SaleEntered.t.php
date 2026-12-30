<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les ventes importées que la structure avait peut-être déjà enregistrées (`SaleEnteredLib::getImported()`), et leur point
 * sur la page de clôture (`financialYear/index:close`).
 *
 * Une facture de 100,00 toutes taxes comprises, à 20 %, réglée par un virement rapproché le 20 novembre 2026, est importée
 * par `ImportLib::do()`. La même vente est saisie par « Enregistrer une écriture » (`OperationLib::prepareOperations()`).
 *
 * Pas joués ici : une vente réglée au cahier de caisse, une écriture extournée par l'ouverture et une reprise de FEC, lues
 * sur les structures de dev le 28/12/2026.
 *
 * Lancement : dev/test package=preaccounting file=SaleEntered
 */
class SaleEnteredTest extends FecFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const DATE = '2026-11-20';

	/** La vente et sa saisie comptent deux fois le produit, au livre comme en comptabilité, assujettie ou non. */
	public function testASaleEnteredThenImportedIsShownUntilItIsCorrected(): void {

		$regimes = [
			[\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH],
			[\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL],
			[\financialYear\FinancialYear::CASH_RECEIPTS, \financialYear\FinancialYear::CASH],
		];

		foreach($regimes as [$accountingMode, $accountingType]) {

			foreach([TRUE, FALSE] as $hasVat) {

				$label = $accountingMode.' '.$accountingType.' '.($hasVat ? 'avec TVA' : 'sans TVA');

				$this->restart($accountingMode, $accountingType, $hasVat);

				$rate = $hasVat ? 20.0 : 0.0;
				$this->importSale([[100.0, $rate]]);
				$this->assertEquals([], $this->getImported(), $label.' : une vente importée seule n\'est pas un doublon');

				$hash = $this->enterSale('512', [[100.0, $rate]]);
				$sales = $this->getImported();

				$this->assertEquals([100.0], array_column($sales, 'amount'), $label.' : la vente est montrée une fois');
				$this->assertEquals([$hash, 'f'], [$sales[0]['eOperationEntered']['hash'], substr($sales[0]['eOperationImported']['hash'], -1)], $label.' : avec la saisie et l\'import');
				$this->assertEquals($hasVat ? SaleEnteredLib::GESTURE_ASK : SaleEnteredLib::GESTURE_DELETE, $sales[0]['gesture'], $label.' : le geste dépend de la TVA');

				\journal\OperationLib::deleteByHash($hash);
				$this->assertEquals([], $this->getImported(), $label.' : la saisie supprimée, la vente n\'est plus montrée');

			}

		}

	}

	/** L'écriture donnée par le point, enregistrée telle quelle, fait disparaitre la vente ; l'autre vente reste. */
	public function testTheReversalGivenRemovesTheSale(): void {

		foreach(['512' => FALSE, '411' => TRUE] as $class => $isUnpaid) {

			$this->restart();

			$items = [[105.5, 5.5], [120.0, 20.0]];
			$this->importSale($items);
			$this->importSale([[50.0, 20.0]]);
			$this->enterSale((string)$class, $items);
			$this->enterSale('512', [[50.0, 20.0]]);

			$sales = $this->getImported();
			$this->assertEquals([50.0, 225.5], $this->sorted(array_column($sales, 'amount')), $class.' : les deux ventes');

			$sale = array_find($sales, fn(array $e) => $e['amount'] === 225.5);

			$this->assertEquals($isUnpaid, $sale['isUnpaid'], $class.' : l\'encaissement est lu sur la saisie');
			$this->assertTrue($sale['isImportPaid'], $class.' : et sur l\'import');
			$this->assertEquals([[NULL, 'credit', 225.5], [5.5, 'debit', 100.0], [20.0, 'debit', 100.0]], $this->sorted(array_map(fn(array $line) => [$line['vatRate'], $line['type'], $line['amount']], $sale['reversal'])), $class.' : une ligne par taux, hors taxe, puis le total en face');
			$this->assertEquals((string)$class, array_last($sale['reversal'])['eAccount']['class'], $class.' : en face, le compte qui garde un débit en trop');

			$this->enterReversal($sale);

			$this->assertEquals([50.0], array_column($this->getImported(), 'amount'), $class.' : la vente annulée n\'est plus montrée, l\'autre si');

			// 105,50 à 5,5 % et 120,00 à 20 % comptés une fois, 50,00 à 20 % encore deux
			$this->assertEquals(round(5.5 + 20.0 + 2 * 8.33, 2), $this->getVatToDeclare(), $class.' : la déclaration à venir ne compte la TVA de la vente qu\'une fois');

		}

	}

	/** Deux ventes du même jour au même prix : l'écriture donnée annule celle que le point montrait, ou celle du client qu'elle porte. */
	public function testTheReversalIsOfTheSaleShown(): void {

		foreach(['numéro de la vente' => FALSE, 'numéro de l\'autre vente' => TRUE, 'ni numéro ni tiers' => FALSE] as $label => $hasOther) {

			$this->restart();

			$eInvoiceOther = $this->importSale();
			$eInvoice = $this->importSale();
			$hash = $this->enterSale('512');
			$this->setOnEntry($hash, ['document' => $eInvoice['number']]);

			$sales = $this->getImported();
			$this->assertEquals([$eInvoice['id']], array_map(fn(array $e) => $e['eDocument']['id'], $sales), 'témoin : la vente du numéro');

			$hashReversal = $this->enterReversal($sales[0]);

			if($hasOther) {
				$this->setOnEntry($hashReversal, ['document' => $eInvoiceOther['number']]);
			} else if($label === 'ni numéro ni tiers') {
				$this->setOnEntry($hashReversal, ['document' => NULL, 'thirdParty' => NULL]);
			}

			$this->assertEquals($hasOther ? [$eInvoice['id']] : [], array_map(fn(array $e) => $e['eDocument']['id'], $this->getImported()), $label);

		}

	}

	/** Une écriture n'enregistre qu'une vente, et le numéro de pièce prime le même jour. */
	public function testAnEntryRecognizesOneSale(): void {

		$this->restart();

		$this->importSale();
		$eInvoice = $this->importSale();

		$hash = $this->enterSale('512', date: '2026-10-05');
		$this->assertEquals([], $this->getImported(), 'ni le jour, ni le client, ni le numéro : le montant seul ne suffit pas');

		$this->setOnEntry($hash, ['document' => $eInvoice['number'], 'thirdParty' => $this->getCustomerThirdParty($eInvoice)]);
		$sales = $this->getImported();
		$this->assertEquals([[$eInvoice['id'], SaleEnteredLib::REASON_NUMBER_CUSTOMER]], array_map(fn(array $e) => [$e['eDocument']['id'], $e['reason']], $sales), 'la facture du numéro, et elle seule');

		$this->setOnEntry($hash, ['date' => '2025-10-05']);
		$this->assertEquals([$eInvoice['id']], array_map(fn(array $e) => $e['eDocument']['id'], $this->getImported()), 'le numéro et le client valent à plus d\'un an');
		$this->setOnEntry($hash, ['date' => '2026-10-05']);

		$this->enterSale('512');
		$this->assertEquals(2, count($this->getImported()), 'une seconde écriture reconnait la seconde vente');

	}

	/** La saisie dont la TVA est déclarée est gardée ; déclarée des deux côtés, la vente le dit. */
	public function testADeclaredEntryIsKept(): void {

		$this->restart();

		$this->importSale();
		$hash = $this->enterSale('512');
		$hashImported = $this->getImported()[0]['eOperationImported']['hash'];

		$eDeclaration = $this->declare('2026-11-01', '2026-11-30', '2026-12-31 10:00:00');
		$this->setOnEntry($hash, ['vatDeclaration' => $eDeclaration]);

		$sale = $this->getImported()[0];
		$this->assertEquals([SaleEnteredLib::GESTURE_KEEP, FALSE], [$sale['gesture'], $sale['isDeclaredTwice']], 'la saisie seule est déclarée');

		$this->setOnEntry($hashImported, ['vatDeclaration' => $eDeclaration]);
		$sale = $this->getImported()[0];
		$this->assertEquals([SaleEnteredLib::GESTURE_KEEP, TRUE], [$sale['gesture'], $sale['isDeclaredTwice']], 'les deux le sont');

		// Un remboursement obtenu sur la période suivante : la vente en trop ne se corrige plus que par une rectificative
		$eDeclarationRefund = $this->declare('2026-12-01', '2026-12-31', '2026-12-31 11:00:00', [$eDeclaration->getCerfaClass()::REFUND_REQUESTED_FIELD => 800], TRUE);
		$sale = $this->getImported()[0];
		$this->assertEquals([NULL, SaleEnteredLib::CASE_RECTIFICATION], [$sale['gesture'], $sale['case']], 'aucun geste ne promet une reprise automatique');

		\vat\Declaration::model()->delete($eDeclarationRefund);

		// Rattachée par sa date après le dépôt : rien ne dit qu'elle y a été comptée
		\vat\Declaration::model()->update($eDeclaration, ['declaredAt' => '2026-12-01 10:00:00']);
		$sale = $this->getImported()[0];
		$this->assertEquals([NULL, SaleEnteredLib::CASE_FROZEN], [$sale['gesture'], $sale['case']], 'ni gardée d\'office, ni supprimable');

	}

	/** Deux opérations bancaires sont deux ventes, sauf même numéro ; la même opération, ou la même relevée deux fois, en est une. */
	public function testBankOperationsTellSalesApart(): void {

		$this->restart();

		$eInvoice = $this->importSale();
		$hash = $this->enterSale('512');
		$this->assertEquals(1, count($this->getImported()), 'témoin : sans opération bancaire, la vente est montrée');

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 100.0, 'Un autre virement');
		$this->link($hash, $eCashflow);
		$this->assertEquals([], $this->getImported(), 'deux virements différents');

		$this->setOnEntry($hash, ['document' => $eInvoice['number']]);
		$this->assertEquals([SaleEnteredLib::REASON_NUMBER], array_column($this->getImported(), 'reason'), 'deux virements, le même numéro');

		$this->setOnEntry($hash, ['document' => NULL]);

		// Le fichier de la banque, puis la connexion à la banque, qui n'a pas le libellé au même endroit
		$eImport = $this->createBankImport(\bank\Import::ENABLE_BANKING);
		\bank\Cashflow::model()->update($this->getCashflow(), ['import' => $this->createBankImport(\bank\Import::OFX)]);
		\bank\Cashflow::model()->update($eCashflow, ['date' => self::DATE, 'name' => NULL, 'import' => $eImport]);
		$this->assertEquals([SaleEnteredLib::CASE_BANKED_TWICE], array_column($this->getImported(), 'case'), 'le même virement, relevé deux fois');

		\bank\Cashflow::model()->update($this->getCashflow(), ['import' => $eImport]);
		$this->assertEquals([], $this->getImported(), 'deux virements du même relevé');

		\bank\Cashflow::model()->update($this->getCashflow(), ['import' => $this->createBankImport(\bank\Import::OFX)]);
		\bank\Cashflow::model()->update($eCashflow, ['import' => $this->createBankImport(\bank\Import::OFX)]);
		$this->assertEquals([], $this->getImported(), 'deux fichiers, sans le même libellé');

		$eCashflowImported = $this->getCashflow();
		$this->link($hash, $eCashflowImported);
		$this->assertEquals([[SaleEnteredLib::REASON_BANK, SaleEnteredLib::GESTURE_ASK]], array_map(fn(array $e) => [$e['reason'], $e['gesture']], $this->getImported()), 'le même virement');

	}

	/** Un marché réglé par plusieurs moyens : la saisie des seules espèces reconnait leur règlement, le même jour seulement. */
	public function testTheCashOfAMarketIsRecognized(): void {

		foreach([[self::DATE, 1], ['2026-10-05', 0]] as [$date, $n]) {

			$this->restart();

			$eSale = $this->importPayment(250.0, 100.0);
			$this->enterSale('531', date: $date);

			$sales = $this->getImported();
			$this->assertEquals($n, count($sales), 'saisie du '.$date);

			if($n === 1) {
				$this->assertEquals([$eSale['id'], 100.0, SaleEnteredLib::REASON_DAY, SaleEnteredLib::GESTURE_ASK], [$sales[0]['eDocument']['id'], $sales[0]['amount'], $sales[0]['reason'], $sales[0]['gesture']], 'le montant des espèces, pas celui du marché');
			}

		}

	}

	/** Une écriture pour les règlements d'une journée les reconnait tous, sauf quand deux combinaisons donnent la même somme. */
	public function testAnEntryForSeveralPaymentsRecognizesThem(): void {

		$this->restart();

		$ids = [];

		foreach([59.0, 78.25, 54.35] as $amount) {
			$ids[] = $this->importPayment($amount, $amount)['id'];
		}

		$this->importPayment(500.0, 500.0);
		$hash = $this->enterSale('531', [[191.6, 20.0]]);

		$sales = $this->getImported();
		$this->assertEquals($this->sorted($ids), $this->sorted(array_map(fn(array $e) => $e['eDocument']['id'], $sales)), 'les trois règlements de la somme, pas le quatrième');
		$this->assertEquals([$hash], array_values(array_unique(array_map(fn(array $e) => $e['eOperationEntered']['hash'], $sales))), 'une seule écriture');
		$this->assertEquals([SaleEnteredLib::GESTURE_ASK], array_values(array_unique(array_column($sales, 'gesture'))), 'le geste vaut pour chacun');

		$h = new SaleEnteredUi()->listForClosing($sales, FALSE);
		$this->assertEquals([1, 1, 1], [substr_count($h, 'Si toutes ces ventes sont en double, regardez'), substr_count($h, 'Sinon, ne supprimez aucune'), substr_count($h, '<ol>')], 'l\'écriture se supprime pour toutes ou pour aucune');
		$this->assertEquals([SaleEnteredLib::REASON_GROUPED], array_values(array_unique(array_column($sales, 'reason'))), 'la raison ne dit pas « même montant »');

		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%')->update(['amount' => 9.99]);
		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', '70%')->update(['amount' => 181.61, 'vatRate' => 5.5]);
		$salesOtherVat = $this->getImported();
		$this->assertEquals([[NULL, SaleEnteredLib::CASE_VAT_AMOUNT]], array_values(array_unique(array_map(fn(array $e) => [$e['gesture'], $e['case']], $salesOtherVat), SORT_REGULAR)), 'la même somme, une autre TVA');
		$this->assertEquals([3, 0], [substr_count($h = new SaleEnteredUi()->listForClosing($salesOtherVat, FALSE), ' de TVA à '), substr_count($h, '9,99')], 'la TVA de chaque import, pas celle de toute la saisie en face d\'une seule vente');
		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%')->update(['amount' => 31.93]);
		\journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', '70%')->update(['amount' => 159.67, 'vatRate' => 20.0]);

		$saleReversed = array_find($sales, fn(array $e) => $e['amount'] === 78.25);

		$hashNotCounted = $saleReversed['eOperationImported']['hash'];
		$eDeclaration = $this->declare('2026-11-01', '2026-11-30', '2026-12-01 10:00:00');
		$this->setOnEntry($hashNotCounted, ['vatDeclaration' => $eDeclaration]);
		$this->assertEquals([[NULL, SaleEnteredLib::CASE_AMOUNT], [NULL, SaleEnteredLib::CASE_AMOUNT], [NULL, SaleEnteredLib::CASE_NOT_COUNTED]], $this->sorted(array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported())), 'une seule sans geste : supprimer la saisie emporterait aussi celle-là');
		$this->setOnEntry($hashNotCounted, ['vatDeclaration' => NULL]);
		\vat\Declaration::model()->delete($eDeclaration);

		$hashReversal = $this->enterReversal($saleReversed);
		$this->assertEquals([54.35, 59.0], $this->sorted(array_column($this->getImported(), 'amount')), 'la première annulée, les deux autres sont encore comptées deux fois');
		$this->assertEquals([[NULL, SaleEnteredLib::CASE_AMOUNT, []]], array_values(array_unique(array_map(fn(array $e) => [$e['gesture'], $e['case'], $e['reversal']], $this->getImported()), SORT_REGULAR)), 'supprimer la saisie emporterait la vente déjà annulée');

		$this->setOnEntry($hash, ['vatDeclaration' => $this->declare('2026-11-01', '2026-11-30', '2026-12-31 10:00:00')]);
		$this->assertEquals([[SaleEnteredLib::GESTURE_KEEP, 2], [SaleEnteredLib::GESTURE_KEEP, 2]], array_map(fn(array $e) => [$e['gesture'], count($e['reversal'])], $this->getImported()), 'gardée, la saisie vaut encore pour les deux autres');
		$this->setOnEntry($hash, ['vatDeclaration' => NULL]);

		\journal\OperationLib::deleteByHash($hashReversal);

		$this->importPayment(59.0, 59.0);
		$this->assertEquals([], $this->getImported(), 'deux règlements de 59,00 : rien ne dit lequel');

	}

	/** Un client régulier paie souvent la même somme : un règlement partiel n'est pas reconnu un autre jour par son seul client. */
	public function testACustomerAloneDoesNotRecognizeAPartialPayment(): void {

		$this->restart();

		$eSale = $this->importPayment(250.0, 100.0);
		$hash = $this->enterSale('531', date: '2026-10-05');
		$this->setOnEntry($hash, ['thirdParty' => $this->getCustomerThirdParty($eSale)]);
		$this->assertEquals([], $this->getImported(), 'même client et même montant, un autre jour');

		$this->setOnEntry($hash, ['date' => self::DATE]);
		$this->assertEquals([$eSale['id']], array_map(fn(array $e) => $e['eDocument']['id'], $this->getImported()), 'témoin : le même jour');

	}

	/** À l'engagement, la saisie du jour d'un paiement pas importé est montrée. Une condition manque, et rien n'est montré. */
	public function testTheDayOfAPaymentNotImportedIsRecognized(): void {

		$date = '2026-12-05';
		$enter = fn() => $this->enterSale('512', date: $date);

		$enters = [
			'le jour du paiement' => [1, $enter],
			'au compte du client' => [1, fn() => $this->enterSale('411', date: $date)],
			'un autre jour' => [0, fn() => $this->enterSale('512', date: '2026-12-06')],
			'le même total, une autre TVA' => [0, fn() => $this->enter([['7011', 'credit', 83.34, 20.0, 16.66], ['512', 'debit', 100.0, 0.0, 0.0]], $date)],
			'le même hors taxe, une autre TVA' => [0, fn() => $this->enter([['7011', 'credit', 83.33, 20.0, 16.66], ['512', 'debit', 99.99, 0.0, 0.0]], $date)],
			'la même TVA, un autre hors taxe' => [0, fn() => $this->enterSale('512', [[100.0, 20.0], [50.0, 0.0]], $date)],
			'un second paiement de ce montant ce jour-là' => [0, function() use($enter, $date): void {
				$ePayment = $this->createPayment($this->createSaleWithItems([[100.0, 20.0]], withPayment: FALSE), 100.0, $this->getMethodTransfer());
				\payment\Payment::model()->update($ePayment, ['paidAt' => $date]);
				$enter();
			}],
			'la saisie est celle d\'une autre vente' => [0, function() use($enter): void {
				$ePayment = $this->createPayment($this->createSaleWithItems([[30.0, 20.0]], withPayment: FALSE), 30.0, $this->getMethodTransfer());
				\payment\Payment::model()->update($ePayment, ['accountingHash' => $enter()]);
			}],
			'un acompte' => [0, function(\selling\Invoice $eInvoice) use($date): void {
				\payment\Payment::model()->whereInvoice($eInvoice)->update(['amountIncludingVat' => 45.0]);
				$this->enterSale('512', [[45.0, 20.0]], $date);
			}],
			'le total, le jour d\'un acompte' => [0, function(\selling\Invoice $eInvoice) use($enter): void {
				\payment\Payment::model()->whereInvoice($eInvoice)->update(['amountIncludingVat' => 45.0]);
				$this->enterSale('512', [[45.0, 20.0]], '2026-12-10');
				$enter();
			}],
		];

		foreach($enters as $label => [$n, $enterSale]) {

			$eInvoice = $this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $date);
			$enterSale($eInvoice);

			$sales = $this->getImported();
			$this->assertEquals($n, count($sales), $label);

			if($n === 1) {
				$this->assertEquals([$eInvoice['id'], SaleEnteredLib::REASON_PAYMENT], [$sales[0]['eDocument']['id'], $sales[0]['reason']], $label);
			}

		}

	}

	/** Le paiement pas rapproché est à ignorer, et l'écriture donnée laisse la vente, l'argent et la TVA comptés une fois, après l'import des mois suivants aussi. */
	public function testAPaymentNotImportedIsKeptInTheEntry(): void {

		foreach(['écriture puis ignorer' => FALSE, 'ignorer puis écriture' => TRUE] as $label => $isIgnoredFirst) {

			$eInvoice = $this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, '2026-12-05');
			$this->enterSale('512', date: '2026-12-05');
			$balances = ['411' => 100.0, '44588' => -16.67, '44571' => -16.67, '512' => 100.0, '70' => -166.66];
			$this->assertEquals($balances, $this->getBalances(), $label.' : comptée deux fois');

			$sale = $this->getImported()[0];
			$this->assertEquals([SaleEnteredLib::GESTURE_KEEP_PAYMENT, NULL], [$sale['gesture'], $sale['case']], $label);
			$this->assertEquals([
				['70', \journal\Operation::DEBIT, 83.33, \journal\Operation::VAT_HC], ['44', \journal\Operation::DEBIT, 16.67, NULL], ['41', \journal\Operation::CREDIT, 100.0, NULL],
			], array_map(fn(array $line) => [substr($line['eAccount']['class'], 0, 2), $line['type'], $line['amount'], $line['vatRule']], $sale['reversal']), $label.' : la vente, la TVA qui attend, le client');

			$h = new SaleEnteredUi()->listForClosing([$sale], FALSE);
			$this->assertEquals([1, 0], [substr_count($h, 'À partir du 01/01/2027, à l\'import des ventes, cliquez'), substr_count($h, 'import/ventes')], $label.' : le mois du paiement pas fini, sa page n\'existe pas');

			$this->setClock('2027-01-10 10:00:00');
			$h = new SaleEnteredUi()->listForClosing([$sale], FALSE);
			$this->setClock('2026-12-20 10:00:00');
			$this->assertEquals([1, 1, 3, 1, 1, 1, 1], array_map(fn(string $text) => substr_count($h, $text), ['<ol>', 'Ignorer ce règlement', '05/12/2026', '&date=2026-12-05">Saisissez</a>', 'sur la ligne du compte n°'.$sale['reversal'][0]['eAccount']['class'].'.', 'taux de TVA de 0&nbsp;%', 'import/ventes:regulariser?month=2026-12&financialYear='.$this->getFinancialYear()['id'].'"']), $label.' : deux étapes, à la date du paiement, celle du lien compris');

			if($isIgnoredFirst) {
				$this->ignorePayment($eInvoice);
				$sale = $this->getImported()[0];
				$h = new SaleEnteredUi()->listForClosing([$sale], FALSE);
				$this->assertEquals([SaleEnteredLib::GESTURE_KEEP_PAYMENT, FALSE, FALSE, TRUE], [$sale['gesture'], str_contains($h, 'Ignorer ce règlement'), str_contains($h, '<ol>'), str_contains($h, 'Si oui, gardez')], 'déjà ignoré, il ne reste que l\'écriture, sans numéro');
			}

			$hash = $this->enterReversal($sale);
			$eOperationReversal = \journal\Operation::model()->select(['document', 'date', 'thirdParty'])->whereHash($hash)->get();
			$document = $sale['eOperationImported']['document'];
			$this->assertTrue($document !== NULL, 'décor : l\'import a un numéro de pièce');
			$this->assertEquals([$document, '2026-12-05', $sale['eOperationImported']['thirdParty']['id'] ?? NULL], [$eOperationReversal['document'], $eOperationReversal['date'], $eOperationReversal['thirdParty']['id'] ?? NULL], $label.' : la pièce, le tiers de l\'import et la date du paiement');
			$this->assertTrue(str_contains($h, 'Pièce comptable '.encode($document)), $label.' : la pièce est affichée');
			$this->assertEquals([], $this->getImported(), $label.' : corrigée, la vente n\'est plus montrée');

			if($isIgnoredFirst === FALSE) {
				$this->ignorePayment($eInvoice);
			}

			$this->importMonths();
			$this->assertEquals(['411' => 0.0, '44588' => 0.0, '44571' => -16.67, '512' => 100.0, '70' => -83.33], $this->getBalances(), $label.' : une vente, une TVA, un paiement');

		}

	}

	/** Vendue une année et payée la suivante : la correction est de l'exercice du paiement, et chaque exercice compte la vente au plus une fois. */
	public function testAPaymentOfTheNextYearIsCorrectedInItsYear(): void {

		$eInvoice = $this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, '2026-01-05');
		$hashEntered = $this->enterSale('512', date: '2026-01-05');

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);
		$this->assertDecorPresent($eFinancialYearPrevious->notEmpty(), 'l\'exercice précédent');
		\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['accountingType' => \financialYear\FinancialYear::ACCRUAL]);

		$hashImported = \selling\Invoice::model()->select(['accountingHash'])->whereId($eInvoice['id'])->get()['accountingHash'];
		$this->setOnEntry($hashImported, ['date' => '2025-12-20', 'financialYear' => $eFinancialYearPrevious]);

		$this->assertEquals([], SaleEnteredLib::getImported($this->eStructure, $eFinancialYearPrevious), 'à la clôture de l\'exercice de la vente, elle n\'est comptée qu\'une fois');

		$sales = $this->getImported();
		$this->assertEquals([SaleEnteredLib::GESTURE_KEEP_PAYMENT], array_column($sales, 'gesture'), 'montrée à la clôture de l\'exercice du paiement');

		$hashReversal = $this->enterReversal($sales[0]);
		$eOperation = \journal\Operation::model()->select(['date', 'financialYear'])->whereHash($hashReversal)->get();
		$this->assertEquals(['2026-01-05', $eFinancialYear['id']], [$eOperation['date'], $eOperation['financialYear']['id']], 'à la date et dans l\'exercice du paiement');
		$this->assertEquals([], $this->getImported(), 'corrigée, elle n\'est plus montrée');

		$sum = function(\financialYear\FinancialYear $e, string $class) use ($hashImported, $hashEntered, $hashReversal): float {

			$total = 0.0;

			foreach(\journal\Operation::model()->select(['type', 'amount'])->whereHash('IN', [$hashImported, $hashEntered, $hashReversal])->whereFinancialYear($e)->whereAccountLabel('LIKE', $class.'%')->getCollection() as $eLine) {
				$total = round($total + (($eLine['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eLine['amount'], 2);
			}

			return $total;

		};

		$this->assertEquals([83.33, 0.0], [$sum($eFinancialYearPrevious, '70'), $sum($eFinancialYear, '70')], 'la vente reste à l\'exercice où elle a été faite');
		$this->assertEquals([0.0, 16.67], [$sum($eFinancialYearPrevious, '44571'), $sum($eFinancialYear, '44571')], 'sa TVA est collectée au paiement');

	}

	/** Le paiement rapproché sera importé, à la date de l'opération bancaire : la saisie est en trop, et sa TVA est remplacée dans le même mois. */
	public function testAPaymentReconciledIsImportedInsteadOfTheEntry(): void {

		$this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, '2026-12-05', isReconciled: TRUE);
		$hash = $this->enterSale('512', date: '2026-12-05');

		$sale = $this->getImported()[0];
		$this->assertEquals([SaleEnteredLib::GESTURE_DELETE_PAYMENT, NULL, []], [$sale['gesture'], $sale['case'], $sale['reversal']], 'supprimer la saisie');

		$h = new SaleEnteredUi()->listForClosing([$sale], FALSE);
		$this->assertEquals([TRUE, TRUE, FALSE], [str_contains($h, 'Supprimez l\'écriture comptable enregistrée manuellement.'), str_contains($h, 'import/importer?from=2026-12-01&financialYear='.$this->getFinancialYear()['id'].'"') and str_contains($h, 'importez le règlement du 05/12/2026'), str_contains($h, 'Ignorer ce règlement')], 'deux étapes, à la date de l\'opération bancaire');

		$data = new \stdClass();
		$thrown = $this->replayPage('preaccounting/import', '/@/import/importer', 'GET', \user\ConnectionLib::getOnline(), ['structure' => (string)static::STRUCTURE, 'from' => '2026-12-01', 'financialYear' => (string)$this->getFinancialYear()['id']], data: $data);
		$this->assertTrue($thrown instanceof \ViewAction and $data->count === 1, 'le lien ouvre le règlement à importer, avant la fin du mois ('.get_class($thrown).')');

		$obstacle = [[NULL, SaleEnteredLib::CASE_IMPORT_UNPAID]];
		$getGestures = fn(): array => array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported());

		$this->setOnEntry($hash, ['number' => 1]);
		$this->assertEquals($obstacle, $getGestures(), 'validée, elle ne peut plus être supprimée');
		$this->setOnEntry($hash, ['number' => NULL]);

		$eCashflow = \payment\Payment::model()->select(['cashflow'])->wherePaidAt('2026-12-05')->whereAmountIncludingVat(100.0)->whereStructure($this->eStructure)->get()['cashflow'];
		\bank\Cashflow::model()->update($eCashflow, ['date' => '2027-01-02']);
		$this->assertEquals($obstacle, $getGestures(), 'encaissée en banque un autre mois, sa TVA changerait de déclaration');
		\bank\Cashflow::model()->update($eCashflow, ['date' => '2026-12-31']);
		$this->assertEquals([[SaleEnteredLib::GESTURE_DELETE_PAYMENT, NULL]], $getGestures(), 'encaissée en banque le même mois');

		\payment\Payment::model()->whereCashflow($eCashflow)->whereStructure($this->eStructure)->update(['accountingIgnoredAt' => '2026-12-06 10:00:00']);
		$this->assertEquals($obstacle, $getGestures(), 'ignoré, le paiement ne serait plus importé');
		\payment\Payment::model()->whereCashflow($eCashflow)->whereStructure($this->eStructure)->update(['accountingIgnoredAt' => NULL]);

		$mOperationSale = fn() => \journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', '70%');
		$mOperationSale()->update(['vatRate' => 10.0]);
		$this->assertEquals($obstacle, $getGestures(), 'mêmes montants à un autre taux, la déclaration changerait');
		$mOperationSale()->update(['vatRate' => 20.0]);

		\journal\OperationLib::deleteByHash($hash);
		$this->importMonths();
		$this->assertEquals(['411' => 0.0, '44588' => 0.0, '44571' => -16.67, '512' => 100.0, '70' => -83.33], $this->getBalances(), 'une vente, une TVA, un paiement');
		$this->assertEquals(['2026-12-31'], array_values(\journal\Operation::model()->whereAccountLabel('LIKE', '44571%')->whereDate('>=', '2026-12-01')->getColumn('date')), 'la TVA est exigible le mois de la saisie supprimée');

	}

	/**
	 * L'écriture saisie est liée à l'opération bancaire du paiement, que l'import écarte alors (`CashflowEntryLib`). Le geste
	 * aboutit : l'écriture supprimée, le règlement est de nouveau à importer, et la vente ne compte qu'une fois.
	 */
	public function testAnEntryLinkedToTheBankOperationIsReplacedByThePayment(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$label = $hasVat ? 'avec TVA' : 'sans TVA';
			$rate = $hasVat ? 20.0 : 0.0;

			$eInvoice = $this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, '2026-12-05', isReconciled: TRUE, vatRate: $rate);
			$hash = $this->enterLinkedSale($eInvoice, '2026-12-05', $rate);
			$ePayment = \payment\Payment::model()->select(['cashflow'])->whereInvoice($eInvoice)->get();

			$this->assertEquals(1, ResumeLib::getEnteredToClose($this->getStructureAccounting(), $this->getFinancialYear())->count(), $label.', décor : le règlement est à vérifier');
			$this->assertEquals([[SaleEnteredLib::GESTURE_DELETE_PAYMENT], NULL, NULL], $this->getPoints(), $label.', un seul point montre la vente, avec les étapes');
			$this->assertFalse($this->isPaymentToImport($eInvoice), $label.', l\'import écarte le règlement');

			$thrown = $this->replayPage('bank/cashflow', 'doDeallocate', 'POST', \user\ConnectionLib::getOnline(), ['structure' => (string)static::STRUCTURE, 'id' => (string)$ePayment['cashflow']['id'], 'action' => 'delete']);
			$this->assertEquals(0, \journal\Operation::model()->whereHash($hash)->count(), $label.', l\'écriture est supprimée ('.get_class($thrown).' '.$thrown->getMessage().')');
			$this->assertTrue($this->isPaymentToImport($eInvoice), $label.', le règlement est de nouveau à importer');

			$this->importMonths();

			$this->assertEquals(
				['411' => 0.0, '44588' => 0.0, '44571' => $hasVat ? -16.67 : 0.0, '512' => 100.0, '70' => $hasVat ? -83.33 : -100.0],
				$this->getBalances(),
				$label.', une vente, une TVA, un paiement'
			);
			$this->assertEquals([[], NULL, NULL], $this->getPoints(), $label.', plus aucun point ne montre la vente');

		}

	}

	/** Sans geste possible, ou une fois la vente vérifiée, le règlement que l'import écarte reste à vérifier dans son propre point. */
	public function testAPaymentWithoutGestureStaysToCheck(): void {

		$date = '2026-12-05';

		$states = [
			'validée' => fn(string $hash) => $this->setOnEntry($hash, ['number' => 1]),
			'déclarée' => fn(string $hash) => $this->setOnEntry($hash, ['vatDeclaration' => $this->declare('2026-12-01', '2026-12-31', '2026-12-10 10:00:00')]),
			'exercice clos' => fn(string $hash) => \financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::CLOSE]),
		];

		foreach($states as $label => $set) {

			$hash = $this->enterLinkedSale($this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $date, isReconciled: TRUE), $date);
			$set($hash);

			$points = $this->getPoints();
			$this->assertEquals([], array_filter($points[0]), $label.', aucun geste');
			$this->assertEquals([1, 100.0], array_slice($points, 1), $label.', le règlement reste à vérifier');

		}

		$this->enterLinkedSale($this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $date, isReconciled: TRUE), $date);
		\financialYear\CheckLib::verify($this->getFinancialYear(), 'saleEntered', \financialYear\ClosingLib::getCheckSignature($this->getCheck()));

		$this->assertEquals([[SaleEnteredLib::GESTURE_DELETE_PAYMENT], 1, 100.0], $this->getPoints(), 'vérifiée, la vente n\'est pas un doublon : le règlement et sa TVA attendent encore');

	}

	/** Règlement par règlement : seul celui que le geste corrige en entier sort du point. */
	public function testOnlyThePaymentCorrectedLeavesTheOtherPoint(): void {

		$eOperation = new \journal\Operation(['hash' => 'saisie']);
		$getPayment = fn(int $id, array $hashes = ['saisie'], ?float $vatWaiting = 16.67, ?array $vatAdvance = NULL) => new \payment\Payment([
			'id' => $id, 'cashflowEntry' => ['pieces' => array_map(fn(string $hash) => ['hash' => $hash], $hashes)], 'vatWaiting' => $vatWaiting, 'vatAdvance' => $vatAdvance,
		]);
		$getSale = fn(int $id, ?string $gesture = SaleEnteredLib::GESTURE_DELETE_PAYMENT) => ['gesture' => $gesture, 'ePayment' => new \payment\Payment(['id' => $id]), 'eOperationEntered' => $eOperation, 'vatPending' => 16.67];

		$cases = [
			'le geste corrige le premier des deux' => [[2], [$getPayment(1), $getPayment(2)], [$getSale(1)]],
			'chacun a le sien' => [[], [$getPayment(1), $getPayment(2)], [$getSale(1), $getSale(2)]],
			'sans TVA en attente' => [[], [$getPayment(1, vatWaiting: NULL)], [$getSale(1)]],
			'au crédit' => [[], [$getPayment(1, vatWaiting: -16.67)], [$getSale(1)]],
			'aucun geste' => [[1], [$getPayment(1)], [$getSale(1, NULL)]],
			'un geste qui laisse le règlement' => [[1], [$getPayment(1)], [$getSale(1, SaleEnteredLib::GESTURE_KEEP_PAYMENT)]],
			'une autre écriture l\'écarte aussi' => [[1], [$getPayment(1, ['saisie', 'autre'])], [$getSale(1)]],
			'une autre écriture l\'écarte seule' => [[1], [$getPayment(1, ['autre'])], [$getSale(1)]],
			'une autre TVA attend' => [[1], [$getPayment(1, vatWaiting: 20.0)], [$getSale(1)]],
			'la TVA d\'un acompte attend' => [[1], [$getPayment(1, vatAdvance: ['number' => '', 'rates' => []])], [$getSale(1)]],
			'aucune vente' => [[1, 2], [$getPayment(1), $getPayment(2)], []],
		];

		foreach($cases as $label => [$expected, $payments, $sales]) {
			$this->assertEquals($expected, array_values(SaleEnteredLib::withoutCorrected(new \Collection($payments), $sales)->getIds()), $label);
		}

	}

	/**
	 * Une facture de 11 131,67 payée par trois virements, dont deux de 5 000,00. Le premier est importé, et la structure saisit
	 * le deuxième sous le numéro de la facture : ce sont deux paiements, que rien ne doit faire supprimer.
	 */
	public function testAnotherPaymentOfTheSameInvoiceIsNotADuplicate(): void {

		foreach(['2026-12-08', self::DATE] as $date) {

			$this->restart();
			$eInvoice = $this->importSale([[5000.0, 20.0]]);

			$prices = ['priceExcludingVat' => 9276.39, 'priceIncludingVat' => 11131.67];
			\selling\Invoice::model()->update($eInvoice, $prices);
			\selling\Sale::model()->whereInvoice($eInvoice)->update($prices);

			$this->setClock('2026-12-08 10:00:00');
			$this->createPayment(\selling\InvoiceLib::getById($eInvoice['id']), 6131.67, $this->getMethodTransfer());

			foreach([5000.0, 1131.67] as $amount) {
				$cashflows[$amount === 5000.0 ? 0 : 1] = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du 08/12 '.$amount);
			}

			$this->setClock('2026-12-20 10:00:00');
			$hash = $this->enter([['7011', 'credit', 4166.67, 20.0, 833.33], ['512', 'debit', 5000.0, 0.0, 0.0]], $date, (string)$eInvoice['number'], $this->getCustomerThirdParty($eInvoice)['id']);

			if($date === self::DATE) {
				$this->assertEquals([[$eInvoice['id'], 5000.0]], array_map(fn(array $e) => [$e['eDocument']['id'], $e['amount']], $this->getImported()), 'témoin : saisi le jour du paiement importé');
				continue;
			}

			$this->assertEquals([], $this->getImported(), 'saisi à la main, le deuxième paiement n\'est pas le premier');

			\journal\OperationLib::attachOperationsToCashflow(\bank\CashflowLib::getById($cashflows[0]['id']), \journal\OperationLib::getByHash($hash), new \thirdParty\ThirdParty(), createBankOperation: FALSE, isLink: TRUE);
			$this->assertEquals([], $this->getImported(), 'ni relié à l\'opération bancaire de son virement');

		}

	}

	/** Collectée dès la vente, la TVA de l'import est dans le mois de la vente : la saisie n'est à supprimer que dans ce mois. */
	public function testAPaymentReconciledWithItsVatCollectedAtTheSaleIsReplacedInTheSameMonth(): void {

		foreach(['2026-11-27' => SaleEnteredLib::GESTURE_DELETE_PAYMENT, '2026-12-05' => NULL] as $date => $gesture) {

			$this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $date, isReconciled: TRUE, vatChargeability: \structure\Configuration::DEBIT);
			$hash = $this->enterSale('512', date: $date);
			$this->assertEquals([$gesture], array_column($this->getImported(), 'gesture'), $date);

			if($gesture !== NULL) {
				\journal\OperationLib::deleteByHash($hash);
				$this->importMonths();
				$this->assertEquals(['411' => 0.0, '44588' => 0.0, '44571' => -16.67, '512' => 100.0, '70' => -83.33], $this->getBalances(), $date.' : une vente, une TVA, un paiement');
			}

		}

		$this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, '2026-12-05', isReconciled: TRUE, vatRate: 0.0);
		$this->enterSale('512', [[100.0, 0.0]], '2026-12-05');
		$this->assertEquals([SaleEnteredLib::GESTURE_DELETE_PAYMENT], array_column($this->getImported(), 'gesture'), 'sans TVA');

	}

	/** Un geste qui laisserait un compte faux n'est pas donné. */
	public function testAPaymentNotImportedHasNoGestureWhenNoneIsRight(): void {

		$date = '2026-12-05';

		$cases = [
			'témoin' => [SaleEnteredLib::GESTURE_KEEP_PAYMENT, \structure\Configuration::CASH, fn() => $this->enterSale('512', date: $date)],
			'la saisie n\'a pas le paiement' => [NULL, \structure\Configuration::CASH, fn() => $this->enterSale('411', date: $date)],
			'la TVA de l\'import est déjà collectée' => [NULL, \structure\Configuration::DEBIT, fn() => $this->enterSale('512', date: $date)],
			'la TVA de la saisie attend' => [NULL, \structure\Configuration::CASH, fn() => $this->enter([['7011', 'credit', 83.33, 0.0, 0.0], ['44588', 'credit', 16.67, 0.0, 0.0], ['512', 'debit', 100.0, 0.0, 0.0]], $date)],
			'la saisie a une autre ligne' => [NULL, \structure\Configuration::CASH, fn() => $this->enter([['7011', 'credit', 83.33, 20.0, 16.67], ['512', 'debit', 110.0, 0.0, 0.0], ['1641', 'credit', 10.0, 0.0, 0.0]], $date)],
			'la saisie est rattachée à une déclaration qui ne l\'a pas comptée' => [NULL, \structure\Configuration::CASH, function() use($date): void {
				$hash = $this->enterSale('512', date: $date);
				$this->setOnEntry($hash, ['vatDeclaration' => $this->declare('2026-12-01', '2026-12-31', '2026-12-10 10:00:00')]);
			}],
			'un cahier de caisse a le paiement' => [NULL, \structure\Configuration::CASH, function(\selling\Invoice $eInvoice) use($date): void {
				$this->enterSale('512', date: $date);
				\payment\Payment::model()->whereInvoice($eInvoice)->update(['cash' => new \cash\Cash(['id' => 1])]);
			}],
			'l\'exercice est clos' => [NULL, \structure\Configuration::CASH, function() use($date): void {
				$this->enterSale('512', date: $date);
				\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::CLOSE]);
			}],
		];

		foreach($cases as $label => [$gesture, $vatChargeability, $enterSale]) {

			$enterSale($this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $date, vatChargeability: $vatChargeability));
			$eFinancialYear = \financialYear\FinancialYearLib::getById($this->getFinancialYear()['id']);

			$this->assertEquals([[$gesture, ($gesture === NULL) ? SaleEnteredLib::CASE_IMPORT_UNPAID : NULL]], array_map(fn(array $e) => [$e['gesture'], $e['case']], SaleEnteredLib::getImported($this->eStructure, $eFinancialYear)), $label);

		}

		$this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $date, vatRate: 0.0);
		$this->enterSale('512', [[100.0, 0.0]], $date);
		$this->assertEquals([[NULL, SaleEnteredLib::CASE_IMPORT_UNPAID]], array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported()), 'sans TVA, sa base resterait comptée deux fois');

	}

	/** Ce qui empêche un geste est dit, avec ce qu'il ne faut pas faire. */
	public function testAnObstacleIsSaid(): void {

		$this->restart();
		$this->importSale();
		$this->enterSale('512');
		$sale = $this->getImported()[0];

		foreach([
			SaleEnteredLib::CASE_BANKED_TWICE => 'présent deux fois dans vos opérations bancaires',
			SaleEnteredLib::CASE_MEANS => 'S\'il n\'y a eu qu\'un paiement, la vente est comptée deux fois.',
			SaleEnteredLib::CASE_FROZEN => 'Si oui, la vente est comptée deux fois.',
		] as $case => $text) {
			$sales[] = ['gesture' => NULL, 'case' => $case, 'reversal' => []] + $sale;
			$this->assertTrue(str_contains(new SaleEnteredUi()->listForClosing([array_last($sales)], FALSE), $text), $case);
			$texts[] = $text;
		}

		$h = new SaleEnteredUi()->listForClosing($sales, FALSE);
		$this->assertEquals([1, 1, 1], array_map(fn(string $text) => substr_count($h, $text), $texts), 'ensemble, chacune a le sien');
		$this->assertEquals([3, 3], [substr_count($h, 'Ne supprimez aucune'), substr_count($h, 'Aucune correction n\'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.')], 'aucune des écritures n\'est à supprimer, et rien d\'autre n\'est proposé');

	}

	/** En trésorerie, un paiement pas importé n'est compté nulle part : sa saisie n'est pas un doublon. */
	public function testAPaymentNotImportedIsNotADuplicateOnCashBasis(): void {

		$this->restart();

		$eSale = $this->importPayment(250.0, 100.0);
		\payment\Payment::model()->update($this->createPayment($eSale, 150.0, $this->getMethodTransfer()), ['paidAt' => '2026-12-05']);
		$this->enterSale('531', [[150.0, 20.0]], '2026-12-05');
		$this->assertEquals([], $this->getImported(), 'vente payée en deux fois, une seule importée');

		$this->importWithoutPayment(\financialYear\FinancialYear::CASH, '2026-12-05');
		$this->enterSale('512', date: '2026-12-05');
		$this->assertEquals([], $this->getImported(), 'le montant entier');

	}

	/** Une facture de 100,00 importée dont le paiement, d'un autre jour, ne l'est pas, à côté d'une facture de 45,00 importée et payée. */
	private function importWithoutPayment(string $accountingType, string $paidAt, bool $isReconciled = FALSE, string $vatChargeability = \structure\Configuration::CASH, float $vatRate = 20.0): \selling\Invoice {

		$this->restart(accountingType: $accountingType);
		$this->setVatChargeability($vatChargeability);

		$this->importSale([[45.0, 20.0]]);
		$eInvoice = $this->importSale([[100.0, $vatRate]]);
		$ePayment = \payment\Payment::model()->select(['id', 'accountingHash', 'cashflow'])->whereInvoice($eInvoice)->get();
		$this->assertTrue($ePayment['accountingHash'] !== NULL, 'décor : le paiement est importé');

		if($eInvoice['accountingHash'] === NULL) {
			\selling\Invoice::model()->update($eInvoice, ['accountingHash' => $ePayment['accountingHash']]);
		} else {
			\journal\Operation::model()->whereHash($ePayment['accountingHash'])->delete();
		}

		\journal\OperationCashflow::model()->whereCashflow($ePayment['cashflow'])->delete();
		\bank\Reconciliation::model()->whereInvoice($eInvoice)->update(['accountingHash' => NULL]);
		\bank\Cashflow::model()->update($ePayment['cashflow'], ['date' => $paidAt, 'status' => \bank\Cashflow::WAITING]);
		\payment\Payment::model()->update($ePayment, ['accountingHash' => NULL, 'paidAt' => $paidAt]);

		if($isReconciled === FALSE) {
			\bank\Reconciliation::model()->whereInvoice($eInvoice)->delete();
			\payment\Payment::model()->update($ePayment, ['cashflow' => NULL]);
		}

		return $eInvoice;

	}

	/** Le règlement partiel d'une facture électronique est reconnu comme celui d'une vente. */
	public function testAPartialPaymentOfAnElectronicInvoiceIsRecognized(): void {

		$this->restart();
		$eInvoice = $this->importSale();
		$this->enterSale('512');

		// Le règlement de 100,00 et son écriture ne sont plus qu'une part de la facture
		$prices = ['priceExcludingVat' => 208.33, 'priceIncludingVat' => 250.0];
		\selling\Invoice::model()->update($eInvoice, $prices);
		\selling\Sale::model()->whereInvoice($eInvoice)->update($prices);
		$this->assertEquals(1, \payment\Payment::model()->whereInvoice($eInvoice)->whereAmountIncludingVat(100.0)->update(['source' => \payment\Payment::INVOICING]), 'décor : un règlement');

		$this->assertEquals([[$eInvoice['id'], 100.0]], array_map(fn(array $e) => [$e['eDocument']['id'], $e['amount']], $this->getImported()), 'le montant du règlement');

	}

	/** Une facture électronique a la marque de son import sur sa facture transmise, la facture de vente n'en a aucune. */
	public function testAnElectronicInvoiceIsRecognized(): void {

		$this->restart();
		$eInvoice = $this->importSale();
		$this->enterSale('512');

		$hash = $this->getImported()[0]['eOperationImported']['hash'];
		$eInvoicing = $this->createInvoicing($eInvoice);

		\payment\Payment::model()->whereAccountingHash($hash)->update(['accountingHash' => NULL]);
		\selling\Invoice::model()->update($eInvoice, ['accountingHash' => NULL]);
		$this->assertEquals([], $this->getImported(), 'témoin : plus aucune marque');

		\invoicing\Invoicing::model()->update($eInvoicing, ['accountingHash' => $hash]);
		$this->assertEquals([[$eInvoice['id'], $hash]], array_map(fn(array $e) => [$e['eDocument']['id'], $e['eOperationImported']['hash']], $this->getImported()), 'la facture de vente, montrée une fois');

	}

	/** La vente et son règlement ont la même écriture importée : la vente n'est montrée qu'une fois. */
	public function testASaleAndItsPaymentAreShownOnce(): void {

		$this->restart();

		$this->importPayment(100.0, 97.0);
		$this->enterSale('531');
		$this->enterSale('531', [[97.0, 20.0]]);

		$this->assertEquals(1, count($this->getImported()), 'une seule écriture importée');

	}

	/** Deux ventes importées dans une seule écriture sont montrées toutes les deux. */
	public function testTwoSalesImportedTogetherAreBothShown(): void {

		$this->restart();

		$ids = [$this->importPayment(100.0, 100.0)['id'], $this->importPayment(60.0, 60.0)['id']];
		$hashes = \payment\Payment::model()->whereSale('IN', $ids)->sort(['id' => SORT_ASC])->getColumn('accountingHash');

		\journal\Operation::model()->whereHash($hashes[1])->update(['hash' => $hashes[0]]);
		\payment\Payment::model()->whereSale($ids[1])->update(['accountingHash' => $hashes[0]]);

		$this->enterSale('531');
		$this->enterSale('531', [[60.0, 20.0]]);

		$this->assertEquals([[$ids[0], SaleEnteredLib::CASE_AMOUNT], [$ids[1], SaleEnteredLib::CASE_AMOUNT]], $this->sorted(array_map(fn(array $e) => [$e['eDocument']['id'], $e['case']], $this->getImported())), 'l\'import enregistre plus que chacune');

	}

	/** La somme cherchée est celle de deux à quatre règlements, d'une seule façon. */
	public function testOnlyOneCombination(): void {

		$cents = ['a' => 5900, 'b' => 7825, 'c' => 5435, 'd' => 1000, 'e' => 2000];

		$cases = [
			['trois règlements', $cents, 19160, ['a', 'b', 'c']],
			['un seul n\'est pas une combinaison', $cents, 5900, NULL],
			['cinq dépassent la borne', $cents, 22160, NULL],
			['deux façons', $cents + ['f' => 5900], 13725, NULL],
			['un seul règlement', ['a' => 5900], 5900, NULL],
			['trop de règlements ce jour-là', array_combine(range('a', 'p'), array_map(fn(int $n) => 2 ** $n, range(0, 15))), 3, NULL],
		];

		foreach($cases as [$label, $values, $total, $expected]) {
			$this->assertEquals($expected, SaleEnteredLib::getOnlyCombination($values, $total), $label);
		}

	}

	/** Créée après le dépôt, la saisie est déclarée quand les montants déposés ne sont justes qu'avec elle. */
	public function testAnEntryCreatedAfterTheReturnIsDeclaredWhenItsAmountsAreInIt(): void {

		// Quatre ventes en espèces, trois d'un marché réglé par plusieurs moyens : 294,73 et 16,22 avant le dépôt, 424,83 et 23,37 après
		$sales = [[62.9, 59.4], [386.3, 219.7], [209.2, 64.6], [104.5, 104.5]];

		$cases = [
			['les cases les contiennent', ['0105' => '40', '0105-base' => '720'], [SaleEnteredLib::GESTURE_KEEP], [NULL]],
			['jamais déclarées, rattachées par une reprise', ['0105' => '16', '0105-base' => '295'], [NULL], [SaleEnteredLib::CASE_FROZEN]],
			['trois sur quatre : aucune n\'est tranchée seule', ['0105' => '34', '0105-base' => '621'], [NULL], [SaleEnteredLib::CASE_FROZEN]],
			['la base seule ne suffit pas', ['0105' => '16', '0105-base' => '720'], [NULL], [SaleEnteredLib::CASE_FROZEN]],
		];

		foreach($cases as [$label, $data, $gestures, $casesExpected]) {

			$this->restart();

			$eDeclaration = $this->declare('2026-11-01', '2026-11-30', '2026-12-10 10:00:00', $data);
			$this->setOnEntry($this->enterSale('531', [[310.95, 5.5]]), ['vatDeclaration' => $eDeclaration, 'createdAt' => '2026-12-02 10:00:00']);

			foreach($sales as [$total, $amount]) {
				$this->importPayment($total, $amount, 5.5);
				$this->setOnEntry($this->enterSale('531', [[$amount, 5.5]]), ['vatDeclaration' => $eDeclaration, 'createdAt' => '2026-12-15 10:00:00']);
			}

			$imported = $this->getImported();
			$this->assertEquals([4, $gestures, $casesExpected], [count($imported), array_values(array_unique(array_column($imported, 'gesture'))), array_values(array_unique(array_column($imported, 'case')))], $label);

		}

	}

	/** Deux écritures créées après le dépôt qui ne tombent juste qu'ensemble sont jugées ensemble ; d'un montant que l'arrondi avale, l'une reste à vérifier. */
	public function testEntriesCreatedAfterTheReturnAreJudgedTogether(): void {

		foreach([
			[[59.4, 219.7], ['0105' => '15', '0105-base' => '265'], [SaleEnteredLib::GESTURE_KEEP, SaleEnteredLib::GESTURE_KEEP]],
			[[59.4, 219.7], ['0105' => '3', '0105-base' => '56'], ['aucun', 'aucun']],
			[[59.4, 0.2], ['0105' => '3', '0105-base' => '56'], [SaleEnteredLib::GESTURE_KEEP, 'aucun']],
		] as [$amounts, $data, $expected]) {

			$this->restart();

			$eDeclaration = $this->declare('2026-11-01', '2026-11-30', '2026-12-10 10:00:00', $data);
			$gestures = [];

			foreach($amounts as $amount) {
				$this->importPayment($amount, $amount, 5.5);
				$this->setOnEntry($this->enterSale('531', [[$amount, 5.5]]), ['vatDeclaration' => $eDeclaration, 'createdAt' => '2026-12-15 10:00:00']);
			}

			foreach($this->getImported() as $sale) {
				$gestures[(string)$sale['amount']] = $sale['gesture'] ?? 'aucun';
			}

			$this->assertEquals($expected, array_map(fn(float $amount) => $gestures[(string)$amount] ?? 'absente', $amounts), 'cases '.json_encode($data));

		}

	}

	/** Les situations où aucun des gestes n'est juste : la vente est montrée, sans geste ni écriture à saisir. */
	public function testNoGestureWhenNoneIsRight(): void {

		$cases = [
			SaleEnteredLib::CASE_FROZEN => function(): void {
				$this->setOnEntry($this->enter([['7011', 'credit', 83.34, 20.0, 16.66], ['512', 'debit', 100.0, 0.0, 0.0]], self::DATE), ['number' => 1]);
			},
			SaleEnteredLib::CASE_MEANS => function(): void {

				$this->enterSale('531');
				$this->assertEquals([], $this->getImported(), 'en espèces, et l\'import relié à un virement : une autre vente');

				\journal\OperationCashflow::model()->whereHash('LIKE', '%f')->delete();

			},
			SaleEnteredLib::CASE_SETTLED_APART => function(): void {
				$this->enterSale('411');
				$this->enter([['512', 'debit', 100.0, 0.0, 0.0], ['411', 'credit', 100.0, 0.0, 0.0]], '2026-12-02');
			},
			SaleEnteredLib::CASE_LOST => function(): void {
				$this->enterSale('411');
				$this->enter([['654', 'debit', 100.0, 0.0, 0.0], ['411', 'credit', 100.0, 0.0, 0.0]], '2026-12-02');
			},
			SaleEnteredLib::CASE_LINES => function(): void {
				$this->enterSale('401');
			},
			SaleEnteredLib::CASE_AMOUNT => function(): void {
				$this->enterSale('512', [[100.0, 20.0], [60.0, 20.0]]);
			},
			SaleEnteredLib::CASE_FEC => function(): void {
				$this->importFec($this->enterSale('512'));
				$h = new SaleEnteredUi()->listForClosing($this->getImported(), FALSE);
				$this->assertEquals([TRUE, FALSE], [str_contains($h, 'reprise de votre fichier FEC'), str_contains($h, 'enregistrée manuellement')], 'reprise d\'un fichier, elle n\'est pas enregistrée par la structure');
			},
			SaleEnteredLib::CASE_FEC.' rattachée à la banque' => function(): void {
				$this->setOnEntry($this->enterSale('512'), ['import' => 1]);
			},
		];

		foreach($cases as $case => $enter) {

			$this->restart();
			$this->importSale();
			$enter();

			$this->assertEquals([[NULL, strtok($case, ' '), []]], array_map(fn(array $e) => [$e['gesture'], $e['case'], $e['reversal']], $this->getImported()), 'cas « '.$case.' »');

		}

	}

	/** La saisie ne se supprime ni ne se garde quand elle enregistre autre chose, ou que l'écriture donnée ferait perdre de la TVA. */
	public function testNoGestureWhenItWouldLoseSomething(): void {

		$freeze = fn(string $hash) => $this->setOnEntry($hash, ['number' => 1]);

		$cases = [
			'une cotisation dans la même écriture' => [TRUE, SaleEnteredLib::CASE_LINES, function(): void {
				$this->enter([['7011', 'credit', 83.33, 20.0, 16.67], ['758', 'credit', 50.0, 0.0, 0.0], ['512', 'debit', 150.0, 0.0, 0.0]], self::DATE);
			}],
			'un chèque remis par une autre écriture' => [FALSE, SaleEnteredLib::CASE_LINES, function(): void {
				$this->enterSale('511', [[100.0, 0.0]]);
			}],
			'déclarée peut-être, et l\'argent gardé par la personne' => [TRUE, SaleEnteredLib::CASE_LINES, function(): void {
				$this->enterSale('108');
			}],
			'le même hors taxe, à un autre taux' => [TRUE, SaleEnteredLib::CASE_AMOUNT, function(): void {
				$this->enter([['7011', 'credit', 83.33, 5.5, 4.58], ['512', 'debit', 87.91, 0.0, 0.0]], self::DATE);
			}],
			'le même total, à un autre taux' => [TRUE, SaleEnteredLib::CASE_VAT_AMOUNT, function(): void {
				$this->enterSale('512', [[100.0, 5.5]]);
				$h = str_replace(['&nbsp;', "\u{00A0}", "\u{202F}"], ' ', new SaleEnteredUi()->listForClosing($this->getImported(), FALSE));
				$this->assertEquals([1, 1, 1], [substr_count($h, 'avec deux montants de TVA différents'), preg_match('/5,21 € de TVA à 5,5[0]? %/', $h), preg_match('/16,67 € de TVA à 20[,0]* %/', $h)], 'la TVA de chaque écriture est dite');
			}],
			'encaissée en caisse par une autre écriture' => [TRUE, SaleEnteredLib::CASE_MEANS, function() use($freeze): void {
				$freeze($this->enterSale('411'));
				$this->enter([['531', 'debit', 100.0, 0.0, 0.0], ['411', 'credit', 100.0, 0.0, 0.0]], '2026-12-02');
			}],
			'la TVA de la saisie en attente' => [TRUE, SaleEnteredLib::CASE_VAT_PENDING, function() use($freeze): void {
				$hash = $this->enterSale('512');
				$freeze($hash);
				$nOperation = \journal\Operation::model()->whereHash($hash)->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%')->update(['accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::VAT_SELL_PENDING_CLASS)]);
				$this->assertEquals(1, $nOperation, 'décor : la ligne de TVA');
			}],
			'l\'import rattaché à une déclaration qui ne l\'a pas compté' => [TRUE, SaleEnteredLib::CASE_NOT_COUNTED, function() use($freeze): void {
				$freeze($this->enterSale('512'));
				$this->setOnEntry($this->getImported()[0]['eOperationImported']['hash'], ['vatDeclaration' => $this->declare('2026-11-01', '2026-11-30', '2026-12-01 10:00:00')]);
			}],
		];

		foreach($cases as $label => [$hasVat, $case, $enter]) {

			$this->restart(hasVat: $hasVat);
			$this->importSale([[100.0, $hasVat ? 20.0 : 0.0]]);

			// Sans lien avec la banque, un autre moyen de paiement reste montré
			\journal\OperationCashflow::model()->whereHash('LIKE', '%f')->delete();
			$enter();

			$this->assertEquals([[NULL, $case, []]], array_map(fn(array $e) => [$e['gesture'], $e['case'], $e['reversal']], $this->getImported()), $label);

		}

	}

	/** 1,04 de TVA article par article, 1,05 par le taux sur le total : la saisie donnée reprend le montant de l'import. */
	public function testTheReversalTakesTheVatOfTheImport(): void {

		$this->restart();
		$this->importSale([[2.09, 20.0], [2.09, 20.0], [2.09, 20.0]]);
		$this->enter([['7011', 'credit', 5.23, 20.0, 1.04], ['512', 'debit', 6.27, 0.0, 0.0]], self::DATE);

		$sale = $this->getImported()[0];

		$this->assertEquals([[5.23, 1.04], [6.27, 0.0]], array_map(fn(array $line) => [$line['amount'], $line['vat']], $sale['reversal']), 'la TVA de l\'import, que le taux ne redonne pas');

		$this->enterReversal($sale);

		$this->assertEquals([], $this->getImported(), 'la vente annulée n\'est plus montrée');
		$this->assertEquals(1.04, $this->getVatToDeclare(), 'sa TVA n\'est comptée qu\'une fois, au centime');

	}

	/** Une ligne hors champ de la TVA serait ressaisie sous la règle de son compte, et baisserait une base que l'import n'a pas. */
	public function testALineOutsideVatIsNotReversed(): void {

		$this->restart();
		$this->importSale([[100.0, 20.0], [50.0, 0.0]]);
		$this->enterSale('512', [[100.0, 20.0], [50.0, 0.0]]);

		$sale = $this->getImported()[0];
		$this->assertEquals([SaleEnteredLib::GESTURE_ASK, NULL, 3], [$sale['gesture'], $sale['case'], count($sale['reversal'])], 'témoin : la règle du compte');

		$nOperation = \journal\Operation::model()
			->whereHash($sale['eOperationImported']['hash'])
			->whereAccountLabel('LIKE', '70%')
			->whereVatRate(0.0)
			->update(['vatRule' => \journal\Operation::VAT_HC]);
		$this->assertEquals(1, $nOperation, 'décor : une ligne sans taux');

		$sale = $this->getImported()[0];
		$this->assertEquals([NULL, SaleEnteredLib::CASE_LINES, []], [$sale['gesture'], $sale['case'], $sale['reversal']], 'montrée sans geste');

	}

	/** Validée, la saisie ne se supprime plus : elle est gardée, et l'écriture donnée annule l'import, face au compte qui a un débit en trop. */
	public function testAnEntryThatCannotBeDeletedIsKept(): void {

		$enters = [
			'encaissée' => [fn() => $this->enterSale('512'), '512'],
			'au compte du client' => [fn() => $this->enterSale('411'), '411'],
			'au compte du client, puis encaissée' => [function(): string {
				$hash = $this->enterSale('411');
				$this->enter([['512', 'debit', 100.0, 0.0, 0.0], ['411', 'credit', 100.0, 0.0, 0.0]], '2026-12-02');
				return $hash;
			}, '512'],
		];

		foreach($enters as $label => [$enter, $class]) {

			$this->restart();
			$this->importSale();
			$hash = $enter();
			$this->setOnEntry($hash, ['number' => 1]);

			$sale = $this->getImported()[0];
			$this->assertEquals($label === 'au compte du client', $sale['isUnpaid'], $label.' : encaissée par l\'une ou l\'autre écriture');
			$this->assertEquals([SaleEnteredLib::GESTURE_KEEP_FROZEN, $class], [$sale['gesture'], (string)array_last($sale['reversal'])['eAccount']['class']], $label);

			$this->enterReversal($sale);

			$this->assertEquals([], $this->getImported(), $label.' : la vente annulée n\'est plus montrée');
			$this->assertEquals(16.67, $this->getVatToDeclare(), $label.' : sa TVA est comptée une fois');

			$balance = \journal\Operation::model()->select(['type', 'amount'])->whereAccountLabel('LIKE', '411%')->whereDate('>=', self::DATE)->getCollection()->sum(fn(\journal\Operation $e) => ($e['type'] === \journal\Operation::DEBIT) ? $e['amount'] : -$e['amount']);
			$this->assertEquals(0.0, round($balance, 2), $label.' : le compte du client est soldé');

		}

	}

	/** Pas déclarée, la saisie ne se garde que si elle est juste et que sa TVA peut encore être déclarée. */
	public function testAFrozenEntryIsKeptOnlyWhenItIsRight(): void {

		// L'import est déjà déclaré
		$this->restart();
		$this->importSale();
		$this->setOnEntry($this->enterSale('512'), ['number' => 1]);
		$this->assertEquals([SaleEnteredLib::GESTURE_KEEP_FROZEN], array_column($this->getImported(), 'gesture'), 'témoin');

		$hashImported = $this->getImported()[0]['eOperationImported']['hash'];
		$eDeclaration = $this->declare('2026-11-01', '2026-11-30', '2026-12-31 10:00:00');
		$this->assertEquals([SaleEnteredLib::GESTURE_KEEP_FROZEN], array_column($this->getImported(), 'gesture'), 'période déposée sans elle : la suivante la prendra');

		$this->setOnEntry($hashImported, ['vatDeclaration' => $eDeclaration]);
		$this->assertEquals([[NULL, SaleEnteredLib::CASE_FROZEN]], array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported()), 'l\'import est déclaré');
		$this->setOnEntry($hashImported, ['vatDeclaration' => NULL]);

		// Un remboursement obtenu ensuite : sa TVA ne passe plus que par une rectificative
		$this->declare('2026-12-01', '2026-12-31', '2026-12-31 11:00:00', [$eDeclaration->getCerfaClass()::REFUND_REQUESTED_FIELD => 800], TRUE);
		$this->assertEquals([[NULL, SaleEnteredLib::CASE_RECTIFICATION]], array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported()), 'sa TVA n\'entre plus d\'elle-même');

		// L'exercice de la vente : celui de l'encaissement en trésorerie, celui de la livraison à l'engagement
		foreach([
			[\financialYear\FinancialYear::CASH, '512', '2025-12-30', TRUE],
			[\financialYear\FinancialYear::CASH, '411', '2025-12-30', FALSE],
			[\financialYear\FinancialYear::ACCRUAL, '411', '2025-12-30', TRUE],
			[\financialYear\FinancialYear::ACCRUAL, '411', '2026-11-20', FALSE],
		] as [$accountingType, $class, $deliveredAt, $isKept]) {

			$this->restart();
			$eInvoice = $this->importSale();
			$hash = $this->enterSale($class);

			$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($this->getFinancialYear());
			$this->assertDecorPresent($eFinancialYearPrevious->notEmpty(), 'l\'exercice précédent');
			\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['accountingType' => $accountingType]);

			$this->setOnEntry($hash, ['number' => 1, 'date' => '2025-12-31', 'financialYear' => $eFinancialYearPrevious, 'document' => $eInvoice['number']]);
			\selling\Sale::model()->whereInvoice($eInvoice)->update(['deliveredAt' => $deliveredAt]);

			$this->assertEquals([$isKept ? SaleEnteredLib::GESTURE_KEEP_FROZEN : NULL], array_column($this->getImported(), 'gesture'), $accountingType.' '.$class.' livrée le '.$deliveredAt);

		}

	}

	/** Encaissée bien avant la livraison et reconnue par le seul client, l'écriture est une autre vente au même prix. */
	public function testAnEntryLongBeforeTheSaleIsAnotherSale(): void {

		$this->restart();
		$eInvoice = $this->importSale();
		$hash = $this->enterSale('512');
		$this->setOnEntry($hash, ['thirdParty' => $this->getCustomerThirdParty($eInvoice)]);

		foreach([60 => 1, 61 => 0] as $days => $count) {
			$this->setOnEntry($hash, ['date' => date('Y-m-d', strtotime(self::DATE.' - '.$days.' day'))]);
			$this->assertEquals($count, count($this->getImported()), $days.' jours avant');
		}

		$this->setOnEntry($hash, ['document' => $eInvoice['number']]);
		$this->assertEquals(1, count($this->getImported()), 'le même numéro suffit, à toute date');

	}

	/** À l'engagement, la TVA d'une facture importée et pas encaissée n'est pas encore à déclarer : l'annuler en baisserait une autre. */
	public function testAPendingVatIsNotReversed(): void {

		foreach([\structure\Configuration::DEBIT => SaleEnteredLib::GESTURE_ASK, \structure\Configuration::CASH => NULL] as $vatChargeability => $gesture) {

			$this->restart(accountingType: \financialYear\FinancialYear::ACCRUAL);
			$this->setVatChargeability($vatChargeability);

			$this->setClock(self::DATE.' 10:00:00');
			$this->createInvoice($this->createSaleWithItems([[100.0, 20.0]], withPayment: FALSE));

			$this->setClock('2026-12-20 10:00:00');
			$this->setAdminOnline();
			ImportLib::do($this->getStructureAccounting(), 'invoice', '2026-11-01', $this->getRegister());

			$this->enterSale('411');

			$this->assertEquals([[$gesture, ($gesture === NULL) ? SaleEnteredLib::CASE_VAT_PENDING : NULL]], array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported()), $vatChargeability);
			$this->assertEquals([[TRUE, FALSE]], array_map(fn(array $e) => [$e['isUnpaid'], $e['isImportPaid']], $this->getImported()), $vatChargeability.' : aucune des deux écritures n\'a le paiement');

		}

	}

	/** Une saisie déjà annulée par la structure ne compte plus la vente, ni une vente dont l'import n'a qu'une part. */
	public function testNothingIsCountedTwice(): void {

		$this->restart();
		$this->importSale();
		$this->enterSale('512');
		$this->assertEquals(1, count($this->getImported()), 'témoin');

		$this->enter([['7011', 'debit', 83.33, 20.0, 16.67], ['512', 'credit', 100.0, 0.0, 0.0]], '2026-12-10');
		$this->assertEquals([], $this->getImported(), 'la structure a annulé sa saisie');

	}

	/** Le point des sommes encore dues montre déjà la vente, sauf quand il a été vérifié avant l'import. */
	public function testASaleStillDueIsLeftToItsOwnPoint(): void {

		$this->restart();
		$this->importSale();
		$hash = $this->enterSale('411');

		$getImported = fn(array $hashesDue, ?string $checkedAt): int => count(SaleEnteredLib::getImported($this->eStructure, $this->getFinancialYear(), $hashesDue, $checkedAt));
		$createdAt = $this->getImported()[0]['eOperationImported']['createdAt'];

		$this->assertEquals(1, $getImported([], NULL), 'l\'autre point ne la montre pas');
		$this->assertEquals(0, $getImported([$hash], NULL), 'il la montre');
		$this->assertEquals(0, $getImported([$hash], $createdAt), 'il a été vérifié une fois l\'import arrivé');
		$this->assertEquals(1, $getImported([$hash], date('Y-m-d H:i:s', strtotime($createdAt.' - 1 second'))), 'il a été vérifié avant');

	}

	/** Sur la page de clôture : à vérifier sans bloquer, le bouton le ferme, une autre vente le rouvre. */
	public function testThePointOfTheClosingPage(): void {

		$this->restart();
		$this->importSale();
		$this->assertEquals(NULL, $this->getCheck(), 'aucun doublon, aucun point');

		$this->enterSale('512');
		$check = $this->getCheck();
		$this->assertEquals([\financialYear\ClosingLib::STATUS_WATCH, 1], [$check['status'] ?? NULL, count($check['salesEntered'] ?? [])], 'à vérifier, jamais bloquant');

		$signature = \financialYear\ClosingLib::getCheckSignature($check);
		$this->assertEquals($signature, \financialYear\ClosingLib::getCheckSignature($this->getCheck()), 'la même liste garde la coche');

		$sales = $check['salesEntered'];
		$sales[0]['eOperationEntered'] = new \journal\Operation(['hash' => str_repeat('0', 19).'w'] + $sales[0]['eOperationEntered']->getArrayCopy());
		$this->assertDiffer($signature, \financialYear\ClosingLib::getCheckSignature(['salesEntered' => $sales] + $check), 'autant de ventes, mais une autre écriture');

		$h = new SaleEnteredUi()->listForClosing($check['salesEntered'], TRUE);

		foreach(['eOperationEntered', 'eOperationImported'] as $property) {
			$this->assertTrue(str_contains($h, 'href="'.\journal\OperationUi::url($check['salesEntered'][0][$property]).'"'), 'le lien vers l\'écriture, '.$property);
		}

		$this->assertTrue(str_contains($h, 'J\'ai vérifié'), 'le bouton est cité');
		$this->assertTrue(str_contains(new SaleEnteredUi()->listForClosing($check['salesEntered'], FALSE), 'J\'ai vérifié') === FALSE, 'sauf quand il n\'est pas là');

	}

	/** Le nom d'un client est écrit par la structure, ou par lui-même dans une boutique. */
	public function testTheCustomerNameIsEscaped(): void {

		$this->restart();
		$this->importSale();
		$this->enterSale('512');

		$sales = $this->getImported();
		$sales[0]['eCustomer'] = new \selling\Customer(['id' => 1, 'name' => '<b>Halles</b>']);

		$h = new SaleEnteredUi()->listForClosing($sales, TRUE);
		$this->assertEquals([TRUE, FALSE], [str_contains($h, '&lt;b&gt;Halles'), str_contains($h, '<b>Halles')], 'le nom est échappé');

	}

	/** Importée sans son paiement, la vente saisie au compte de la personne qui a gardé l'argent est la seule à avoir l'encaissement. */
	public function testMoneyKeptByThePersonIsNotDeletedWithTheEntry(): void {

		foreach(['108' => [NULL, SaleEnteredLib::CASE_IMPORT_UNPAID], '411' => [SaleEnteredLib::GESTURE_DELETE, NULL]] as $class => $expected) {

			$this->restart(accountingType: \financialYear\FinancialYear::ACCRUAL, hasVat: FALSE);

			$this->setClock(self::DATE.' 10:00:00');
			$this->createInvoice($this->createSaleWithItems([[100.0, 0.0]], withPayment: FALSE));

			$this->setClock('2026-12-20 10:00:00');
			$this->setAdminOnline();
			ImportLib::do($this->getStructureAccounting(), 'invoice', '2026-11-01', $this->getRegister());

			$this->enterSale((string)$class, [[100.0, 0.0]]);

			$this->assertEquals([$expected], array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported()), 'au '.$class);

		}

	}

	/** La TVA a attendu le paiement : importé un autre mois que la vente, l'écriture donnée la retirerait du mauvais mois. */
	public function testAVatCollectedInAnotherMonthIsNotReversed(): void {

		foreach(['2026-11-25' => [SaleEnteredLib::GESTURE_ASK, NULL], '2026-12-05' => [NULL, SaleEnteredLib::CASE_VAT_MONTH]] as $paidAt => $expected) {

			$this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, $paidAt, isReconciled: TRUE);
			$this->importMonths();
			$this->setClock('2026-12-20 10:00:00');
			$this->assertEquals(0.0, $this->getBalances()['44588'], $paidAt.' : décor, le paiement importé a collecté la TVA');

			$this->enterSale('512', date: $paidAt);

			$this->assertEquals([$expected], array_map(fn(array $e) => [$e['gesture'], $e['case']], $this->getImported()), $paidAt);

			$h = new SaleEnteredUi()->listForClosing($this->getImported(), FALSE);
			$this->assertEquals(($expected[0] === NULL) ? [1, 2] : [0, 0], [substr_count($h, 'la vente et sa TVA sont comptées deux fois'), substr_count($h, ' de TVA à ')], $paidAt.' : le montant de TVA de chaque écriture');

		}

	}

	/** Plusieurs ventes au même geste partagent leur explication, sauf quand leurs règlements sont à deux mois d'import. */
	public function testSalesOfTheSameGestureAreExplainedByMonth(): void {

		$this->importWithoutPayment(\financialYear\FinancialYear::ACCRUAL, '2026-12-05');
		$this->enterSale('512', date: '2026-12-05');
		$sale = $this->getImported()[0];
		$this->assertEquals(SaleEnteredLib::GESTURE_KEEP_PAYMENT, $sale['gesture'], 'décor');

		$getOther = fn(string $paidAt): array => ['ePayment' => new \payment\Payment(['id' => 1, 'accountingIgnoredAt' => NULL, 'paidAt' => $paidAt])] + $sale;
		$this->setClock('2027-01-10 10:00:00');
		$getCounts = fn(string $h): array => array_map(fn(string $text) => substr_count($h, $text), ['<ol>', '&date=', 'sur les lignes de vente', 'les règlements du 05/12/2026, 07/12/2026', 'month=2026-12', 'month=2026-11']);

		$this->assertEquals([1, 0, 1, 1, 1, 0], $getCounts(new SaleEnteredUi()->listForClosing([$sale, $getOther('2026-12-07')], FALSE)), 'le même mois');
		$this->assertEquals([2, 2, 0, 0, 1, 1], $getCounts(new SaleEnteredUi()->listForClosing([$sale, $getOther('2026-11-28')], FALSE)), 'deux mois, deux liens');

	}

	private function restart(string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, string $accountingType = \financialYear\FinancialYear::CASH, bool $hasVat = TRUE): void {

		$this->tearDown();
		$this->setUp();

		$this->assertDecorPresent($this->requireFinancialYear(), 'l\'exercice du jour');
		$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, $accountingType);

		// L'exercice consulté, que chaque page pose sur la structure connectée (`StructureLib::loadAccounting()`)
		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$eStructure['eFinancialYear'] = $this->getFinancialYear();
		\structure\Structure::setConnected($eStructure);

		$this->setAdminOnline();
		$this->getRegister();

	}

	private function getImported(): array {
		return SaleEnteredLib::getImported($this->eStructure, $this->getFinancialYear());
	}

	private function getCheck(): ?array {

		$data = new \stdClass();
		$thrown = $this->replayPage('financialYear/index', 'close', 'GET', \user\ConnectionLib::getOnline(), ['structure' => (string)static::STRUCTURE, 'id' => (string)$this->getFinancialYear()['id']], data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page de clôture s\'affiche ('.get_class($thrown).' '.$thrown->getMessage().')');

		return array_find($data->checks, fn(array $check) => $check['key'] === 'saleEntered');

	}

	/** Une saisie encaissée en banque, puis liée à l'opération bancaire dont la facture a déjà le paiement. */
	private function enterLinkedSale(\selling\Invoice $eInvoice, string $date, float $rate = 20.0): string {

		$hash = $this->enterSale('512', [[100.0, $rate]], $date);
		$eCashflow = \payment\Payment::model()->select(['cashflow'])->whereInvoice($eInvoice)->get()['cashflow'];

		\journal\OperationLib::attachOperationsToCashflow(\bank\CashflowLib::getById($eCashflow['id']), \journal\OperationLib::getByHash($hash), new \thirdParty\ThirdParty(), createBankOperation: FALSE, isLink: TRUE);
		\bank\Cashflow::model()->update($eCashflow, ['status' => \bank\Cashflow::ALLOCATED]); // Comme CashflowLib::attach()
		$this->assertTrue(\journal\OperationCashflow::model()->whereHash($hash)->whereCashflow($eCashflow)->exists(), 'décor : l\'écriture est liée à l\'opération bancaire');

		return $hash;

	}

	/** Ce que les deux points de la clôture montrent : les gestes des ventes en double, et les règlements à vérifier. */
	private function getPoints(): array {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = \financialYear\FinancialYearLib::getById($this->getFinancialYear()['id']);
		$eStructure = $this->getStructureAccounting();
		$checks = array_column(\financialYear\ClosingLib::getChecks($eStructure, $eFinancialYear, \financialYear\ClosingLib::getChecksData($eStructure, $eFinancialYear)), NULL, 'key');

		return [array_column($checks['saleEntered']['salesEntered'] ?? [], 'gesture'), $checks['paymentEntered']['count'] ?? NULL, $checks['paymentEntered']['amount'] ?? NULL];

	}

	/** La page que l'étape « importez le règlement » ouvre propose-t-elle celui de cette facture ? */
	private function isPaymentToImport(\selling\Invoice $eInvoice): bool {

		$data = new \stdClass();
		$this->replayPage('preaccounting/import', '/@/import/importer', 'GET', \user\ConnectionLib::getOnline(), ['structure' => (string)static::STRUCTURE, 'from' => '2026-12-01', 'financialYear' => (string)$this->getFinancialYear()['id']], data: $data);

		return (($data->count ?? 0) === 1);

	}

	private function ignorePayment(\selling\Invoice $eInvoice): void {

		$ePayment = \payment\Payment::model()->select(\payment\Payment::model()->getProperties())->whereInvoice($eInvoice)->get();
		$this->assertTrue($ePayment->acceptAccountingIgnore(), 'décor : le règlement peut être ignoré');
		\payment\PaymentLib::ignoreAccounting($ePayment);

	}

	private function importMonths(): void {

		$this->setClock('2027-01-10 10:00:00');
		$this->setAdminOnline();

		foreach(['2026-11-01', '2026-12-01', '2027-01-01'] as $from) {
			ImportLib::do($this->getStructureAccounting(), 'invoice', $from, $this->getRegister());
		}

	}

	/** Les soldes de la vente de 100,00, sans la facture de 45,00 du décor. */
	private function getBalances(): array {

		$hashes = \selling\Invoice::model()->whereStructure($this->eStructure)->wherePriceIncludingVat(45.0)->getColumn('accountingHash');
		$hashes = [...$hashes, ...\payment\Payment::model()->whereStructure($this->eStructure)->whereAmountIncludingVat(45.0)->getColumn('accountingHash')];
		$balances = ['411' => 0.0, '44588' => 0.0, '44571' => 0.0, '512' => 0.0, '70' => 0.0];

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereHash('NOT IN', $hashes)->whereDate('>=', '2026-11-01')->getCollection() as $eOperation) {
			foreach($balances as $class => $balance) {
				if(str_starts_with($eOperation['accountLabel'], (string)$class)) {
					$balances[$class] = round($balance + (($eOperation['type'] === \journal\Operation::DEBIT) ? 1 : -1) * $eOperation['amount'], 2);
				}
			}
		}

		return $balances;

	}

	private function getVatToDeclare(): float {

		$cOperation = \journal\OperationLib::applySearch(\vat\VatLib::getSearchForPeriod('2026-11-01', '2026-11-30'))
			->select(['type', 'amount'])
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%')
			->getCollection();

		return round($cOperation->sum(fn(\journal\Operation $e) => ($e['type'] === \journal\Operation::CREDIT) ? $e['amount'] : -1 * $e['amount']), 2);

	}

	private function sorted(array $values): array {
		sort($values);
		return $values;
	}

	/** Une facture réglée par un virement rapproché, puis importée. Les prix des articles sont toutes taxes comprises. */
	private function importSale(array $items = [[100.0, 20.0]]): \selling\Invoice {

		$this->setClock(self::DATE.' 10:00:00');

		$eInvoice = $this->createInvoice($this->createSaleWithItems($items, withPayment: FALSE));
		$this->createPayment($eInvoice, $eInvoice['priceIncludingVat'], $this->getMethodTransfer());

		$ePayment = \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->first();

		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $eInvoice['priceIncludingVat'], 'Virement '.$eInvoice['id']),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => $ePayment,
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $eInvoice['priceIncludingVat'],
		]);
		\bank\ReconciliationLib::create($eReconciliation);

		$this->setClock('2026-12-20 10:00:00');
		$this->setAdminOnline();

		$nOperation = \journal\Operation::model()->count();
		ImportLib::do($this->getStructureAccounting(), 'invoice', '2026-11-01', $this->getRegister());
		$this->assertTrue(\journal\Operation::model()->count() > $nOperation, 'décor : la facture est importée');

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Une vente livrée dont un règlement est importé. L'écriture est celle d'une saisie, sous une empreinte d'import. */
	private function importPayment(float $total, float $amount, float $vatRate = 20.0): \selling\Sale {

		$this->setClock(self::DATE.' 10:00:00');

		$eSale = $this->createSaleWithItems([[$total, $vatRate]], withPayment: FALSE);
		$ePayment = $this->createPayment($eSale, $amount, $this->getMethodTransfer());

		$this->setClock('2026-12-20 10:00:00');

		$hash = $this->enterSale('531', [[$amount, $vatRate]]);
		$hashImported = substr($hash, 0, -1).\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING;
		\journal\Operation::model()->whereHash($hash)->update(['hash' => $hashImported]);
		\payment\Payment::model()->update($ePayment, ['accountingHash' => $hashImported]);

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$this->assertEquals([\selling\Sale::DELIVERED, $total], [$eSale['preparationStatus'], $eSale['priceIncludingVat']], 'décor : la vente est livrée');

		return $eSale;

	}

	private function createBankImport(string $source): \bank\Import {

		$eImport = new \bank\Import(['filename' => 'releve', 'source' => $source, 'status' => \bank\Import::FULL, 'result' => [], 'startDate' => self::DATE.' 00:00:00', 'endDate' => self::DATE.' 23:59:59']);
		\bank\Import::model()->insert($eImport);

		return $eImport;

	}

	private function enterSale(string $class, array $items = [[100.0, 20.0]], string $date = self::DATE): string {

		$lines = [];

		foreach($items as [$amount, $rate]) {
			$amountExcludingVat = round($amount / (1 + $rate / 100), 2);
			$lines[] = ['7011', 'credit', $amountExcludingVat, $rate, round($amount - $amountExcludingVat, 2)];
		}

		if($this->getFinancialYear()->isCashReceipts() === FALSE) {
			$lines[] = [$class, 'debit', round(array_sum(array_column($items, 0)), 2), 0.0, 0.0];
		}

		return $this->enter($lines, $date);

	}

	/** Une saisie par « Enregistrer une écriture ». */
	private function enter(array $lines, string $date, string $document = '', ?int $thirdPartyId = NULL): string {

		$this->setAdminOnline();

		$input = ['financialYear' => $this->getFinancialYear()['id']];

		foreach($lines as $index => $line) {
			[$class, $type, $amount, $vatRate, $vatValue] = $line;
			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $class;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'Vente du décor';
			$input['document'][$index] = $document;
			$input['thirdParty'][$index] = $thirdPartyId ?? '';
			$input['type'][$index] = $type;
			$input['amount'][$index] = $amount;
			$input['vatRate'][$index] = $vatRate;
			$input['vatValue'][$index] = $vatValue;

			// Sans elle, l'écriture prend la règle du compte
			if(($line[5] ?? '') !== '') {
				$input['vatRule'][$index] = $line[5];
			} else if((float)$vatRate === 0.0 and $type === 'credit' and \account\AccountLabelLib::isFromClass($class, (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)) {
				// Une vente sans taux se saisit avec une règle sans TVA : « Avec TVA » est refusé (`Operation::vatRate.missing`)
				$input['vatRule'][$index] = \journal\Operation::VAT_0;
			}

		}

		$fw = new \FailWatch();
		$cOperation = \journal\OperationLib::prepareOperations($this->getStructureAccounting(), $input, manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);

		$this->assertEquals([], array_column($fw->get(), 1), 'décor : l\'écriture est acceptée');

		return $cOperation->first()['hash'];

	}

	/** L'écriture donnée par le point, enregistrée telle quelle. */
	private function enterReversal(array $sale): string {

		return $this->enter(array_map(fn(array $line) => [
			$line['eAccount']['class'], $line['type'], $line['amount'], $line['vatRate'] ?? 0.0, $line['vat'], $line['vatRule'] ?? ''
		], $sale['reversal']), $sale['ePayment']->empty() ? $sale['eOperationImported']['date'] : $sale['ePayment']['paidAt'], $sale['eOperationImported']['document'] ?? '', $sale['eOperationImported']['thirdParty']['id'] ?? NULL);

	}

	/** L'écriture d'une saisie, sous l'empreinte d'une reprise. */
	private function importFec(string $hash): void {
		$this->setOnEntry($hash, ['hash' => substr($hash, 0, -1).\journal\JournalSetting::HASH_LETTER_FEC_IMPORT]);
	}

	private function setOnEntry(string $hash, array $values): void {

		$nOperation = \journal\Operation::model()->whereHash($hash)->count();
		$this->assertTrue($nOperation > 0, 'décor : l\'écriture existe');

		\journal\Operation::model()->whereHash($hash)->update($values);

	}

	private function getCustomerThirdParty(\selling\Sale|\selling\Invoice $eDocument): \thirdParty\ThirdParty {

		$eCustomer = \selling\Customer::model()->select(['id', 'thirdParty'])->whereId($eDocument['customer']['id'])->get();

		if($eCustomer['thirdParty']->empty()) {

			$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Client du décor']);
			\thirdParty\ThirdParty::model()->insert($eThirdParty);
			\selling\Customer::model()->update($eCustomer, ['thirdParty' => $eThirdParty]);

			return $eThirdParty;

		}

		return $eCustomer['thirdParty'];

	}

	private function getCashflow(): \bank\Cashflow {

		return \journal\OperationCashflow::model()
			->select(['cashflow' => ['id']])
			->whereHash('LIKE', '%f')
			->sort(['operation' => SORT_DESC])
			->get()['cashflow'];

	}

	/** Le lien tel que le rattachement l'écrit, une ligne par ligne d'écriture. */
	private function link(string $hash, \bank\Cashflow $eCashflow): void {

		\journal\OperationCashflow::model()->whereHash($hash)->delete();

		foreach(\journal\Operation::model()->select(['id'])->whereHash($hash)->getCollection() as $eOperation) {
			$eOperationCashflow = new \journal\OperationCashflow(['operation' => $eOperation, 'cashflow' => $eCashflow, 'hash' => $hash]);
			\journal\OperationCashflow::model()->insert($eOperationCashflow);
		}

	}

	private function declare(string $from, string $to, string $declaredAt, array $data = [], ?bool $isRefundReceived = NULL): \vat\Declaration {

		$eDeclaration = new \vat\Declaration([
			'from' => $from, 'to' => $to, 'limit' => $to, 'status' => \vat\Declaration::DECLARED, 'declaredAt' => $declaredAt,
			'cerfa' => \vat\Declaration::CA3, 'cerfaYear' => 2026, 'data' => $data, 'refundReceived' => $isRefundReceived,
			'financialYear' => $this->getFinancialYear(), 'createdBy' => \user\ConnectionLib::getOnline(), 'updatedBy' => \user\ConnectionLib::getOnline(),
		]);

		\vat\Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

}
?>
