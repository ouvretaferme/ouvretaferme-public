<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';

/**
 * La liste des opérations bancaires se lit page par page sans rien perdre, et une opération s'y retrouve par le
 * libellé qu'elle affiche.
 *
 * Une date ou un libellé que des centaines d'opérations partagent ne suffit pas à les ordonner : MySQL rend alors
 * les égalités dans un ordre différent d'une page à l'autre. Et une banque qui ne met qu'un point dans le libellé
 * laisse la liste afficher le nom à sa place (`Cashflow::getMemo()`).
 *
 * Lancement : dev/test package=bank file=CashflowList
 */
class CashflowListTest extends BankFixtureTest {

	use \main\ListPressFixture;
	use \structure\PageReplayFixture;

	public function testSortedPagesLoseNothing(): void {

		$eBankAccount = $this->getBankAccount();
		$number = CashflowLib::PAGE_SIZE * 2 + 50;

		for($i = 0; $i < $number; $i++) {
			CashflowLib::create(new Cashflow([
				'import' => $this->getImport(),
				'account' => $eBankAccount,
				'date' => '2026-05-0'.(1 + $i % 3),
				'type' => Cashflow::CREDIT,
				'amount' => 10.0,
				'memo' => 'Remise de carte '.($i % 4),
				'status' => Cashflow::WAITING,
				'cashStatus' => Cashflow::WAITING,
			]));
		}

		foreach(['date-', 'date', 'memo', 'memo-', 'amount'] as $sort) {

			$ids = [];

			for($page = 0; $page < 3; $page++) {
				$ids = array_merge($ids, $this->getIds([], $page, $sort));
			}

			$this->assertEquals($number, count($ids), 'tri « '.$sort.' » : trois pages rendent autant de lignes que d\'opérations');
			$this->assertEquals($number, count(array_unique($ids)), 'tri « '.$sort.' » : chaque opération est dans une page et une seule');

		}

	}

	public function testMemoSearchFindsTheDisplayedLabel(): void {

		$eCashflowNamed = $this->add('.', 'GARAGE LEFEBVRE');
		$eCashflowMemo = $this->add('Facture Lefebvre', NULL);
		$this->add('Virement boulangerie', NULL);

		$ids = $this->getIds(['memo' => 'lefebvre'], 0);
		sort($ids);

		$this->assertEquals([$eCashflowNamed['id'], $eCashflowMemo['id']], $ids, 'le nom se cherche comme le libellé');
		$this->assertEquals([], $this->getIds(['memo' => 'lefebvre', 'type' => Cashflow::DEBIT], 0), 'et les autres critères bornent toujours la recherche');

	}

	/**
	 * Au téléphone, une opération déjà écrite, une période sans relevé et le total des opérations à justifier n'ont pas
	 * de case : la feuille du socle les atténue tant qu'on en coche d'autres.
	 */
	public function testRowsWithoutCheckboxSayIt(): void {

		$this->requireAccount(self::ACCOUNT_SALARY);

		$eCashflowWaiting = $this->createBankCashflow(Cashflow::DEBIT, 12.0, 'Achat du décor bancaire');
		$eCashflowAllocated = $this->createAllocatedCashflow(24.0);

		$eUser = \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR);

		$data = new \stdClass();
		$thrown = $this->replayPage('bank/cashflow', '/@/banque/operations', 'GET', $eUser, ['structure' => (string)$this->eStructure['id'], 'ids' => $eCashflowWaiting['id'].','.$eCashflowAllocated['id']], data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'la liste des opérations s\'affiche : '.$this->describeThrown($thrown));

		// Le relevé manquant se cherche dans tous les imports du compte : il se pose ici devant la première opération
		$gaps = ['before' => [$data->cCashflow->first()['id'] => [['from' => '2026-05-06', 'to' => '2026-05-10', 'declarable' => TRUE]]]] + $data->gaps;

		// Le total ne vient que sous le filtre des opérations à justifier, qui écarterait ici l'opération écrite
		$data->search->set('proof', 'todo');

		// La case ne s'offre qu'à qui tient la comptabilité, lu sur l'utilisateur connecté au rendu
		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		try {
			$html = new CashflowUi()->list($data->eStructure, $data->cCashflow, $this->getBankAccount(), $data->eImport, $data->search, $data->isStart, $data->canImport, $data->eStructure['cFinancialYear'], $data->ePaymentPending, $data->month, $data->hasLettering, $gaps, amountToJustify: -12.0, nCashflow: 1);
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		$this->assertIdleRows(3, 1, $html, 'l\'opération écrite, la période sans relevé et le total, contre l\'opération à écrire');

	}

	private function add(string $memo, ?string $name): Cashflow {

		$eCashflow = new Cashflow([
			'import' => $this->getImport(),
			'account' => $this->getBankAccount(),
			'date' => '2026-05-02',
			'type' => Cashflow::CREDIT,
			'amount' => 10.0,
			'memo' => $memo,
			'name' => $name,
			'status' => Cashflow::WAITING,
			'cashStatus' => Cashflow::WAITING,
		]);

		CashflowLib::create($eCashflow);

		return $eCashflow;

	}

	private function getIds(array $filters, int $page, ?string $sort = NULL): array {

		$search = CashflowLib::getSearch($filters, $this->getBankAccount(), new \financialYear\FinancialYear(), new Import(), sort: $sort ?? 'date-');

		[$cCashflow] = CashflowLib::getAll($search, $page, $sort !== NULL);

		return array_values($cCashflow->getIds());

	}

}
?>
