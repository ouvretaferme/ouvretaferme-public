<?php
namespace journal;

require_once LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php';

/**
 * Une écriture importée à l'engagement, modifiée au livre-journal, garde sa TVA en attente.
 *
 * L'import met la TVA d'une vente au 44588 et celle d'un achat au 44589 quand elle est exigible au règlement, et l'import
 * du règlement la bascule au 44571 ou au 44566 d'après le document. L'écriture modifiée la portait directement au 44571
 * ou au 44566 : la bascule venait en plus, et la même taxe était collectée ou déduite deux fois.
 *
 * Chaque vente est de 100,00 et 20,00 de TVA, sa pièce au premier jour de l'exercice et son règlement au mois du jour, que
 * `FecFixtureTest` pose en décembre. Elle se joue modifiée avant puis après l'import de son règlement, en banque puis au
 * cahier de caisse. Le corps de l'envoi est celui du formulaire rendu. La structure de référence porte ses propres
 * écritures : la déclaration se lit en écart, avant et après la scène.
 *
 * Lancement : dev/test package=journal file=VatWaitingUpdate
 */
class VatWaitingUpdateTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;

	private const ACCOUNT_SALE_OTHER = '7012';
	private const ACCOUNT_SERVICE = '622';
	private const ACCOUNT_ASSET = '2154';

	/** Où se règle le document, et si son règlement est importé avant la modification. */
	private const SETTLEMENTS = [
		'modifiée puis réglée en banque' => ['bank', FALSE],
		'modifiée puis réglée au cahier' => ['register', FALSE],
		'réglée en banque puis modifiée' => ['bank', TRUE],
		'réglée au cahier puis modifiée' => ['register', TRUE],
	];

	/** Le règlement d'une vente de 120,00 : la TVA quitte l'attente. */
	private const SETTLED = ['411' => -120.0, '44588' => 20.0, '44571' => -20.0, '7' => 0.0];

	/** Ce que la déclaration du mois compte pour une vente de 100,00 à 20 %. */
	private const DECLARED = ['44571 à 20' => 20.0, 'base 20' => 100.0, 'taxe 20' => 20.0];

	/** Une ligne de 100,00 enregistrée « Sans TVA ». */
	private const VAT_REMOVED = ['vatRule' => Operation::VAT_0, 'vatRate' => '0', 'vatValue' => '0', 'amountIncludingVAT' => '100'];

	/** L'exigibilité de la structure avant le cas, que la transaction ne rend pas à sa mémoire. */
	private string $vatChargeability;

	public function setUp(): void {

		parent::setUp();

		$this->requireFinancialYear();

		$this->vatChargeability = \structure\Structure::getConnected()->conf()['vatChargeability'];
		$this->setVatChargeability(\structure\Configuration::CASH);
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

	}

	public function tearDown(): void {

		$this->forget();

		parent::tearDown();

		\structure\Structure::getConnected()->conf()['vatChargeability'] = $this->vatChargeability;

	}

	/** Corriger le libellé ne change aucun montant : la TVA était pourtant collectée à la facture et au règlement. */
	public function testInvoiceDescription(): void {
		$this->checkInvoice(fn(array $input) => $input, ['411' => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0]);
	}

	/** Le règlement bascule la TVA de la facture, 20,00, dont 5,00 que l'écriture n'a plus. La base déclarée est celle de l'écriture. */
	public function testInvoiceAmounts(): void {

		$this->checkInvoice(function(array $input): array {

			foreach(['amount', 'vatValue', 'amountIncludingVAT'] as $property) {
				$input[$property] = array_map(fn($value) => (string)round((float)$value * 0.75, 2), $input[$property]);
			}

			return $input;

		}, ['411' => 90.0, '7' => -75.0, '44588' => -15.0, '44571' => 0.0], declared: ['document' => [], 'payment' => array_replace(self::DECLARED, ['base 20' => 75.0])]);

	}

	public function testInvoiceAccount(): void {

		$this->checkInvoice(
			fn(array $input) => $this->replaceAccount($input, self::ACCOUNT_SALE, self::ACCOUNT_SALE_OTHER),
			['411' => 120.0, self::ACCOUNT_SALE_OTHER => -100.0, '44588' => -20.0, '44571' => 0.0]
		);

	}

	/** « TVA du compte » au lieu de « TVA collectée » : le compte désigne le 44571, ou un autre 4457 que la structure lui a donné. */
	public function testInvoiceVatRule(): void {

		foreach([\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, '445719', \account\AccountSetting::VAT_SELL_CLASS_PREFIX] as $vatClass) {

			$this->openAccount($vatClass, 'TVA collectée du décor');
			$this->openAccount(self::ACCOUNT_SALE_OTHER, 'Ventes du décor');
			\account\Account::model()
				->whereFinancialYear($this->getFinancialYear())
				->whereClass(self::ACCOUNT_SALE_OTHER)
				->update(['vatClass' => $vatClass]);

			$this->checkInvoice(
				fn(array $input) => $this->replaceTaxed($this->replaceAccount($input, self::ACCOUNT_SALE, self::ACCOUNT_SALE_OTHER), ['vatRule' => Operation::VAT_STD]),
				['411' => 120.0, self::ACCOUNT_SALE_OTHER => -100.0, '44588' => -20.0, '4457' => 0.0]
			);

		}

	}

	public function testInvoiceVatRate(): void {

		$this->checkInvoice(
			fn(array $input) => $this->replaceTaxed($input, ['vatRate' => '10', 'vatValue' => '10', 'amountIncludingVAT' => '110'], '110'),
			['411' => 110.0, '7' => -100.0, '44588' => -10.0, '44571' => 0.0]
		);

	}

	/** Le règlement lit la date de la facture : celle de l'écriture ne décide de rien. */
	public function testInvoiceDate(): void {

		$this->checkInvoice(function(array $input): array {

			$input['date'] = array_map(fn() => date('Y-m-d', strtotime($this->getFinancialYear()['startDate'].' +1 day')), $input['date']);

			return $input;

		}, ['411' => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0]);

	}

	/** Le produit partagé entre deux comptes, 60,00 et 40,00 : la ligne ajoutée attend avec l'autre. */
	public function testInvoiceSplit(): void {

		$this->checkInvoice(
			fn(array $input) => $this->splitTaxed($input, ['60', '12', '72'], ['40', '8', '48'], self::ACCOUNT_SALE_OTHER),
			['411' => 120.0, self::ACCOUNT_SALE => -60.0, self::ACCOUNT_SALE_OTHER => -40.0, '44588' => -20.0, '44571' => 0.0]
		);

	}

	/** Un effet à recevoir, un client douteux, une facture à établir : rien n'est encore encaissé. */
	public function testInvoiceOnOtherCustomerAccount(): void {

		foreach(['413', '416', '4181'] as $account) {

			$this->checkInvoice(
				fn(array $input) => $this->replaceAccount($input, '411', $account),
				['411' => 0.0, $account => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0]
			);

		}

	}

	/** Une vente à deux taux, 100,00 à 20 % et 100,00 à 5,5 % : chaque ligne attend, et chaque taux bascule une fois. */
	public function testInvoiceTwoRates(): void {

		foreach(['modifiée puis réglée' => FALSE, 'réglée puis modifiée' => TRUE] as $label => $isSettledFirst) {

			$before = $this->measureBothMonths();
			$eInvoice = $this->createInvoiceUnpaid([[120.00, 20.0], [105.50, 5.5]]);
			$hash = $this->importInvoice($eInvoice);

			if($isSettledFirst) {
				$hashSettlement = $this->settleInvoice($eInvoice, 'bank', 225.50);
				$this->update($hash, fn(array $input) => $input, $label);
			} else {
				$this->update($hash, fn(array $input) => $input, $label);
				$hashSettlement = $this->settleInvoice($eInvoice, 'bank', 225.50);
			}

			$this->assertAccounts(['411' => 225.5, '7' => -200.0, '44588' => -25.5, '44571' => 0.0], $hash, $label.' : la facture');
			$this->assertAccounts(['411' => -225.5, '7' => 0.0, '44588' => 25.5, '44571' => -25.5], $hashSettlement, $label.' : le règlement');
			$this->assertDeclared(['document' => [], 'payment' => ['44571 à 20' => 20.0, '44571 à 5.5' => 5.5, 'base 20' => 100.0, 'base 5.5' => 100.0, 'taxe 20' => 20.0, 'taxe 5.5' => 5.5]], $before, $label);

		}

	}

	/** « Sans TVA » enregistré, puis « Avec TVA » remis : la facture n'a pas changé d'exigibilité entre les deux. */
	public function testInvoiceVatRemovedThenBack(): void {

		foreach(['remise puis réglée' => FALSE, 'réglée puis remise' => TRUE] as $label => $isSettledFirst) {

			$before = $this->measureBothMonths();
			$eInvoice = $this->createInvoiceUnpaid();
			$hash = $this->importInvoice($eInvoice);
			$hashSettlement = $isSettledFirst ? $this->settleInvoice($eInvoice, 'bank') : NULL;

			$this->update($hash, fn(array $input) => $this->replaceTaxed($input, self::VAT_REMOVED, '100'), $label.', sans TVA');
			$this->assertAccounts(['411' => 100.0, '7' => -100.0, '4458' => 0.0, '4457' => 0.0], $hash, $label.' : sans TVA');

			$this->update($hash, fn(array $input) => $this->putVatBack($input, '7', '411', Operation::VAT_STD_COLLECTED), $label.', avec TVA');
			$hashSettlement ??= $this->settleInvoice($eInvoice, 'bank');

			$this->assertAccounts(['411' => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0], $hash, $label.' : la facture');
			$this->assertAccounts(self::SETTLED, $hashSettlement, $label.' : le règlement');
			$this->assertDeclared(['document' => [], 'payment' => self::DECLARED], $before, $label);

		}

	}

	/** Une écriture validée se refuse avant toute écriture. */
	public function testInvoiceValidated(): void {

		$hash = $this->importInvoice($this->createInvoiceUnpaid());
		$input = $this->readUpdateForm($hash);

		Operation::model()->whereHash($hash)->update(['number' => 999999, 'validatedAt' => new \Sql('NOW()')]);

		$this->assertRefused($input, 'Operation::notUpdatable', ['411' => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0], $hash, 'validée');

	}

	/** Deux corrections de suite : la seconde part d'une écriture déjà modifiée. */
	public function testInvoiceTwice(): void {

		$hash = $this->importInvoice($this->createInvoiceUnpaid());

		foreach([1, 2] as $time) {
			$this->update($hash, fn(array $input) => $input, 'correction '.$time);
			$this->assertAccounts(['411' => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0], $hash, 'correction '.$time);
		}

	}

	/** Le client remplacé par la banque, un associé ou un acompte déjà reçu : la vente est payée, sa TVA est exigible. */
	public function testInvoicePaidInItsEntry(): void {

		foreach(['5121', '4551', '4191'] as $account) {

			$hash = $this->importInvoice($this->createInvoiceUnpaid());
			$label = 'client remplacé par le '.$account;

			$this->update($hash, fn(array $input) => $this->replaceAccount($input, '411', $account), $label);

			$this->assertAccounts(['411' => 0.0, $account => 120.0, '7' => -100.0, '44588' => 0.0, '44571' => -20.0], $hash, $label);
			$this->assertVatAccounts([\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT], $hash, $label);

		}

	}

	/** Le client débité de la vente puis crédité du paiement, dans la même écriture : tant qu'il doit un centime, la TVA attend. */
	public function testInvoiceSettledInItsEntry(): void {

		$this->openAccount('5121', 'Banque du décor');

		foreach([
			'client soldé' => ['120', ['411' => 0.0, '5121' => 120.0, '44588' => 0.0, '44571' => -20.0]],
			'client soldé à un centime près' => ['119.99', ['411' => 0.01, '5121' => 119.99, '44588' => -20.0, '44571' => 0.0]],
		] as $label => [$paid, $expected]) {

			$hash = $this->importInvoice($this->createInvoiceUnpaid());

			$this->update($hash, function(array $input) use($paid): array {

				$customer = $this->getAccountIndex($input, '411');
				$values = ['amount' => $paid, 'amountIncludingVAT' => $paid];

				$input = $this->addLine($input, $customer, $values + ['type' => Operation::CREDIT]);

				return $this->addLine($input, $customer, $values + ['accountNumber' => '5121', 'accountLabel' => \account\AccountLabelLib::pad('5121')]);

			}, $label);

			$this->assertAccounts($expected + ['7' => -100.0], $hash, $label);

		}

	}

	/** Une vente au comptant ajoutée à l'écriture d'un règlement, où la bascule passe au 44588 : elle est payée, sa TVA est exigible. */
	public function testSettlementWithSale(): void {

		$eInvoice = $this->createInvoiceUnpaid();
		$this->importInvoice($eInvoice);
		$hash = $this->settleInvoice($eInvoice, 'bank');

		$this->update($hash, function(array $input): array {

			$customer = $this->getAccountIndex($input, '411');
			$input = $this->addLine($input, $customer, [
				'accountNumber' => self::ACCOUNT_SALE, 'accountLabel' => \account\AccountLabelLib::pad(self::ACCOUNT_SALE),
				'amount' => '20', 'vatRate' => '20', 'vatValue' => '4', 'amountIncludingVAT' => '24', 'vatRule' => Operation::VAT_STD_COLLECTED,
			]);
			$input['amount'][$customer] = '96';
			$input['amountIncludingVAT'][$customer] = '96';

			return $input;

		}, 'vente dans le règlement');

		$this->assertAccounts(['512' => 120.0, '411' => -96.0, '7' => -20.0, '44588' => 20.0, '44571' => -24.0], $hash, 'vente dans le règlement');

	}

	/** Une ligne dont la TVA disparaît, ou devient déductible, n'attend plus d'encaissement. */
	public function testInvoiceVatChanged(): void {

		foreach([
			'sans TVA' => [self::VAT_REMOVED, '100', ['411' => 100.0, '7' => -100.0, '4457' => 0.0, '4456' => 0.0, '4458' => 0.0]],
			'TVA déductible' => [['vatRule' => Operation::VAT_STD_DEDUCTIBLE], NULL, ['411' => 120.0, '7' => -100.0, '4457' => 0.0, '4456' => -20.0, '4458' => 0.0]],
		] as $label => [$values, $total, $expected]) {

			$hash = $this->importInvoice($this->createInvoiceUnpaid());

			$this->update($hash, fn(array $input) => $this->replaceTaxed($input, $values, $total), $label);
			$this->assertAccounts($expected, $hash, $label);

		}

	}

	/** Aux débits, la TVA est exigible dès la facture : l'import la porte au 44571, la modification l'y laisse, rien ne bascule. */
	public function testInvoiceOnDebits(): void {

		$this->setVatChargeability(\structure\Configuration::DEBIT);

		$this->checkInvoice(
			fn(array $input) => $input,
			['411' => 120.0, '7' => -100.0, '44588' => 0.0, '44571' => -20.0],
			['411' => -120.0, '44588' => 0.0, '44571' => 0.0, '7' => 0.0],
			['document' => self::DECLARED, 'payment' => []],
			\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT
		);

	}

	/** En trésorerie et au livre des recettes, seul l'encaissement s'écrit : sa TVA n'attend rien, et la modification la laisse au 44571. */
	public function testInvoiceWithoutAccrual(): void {

		foreach([
			'trésorerie' => [\financialYear\FinancialYear::ACCOUNTING, ['512' => 120.0, '7' => -100.0, '44588' => 0.0, '44571' => -20.0]],
			'livre des recettes' => [\financialYear\FinancialYear::CASH_RECEIPTS, ['7' => -100.0, '44588' => 0.0, '44571' => -20.0]],
		] as $label => [$accountingMode, $expected]) {

			$this->setAccountingMode($accountingMode);
			$this->setAccountingType(\financialYear\FinancialYear::CASH);
			$this->flushImports();

			$before = $this->measureBothMonths();
			$hash = $this->settleInvoice($this->createInvoiceUnpaid(), 'bank');

			$this->assertAccounts($expected, $hash, $label.' : à l\'import');
			$this->assertDeclared(['document' => [], 'payment' => self::DECLARED], $before, $label.' : à l\'import');

			$this->update($hash, fn(array $input) => $input, $label);

			$this->assertAccounts($expected, $hash, $label.' : modifiée');
			$this->assertDeclared(['document' => [], 'payment' => self::DECLARED], $before, $label.' : modifiée');

		}

	}

	/** Une vente sans facture se règle au cahier de caisse. */
	public function testSaleWithoutInvoice(): void {

		foreach(['modifiée puis réglée' => FALSE, 'réglée puis modifiée' => TRUE] as $label => $isSettledFirst) {

			$before = $this->measureBothMonths();

			$eSale = $this->createSaleWithItems([[120.00, 20.0]], withPayment: FALSE);
			\selling\Sale::model()->update($eSale, ['deliveredAt' => $this->getFinancialYear()['startDate']]);

			$this->import('sale', $this->getDocumentMonth());
			$hash = \selling\SaleLib::getById($eSale['id'])['accountingHash'];

			if($isSettledFirst) {
				$hashSettlement = $this->settleInRegister(\selling\SaleLib::getById($eSale['id']));
				$this->update($hash, fn(array $input) => $input, $label);
			} else {
				$this->update($hash, fn(array $input) => $input, $label);
				$hashSettlement = $this->settleInRegister(\selling\SaleLib::getById($eSale['id']));
			}

			$this->assertAccounts(['411' => 120.0, '7' => -100.0, '44588' => -20.0, '44571' => 0.0], $hash, $label.' : la vente');
			$this->assertAccounts(self::SETTLED, $hashSettlement, $label.' : le règlement');
			$this->assertDeclared(['document' => [], 'payment' => self::DECLARED], $before, $label);

		}

	}

	/** L'acquéreur d'une immobilisation doit son prix au 462, et son règlement se saisit depuis la banque : la TVA de la vente l'attend. */
	public function testAssetSold(): void {

		foreach([\account\AccountSetting::RECEIVABLES_ON_ASSET_DISPOSAL_CLASS, \account\AccountSetting::PRODUCT_ASSET_VALUE_CLASS] as $class) {
			$this->openAccount($class, 'Compte du décor '.$class);
		}

		foreach(['réglée puis modifiée' => TRUE, 'modifiée puis réglée' => FALSE] as $label => $isSettledFirst) {

			$before = $this->measureBothMonths();
			[$eAsset, $hash] = $this->sellAsset();

			$this->assertAccounts(['462' => 1200.0, '757' => -1000.0, '44588' => -200.0], $hash, $label.' : contrôle du décor, la TVA attend');

			$hashSettlement = $isSettledFirst ? $this->settleAsset($eAsset) : NULL;

			$this->update($hash, fn(array $input) => $input, $label);
			$this->assertAccounts(['462' => 1200.0, '757' => -1000.0, '44588' => -200.0, '44571' => 0.0], $hash, $label.' : la vente');

			$hashSettlement ??= $this->settleAsset($eAsset);

			$this->assertAccounts(['462' => -1200.0, '512' => 1200.0, '44588' => 200.0, '44571' => -200.0], $hashSettlement, $label.' : le règlement');
			$this->assertDeclared(['document' => [], 'payment' => array_map(fn(float $value) => $value * 10, self::DECLARED)], $before, $label);

		}

	}

	/** Un avoir rend la TVA à son remboursement, une fois. */
	public function testCreditNote(): void {

		foreach(['modifié puis remboursé' => FALSE, 'remboursé puis modifié' => TRUE] as $label => $isSettledFirst) {

			$before = $this->measureBothMonths();

			$eInvoice = $this->createInvoice($this->createSaleWithItems([[-120.00, 20.0]], withPayment: FALSE));
			\selling\Invoice::model()->update($eInvoice, ['date' => $this->getFinancialYear()['startDate']]);
			$hash = $this->importInvoice($eInvoice);

			if($isSettledFirst) {
				$hashSettlement = $this->refund($eInvoice);
				$this->update($hash, fn(array $input) => $input, $label);
			} else {
				$this->update($hash, fn(array $input) => $input, $label);
				$hashSettlement = $this->refund($eInvoice);
			}

			$this->assertAccounts(['411' => -120.0, '7' => 100.0, '44588' => 20.0, '44571' => 0.0], $hash, $label.' : l\'avoir');
			$this->assertAccounts(['411' => 120.0, '44588' => -20.0, '44571' => 20.0, '512' => -120.0], $hashSettlement, $label.' : le remboursement');
			$this->assertDeclared(['document' => [], 'payment' => array_map(fn(float $value) => -$value, self::DECLARED)], $before, $label);

		}

	}

	/** Une facture reçue dont l'émetteur dit la TVA exigible au paiement : un bien et une immobilisation attendent aussi. */
	public function testPurchaseDueOnPayment(): void {

		foreach([
			'bien' => [self::ACCOUNT_PURCHASE, Operation::VAT_STD_DEDUCTIBLE, '44566'],
			'immobilisation' => [self::ACCOUNT_ASSET, Operation::VAT_STD_DEDUCTIBLE, '44562'],
			'immobilisation, TVA du compte' => [self::ACCOUNT_ASSET, Operation::VAT_STD, '44562'],
		] as $label => [$account, $vatRule, $vatAccount]) {
			$this->checkPurchase($label, self::VAT_DUE_ON_PAYMENT, $account, fn(array $input) => $this->replaceTaxed($input, ['vatRule' => $vatRule]), [$account => 100.0, '44589' => 20.0, '4456' => 0.0], $vatAccount);
		}

	}

	/** Le bien partagé en deux lignes : la ligne ajoutée attend aussi, le règlement bascule toute la TVA de la facture. */
	public function testPurchaseSplit(): void {

		$this->checkPurchase(
			'bien partagé', self::VAT_DUE_ON_PAYMENT, self::ACCOUNT_PURCHASE,
			fn(array $input) => $this->splitTaxed($input, ['60', '12', '72'], ['40', '8', '48'], '606'),
			[self::ACCOUNT_PURCHASE => 60.0, '606' => 40.0, '44589' => 20.0, '4456' => 0.0], '44566'
		);

	}

	/** Une prestation dont la charge devient un bien dans l'écriture : son règlement lit toujours la facture. */
	public function testPurchaseServiceBecomesGood(): void {

		$this->checkPurchase(
			'prestation devenue un bien', [], self::ACCOUNT_SERVICE,
			fn(array $input) => $this->replaceAccount($input, self::ACCOUNT_SERVICE, self::ACCOUNT_PURCHASE),
			[self::ACCOUNT_PURCHASE => 100.0, '44589' => 20.0, '4456' => 0.0], '44566'
		);

	}

	/** Un bien sans mention se déduit à la facture : la modification ne le met pas en attente, son règlement ne bascule rien. */
	public function testPurchaseGoodStaysDeducted(): void {

		$before = $this->measureBothMonths();
		[$eInvoicing, $hash] = $this->importPurchase([], self::ACCOUNT_PURCHASE);

		$this->update($hash, fn(array $input) => $input, 'bien sans mention');
		$hashSettlement = $this->settlePurchase($eInvoicing, 'bank');

		$this->assertAccounts(['401' => -120.0, self::ACCOUNT_PURCHASE => 100.0, '44589' => 0.0, '44566' => 20.0], $hash, 'bien sans mention : la facture');
		$this->assertAccounts(['401' => 120.0, '44589' => 0.0, '44566' => 0.0], $hashSettlement, 'bien sans mention : le règlement');
		$this->assertDeclared(['document' => ['44566 à 20' => 20.0], 'payment' => []], $before, 'bien sans mention');

	}

	/**
	 * Une facture de 100,00 de bien à 20 % et de 100,00 de prestation à 10 %, sans mention : la prestation attend, le bien
	 * est déduit, et chacun garde son compte quand la charge change. Une ligne ajoutée suit sa nature.
	 */
	public function testPurchaseGoodAndService(): void {

		foreach([
			'immobilisation partagée' => [fn(array $input) => $this->splitTaxed($input, ['60', '12', '72'], ['40', '8', '48'], '606', '20'), ['44589' => 10.0, '4456' => 20.0], self::ACCOUNT_ASSET],
			'libellé' => [fn(array $input) => $input, ['44589' => 10.0, '44566' => 20.0], self::ACCOUNT_PURCHASE],
			'bien devenu une prestation' => [fn(array $input) => $this->replaceAccount($input, self::ACCOUNT_PURCHASE, self::ACCOUNT_SERVICE), ['44589' => 10.0, '44566' => 20.0], self::ACCOUNT_PURCHASE],
			'bien partagé' => [fn(array $input) => $this->splitTaxed($input, ['60', '12', '72'], ['40', '8', '48'], '606', '20'), ['44589' => 10.0, '44566' => 20.0], self::ACCOUNT_PURCHASE],
			'prestation partagée' => [fn(array $input) => $this->splitTaxed($input, ['60', '6', '66'], ['40', '4', '44'], '611', '10'), ['44589' => 10.0, '44566' => 20.0], self::ACCOUNT_PURCHASE],
		] as $label => [$change, $expected, $account]) {

			[, $hash] = $this->importPurchase([
				'priceExcludingVat' => 200.00,
				'vat' => 30.00,
				'vatByRate' => [['vatRate' => 20.0, 'amount' => 100.00, 'vat' => 20.00], ['vatRate' => 10.0, 'amount' => 100.00, 'vat' => 10.00]],
			], $account, 230.00, [10 => self::ACCOUNT_SERVICE]);

			$this->assertAccounts(['40' => -230.0, '44589' => 10.0, '4456' => 20.0], $hash, $label.' : contrôle du décor, la prestation seule attend');

			$this->update($hash, $change, $label);

			$this->assertAccounts(['40' => -230.0] + $expected, $hash, $label);

		}

	}

	/** « Sans TVA » enregistré, puis « Avec TVA » remis : le règlement lit toujours la facture. */
	public function testPurchaseVatRemovedThenBack(): void {

		$before = $this->measureBothMonths();
		[$eInvoicing, $hash] = $this->importPurchase(self::VAT_DUE_ON_PAYMENT, self::ACCOUNT_PURCHASE);

		$this->update($hash, fn(array $input) => $this->replaceTaxed($input, self::VAT_REMOVED, '100'), 'achat sans TVA');
		$this->assertAccounts(['401' => -100.0, self::ACCOUNT_PURCHASE => 100.0, '4458' => 0.0, '4456' => 0.0], $hash, 'achat sans TVA');

		$this->update($hash, fn(array $input) => $this->putVatBack($input, self::ACCOUNT_PURCHASE, '401', Operation::VAT_STD_DEDUCTIBLE), 'achat avec TVA');
		$hashSettlement = $this->settlePurchase($eInvoicing, 'bank');

		$this->assertAccounts(['401' => -120.0, self::ACCOUNT_PURCHASE => 100.0, '44589' => 20.0, '4456' => 0.0], $hash, 'achat avec TVA : la facture');
		$this->assertAccounts(['401' => 120.0, '44589' => -20.0, '44566' => 20.0], $hashSettlement, 'achat avec TVA : le règlement');
		$this->assertDeclared(['document' => [], 'payment' => ['44566 à 20' => 20.0]], $before, 'achat avec TVA');

	}

	/** Autoliquidée, la TVA est due et déduite dans la même écriture. Le fournisseur remplacé par la banque, l'achat est payé. */
	public function testPurchaseNoLongerWaiting(): void {

		foreach([
			'autoliquidé' => [fn(array $input) => $this->replaceTaxed($input, ['vatRule' => Operation::VAT_AUTO_LIQUIDATION, 'amountIncludingVAT' => '100'], '100'), ['401' => -100.0, '44589' => 0.0, '445662' => 20.0, '4452' => -20.0]],
			'payé' => [fn(array $input) => $this->replaceAccount($input, '401', '5121'), ['401' => 0.0, '5121' => -120.0, '44589' => 0.0, '44566' => 20.0]],
		] as $label => [$change, $expected]) {

			[, $hash] = $this->importPurchase(self::VAT_DUE_ON_PAYMENT, self::ACCOUNT_PURCHASE);

			$this->update($hash, $change, 'achat '.$label);
			$this->assertAccounts([self::ACCOUNT_PURCHASE => 100.0] + $expected, $hash, 'achat '.$label);

		}

	}

	/** Une facture de vente modifiée par `$change`, dans les deux ordres, en banque et au cahier. */
	private function checkInvoice(\Closure $change, array $expected, array $expectedSettlement = self::SETTLED, array $declared = ['document' => [], 'payment' => self::DECLARED], string $vatAccount = \account\AccountSetting::VAT_SELL_PENDING_CLASS): void {

		$this->flushImports();

		foreach(self::SETTLEMENTS as $label => [$place, $isSettledFirst]) {

			$before = $this->measureBothMonths();
			$eInvoice = $this->createInvoiceUnpaid();
			$hash = $this->importInvoice($eInvoice);

			if($isSettledFirst) {
				$hashSettlement = $this->settleInvoice($eInvoice, $place);
				$this->update($hash, $change, $label);
			} else {
				$this->update($hash, $change, $label);
				$hashSettlement = $this->settleInvoice($eInvoice, $place);
			}

			$this->assertAccounts($expected, $hash, $label.' : la facture');
			$this->assertVatAccounts([$vatAccount], $hash, $label);
			$this->assertAccounts($expectedSettlement, $hashSettlement, $label.' : le règlement');
			$this->assertDeclared($declared, $before, $label);

		}

	}

	/** Une facture reçue modifiée avant son règlement, en banque et au cahier, puis refusée une fois réglée. */
	private function checkPurchase(string $case, array $properties, string $account, \Closure $change, array $expected, string $vatAccount): void {

		$this->flushImports();

		foreach(['bank', 'register'] as $place) {

			$label = $case.', '.$place;
			$before = $this->measureBothMonths();
			[$eInvoicing, $hash] = $this->importPurchase($properties, $account);

			$this->update($hash, $change, $label);
			$hashSettlement = $this->settlePurchase($eInvoicing, $place);

			$this->assertAccounts(['40' => -120.0] + $expected, $hash, $label.' : la facture');
			$this->assertVatAccounts([\account\AccountSetting::VAT_BUY_PENDING_CLASS], $hash, $label);
			$this->assertAccounts(['40' => 120.0, '44589' => -20.0, $vatAccount => 20.0], $hashSettlement, $label.' : le règlement');
			$this->assertDeclared(['document' => [], 'payment' => [$vatAccount.' à 20' => 20.0]], $before, $label);

			$this->assertRefused($change($this->readUpdateForm($hash)), 'Operation::vatFlippedNotUpdatable', ['40' => -120.0] + $expected, $hash, $label.' : réglée');

		}

	}

	/** Sans la page, qui annule tout sur un refus : ce que le Lib a écrit avant de refuser se lirait ici. */
	private function assertRefused(array $input, string $fail, array $expected, string $hash, string $label): void {

		$fw = new \FailWatch();
		$cOperation = OperationLib::prepareOperations($this->getStructureFull(), $input, 'update', manualFrom: CashReceiptsBookLib::FROM_JOURNAL);

		$this->assertEquals([$fail], array_column($fw->get(), 1), $label.' : la modification est refusée');
		$this->assertTrue($cOperation->empty(), $label.' : aucune écriture n\'est rendue');
		$this->assertAccounts($expected, $hash, $label.' : l\'écriture n\'a pas bougé');

	}

	private function createInvoiceUnpaid(array $items = [[120.00, 20.0]]): \selling\Invoice {

		$eInvoice = $this->createInvoice($this->createSaleWithItems($items, withPayment: FALSE));
		\selling\Invoice::model()->update($eInvoice, ['date' => $this->getFinancialYear()['startDate']]);

		return $eInvoice;

	}

	private function importInvoice(\selling\Invoice $eInvoice): string {

		$this->import('invoice', $this->getDocumentMonth());

		return \selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'];

	}

	/**
	 * @param array<int, string> $accountByRate Le compte des lignes à ce taux, à la place de `$account`
	 * @return array{0: \invoicing\Invoicing, 1: string}
	 */
	private function importPurchase(array $properties, string $account, float $amount = 120.00, array $accountByRate = []): array {

		$this->openAccount($account, 'Compte du décor '.$account);

		$eInvoicing = $this->createInvoicingIn($amount, 20.0, $properties + ['date' => $this->getFinancialYear()['startDate']]);
		\invoicing\Line::model()->whereInvoicing($eInvoicing)->update(['accountNumber' => $account]);

		foreach($accountByRate as $vatRate => $accountRate) {
			\invoicing\Line::model()->whereInvoicing($eInvoicing)->whereVatRate($vatRate)->update(['accountNumber' => $accountRate]);
		}

		$this->import('invoicing', $this->getDocumentMonth(), \invoicing\Invoicing::IN);

		return [$eInvoicing, \invoicing\InvoicingLib::getById($eInvoicing['id'])['accountingHash']];

	}

	/**
	 * Une immobilisation vendue 1 000,00 et 200,00 de TVA depuis sa fiche.
	 *
	 * @return array{0: \asset\Asset, 1: string}
	 */
	private function sellAsset(): array {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Acquéreur '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$this->setAdminOnline();
		$eAsset = \asset\AssetFixtureTest::asset($this->getFinancialYear());

		\asset\AssetLib::disposeFromInput($eAsset, [
			'disposalReason' => \asset\Asset::SALE,
			'endedDate' => $this->getFinancialYear()['startDate'],
			'amountSold' => '1000',
			'vatRate' => '20',
			'thirdParty' => $eThirdParty['id'],
		], sale: TRUE);

		$eOperationProduct = OperationAsset::model()
			->select(['operation' => ['hash', 'accountLabel']])
			->whereAsset($eAsset)
			->whereMode(OperationAsset::DISPOSAL)
			->getCollection()
			->getColumnCollection('operation')
			->find(fn(Operation $eOperation) => str_starts_with($eOperation['accountLabel'], \account\AccountSetting::PRODUCT_ASSET_VALUE_CLASS), limit: 1);

		return [\asset\AssetLib::getById($eAsset['id']), $eOperationProduct['hash']];

	}

	private function settleAsset(\asset\Asset $eAsset): string {

		$this->forget();

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 1200.00, 'Virement de l\'acquéreur');
		$class = \account\AccountSetting::RECEIVABLES_ON_ASSET_DISPOSAL_CLASS;

		$input = [
			'journalCode' => JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_SELL)['id'],
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'paymentDate' => $eCashflow['date'],
			'date' => [$eCashflow['date']],
			'accountNumber' => [$class],
			'accountLabel' => [\account\AccountLabelLib::pad($class)],
			'description' => ['Virement de l\'acquéreur'],
			'document' => [''],
			'thirdParty' => [$eAsset['thirdParty']['id']],
			'type' => [Operation::CREDIT],
			'amount' => [1200.00],
			'vatRate' => ['0'],
			'vatValue' => ['0'],
			'asset' => [$eAsset['id']],
			'financialYear' => $this->getFinancialYear()['id'],
		];

		return \bank\CashflowLib::allocate($this->getStructureFull(), $eCashflow, $this->getFinancialYear(), $input, FALSE, $input)->first()['hash'];

	}

	private function settleInvoice(\selling\Invoice $eInvoice, string $place, float $amount = 120.00): string {

		if($place === 'register') {
			return $this->settleInRegister(\selling\InvoiceLib::getById($eInvoice['id']));
		}

		$this->forget();
		$ePayment = $this->addPaymentReconciled($eInvoice, $amount);
		$this->import('invoice', $this->getPaymentMonth());

		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

	}

	private function settleInRegister(\selling\Invoice|\selling\Sale $eDocument): string {

		$this->forget();
		$eCash = $this->createCashSelling($eDocument, $this->createPayment($eDocument, 120.00), 120.00, 20.0);
		$this->importCash();

		return $this->getCashForFec($eCash['id'])['accountingHash'];

	}

	private function refund(\selling\Invoice $eInvoice): string {

		$this->forget();
		$this->createPayment($eInvoice, -120.00, $this->getMethodTransfer());

		$ePayment = \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->first();

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 120.00, 'Remboursement du décor'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => $ePayment,
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => -120.00,
		]));

		$this->import('invoice', $this->getPaymentMonth());

		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

	}

	private function settlePurchase(\invoicing\Invoicing $eInvoicing, string $place): string {

		$this->forget();

		if($place === 'bank') {

			$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 120.00, 'Virement du décor'));
			$this->import('invoicing', $this->getPaymentMonth(), \invoicing\Invoicing::IN);

		} else {

			$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 120.00, new \bank\Cashflow(), ['method' => $this->getMethod(), 'methodName' => $this->getMethod()['name']]);
			$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

			$this->setAdminOnline();
			\cash\SuggestionLib::import($eRegister, \cash\Cash::INVOICING, $ePayment['id']);
			\cash\CashLib::validateUntilDate($eRegister, \Clock::date());
			$this->importCash();

		}

		return \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

	}

	/** Le geste au livre-journal : le formulaire rendu, `$change` sur ses champs, un libellé neuf, puis l'envoi. */
	private function update(string $hash, \Closure $change, string $label): void {

		$input = $change($this->readUpdateForm($hash));
		$input['description'] = array_map(fn() => 'Libellé corrigé', $input['description']);

		$thrown = $this->replayPage('journal/operation', 'doUpdate', 'POST', \user\ConnectionLib::getOnline(), $input + ['structure' => (string)$this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, $label.' : la modification est enregistrée, '.$this->describeThrown($thrown));
		$this->assertTrue(in_array('Libellé corrigé', Operation::model()->whereHash($hash)->getColumn('description'), TRUE), $label.' : le libellé est changé');

	}

	/** Les champs que le navigateur envoie, dans leur forme de `$_POST`. */
	private function readUpdateForm(string $hash): array {

		$this->setAdminOnline();

		$input = ['id' => (string)OperationLib::getByHash($hash)->first()['id'], 'structure' => (string)$this->eStructure['id']];
		$thrown = $this->replayPage('journal/operation', 'update', 'GET', \user\ConnectionLib::getOnline(), $input);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le formulaire s\'ouvre, '.$this->describeThrown($thrown)) === FALSE) {
			throw new \Exception('Formulaire refusé');
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$view = $this->getView('journal/operation', 'update');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		// Le formulaire lit la structure dans la requête, que le rejeu a déjà rendue
		$getInitial = $_GET;
		$_GET = $input;

		try {
			$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			$_GET = $getInitial;
		}

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$panel->dialogOpen.$panel->body.$panel->footer.$panel->dialogClose.'</body>', LIBXML_NOERROR);
		$fields = [];

		foreach($document->querySelectorAll('input[name], select[name], textarea[name]') as $node) {

			if(
				$node->hasAttribute('disabled') or
				(in_array($node->getAttribute('type'), ['checkbox', 'radio'], TRUE) and $node->hasAttribute('checked') === FALSE)
			) {
				continue;
			}

			$value = match($node->localName) {
				'select' => ($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value') ?? '',
				'textarea' => $node->textContent,
				default => $node->getAttribute('value') ?? ''
			};

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value);

		}

		parse_str(implode('&', $fields), $values);

		return $values;

	}

	private function replaceAccount(array $input, string $from, string $to): array {

		$this->openAccount($to, 'Compte du décor '.$to);

		foreach($input['accountNumber'] as $index => $accountNumber) {

			if(str_starts_with($accountNumber, $from)) {
				$input['accountNumber'][$index] = $to;
				$input['accountLabel'][$index] = \account\AccountLabelLib::pad($to);
			}

		}

		return $input;

	}

	/** Les champs de la ligne qui porte la TVA, et `$total` au compte du client en face. */
	private function replaceTaxed(array $input, array $values, ?string $total = NULL): array {

		$taxed = $this->getTaxedIndex($input);

		foreach($values as $property => $value) {
			$input[$property][$taxed] = $value;
		}

		if($total !== NULL) {

			foreach(array_diff(array_keys($input['amount']), [$taxed]) as $index) {
				$input['amount'][$index] = $total;
				$input['amountIncludingVAT'][$index] = $total;
			}

		}

		return $input;

	}

	/** « Avec TVA » sur la ligne du compte `$class`, 100,00 et 20,00 de TVA, et 120,00 au compte du tiers. */
	private function putVatBack(array $input, string $class, string $classThirdParty, string $vatRule): array {

		foreach([
			[$class, ['vatRule' => $vatRule, 'vatRate' => '20', 'vatValue' => '20', 'amountIncludingVAT' => '120']],
			[$classThirdParty, ['amount' => '120', 'amountIncludingVAT' => '120']],
		] as [$account, $values]) {

			foreach($values as $property => $value) {
				$input[$property][$this->getAccountIndex($input, $account)] = $value;
			}

		}

		return $input;

	}

	/**
	 * La ligne qui porte la TVA, partagée avec une ligne neuve sur un autre compte.
	 *
	 * @param array{0: string, 1: string, 2: string} $kept Le HT, la TVA et le TTC que la ligne garde
	 * @param array{0: string, 1: string, 2: string} $added Ceux de la ligne ajoutée
	 */
	private function splitTaxed(array $input, array $kept, array $added, string $account, ?string $vatRate = NULL): array {

		$this->openAccount($account, 'Compte du décor '.$account);

		$taxed = $this->getTaxedIndex($input, $vatRate);
		$properties = ['amount', 'vatValue', 'amountIncludingVAT'];

		$input = $this->addLine($input, $taxed, ['accountNumber' => $account, 'accountLabel' => \account\AccountLabelLib::pad($account)] + array_combine($properties, $added));

		foreach(array_combine($properties, $kept) as $property => $value) {
			$input[$property][$taxed] = $value;
		}

		return $input;

	}

	/** Une ligne neuve, avec les champs de la ligne `$index` que `$values` ne remplace pas. */
	private function addLine(array $input, int $index, array $values): array {

		$new = max(array_keys($input['amount'])) + 1;

		foreach($input as $property => $lines) {
			if(is_array($lines) and array_key_exists($index, $lines)) {
				$input[$property][$new] = $values[$property] ?? $lines[$index];
			}
		}

		// Le formulaire ne pose l'identifiant que sur une ligne déjà écrite
		unset($input['id'][$new]);

		return $input;

	}

	private function getAccountIndex(array $input, string $class): int {
		return array_find_key($input['accountNumber'], fn(string $accountNumber) => str_starts_with($accountNumber, $class));
	}

	private function getTaxedIndex(array $input, ?string $vatRate = NULL): int {

		foreach($input['vatValue'] as $index => $vatValue) {
			if((float)$vatValue !== 0.0 and ($vatRate === NULL or (float)$input['vatRate'][$index] === (float)$vatRate)) {
				return $index;
			}
		}

		throw new \Exception('Aucune ligne du formulaire ne porte de TVA');

	}

	/** Le solde, débit moins crédit, des seules classes de `$expected`. */
	private function assertAccounts(array $expected, string $hash, string $label): void {

		$aggregated = $this->aggregateOperations($hash);
		$amounts = [];

		foreach(array_keys($expected) as $class) {
			$amounts[$class] = $this->sumFromClass($aggregated, (string)$class);
		}

		$this->assertEquals($expected, $amounts, $label);

	}

	/** Le compte de TVA que désignent les lignes de produit ou de charge, que la déclaration lit. */
	private function assertVatAccounts(array $expected, string $hash, string $label): void {
		$this->assertEquals($expected, array_values(array_unique(Operation::model()->whereHash($hash)->whereVatAccountNumber('!=', NULL)->getColumn('vatAccountNumber'))), $label.' : le compte de TVA de la ligne');
	}

	/** Ce que la scène ajoute à la déclaration du mois de la pièce et à celle du mois du règlement. */
	private function assertDeclared(array $expected, array $before, string $label): void {

		$declared = [];

		foreach($this->measureBothMonths() as $month => $amounts) {

			$moved = array_map(fn(string $key) => round($amounts[$key] - ($before[$month][$key] ?? 0.0), 2), array_combine(array_keys($amounts), array_keys($amounts)));
			$declared[$month] = array_filter($moved, fn(float $amount) => $amount !== 0.0);
			ksort($declared[$month]);

		}

		$this->assertEquals($expected, $declared, $label.' : la déclaration des deux mois');

	}

	private function measureBothMonths(): array {
		return ['document' => $this->measure($this->getDocumentMonth()), 'payment' => $this->measure($this->getPaymentMonth())];
	}

	private function measure(string $month): array {

		$context = \vat\VatLib::getContext($this->getStructureAccounting(), $this->getFinancialYear(), \vat\VatLib::getSearchForPeriod($month, date('Y-m-t', strtotime($month))), 2);
		$amounts = [];

		foreach($context['sales'] as $vatRate => $sale) {
			$amounts['base '.$vatRate] = $sale['amount'];
			$amounts['taxe '.$vatRate] = $sale['tax'];
		}

		foreach($context['taxes'] as $account => $taxes) {
			foreach($taxes as $vatRate => $tax) {
				$amounts[$account.' à '.$vatRate] = $tax['amount'];
			}
		}

		return $amounts;

	}

	/** Ce que la structure de référence a en attente d'import, entré avant la première lecture : il compterait comme la scène. */
	private function flushImports(): void {

		foreach([$this->getDocumentMonth(), $this->getPaymentMonth()] as $month) {
			$this->import('invoice', $month);
			$this->import('invoicing', $month, \invoicing\Invoicing::IN);
		}

		$this->import('sale', $this->getDocumentMonth());
		$this->importCash();
		$this->forget();

	}

	/** Le processus garde d'un import à l'autre les pièces des ventes et le plan de comptes, qu'une requête relit. */
	private function forget(): void {

		foreach(['ccAccrualBySaleByStructure', 'advanceByStructure'] as $property) {
			new \ReflectionProperty(\preaccounting\FecLib::class, $property)->setValue(NULL, []);
		}

		\account\AccountLib::emptyCache($this->eStructure, $this->getFinancialYear());

	}

	private function getDocumentMonth(): string {
		return substr($this->getFinancialYear()['startDate'], 0, 7).'-01';
	}

	private function getPaymentMonth(): string {
		return substr(\Clock::date(), 0, 7).'-01';
	}

	private function import(string $type, string $from, string $direction = \invoicing\Invoicing::OUT): void {

		$this->setAdminOnline();
		\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, $from, $this->getRegister(), $direction);

	}

}
?>
