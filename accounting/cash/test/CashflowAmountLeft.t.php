<?php
namespace cash;

/**
 * Le montant d'un mouvement bancaire proposé au cahier est ce qu'il lui reste à rapprocher, lu avec la liste des
 * mouvements et non mouvement par mouvement ; et deux montants du cahier et de la banque ne sont dits égaux qu'au centime.
 *
 * La liste relisait chaque mouvement deux fois, avec ses rapprochements et ses écritures. L'égalité se jugeait par un
 * écart flottant inférieur à 0,01, qui laisse passer 10,01 contre 10,00 (0,009999999999999787).
 *
 * Lancement : dev/test package=cash file=CashflowAmountLeft
 */
class CashflowAmountLeftTest extends RegisterFixtureTest {

	private const MEMO = 'VERSEMENT ESPECES DECOR';

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH));
	}

	/** Les mouvements proposés, par identifiant : leur sens au cahier et leur reste. */
	private function getSuggestions(): array {

		$eRegister = $this->once('register', fn() => $this->createRegisterOpen());

		$suggestions = [];

		foreach(SuggestionLib::getForCashflow($eRegister, CashUi::getFirstDate(), CashUi::getFirstDate()) as $eSuggestion) {
			$suggestions[$eSuggestion['reference']] = [$eSuggestion['type'], round($eSuggestion['amount'], 2), round($eSuggestion['amountIncludingVat'], 2)];
		}

		return $suggestions;

	}

	public function testTheAmountIsWhatIsLeftToReconcile(): void {

		$eCashflowCredit = self::createCashflow(\bank\Cashflow::CREDIT, 100.00, self::MEMO);
		$eCashflowDebit = self::createCashflow(\bank\Cashflow::DEBIT, -40.00, self::MEMO);
		$eCashflowPartial = self::createCashflow(\bank\Cashflow::CREDIT, 80.00, self::MEMO);

		// Sans build() ni ReconciliationLib : seuls le montant rapproché et l'état du mouvement sont lus
		$eReconciliation = new \bank\Reconciliation([
			'cashflow' => $eCashflowPartial,
			'source' => \bank\Reconciliation::SALE,
			'amount' => 30.00,
			'paidAt' => \Clock::date(),
		]);
		\bank\Reconciliation::model()->insert($eReconciliation);
		\bank\Cashflow::model()->update($eCashflowPartial, ['reconciliationStatus' => \bank\Cashflow::PARTIAL]);

		$suggestions = $this->getSuggestions();

		$this->assertEquals([Cash::DEBIT, 100.00, 100.00], $suggestions[$eCashflowCredit['id']] ?? NULL, 'un versement sort de la caisse, pour son montant');
		$this->assertEquals([Cash::CREDIT, -40.00, 40.00], $suggestions[$eCashflowDebit['id']] ?? NULL, 'un retrait y entre, son montant positif au cahier');
		$this->assertEquals([Cash::DEBIT, 50.00, 50.00], $suggestions[$eCashflowPartial['id']] ?? NULL, 'un mouvement rapproché de 30 € sur 80 € est proposé pour 50 €');

		foreach($suggestions as $id => [, $amount]) {
			$this->assertEquals(round(\bank\CashflowLib::getReconciliationMissing($id), 2), $amount, 'mouvement #'.$id.' : le montant proposé est celui que la banque calcule');
		}

	}

	private function countSelects(): int {
		return (int)\bank\Cashflow::model()->pdo()->query('SHOW SESSION STATUS LIKE "Com_select"')->fetch()['Value'];
	}

	public function testTheCostDoesNotGrowWithEachCashflow(): void {

		self::createCashflow(\bank\Cashflow::CREDIT, 100.00, self::MEMO);

		// Le premier appel remplit les mémoïsations du cadriciel, que les suivants ne repaient pas
		$this->getSuggestions();

		$before = $this->countSelects();
		$this->getSuggestions();
		$queriesOne = $this->countSelects() - $before;

		for($i = 1; $i <= 4; $i++) {
			self::createCashflow(\bank\Cashflow::CREDIT, 100.00 + $i, self::MEMO);
		}

		$before = $this->countSelects();
		$this->getSuggestions();
		$queriesFive = $this->countSelects() - $before;

		$this->assertEquals($queriesOne, $queriesFive, 'quatre mouvements de plus ne coûtent aucune requête');

	}

	public function testACentIsNotEqual(): void {

		$eRegister = $this->createRegisterOpen(100.0);

		$eCash = new Cash([
			'register' => $eRegister,
			'date' => CashUi::getFirstDate(),
			'type' => Cash::DEBIT,
			'source' => Cash::BANK_MANUAL,
			'description' => 'Versement du décor',
			'amountIncludingVat' => 10.00,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
		]);

		CashLib::create($eCash); // Sans build() : le décor veut une ligne précise, que le formulaire n'a pas à juger ici.
		Cash::model()->update($eCash, ['status' => Cash::VALID]);

		$eCashflowCent = self::createCashflow(\bank\Cashflow::CREDIT, 10.01, self::MEMO);
		$eCashflowEqual = self::createCashflow(\bank\Cashflow::CREDIT, 10.00, self::MEMO);

		// Sans le Lib : le compte d'un mouvement vient de son import, aucun geste du produit ne l'écrit
		$eBankAccount = \bank\BankFixtureTest::createBankAccount();
		\bank\Cashflow::model()->whereId('IN', [$eCashflowCent['id'], $eCashflowEqual['id']])->update(['account' => $eBankAccount]);

		$refused = FALSE;

		try {
			SuggestionLib::associateExisting(CashLib::getById($eCash['id']), \bank\CashflowLib::getById($eCashflowCent['id']));
		} catch(\Exception $e) {
			$refused = str_contains($e->getMessage(), 'not compatible');
		}

		$this->assertTrue($refused, 'une ligne de 10,00 € ne se rapproche pas d\'un mouvement de 10,01 €');

		SuggestionLib::associateExisting(CashLib::getById($eCash['id']), \bank\CashflowLib::getById($eCashflowEqual['id']));

		$this->assertTrue(CashLib::getById($eCash['id'])['cashflow']->is($eCashflowEqual), 'elle se rapproche d\'un mouvement de 10,00 €');

		$reprise = ['isOpen' => TRUE, 'balance' => 10.01, 'isReliable' => TRUE];

		$this->assertTrue(RegisterLib::hasLinkBalanceGap($reprise, 10.00), 'un centime d\'écart de solde est un écart');
		$this->assertFalse(RegisterLib::hasLinkBalanceGap($reprise, 10.01), 'un solde égal n\'en a pas');

	}

}
?>
