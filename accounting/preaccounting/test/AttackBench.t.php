<?php
namespace preaccounting;

require_once __DIR__.'/../../../base/structure/test/AttackBenchFixture.php';
require_once __DIR__.'/../../../base/structure/test/AttackBenchSecondFixture.php';

/**
 * Le banc d'attaque de la précomptabilité (`structure\AttackBenchFixture`, qui dit ce que le banc joue et juge) :
 * chaque route d'écriture ou de lecture de `preaccounting` qui désigne un élément, contre un élément de F1 joué par
 * l'administrateur de F2 et par un lecteur qui n'est pas membre de F1.
 *
 * Les pages du paquet rejouent aussi des gestes sur le règlement, la vente et le client, qui vivent dans la base
 * commune : leur `canWrite()` les juge sur leur propre structure, et la page borne l'élément à la structure ouverte.
 *
 * Lancement : dev/test package=preaccounting file=AttackBench
 */
class AttackBenchTest extends \bank\BankFixtureTest {

	use \structure\AttackBenchFixture;
	use \structure\AttackBenchSecondFixture;

	const PAGES = ['accounting/preaccounting/page'];

	const MODULES = [
		Suggestion::class,
		\payment\Payment::class,
		\selling\Customer::class,
		\selling\Sale::class,
	];

	const UNCOVERED = [];

	const ELEMENTS = [];

	const INPUTS = [
		'preaccounting/bank:doDecline' => ['from' => 'month', 'declined' => 1],
		'preaccounting/bank:doTryAccount' => ['from' => 'month', 'accountNumber' => '616'],
		'preaccounting/bank:doChooseAccounts' => ['from' => 'month', 'cashflows' => 'elementList', 'importAccountNumber' => 'accountByLine', 'importVatRate' => 'vatRateByLine'],
		'preaccounting/purchase:doAcceptAccount' => ['from' => 'month'],
		'preaccounting/purchase:doChooseAccount' => ['from' => 'month', 'accountNumber' => '601'],
		'preaccounting/purchase:doChooseAccounts' => ['from' => 'month', 'accountNumber' => 'accountByLine'],
		'preaccounting/purchase:doAcceptAllAccounts' => ['from' => 'month'],
		'preaccounting/purchase:doChooseSet' => ['from' => 'month', 'lines' => 'elementList', 'accountNumber' => '601'],
		'preaccounting/purchase:doLeaveSet' => ['from' => 'month', 'lines' => 'elementList'],
		'preaccounting/purchase:doShareLine' => ['from' => 'month'],
		'preaccounting/sale:doUpdateAccount' => ['from' => 'month', 'lines' => 'coupleKeys', 'privateAccountNumber' => '706'],
		'preaccounting/sale:doChooseAccount' => ['from' => 'month', 'row' => 'coupleKey', 'lines' => 'coupleKeys', 'privateAccountNumber' => '706'],
		'preaccounting/sale:doChooseAccounts' => ['from' => 'month', 'privateAccountNumber' => 'accountByCoupleKey'],
		'preaccounting/sale:doUpdateCashAccount' => ['from' => 'month', 'ids' => ['Article du banc'], 'privateAccountNumber' => '706'],
		'preaccounting/sale:doUpdateWalletAccount' => ['accountNumber' => '758'],
		'preaccounting/sale:doImport' => ['from' => 'day', 'type' => 'cash'],
		'preaccounting/sale:doIgnoreAccountingAll' => ['month' => 'monthPrevious'],
		'preaccounting/index:index' => ['tab' => 'export'],
		'preaccounting/reconciliate:index' => ['origin' => 'cash'],
		'preaccounting/sale:/@/import/ventes' => ['from' => 'month', 'type' => 'cash'],
		'preaccounting/sale:updateAccounts' => ['from' => 'month', 'ids' => 'coupleKeys'],
		'preaccounting/sale:updateCashAccounts' => ['from' => 'month', 'ids' => ['Article du banc']],
		'preaccounting/bank:doImport' => ['from' => 'month'],
		'preaccounting/purchase:doImport' => ['from' => 'month'],
		'preaccounting/sale:doImportMonth' => ['month' => 'monthKey'],
		'preaccounting/import:doSaveAccounts' => ['month' => 'monthKey', 'importAccountNumber' => 'accountByLine'],
		'preaccounting/task:doReconciliate' => ['from' => 'monthPreviousStart', 'type' => 'sale', 'ignore' => 'ignoreByPayment'],
		'preaccounting/task:doPay' => ['from' => 'monthPreviousStart', 'ignore' => 'ignoreBySale'],
		'preaccounting/task:accounts' => ['from' => 'month', 'type' => 'cash'],
		'preaccounting/task:walletAccounts' => ['from' => 'month'],
		'preaccounting/task:purchases' => ['from' => 'month'],
		'preaccounting/task:payments' => ['from' => 'month', 'type' => 'invoice'],
		'preaccounting/task:sales' => ['from' => 'month'],
		'preaccounting/task:blocked' => ['from' => 'month'],
		'preaccounting/task:bank' => ['from' => 'month'],
	];

	/**
	 * Les routes `->post()` rejouées, route => [élément, champ qui le désigne]. Une ligne d'achat se désigne par
	 * `line`, ou par la liste `lines` que `getInput()` remplit de l'élément de la route ; un rang de vente par la clé
	 * de son article (`item-<id>`, `ResumeLib::getCoupleKey()`), posée de même. Les imports de la banque, des achats et
	 * des ventes se jouent sur le mois du test de la structure postée (`INPUTS`).
	 */
	const POSTS = [
		'preaccounting/bank:doDecline' => ['cashflowListed', 'id'],
		'preaccounting/bank:doTryAccount' => ['cashflowReady', 'id'],
		'preaccounting/bank:doChooseAccounts' => ['cashflowUnproposed', 'importAccountNumber'],
		'preaccounting/import:doSaveAccounts' => ['cashflowReady', 'importAccountNumber'],
		'preaccounting/purchase:doAcceptAccount' => ['purchaseLine', 'line'],
		'preaccounting/purchase:doChooseAccount' => ['purchaseLine', 'line'],
		'preaccounting/purchase:doChooseAccounts' => ['purchaseLine', 'accountNumber'],
		'preaccounting/purchase:doAcceptAllAccounts' => ['purchaseLine', 'line'],
		'preaccounting/purchase:doChooseSet' => ['purchaseLine', 'lines'],
		'preaccounting/purchase:doLeaveSet' => ['purchaseLine', 'lines'],
		'preaccounting/purchase:doShareLine' => ['purchaseLine', 'line'],
		'preaccounting/sale:doUpdateAccount' => ['saleItemMissing', 'lines'],
		'preaccounting/sale:doChooseAccount' => ['saleItemMissing', 'lines'],
		'preaccounting/sale:doChooseAccounts' => ['saleItemMissing', 'privateAccountNumber'],
		'preaccounting/sale:doUpdateCashAccount' => [\cash\Register::class, 'register'],
		'preaccounting/sale:doUpdateWalletAccount' => [\payment\Wallet::class, 'id'],
		'preaccounting/sale:doImport' => [\cash\Register::class, 'register'],
		'preaccounting/sale:doIgnoreAccountingAll' => ['paymentPrevious', 'payment'],
		'preaccounting/task:doReconciliate' => ['paymentPrevious', 'ignore'],
		'preaccounting/task:doPay' => ['salePrevious', 'ignore'],
		'preaccounting/suggestion:doReconciliateCollection' => [Suggestion::class, 'ids'],
		'preaccounting/suggestion:doAllocateCollection' => ['proofSuggestion', 'proofs[]'],
		'preaccounting/suggestion:doIgnoreCollection' => [Suggestion::class, 'ids'],
		'preaccounting/bank:doImport' => [\structure\Structure::class, 'structure'],
		'preaccounting/purchase:doImport' => [\structure\Structure::class, 'structure'],
		'preaccounting/sale:doImportMonth' => [\structure\Structure::class, 'structure'],
		'preaccounting/sale:doImportAll' => [\structure\Structure::class, 'structure'],
	];

	const ATTACK_A_ONLY = [
		'preaccounting/purchase:doAcceptAccount' => 'F2 tient un livre des recettes, que la route ferme avant de lire la ligne (`isCashReceipts()`) : sous B, l\'attaque (b) ne lit jamais l\'élément',
		'preaccounting/purchase:doChooseAccount' => 'F2 tient un livre des recettes, que la route ferme avant de lire la ligne (`isCashReceipts()`) : sous B, l\'attaque (b) ne lit jamais l\'élément',
		'preaccounting/purchase:doChooseAccounts' => 'F2 tient un livre des recettes, que la route ferme avant de lire la ligne (`isCashReceipts()`) : sous B, l\'attaque (b) ne lit jamais l\'élément',
		'preaccounting/purchase:doAcceptAllAccounts' => 'Accepte les propositions du mois entier de la structure postée, sans élément désigné : sous B, ce sont celles de B',
		'preaccounting/bank:doImport' => 'Importe le mois de la banque de la structure postée, sans élément désigné, que l\'action borne (canManageAccounting) : sous B, c\'est celui de B',
		'preaccounting/purchase:doImport' => 'Importe le mois des achats de la structure postée, sans élément désigné, que l\'action borne (canManageAccounting) : sous B, c\'est celui de B',
		'preaccounting/sale:doImportMonth' => 'Importe le mois des ventes de la structure postée, sans élément désigné, que la garde du constructeur borne (canManageAccounting) : sous B, c\'est celui de B',
		'preaccounting/sale:doImportAll' => 'Importe tous les mois prêts de la structure postée, sans élément désigné, que la garde du constructeur borne (canManageAccounting) : sous B, ce sont ceux de B',
		'preaccounting/sale:doIgnoreAccountingAll' => 'Écarte les règlements et les ventes en attente du mois de la structure postée, sans élément désigné : sous B, ce sont ceux de B',
		'preaccounting/index:index' => 'F2 tient un livre des recettes, que la route renvoie à la synthèse des ventes avant de lire le client (`isCashReceipts()`) : sous B, l\'attaque (b) ne lit jamais l\'élément. Les deux gardes du client de cette route (validateProperty(\'structure\'), sous l\'onglet des règlements et sous celui de l\'export) ne sont donc jugées par aucune attaque, (a) et (c) s\'arrêtant à la garde du constructeur, et le banc ne posant que l\'onglet de l\'export ; celle de l\'export de la route index:fec l\'est',
		'preaccounting/bank:/@/import/banque' => 'la page ne désigne que la structure postée, les opérations bancaires d\'un mois de l\'exercice ouvert de la structure, bornées par la garde du constructeur (canObserveAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/import:/@/import/importer' => 'la page ne désigne que la structure postée, le mois à importer de l\'exercice ouvert de la structure, borné par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/import:all' => 'la page ne désigne que la structure postée, ce qui est prêt à importer sur tous les mois de l\'exercice ouvert de la structure, borné par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/purchase:/@/import/achats:synthese' => 'la page ne désigne que la structure postée, redirection vers la synthèse ou le mois des achats de la structure, bornée par la garde du constructeur (canObserveAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/purchase:/@/import/achats' => 'la page ne désigne que la structure postée, les factures reçues d\'un mois de l\'exercice ouvert de la structure, bornées par la garde du constructeur (canObserveAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/sale:/@/import/ventes:synthese' => 'la page ne désigne que la structure postée, la synthèse des ventes de l\'exercice ouvert de la structure, bornée par la garde du constructeur (canObserveAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/sale:/@/import/ventes:regulariser' => 'la page ne désigne que la structure postée, les règlements et les ventes en attente d\'un mois de l\'exercice ouvert de la structure, bornés par la garde du constructeur (canObserveAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/task:walletAccounts' => 'la page ne désigne que la structure postée, les comptes et les opérations de cagnotte d\'un mois de l\'exercice ouvert de la structure, bornés par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/task:purchases' => 'la page ne désigne que la structure postée, les articles achetés sans compte d\'un mois de l\'exercice ouvert de la structure, bornés par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/task:payments' => 'la page ne désigne que la structure postée, les règlements en attente d\'un mois de l\'exercice ouvert de la structure, bornés par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/task:sales' => 'la page ne désigne que la structure postée, les règlements des ventes en attente d\'un mois de l\'exercice ouvert de la structure, bornés par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/task:blocked' => 'la page ne désigne que la structure postée, les opérations retenues d\'un mois de l\'exercice ouvert de la structure, bornées par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
		'preaccounting/task:bank' => 'la page ne désigne que la structure postée, les opérations bancaires sans compte d\'un mois de l\'exercice ouvert de la structure, bornés par la garde du constructeur (canManageAccounting) : sous F2, B lirait la sienne, ce qu\'il a le droit de faire',
	];

	const EXCEPTIONS = [];

	const OUTSIDE = [
		'Lecture servie en POST qui ne désigne aucun élément (recherche de comptes de l\'exercice ouvert, les comptes proposés passés par leur numéro) : elle ne lit que la structure postée, bornée par la garde du constructeur de l\'écran des natures (canManageAccounting)' => [
			'preaccounting/purchase:query',
		],
	];

	const BREACHES = [];

	/** Les natures d'achat ne s'ouvrent qu'aux structures de `CompanySetting::NATURE_STRUCTURE_BETA`, dont F1 n'est pas. */
	const NATURES = 'isNatureActive : la page des natures d\'achat refuse toute structure hors de la bêta (`CompanySetting::NATURE_STRUCTURE_BETA`), dont F1';

	const UNJUDGED = [
		'preaccounting/purchase:doAcceptAccount' => 'proposalGone : la proposition de compte d\'une ligne d\'achat vient de l\'historique des factures du même vendeur, que le décor de F1 ne porte pas',
		'preaccounting/purchase:doChooseSet' => self::NATURES,
		'preaccounting/purchase:doLeaveSet' => self::NATURES,
		'preaccounting/purchase:doShareLine' => self::NATURES,
		'preaccounting/sale:doUpdateCashAccount' => 'rowGone : un rang de caisse est un article sans compte d\'une vente passée au cahier du mois (`ResumeLib::getCash()`), que le décor de F1 ne pose pas',
		'preaccounting/sale:updateCashAccounts' => 'rowGone : un rang de caisse est un article sans compte d\'une vente passée au cahier du mois (`SaleAccountLib::getCashItems()`), que le décor de F1 ne pose pas',
		'preaccounting/sale:/@/import/ventes:regulariser' => 'le témoin y est refusé, le résumé de l\'import n\'a aucun mois échu chez F1 (ResumeLib::getPendingPeriod()), à fabriquer en L7e-2',
	];

	/**
	 * Les routes `->get()` rejouées : la précomptabilité et son export filtrés sur un client, les rapprochements et
	 * l'écran des ventes ouverts sur un cahier, les propositions de rapprochement cochées, et les panneaux du compte
	 * d'un rang, d'un rang de caisse ou d'un crédit de cagnotte. Les justificatifs proposés au rapprochement
	 * (`proofs`) ne se postent pas : ils se lisent dans la base de la structure postée, sous `validate('canProof')`.
	 */
	protected static function getGetRoutes(): array {
		return [
			'preaccounting/index:index' => [\selling\Customer::class, 'customer'],
			'preaccounting/index:fec' => [\selling\Customer::class, 'customer'],
			'preaccounting/reconciliate:index' => [\cash\Register::class, 'register'],
			'preaccounting/suggestion:/@/preaccounting/suggestion:reconciliate' => [Suggestion::class, 'ids'],
			'preaccounting/suggestion:/@/preaccounting/suggestion:allocate' => ['proofSuggestion', 'proofs[]'],
			'preaccounting/sale:/@/import/ventes' => [\cash\Register::class, 'register'],
			'preaccounting/sale:updateAccounts' => ['saleItemMissing', 'ids'],
			'preaccounting/sale:updateCashAccounts' => [\cash\Register::class, 'register'],
			'preaccounting/sale:updateWalletAccount' => [\payment\Wallet::class, 'id'],
			// Les pages de la structure postée, rejouées sur F1 elle-même (ATTACK_A_ONLY)
			'preaccounting/bank:/@/import/banque' => [\structure\Structure::class, 'structure'],
			'preaccounting/import:/@/import/importer' => [\structure\Structure::class, 'structure'],
			'preaccounting/import:all' => [\structure\Structure::class, 'structure'],
			'preaccounting/purchase:/@/import/achats:synthese' => [\structure\Structure::class, 'structure'],
			'preaccounting/purchase:/@/import/achats' => [\structure\Structure::class, 'structure'],
			'preaccounting/sale:/@/import/ventes:synthese' => [\structure\Structure::class, 'structure'],
			'preaccounting/sale:/@/import/ventes:regulariser' => [\structure\Structure::class, 'structure'],
			'preaccounting/task:accounts' => [\cash\Register::class, 'register'],
			'preaccounting/task:walletAccounts' => [\structure\Structure::class, 'structure'],
			'preaccounting/task:purchases' => [\structure\Structure::class, 'structure'],
			'preaccounting/task:payments' => [\structure\Structure::class, 'structure'],
			'preaccounting/task:sales' => [\structure\Structure::class, 'structure'],
			'preaccounting/task:blocked' => [\structure\Structure::class, 'structure'],
			'preaccounting/task:bank' => [\structure\Structure::class, 'structure'],
		];
	}

	/**
	 * Les rapprochements lisent le cahier dans la base de la structure postée et s'affichent sans lui, après avoir écrit
	 * l'astuce montrée au compte connecté (`TipLib::pickOne()`) : en (b), B lit sa propre page, où l'identifiant du cahier
	 * de A n'existe pas.
	 */
	protected function getBoundedInAttackB(): array {
		return [
			'preaccounting/reconciliate:index' => 'le cahier se lit dans la base de la structure postée, la page s\'affiche sans lui',
		];
	}

	protected static function replaysReads(): bool {
		return TRUE;
	}

	public function setUp(): void {

		parent::setUp();

		$this->setUpAttackers();

	}

	public function testInventory(): void {
		$this->assertInventory();
	}

	public function testSuggestion(): void {
		$this->attackModule(Suggestion::class);
	}

	public function testPayment(): void {
		$this->attackModule(\payment\Payment::class);
	}

	public function testCustomer(): void {
		$this->attackModule(\selling\Customer::class);
	}

	public function testSale(): void {
		$this->attackModule(\selling\Sale::class);
	}

	public function testPosts(): void {

		$this->setClockInFinancialYear();

		$this->attackPosts();

	}

	/**
	 * L'horloge dans l'exercice que la page ouvre au témoin, et non dans le premier venu : une route du mois refuse un
	 * mois hors de cet exercice (`PurchaseLib::getMonthInFinancialYear()`), et l'écart en bloc veut un mois révolu du
	 * même exercice (`ResumeLib::getPendingPeriod()`). F1 peut tenir deux exercices ouverts, et la page prend celui que
	 * le témoin regarde ou le plus récent (`FinancialYearLib::loadFinancialYear()`).
	 */
	private function setClockInFinancialYear(): void {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->eUserWitness);

		try {
			$eFinancialYear = \financialYear\FinancialYearLib::loadFinancialYear($this->getStructureFull(), FALSE);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

		$day = \Clock::date();

		if(
			$day < $eFinancialYear['startDate'] or
			$day > $eFinancialYear['endDate'] or
			mb_substr($day, 0, 7) === mb_substr($eFinancialYear['startDate'], 0, 7)
		) {
			$this->setClock(date('Y-m-15', strtotime($eFinancialYear['startDate'].' + 1 MONTH')).' 12:00:00');
		}

	}

	/** Le dernier élément fabriqué, celui de la route en cours : `getInput()` en tire les listes qui le désignent. */
	private \Element $eElementLast;

	protected function createElement(string $element): \Element {

		$this->eElementLast = match($element) {
			Suggestion::class => $this->createSuggestion(),
			\payment\Payment::class => $this->getPaymentForReconciliation($this->createSale(10.0, \Clock::date())),
			\selling\Customer::class => $this->createCustomer(),
			\selling\Sale::class => $this->createSale(10.0, \Clock::date()),
			// Un seul pour toutes les routes : `createProofSuggestion()` met ensuite l'exercice au livre des recettes, où un
			// cahier ne s'ouvre qu'avec un compte au nom de la personne connectée
			\cash\Register::class => $this->once('registerOpen', fn() => $this->createRegisterOpen()),
			\payment\Wallet::class => $this->createWallet(),
			'cashflowListed' => $this->createCashflowDeclined(),
			'cashflowUnproposed' => $this->createCashflowUnproposed(),
			'cashflowReady' => $this->createCashflowReady(),
			'purchaseLine' => $this->createPurchaseLine(),
			'proofSuggestion' => $this->createProofSuggestion(),
			'saleItemMissing' => $this->createSaleItemMissing(),
			'paymentPrevious' => $this->getPaymentForReconciliation($this->createSale(10.0, $this->getMonthPrevious().'-15')),
			'salePrevious' => $this->createSale(10.0, $this->getMonthPrevious().'-15'),
			\structure\Structure::class => \structure\StructureLib::getById(\structure\FixtureLib::F1),
		};

		return $this->eElementLast;

	}

	/**
	 * Les valeurs calculées des routes : le mois et le jour du test, le mois d'avant (que l'écart en bloc exige
	 * révolu), et les listes qui désignent l'élément de la route.
	 */
	protected function getInput(string $name, mixed $value): mixed {

		return match($value) {
			'month' => \Clock::month().'-01',
			'monthKey' => \Clock::month(),
			'day' => \Clock::date(),
			'monthPrevious' => $this->getMonthPrevious(),
			'elementList' => [$this->eElementLast['id']],
			'coupleKey' => \preaccounting\ResumeLib::getCoupleKey($this->eElementLast),
			'coupleKeys' => [\preaccounting\ResumeLib::getCoupleKey($this->eElementLast)],
			'accountByLine' => [$this->eElementLast['id'] => '601'],
			'vatRateByLine' => [$this->eElementLast['id'] => '10'],
			'ignoreByPayment' => [$this->eElementLast['id'] => 'payment'],
			'ignoreBySale' => [$this->eElementLast['id'] => 'sale'],
			'monthPreviousStart' => $this->getMonthPrevious().'-01',
			'accountByCoupleKey' => [\preaccounting\ResumeLib::getCoupleKey($this->eElementLast) => '706'],
			default => $value,
		};

	}

	/**
	 * Une route `->post()` qui relit son élément dans la structure postée et ne l'y trouve pas le dit par la réponse
	 * qu'elle rend à l'écran : un rang disparu de la liste du mois (`rowGone`, `proposalGone`), une sélection vide
	 * (`suggestions.check`), une ligne ou une opération inconnue (`NotExpectedAction`). Le témoin poste le même
	 * élément dans sa structure : s'il reçoit la même réponse, la route reste non jugée.
	 */
	protected function isRefusedResponse(\Throwable $thrown): bool {

		if($thrown instanceof \FailAction) {
			return in_array($thrown->getFailWatch()->getLast(), [
				'bank\\Cashflow::allocate.allocated',
				'preaccounting\\Import::accountGone',
				'preaccounting\\Purchase::rowGone',
				'preaccounting\\Purchase::proposalGone',
				'preaccounting\\Sale::rowGone',
				'preaccounting\\Suggestion::suggestions.check',
			], TRUE);
		}

		if($thrown instanceof \NotExpectedAction) {
			return preg_match('/Data is unexpected: Unknown (line|cashflow)/', $this->describeThrown($thrown)) === 1;
		}

		return FALSE;

	}

	/**
	 * Une opération bancaire de F1 décochée : la liste du mois la montre sans historique de son libellé
	 * (`BankLib::isProposed()`), et la route la recoche.
	 */
	private function createCashflowDeclined(): \bank\Cashflow {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::CREDIT, 12.0, 'Virement du banc');
		$eCashflow['declined'] = TRUE;

		\bank\Cashflow::model()->select('declined')->update($eCashflow);

		return $eCashflow;

	}

	/** Une opération bancaire de F1 dont aucun historique ne donne le compte : la fenêtre de l'import en demande un. */
	private function createCashflowUnproposed(): \bank\Cashflow {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -12.0, 'Prélèvement du banc');
		$eCashflow['suggestedMethod'] = \bank\BankFixtureTest::createTransferMethod(\structure\StructureLib::getById(\structure\FixtureLib::F1));

		// Par le modèle : le moyen se déduit à l'import du relevé, qu'aucun geste ne rejoue sur une opération posée
		\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

		return $eCashflow;

	}

	/** Une opération bancaire de F1 dont le compte est choisi : l'aperçu du mois la montre et permet de le changer. */
	private function createCashflowReady(): \bank\Cashflow {

		$eCashflow = $this->createCashflowUnproposed();
		$eCashflow['importAccountNumber'] = '626';

		// Par le modèle : la fenêtre des comptes, qui l'écrit, a son propre cas
		\bank\Cashflow::model()->select('importAccountNumber')->update($eCashflow);

		return $eCashflow;

	}

	private function getMonthPrevious(): string {
		return date('Y-m', strtotime(\Clock::month().'-01 - 1 MONTH'));
	}

	/** Une ligne de facture reçue de F1, sans compte, datée du jour : un rang de l'étape des comptes des achats. */
	private function createPurchaseLine(): \invoicing\Line {

		$siren = (string)random_int(100000000, 999999999);

		$eThirdParty = new \thirdParty\ThirdParty([
			'name' => 'Vendeur du banc '.$siren,
			'siren' => $siren,
		]);

		// Sans build() : le SIREN tiré au hasard n'a pas de clé de contrôle valide, et le banc le veut unique plutôt que vrai
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$partnerId = 990000000 + random_int(0, 9999999);

		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->getPartner(),
			'direction' => \invoicing\Invoicing::IN,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => 'ACH-'.$partnerId,
			'type' => 380,
			'date' => \Clock::date(),
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => $eThirdParty,
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 50.0,
			'priceIncludingVat' => 60.0,
			'netPriceIncludingVat' => 60.0,
			'paymentAmount' => 60.0,
			'hasVat' => TRUE,
			'vat' => 10.0,
			'vatByRate' => [['vatRate' => 20.0, 'amount' => 50.0, 'vat' => 10.0]],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => \Clock::datetime(),
		]);

		// Sans build() : une facture reçue est posée par la synchronisation, pas par un formulaire
		\invoicing\InvoicingLib::create($eInvoicing);

		$eLine = new \invoicing\Line([
			'invoicing' => $eInvoicing,
			'identifier' => '1',
			'name' => 'Fournitures du banc',
			'description' => '',
			'netPriceExcludingVat' => 50.0,
			'netPriceIncludingVat' => 60.0,
			'vatRate' => 20.0,
		]);

		// Sans build() : la ligne est celle que la synchronisation écrit, sans compte
		\invoicing\LineLib::createIgnore($eLine);

		return $eLine;

	}

	/** L'article d'une facture de vente de F1 sans compte : un rang de l'étape des comptes des ventes. */
	private function createSaleItemMissing(): \selling\Item {

		$eStructure = $this->getStructureFull();

		$eSale = $this->createSale(10.0, \Clock::date(), withPayment: FALSE);

		$eInvoiceBase = \selling\InvoiceLib::getNew($eStructure, \selling\Invoice::FINAL);
		$eInvoiceBase['status'] = \selling\Invoice::CONFIRMED;

		$cInvoice = \selling\InvoiceLib::buildCollectionForInvoice($eStructure, $eInvoiceBase, [(string)$eSale['id']]);

		\selling\InvoiceLib::createCollection($cInvoice);

		return \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->get();

	}

	/** Un crédit libre de la cagnotte d'un client de F1, la source dont le compte se choisit (`acceptUpdateAccount()`). */
	private function createWallet(): \payment\Wallet {

		$eWallet = new \payment\Wallet([
			'customer' => $this->createCustomer(),
			'structure' => $this->getStructureFull(),
			'source' => \payment\Wallet::IN_MANUAL,
			'amount' => 10.0,
			'description' => 'Crédit du banc',
			'createdAt' => \Clock::datetime(),
		]);

		// Sans build(), qui ne vérifierait que le montant et le libellé du formulaire de crédit
		\payment\WalletLib::create($eWallet);

		return $eWallet;

	}

	protected static function getSecondElements(): array {
		return [
			'preaccounting/suggestion:doUpdatePaymentMethod' => ['paymentMethod' => 'Suggestion::paymentMethod.owned'],
		];
	}

	/**
	 * Une suggestion neuve de la structure ouverte, et un mode de la structure que la suggestion ne porte pas encore :
	 * le chèque, puisqu'une vente se rapproche avec un mode qui arrive sur le relevé (étape `sale`).
	 */
	protected function createSecondInput(string $key, string $field): array {

		return [
			'id' => $this->createSuggestion(),
			'paymentMethod' => self::createMethodByFqn($this->eStructure, \payment\MethodLib::CHECK, 'Chèque'),
		];

	}

	/** Les suggestions de B qui portent le mode. */
	protected function getSecondTrace(string $key, string $field, \Element $eElement): array {
		return [Suggestion::model()->wherePaymentMethod($eElement)->count()];
	}

	private function createSuggestion(): Suggestion {

		$eSuggestion = new Suggestion([
			'cashflow' => $this->createBankCashflow(\bank\Cashflow::CREDIT, 10.0, 'Virement du banc'),
			'invoice' => $this->createSellingInvoice(10.0),
			'paymentMethod' => $this->getMethod(),
			'status' => Suggestion::WAITING,
			'reason' => Suggestion::AMOUNT,
			'confidence' => 3,
			'source' => Suggestion::INVOICE,
			'weight' => 100,
		]);

		// Pas de build() : une suggestion n'a pas de formulaire, le produit la compose lui aussi (`SuggestionLib::createSuggestion()`)
		SuggestionLib::create($eSuggestion);

		return $eSuggestion;

	}

	/**
	 * Un justificatif d'achat lu de F1, proposé au rapprochement d'une opération bancaire de son montant, sur un exercice
	 * mis au livre des recettes pour que le témoin écrive l'opération d'un clic.
	 */
	private function createProofSuggestion(): \proof\Suggestion {

		$eFinancialYear = $this->getFinancialYear();

		// Sans build() : le décor bascule la tenue de l'exercice, que le formulaire refuse sur un exercice qui a des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS,
			'accountingType' => \financialYear\FinancialYear::CASH,
		]);

		\financialYear\FinancialYearLib::deleteCache(\structure\StructureLib::getById(\structure\FixtureLib::F1));

		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Fournisseur du banc '.uniqid()]);

		// Sans build() : un tiers qui n'a que son nom, ce que la lecture laisse d'un fournisseur sans SIREN
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$eProof = new \proof\Proof([
			'fileName' => 'facture-banc-'.uniqid().'.pdf',
			'type' => \proof\Proof::PDF,
			'size' => 1000,
			'files' => 1,
			'status' => \proof\Proof::ACTIVE,
			'retentionDate' => \Clock::date(),
			'expiresAt' => \proof\ProofLib::getExpiresAt(\structure\Structure::getConnected(), \Clock::date()),
			'reading' => \proof\Proof::READ,
			'readAt' => \Clock::datetime(),
			'direction' => \proof\Proof::IN,
			'thirdPartyName' => NULL,
			'number' => NULL,
			'date' => \Clock::date(),
			'amount' => 12.00,
			'vatByRate' => [['rate' => 20, 'base' => 10.00, 'amount' => 2.00]],
			'currency' => 'EUR',
			'thirdParty' => $eThirdParty,
			'invoicing' => new \invoicing\Invoicing(),
			'createdAt' => \Clock::datetime(),
		]);

		// Sans `ProofLib::create()` ni `build()` : le dépôt exige ses fichiers et pousse la lecture dans la file, le banc
		// veut un justificatif déjà lu
		\proof\Proof::model()->insert($eProof);

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -12.0, 'Prélèvement du banc');
		$eCashflow['suggestedMethod'] = $this->getMethod();

		// Sans CashflowLib : le moyen que l'import reconnaît, que le panneau proposerait d'office
		\bank\Cashflow::model()->select('suggestedMethod')->update($eCashflow);

		$eSuggestion = new \proof\Suggestion([
			'proof' => $eProof,
			'source' => \proof\Suggestion::CASHFLOW,
			'cashflow' => $eCashflow,
			'cash' => new \cash\Cash(),
			'hash' => NULL,
			'status' => \proof\Suggestion::PROPOSED,
		]);

		// Pas de build() : une proposition n'a pas de formulaire, la tâche du rapprochement l'écrit (`\proof\SuggestionLib`)
		\proof\SuggestionLib::create($eSuggestion);

		return $eSuggestion;

	}

	/** Un client neuf de F1 à chaque route : `getCustomer()` rendrait celui que la route précédente a écarté. */
	private function createCustomer(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->getStructureFull(),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'name' => 'Client du banc '.uniqid(),
			'firstName' => 'Banc',
			'lastName' => 'Attaque',
			'email' => 'attack-bench-ai-'.uniqid().'@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		return $eCustomer;

	}

}
?>
