<?php
namespace bank;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le panneau du rattachement, ouvert sur un autre panneau qui a son tiers et ses écritures : il demande le total de la
 * sélection de son propre formulaire, à sa propre adresse. L'adresse de la page est encore celle du panneau du dessous, et
 * la demander le rechargerait vide. Ouvert depuis l'alerte d'un panneau sans page dessous, il le dit au serveur.
 *
 * Sans base : les éléments sont construits à la main. Ce que le serveur répond à l'adresse et à l'origine est éprouvé par
 * WritingAlertBankLine (proof), et l'empilement des panneaux se juge dans Chrome.
 *
 * Lancement : dev/test package=bank file=CashflowAttachPanel
 */
class CashflowAttachPanelTest extends \Test {

	use \util\ScreenNodeFixture;

	public function setUp(): void {

		parent::setUp();
		$this->connect(\financialYear\FinancialYear::ACCOUNTING);

	}

	public function tearDown(): void {

		\structure\Structure::resetConnected();

		parent::tearDown();

	}

	/** À l'engagement, l'écriture de l'alerte est déjà choisie, une autre la remplace, et il n'y a pas de tiers. */
	public function testLinkAsksItsOwnAddress(): void {

		$this->assertEquals([
			[$this->getRequest(['41']), $this->getRequest(['42']), $this->getRequest([])],
			[]
		], $this->playPanel(TRUE, $this->getOperations(41), '
			add(42);
			remove(42);
			return [getRequests(), addresses];
		'), 'une écriture à la fois, demandée à l\'adresse du rattachement');

		$this->assertEquals([[], []], $this->playPanel(TRUE, new \Collection(), '
			return [getRequests(), addresses];
		'), 'sans écriture choisie, l\'ouverture ne demande rien');

	}

	/** En trésorerie et au livre des recettes, le tiers se choisit, et les écritures s'ajoutent les unes aux autres. */
	public function testSelectionIsTheOneOfTheForm(): void {

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			$this->connect($accountingMode);

			$this->assertEquals([
				[$this->getRequest(['41'], '7'), $this->getRequest(['41', '42'], '7'), $this->getRequest(['42'], '7')],
				[['7', []], ['7', ['41']], ['7', ['41', '42']], ['7', ['42']]]
			], $this->playPanel(FALSE, new \Collection(), '
				choose(7);
				add(41);
				add(42);
				remove(41);
				return [getRequests(), addresses];
			'), $accountingMode.' : chaque demande et l\'adresse suivent le tiers et les écritures du formulaire');

		}

	}

	/** La recherche d'une écriture écarte celles que le formulaire a déjà, et elles seules. */
	public function testSearchLeavesOutTheSelection(): void {

		$this->assertEquals(['cashflow' => '3', 'thirdParty' => '7', 'excludedOperations' => '41,42', 'excludedPrefix' => '512'], $this->playPanel(FALSE, new \Collection(), '
			choose(7);
			add(41);
			add(42);
			const sent = {};
			const input = get(`[data-operation="cashflow-doAttach"]`);
			select("data-operation", {input: input, body: {append: (name, value) => sent[name] = String(value)}}, "autocompleteBeforeQuery");
			return sent;
		'), 'ce que la recherche envoie');

	}

	/** L'exercice de l'adresse suit jusqu'au calcul, et n'est jamais nommé à sa place : le nommer change l'exercice consulté. */
	public function testYearIsTheOneOfTheAddress(): void {

		$getYear = fn(): ?string => $this->playPanel(TRUE, $this->getOperations(41), '
			return [new URL(requests[0].url).searchParams.get("financialYear")];
		')[0];

		$this->assertEquals(NULL, $getYear(), 'une adresse sans exercice');

		$_GET['financialYear'] = '12';

		try {
			$this->assertEquals('12', $getYear(), 'une adresse qui nomme son exercice');
		} finally {
			unset($_GET['financialYear']);
		}

	}

	public function testOriginSaysThatNoPageIsBelow(): void {

		$alert = new CashflowUi()->getAllocateAlert([[
			'type' => WritingAlertLib::BANK_LINE,
			'key' => 'bankLine-41',
			'eCashflow' => $this->getCashflow(),
			'eOperation' => $this->getOperations(41)->first(),
			'isGroup' => FALSE,
			'isPartial' => FALSE,
			'piece' => NULL,
			'isInstallment' => NULL,
			'isVatMissing' => NULL,
			'isDue' => NULL,
			'isVatDeducted' => NULL,
			'isRemovable' => NULL,
			'isVatPending' => NULL,
			'isChosen' => FALSE,
		]]);

		$getScreen = fn(string $context): string => '<div class="panel" data-context="'.$context.'"><form>'.$alert.'</form></div>';

		$this->assertEquals([['41', 'panel'], ['41', NULL]], $this->playScreen(
			['accounting/bank/static/js/cashflow.js'],
			['alone' => $getScreen('new'), 'layer' => $getScreen('layer')],
			[],
			'
				const read = screen => {
					open(screen);
					const {searchParams} = new URL(get(`a[href*="cashflow:attach"]`).getAttribute("href"), "https://www.dev");
					return [searchParams.get("operations[]"), searchParams.get("origin")];
				};
				return [read(screens.alone), read(screens.layer)];
			'
		), 'l\'origine ne part que du panneau ouvert par son adresse, et le lien garde son écriture');

	}

	private function playPanel(bool $isLink, \Collection $cOperationSelected, string $scenario): ?array {

		$eStructure = \structure\Structure::getConnected();
		$isCashReceipts = $eStructure['eFinancialYear']->isCashReceipts();

		$panel = new CashflowUi()->getAttach($eStructure, $this->getCashflow(), new \thirdParty\ThirdParty(), $isLink, $cOperationSelected);

		// Le panneau du dessous a les mêmes champs, que le rattachement ne doit pas lire
		$form = new \util\FormUi();
		$below = $form->open().$form->hidden('thirdParty', '77').$form->hidden('operations[]', '88').$form->close();

		$rows = [];

		foreach($this->getOperations(41, 42) as $eOperation) {
			$rows[$eOperation['id']] = CashflowUi::getOperationLineForAttachment($this->getCashflow(), $eOperation, $isCashReceipts, $isLink);
		}

		return $this->playScreen(
			['accounting/bank/static/js/cashflow.js'],
			['panels' => $below.$panel->dialogOpen.$panel->body.$panel->dialogClose],
			['rows' => $rows],
			'
				// Ce que ces scripts demandent au navigateur et aux champs de recherche, éprouvés ailleurs
				Element.prototype.click = () => {};
				Element.prototype.insertAdjacentHTML = Element.prototype.renderAdjacentHTML;
				window.addresses = [];
				run(null, `
					globalThis.AutocompleteField = {start: () => {}, empty: () => {}};
					Lime.History.replaceState = url => window.addresses.push(url);
				`);

				open(screens.panels);

				const read = url => new URL(url, "https://www.dev").searchParams;
				const select = (field, detail, type = "autocompleteSelect") => get(`[${field}="cashflow-doAttach"]`).dispatchEvent(new CustomEvent(type, {bubbles: true, detail: detail}));
				// Le champ caché du tiers n\'est écrit qu\'une fois le tiers choisi
				const choose = id => {
					get(`[data-third-party="cashflow-doAttach"]`).renderAdjacentHTML("afterend", `<input type="hidden" name="thirdParty" value="${id}"/>`);
					select("data-third-party", {});
				};
				const add = id => select("data-operation", {tableRow: answers.rows[id]});
				const remove = id => run(null, `CashflowAttach.removeOperation(${id})`);
				const getRequests = () => requests.map(({url}) => [new URL(url).pathname, read(url).get("structure"), read(url).get("id"), read(url).get("thirdParty"), read(url).getAll("operations[]")]);
				const addresses = {toJSON: () => window.addresses.map(url => [read(url).get("thirdParty"), read(url).getAll("operations[]")])};
			'.$scenario
		);

	}

	private function getRequest(array $operations, ?string $thirdParty = NULL): array {
		return ['/bank/cashflow:calculateAttach', (string)PHP_INT_MAX, '3', $thirdParty, $operations];
	}

	/** Une structure dont l'identifiant n'est celui d'aucune autre, que les adresses recopient. */
	private function connect(string $accountingMode): void {

		\structure\Structure::setConnected(new \structure\Structure([
			'id' => PHP_INT_MAX,
			'eFinancialYear' => new \financialYear\FinancialYear(['id' => 1, 'accountingMode' => $accountingMode])
		]));

	}

	private function getCashflow(): Cashflow {

		return new Cashflow([
			'id' => 3,
			'date' => '2026-10-02',
			'memo' => 'Opération',
			'memoNature' => NULL,
			'memoTitle' => 'Opération',
			'memoMotif' => '',
			'memoReferences' => [],
			'type' => Cashflow::DEBIT,
			'amount' => -10.0,
		]);

	}

	private function getOperations(int ...$ids): \Collection {

		return new \Collection(array_map(function(int $id) {

			$eOperation = new \journal\Operation([
				'id' => $id,
				'date' => '2026-10-02',
				'accountLabel' => '51200000',
				'description' => 'Écriture '.$id,
				'type' => \journal\Operation::CREDIT,
				'amount' => 10.0,
				'thirdParty' => new \thirdParty\ThirdParty(),
				'paymentMethod' => new \payment\Method(),
				'cashReceiptsNature' => NULL,
				'cOperationHash' => new \Collection(),
			]);

			$eOperation['cOperationLine'] = new \Collection([clone $eOperation]);

			return $eOperation;

		}, $ids));

	}

}
?>
