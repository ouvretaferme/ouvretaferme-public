<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le décor d'une vente sans facture déjà en comptabilité : livrée en novembre 2026, 120,00 € à 20 %, importée par
 * `ImportLib::do()` dans l'exercice 2026 de F1 tenu à l'engagement, puis changée par les gestes du produit. Le jour est
 * le 20 décembre 2026, son mois est échu.
 */
abstract class SaleAccountedFixtureTest extends FecFixtureTest {

	use \structure\PageReplayFixture;

	protected const ITEMS = [[120.00, 20.0]];

	protected const DATE = '2026-11-28';

	public function setUp(): void {

		parent::setUp();

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);
		$this->setVatChargeability(\structure\Configuration::CASH);

	}

	public function tearDown(): void {

		parent::tearDown();

		// L'exigibilité et le rôle posés par un cas restent en mémoire après le rollback
		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\MemberLib::clearCache();

	}

	/** Une vente livrée sans règlement, importée avec son mois. */
	protected function createSaleImported(array $items = self::ITEMS, array $properties = []): \selling\Sale {

		$eSale = $this->createSaleDelivered($items, $properties);

		$this->importSales();

		$eSale = $this->readSale($eSale);

		$this->assertDiffer(NULL, $eSale['accountingHash'], 'le décor importe la vente');

		return $eSale;

	}

	protected function createSaleDelivered(array $items = self::ITEMS, array $properties = []): \selling\Sale {
		return $this->createSaleWithItems($items, $properties + ['deliveredAt' => self::DATE], withPayment: FALSE);
	}

	protected function importSales(string $month = '2026-11-01', string $type = 'sale'): void {

		$this->setAdminOnline();

		$fw = new \FailWatch();

		ImportLib::do($this->getStructureAccounting(), $type, $month, $this->getRegister());

		$this->assertTrue($fw->ok(), 'l\'import passe ('.implode(', ', array_column($fw->get(), 1)).')');

	}

	protected function readSale(\selling\Sale $eSale): \selling\Sale {
		return \selling\SaleLib::getById($eSale['id']);
	}

	/** Un règlement par virement sur la vente, rapproché d'un mouvement du jour et importé avec son mois. */
	protected function createSettlementImported(\selling\Sale $eSale, float $amount, string $month = '2026-12-01'): \payment\Payment {

		$eCashflow = $this->createCashflowOnBankAccount($amount > 0 ? \bank\Cashflow::CREDIT : \bank\Cashflow::DEBIT, $amount, 'Virement du décor');
		$ePayment = $this->createSettlementReconciled($eSale, $amount, $eCashflow);

		$this->importSales($month);

		$ePayment = \payment\PaymentLib::getById($ePayment['id']);

		$this->assertDiffer(NULL, $ePayment['accountingHash'], 'le décor importe le règlement');

		return $ePayment;

	}

	/** Un règlement par virement sur la vente, rapproché de cette opération bancaire. */
	protected function createSettlementReconciled(\selling\Sale $eSale, float $amount, \bank\Cashflow $eCashflow): \payment\Payment {

		$ePayment = $this->createPayment($this->readSale($eSale), $amount, $this->getMethodTransfer());

		// Sans build() : le cas veut ce rapprochement-là, que le formulaire écrit à l'identique
		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => \bank\CashflowLib::getById($eCashflow['id']),
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\PaymentTransactionLib::getAll($eSale, \payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->find(fn($e) => $e->is($ePayment), limit: 1),
			'sale' => $this->readSale($eSale),
			'amount' => $amount,
		]));

		return $ePayment;

	}

	/** Un règlement en espèces sur la vente, au cahier de caisse et importé avec son mois. */
	protected function createCashImported(\selling\Sale $eSale, float $amount): \cash\Cash {

		$eCash = $this->createCashSelling($eSale, $this->createPayment($this->readSale($eSale), $amount), $amount, 20.0);

		$this->importCash();

		$eCash = \cash\CashLib::getById($eCash['id']);

		$this->assertDiffer(NULL, $eCash['accountingHash'], 'le décor importe la ligne du cahier');

		return $eCash;

	}

	protected function reopen(\selling\Sale $eSale): \selling\Sale {
		return $this->setStatus($eSale, \selling\Sale::CONFIRMED);
	}

	protected function setStatus(\selling\Sale $eSale, string $status): \selling\Sale {

		$fw = new \FailWatch();

		\selling\SaleLib::updatePreparationStatusCollection(new \Collection([$this->readSale($eSale)]), $status);

		$this->assertTrue($fw->ok(), 'la vente change d\'état ('.implode(', ', array_column($fw->get(), 1)).')');

		return $this->readSale($eSale);

	}

	/** La vente rouverte, ses articles remplacés, puis livrée de nouveau. */
	protected function replaceItems(\selling\Sale $eSale, array $items): \selling\Sale {

		$eSale = $this->reopen($eSale);

		\selling\ItemLib::deleteCollection($eSale, \selling\ItemLib::getBySale($eSale));
		$this->createItems($this->readSale($eSale), $items);

		return $this->setStatus($eSale, \selling\Sale::DELIVERED);

	}

	/** La vente rouverte, sa date changée, puis livrée de nouveau. */
	protected function moveSale(\selling\Sale $eSale, string $date): \selling\Sale {

		$eSale = $this->reopen($eSale);
		$eSale['deliveredAt'] = $date;

		\selling\SaleLib::update($eSale, ['deliveredAt']);

		return $this->setStatus($eSale, \selling\Sale::DELIVERED);

	}

	/** Un second client de la structure, avec le tiers que l'import lui aurait donné. */
	protected function transferSale(\selling\Sale $eSale): \selling\Sale {

		$fw = new \FailWatch();

		\selling\SaleLib::updateCustomerLocked($this->readSale($eSale), $this->createCustomerWithThirdParty());

		$this->assertTrue($fw->ok(), 'la vente change de client ('.implode(', ', array_column($fw->get(), 1)).')');

		return $this->readSale($eSale);

	}

	/** Les écritures jusqu'à celle-ci reçoivent leur numéro, par le verrouillage du livre journal. */
	protected function validateEntry(string $hash): void {
		\journal\OperationLib::lockUntil(\journal\OperationLib::getByHash($hash)->last());
	}

	/** Une déclaration de TVA du mois de `$from`, déposée : elle rattache les lignes de taxe que le mois collecte. */
	protected function declareVat(string $from, string $to, string $declaredAt): void {

		$this->setClock($declaredAt);
		$this->setAdminOnline();

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($to, \financialYear\FinancialYearLib::getAll());

		// Sans build() : le cas ne regarde que les lignes que le dépôt rattache
		$eDeclaration = new \vat\Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => $declaredAt,
			'status' => \vat\Declaration::DRAFT,
			'cerfa' => \vat\Declaration::CA3,
			'cerfaYear' => (int)substr($to, 0, 4),
			'financialYear' => $eFinancialYear,
			'data' => [],
			'collectedData' => \vat\DeclarationPurchaseLib::getCollectedTaken($this->eStructure, $eFinancialYear, \vat\VatLib::getSearchForPeriod($from, $to)),
		]);

		\vat\DeclarationLib::create($eDeclaration);
		\vat\DeclarationLib::declare($eDeclaration);

	}

	/** L'exercice clos, sans les écritures de sa clôture : la suppression d'une écriture ne lit que son état. */
	protected function closeFinancialYear(): void {

		\financialYear\FinancialYear::model()
			->whereId($this->getFinancialYear())
			->update(['status' => \financialYear\FinancialYear::CLOSE]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Un avoir du montant donné sur la vente, livré le jour même, par le geste de `selling/sale:doCreditNote`. */
	protected function createCreditNote(\selling\Sale $eSale, float $amount, string $accountNumber = self::ACCOUNT_SALE): \selling\Sale {

		$eSale = $this->readSale($eSale);
		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);

		$eItem = $eSale['cItem']->first();
		$input = ['deliveredAt' => \Clock::date(), 'preparationStatus' => \selling\Sale::DELIVERED];

		$values = [
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => $amount,
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		];

		foreach($values as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCreditNote = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCreditNote);

		$this->assertTrue($fw->ok(), 'le décor crée l\'avoir ('.json_encode($fw->get()).')');

		$this->createAccountOfCreditNote($eSaleCreditNote, $accountNumber);

		return $this->readSale($eSaleCreditNote);

	}

	/** Un avoir de 30,00 € livré et importé en novembre, sur une vente que personne n'a changée. */
	protected function createCreditNoteImported(): \selling\Sale {

		$eSale = $this->createSaleImported();

		$this->setClock('2026-11-29 10:00:00');
		$eSaleCreditNote = $this->createCreditNote($eSale, 30.00);
		$this->setClock('2026-12-20 10:00:00');

		$this->importSales();
		$eSaleCreditNote = $this->readSale($eSaleCreditNote);

		$this->assertTrue($eSaleCreditNote->isCreditNote() and $eSaleCreditNote['accountingHash'] !== NULL, 'le décor importe l\'avoir');

		return $eSaleCreditNote;

	}

	/** Le compte sur les articles de l'avoir, comme depuis l'écran de précomptabilité (`createItems()`). */
	private function createAccountOfCreditNote(\selling\Sale $eSaleCreditNote, string $accountNumber): void {

		foreach(\selling\ItemLib::getBySale($eSaleCreditNote) as $eItem) {
			$eItem['sale'] = $eSaleCreditNote;
			$eItem['accountNumber'] = $accountNumber;
			\selling\ItemLib::update($eItem, ['accountNumber']);
		}

	}

	/** La vente vendue dans une boutique, à sa livraison du jour de la vente. */
	protected function putInShop(\selling\Sale $eSale, \shop\Shop $eShop, \shop\Date $eDate = new \shop\Date()): void {

		// Sans Lib : une vente livrée ne s'associe plus à une boutique, et le cas ne lit que ce qu'elle y montre
		\selling\Sale::model()->update($eSale, ['shop' => $eShop, 'shopDate' => $eDate, 'shopShared' => $eShop['shared']]);

	}

	protected function isDeleted(\selling\Sale $eSale): bool {
		return \selling\Sale::model()->whereId($eSale['id'])->exists() === FALSE;
	}

	protected function getAuthor(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get();

	}

	/** Le texte d'un écran ou d'un message, espaces insécables comprises comme des espaces. */
	protected function getText(string $html): string {
		return trim(preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', html_entity_decode(strip_tags(str_replace('</div>', '</div> ', $html)), ENT_QUOTES | ENT_HTML5))));
	}

	/** Le message d'un refus, tel que la personne le lit. */
	protected function getFailText(\FailWatch $fw): string {

		return $fw->ok() ? 'aucun refus' : $this->getText((string)last($fw->format())[1]);

	}

	/** Une action de `/vente/{id}` ou d'un lot, jouée par l'administrateur du décor sauf à donner la personne : le refus qu'elle affiche, ou l'action. */
	protected function playPage(string $path, array $input, \user\User $eUser = new \user\User()): string {

		$fw = new \FailWatch();

		$thrown = $this->replayPage($path, NULL, 'POST', $eUser->empty() ? $this->getAuthor() : $eUser, $input);

		return ($thrown instanceof \FailAction) ? $this->getFailText($fw) : new \ReflectionClass($thrown)->getShortName();

	}

	/** Ce que la page de la vente prépare : la vente en `e`, ses articles en `cItem`, son écart en `accountingGap`. */
	protected function openSale(\selling\Sale $eSale, \user\User $eUser = new \user\User()): \stdClass {

		$data = new \stdClass();

		$thrown = $this->replayPage('/vente/'.$eSale['id'], NULL, 'GET', $eUser->empty() ? $this->getAuthor() : $eUser, [], data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page de la vente s\'ouvre : '.$this->describeThrown($thrown));

		return $data;

	}

	/** Le texte et le balisage des encarts de la page de la vente. */
	protected function getCallouts(\selling\Sale $eSale, \user\User $eUser = new \user\User()): array {

		$data = $this->openSale($eSale, $eUser);

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser->empty() ? $this->getAuthor() : $eUser);
		\structure\MemberLib::clearCache();

		$html = new \selling\ItemUi()->getBySale($data->e, $data->cItem, accountingGap: $data->accountingGap);

		\user\ConnectionLib::setOnline($eUserInitial);
		\structure\MemberLib::clearCache();

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

		$callouts = [];

		foreach(new \DOMXPath($document)->query('//div[contains(concat(" ", @class, " "), " util-block-info ")]') as $node) {
			$callouts[] = ['text' => $this->getText($document->saveHTML($node)), 'html' => $document->saveHTML($node)];
		}

		return $callouts;

	}

	/** Ce que lit la personne qui tient la structure. */
	protected function asAuthor(\Closure $read): mixed {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getAuthor());
		\structure\MemberLib::clearCache();

		$value = $read();

		\user\ConnectionLib::setOnline($eUserInitial);
		\structure\MemberLib::clearCache();

		return $value;

	}

	/** Un membre de la structure au rôle posé tel quel, qui lit les ventes. */
	protected function createMember(string $accounting): \user\User {

		$eUser = new \user\User([
			'firstName' => 'Vente',
			'lastName' => 'Décor',
			'email' => 'sale-gap-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => FALSE,
			'roleProducer' => TRUE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le domaine réservé et uniqid() assurent ce que build() vérifierait de l'adresse
		\user\UserLib::create($eUser);

		$eRole = new \structure\Role([
			'structure' => $this->eStructure,
			'name' => 'zz'.substr(uniqid(), -12),
			'fqn' => NULL,
			'admin' => FALSE,
			'selling' => TRUE,
			'accounting' => $accounting,
		]);

		// Hors build() : le décor veut exactement ces droits, que le formulaire des rôles ne pose pas un par un
		\structure\Role::model()->insert($eRole);

		// Hors build(), comme le pose InviteLib::accept()
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructure,
			'role' => $eRole,
			'status' => \structure\Member::IN
		]));

		return \user\UserLib::getById($eUser['id']);

	}

	/** La comptabilité de la structure tenue par une seule personne. */
	protected function keepOneManager(): void {

		$cMember = \structure\MemberLib::getAccountingManagersByStructure($this->eStructure);

		if($this->assertDecorPresent($cMember->notEmpty(), 'une personne qui tient la comptabilité de F1') === FALSE) {
			return;
		}

		\structure\Member::model()
			->whereStructure($this->eStructure)
			->whereId('IN', $cMember)
			->whereId('!=', $cMember->first())
			->update(['status' => \structure\Member::OUT]);

	}

}
?>
