<?php
namespace overview;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'onglet Trésorerie des analyses, compte par compte : le choix du compte à consulter, ce que l'écran montre alors, et
 * les mouvements de chaque mois. La somme des comptes redonne la vue de tous les comptes, un virement de l'un à l'autre
 * étant compté des deux côtés. Les à-nouveaux entrent dans le solde, jamais dans les encaissements ni les décaissements.
 *
 * Les écritures se posent dans F7, dans la transaction de la méthode, à l'horloge de la fin de 2027 : les douze mois de
 * 2026 et de 2027 sont montrés.
 *
 * Lancement : dev/test package=overview file=TreasuryAccount
 */
class TreasuryAccountTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F7;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-12-31 18:00:00');

		foreach(['2026', '2027'] as $year) {
			foreach(AnalysisLib::TREASURY_ACCOUNTS as $class) {
				\journal\Operation::model()->whereFinancialYear($this->financialYearByYear($year))->whereAccountLabel('LIKE', $class.'%')->delete();
			}
		}

	}

	public function testOpeningIsNotAReceipt(): void {

		$this->write('51200000', '2026-01-01', 10000.0, isOpening: TRUE);
		// Le bilan d'ouverture reprend aussi le capital et les créances, qui ne sont pas de la trésorerie
		$this->write('10100000', '2026-01-01', -9300.0, isOpening: TRUE);
		$this->write('41100000', '2026-01-01', 700.0, isOpening: TRUE);

		$this->assertMonths(
			['in' => array_fill(0, 12, 0.0), 'out' => array_fill(0, 12, 0.0), 'balance' => array_fill(0, 12, 10000.0)],
			['512', NULL],
			'à-nouveau de 10 000 seul'
		);

	}

	public function testOpeningOverdraftIsNotAPayment(): void {

		$this->write('51200000', '2026-01-01', -800.0, isOpening: TRUE);
		// Une vente encaissée le jour même de l'à-nouveau reste un encaissement
		$this->write('51200000', '2026-01-01', 100.0);

		$this->assertMonths(
			['in' => array_merge([100.0], array_fill(0, 11, 0.0)), 'out' => array_fill(0, 12, 0.0), 'balance' => array_fill(0, 12, -700.0)],
			['512', NULL],
			'découvert repris'
		);

	}

	/** L'ouverture saisie par la structure ne porte pas `isOpening` : son journal de bilan et sa date la disent. */
	public function testOpeningTypedInABalanceSheetJournal(): void {

		$eJournalCodeBilan = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN);
		$eJournalCodeBank = \journal\JournalCodeLib::askBank();

		$this->assertTrue($eJournalCodeBilan->notEmpty(), 'F7 tient un journal de bilan');

		$this->write('51200000', '2026-01-01', 3000.0, eJournalCode: $eJournalCodeBilan);
		$this->write('51200000', '2026-01-01', -200.0, eJournalCode: $eJournalCodeBilan);
		// Une vente encaissée et une dépense du même jour, au journal de banque
		$this->write('51200000', '2026-01-01', 70.0, eJournalCode: $eJournalCodeBank);
		$this->write('51200000', '2026-01-01', -30.0, eJournalCode: $eJournalCodeBank);
		// Du même jour, mais d'un autre exercice
		$this->write('51200000', '2026-01-01', 900.0, isOpening: TRUE, eFinancialYear: $this->financialYearByYear('2027'));
		// Le journal de bilan ne fait pas une ouverture d'une écriture passée en cours d'année
		$this->write('51200000', '2026-02-01', 15.0, eJournalCode: $eJournalCodeBilan);

		$this->assertMonths(
			[
				'in' => array_merge([70.0, 15.0], array_fill(0, 10, 0.0)),
				'out' => array_merge([30.0], array_fill(0, 11, 0.0)),
				'balance' => array_merge([2840.0], array_fill(0, 11, 2855.0)),
			],
			['512', NULL],
			'ouverture saisie dans un journal de bilan'
		);

	}

	public function testStructureWithoutBalanceSheetJournal(): void {

		\journal\JournalCode::model()->whereIsBilan(TRUE)->update(['isBilan' => FALSE]);
		\journal\JournalCodeLib::clearCache();

		$this->assertTrue(\journal\JournalCodeLib::getForBilan()->empty(), 'plus aucun journal de bilan');

		$this->write('51200000', '2026-01-01', 1000.0, isOpening: TRUE);
		$this->write('51200000', '2026-01-01', 70.0);

		$this->assertMonths(
			['in' => array_merge([70.0], array_fill(0, 11, 0.0)), 'out' => array_fill(0, 12, 0.0), 'balance' => array_fill(0, 12, 1070.0)],
			['512', NULL],
			'aucun journal de bilan'
		);

	}

	public function testYearThatDoesNotStartInJanuary(): void {

		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN);

		$eFinancialYear = clone $this->financialYearByYear('2026');
		$eFinancialYear['startDate'] = '2026-04-01';
		$eFinancialYear['endDate'] = '2027-03-31';

		$this->write('51200000', '2026-04-01', 1000.0, eJournalCode: $eJournalCode);
		$this->write('51200000', '2026-04-15', 25.0);
		// Le 1er janvier n'ouvre pas cet exercice
		$this->write('51200000', '2027-01-01', 40.0, eJournalCode: $eJournalCode, eFinancialYear: $eFinancialYear);

		$months = AnalysisLib::getMonthlyTreasury($eFinancialYear);

		$this->assertEquals(['2026-04', '2027-03'], [first($months)['period'], last($months)['period']], 'les mois de l\'exercice décalé');
		$this->assertEquals([25.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 40.0, 0.0, 0.0], array_map(floatval(...), array_column($months, 'in')), 'exercice décalé, encaissements');
		$this->assertEquals(array_fill(0, 12, 0.0), array_map(floatval(...), array_column($months, 'out')), 'exercice décalé, décaissements');
		$this->assertEquals(array_merge(array_fill(0, 9, 1025.0), array_fill(0, 3, 1065.0)), array_map(floatval(...), array_column($months, 'balance')), 'exercice décalé, soldes');

	}

	public function testTransferCountsOnBothSides(): void {

		$this->write('51210000', '2026-01-01', 2000.0, isOpening: TRUE);
		$this->write('51210000', '2026-03-10', -500.0);
		$this->write('51220000', '2026-03-10', 500.0);

		$none = array_fill(0, 12, 0.0);
		$march = array_merge([0.0, 0.0, 500.0], array_fill(0, 9, 0.0));

		$this->assertMonths(['in' => $none, 'out' => $march, 'balance' => array_merge([2000.0, 2000.0], array_fill(0, 10, 1500.0))], ['5121'], 'le compte débité');
		$this->assertMonths(['in' => $march, 'out' => $none, 'balance' => array_merge([0.0, 0.0], array_fill(0, 10, 500.0))], ['5122'], 'le compte crédité');
		$this->assertMonths(['in' => $march, 'out' => $march, 'balance' => array_fill(0, 12, 2000.0)], [NULL], 'tous les comptes');

	}

	public function testAccountsSumToTheTotal(): void {

		$this->write('51200000', '2026-01-01', 1234.56, isOpening: TRUE);
		$this->write('51211000', '2026-01-01', -20.1, isOpening: TRUE);
		$this->write('51200000', '2026-02-14', 999.99);
		$this->write('51200000', '2026-02-20', -300.33);
		$this->write('51211000', '2026-02-20', 300.33);
		$this->write('53100000', '2026-05-02', 80.05);
		$this->write('54100000', '2026-12-31', -0.01);
		// Le même compte, écrit avec et sans ses zéros de remplissage
		$this->write('51220000', '2026-06-01', 40.0);
		$this->write('5122', '2026-06-02', 2.42);
		// Hors trésorerie, et hors de l'exercice
		$this->write('60100000', '2026-06-03', 777.77);
		$this->write('51200000', '2027-02-01', 555.55);

		$eFinancialYear = $this->financialYearByYear('2026');
		$accounts = AnalysisLib::getTreasuryByAccount($eFinancialYear);
		$total = AnalysisLib::getMonthlyTreasury($eFinancialYear);
		$sum = array_fill(0, 12, ['in' => 0.0, 'out' => 0.0, 'balance' => 0.0]);

		foreach(array_keys($accounts) as $account) {

			$months = AnalysisLib::getMonthlyTreasury($eFinancialYear, (string)$account);

			$this->assertEquals($accounts[$account]['months'], array_column($months, 'balance'), $account.' : le solde de l\'empilement et celui de la courbe');

			foreach($months as $index => $month) {
				foreach(['in', 'out', 'balance'] as $key) {
					$sum[$index][$key] = round($sum[$index][$key] + $month[$key], 2);
				}
			}

		}

		$this->assertEquals(['512', '51211', '5122', '531', '541'], $this->sorted(array_keys($accounts)), 'un compte par numéro sans ses zéros');

		foreach($total as $index => $month) {
			foreach(['in', 'out', 'balance'] as $key) {
				$this->assertEquals((float)$month[$key], $sum[$index][$key], 'somme des comptes, '.$key.' de '.$month['period']);
			}
		}

		$this->assertEquals([0.0, 1300.32, 0.0, 0.0, 80.05, 42.42], array_map(floatval(...), array_slice(array_column($total, 'in'), 0, 6)), 'encaissements de janvier à juin, posés à la main');
		$this->assertEquals([1214.46, 2214.45, 2214.45, 2214.45, 2294.5, 2336.92], array_map(floatval(...), array_slice(array_column($total, 'balance'), 0, 6)), 'soldes de janvier à juin, posés à la main');
		$this->assertEquals(42.42, last(AnalysisLib::getMonthlyTreasury($eFinancialYear, '5122'))['balance'], 'les deux écritures du compte aux zéros');

	}

	public function testUnknownChoiceShowsEveryAccount(): void {

		$accounts = ['5121' => [], '51211' => [], '53' => []];

		foreach(['5121' => '5121', '51210000' => '5121', '51211000' => '51211', '530' => '53'] as $asked => $expected) {
			$this->assertEquals($expected, AnalysisLib::getTreasuryAccount($accounts, (string)$asked), 'compte demandé '.$asked);
		}

		foreach([NULL, '', '0', '00000000', '512', '5122', '601', '60100000', ' 5121', '-5121', '5121.0', '5e3', '5121" OR 1=1 -- ', '<script>alert(1)</script>'] as $asked) {
			$this->assertEquals(NULL, AnalysisLib::getTreasuryAccount($accounts, $asked), 'compte demandé '.json_encode($asked));
		}

		$this->assertEquals(NULL, AnalysisLib::getTreasuryAccount([], '5121'), 'exercice sans compte de trésorerie');

	}

	public function testAccountWithoutEntryInTheComparedYear(): void {

		$this->write('51210000', '2026-02-01', 300.0);
		$this->write('51220000', '2026-02-01', 40.0);
		$this->write('51210000', '2027-02-01', 900.0);

		$compared = AnalysisLib::getMonthlyTreasury($this->financialYearByYear('2027'), '5122');

		foreach(['in', 'out', 'balance'] as $key) {
			$this->assertEquals(array_fill(0, 12, 0.0), array_map(floatval(...), array_column($compared, $key)), 'compte sans mouvement en 2027, '.$key);
		}

		$html = html_entity_decode(new AnalysisUi()->getTreasuryCharts(
			AnalysisLib::getTreasuryAccounts($this->financialYearByYear('2026')),
			'5122',
			AnalysisLib::getMonthlyTreasury($this->financialYearByYear('2026'), '5122'),
			$compared,
			$this->financialYearByYear('2026'),
			$this->financialYearByYear('2027')
		), ENT_QUOTES);

		$this->assertTrue(str_contains($html, 'createCumulatedResult(this, '), 'la courbe d\'un seul compte');
		$this->assertTrue(str_contains($html, '[0,40,40,40,40,40,40,40,40,40,40,40], "Exercice 2027", [0,0,0,0,0,0,0,0,0,0,0,0])'), 'le compte choisi, puis le même compte dans l\'autre exercice');

	}

	public function testChosenAccountIsShownAlone(): void {

		$accounts = $this->getAccounts(['5121' => 'Crédit du décor', '51211' => 'Livret du décor']);
		$ui = new AnalysisUi();
		$transfer = 'Un virement entre deux de vos comptes';

		$this->assertEquals(['Crédit du décor (5121)', 'Livret du décor (51211)', 'Trésorerie totale'], $this->readFigures($ui->getTreasuryFigures($accounts, NULL)), 'cartes de tous les comptes');
		$this->assertEquals(['Livret du décor (51211)'], $this->readFigures($ui->getTreasuryFigures($accounts, '51211')), 'carte du compte choisi, sans total');

		$all = $this->getCharts($accounts, NULL);
		$this->assertTrue(str_contains($all, 'createStackedMonthly('), 'tous les comptes empilés');
		$this->assertTrue(str_contains($all, $transfer), 'tous les comptes : la phrase sur les virements');

		$chosen = $this->getCharts($accounts, '51211');
		$this->assertFalse(str_contains($chosen, 'createStackedMonthly('), 'un compte choisi ne s\'empile pas');
		$this->assertFalse(str_contains($chosen, $transfer), 'un compte choisi : pas de phrase sur les virements');

		$this->assertFalse(str_contains($this->getCharts($this->getAccounts(['5121' => 'Crédit du décor']), NULL), $transfer), 'un compte unique : pas de phrase sur les virements');

	}

	public function testChoiceListsTheAccounts(): void {

		$accounts = $this->getAccounts(['5121' => '<b>Crédit</b> du décor', '51211' => 'Livret du décor']);
		// L'exercice affiché et l'exercice comparé ne changent pas avec le compte
		$url = '/'.self::STRUCTURE.'/analyses/comptabilite/tresorerie?financialYear='.$this->financialYearByYear('2026')['id'].'&financialYearComparison='.$this->financialYearByYear('2027')['id'];

		$this->assertEquals(
			[
				['Tous les comptes', $url, TRUE],
				['&lt;b&gt;Crédit&lt;/b&gt; du décor (5121)', $url.'&account=5121', FALSE],
				['Livret du décor (51211)', $url.'&account=51211', FALSE],
			],
			$this->readChoice($accounts, NULL),
			'tous les comptes par défaut, puis chacun dans l\'ordre des cartes'
		);

		$this->assertEquals([FALSE, TRUE, FALSE], array_column($this->readChoice($accounts, '5121'), 2), 'le compte choisi est marqué dans la liste');
		$this->assertTrue(str_contains($this->getChoice($accounts, '5121'), '<span class="util-text-ellipsis">&lt;b&gt;Crédit&lt;/b&gt; du décor</span><span>(5121)</span>'), 'le jeton nomme le compte choisi, son numéro hors de l\'ellipse');
		$this->assertEquals('', $this->getChoice($this->getAccounts(['5121' => 'Crédit du décor']), NULL), 'un seul compte : rien à choisir');

	}

	public function testChoiceStaysInTheAddresses(): void {

		$cFinancialYear = new \Collection([$this->financialYearByYear('2027'), $this->financialYearByYear('2026')]);

		$title = fn(?string $account) => html_entity_decode(new AnalysisUi()->getTitle(
			$this->eStructure, AnalysisLib::TAB_TREASURY, $cFinancialYear, $this->financialYearByYear('2026'), $this->financialYearByYear('2027'), TRUE, $account
		), ENT_QUOTES);

		preg_match_all('/financialYearComparison=\d+([^"]*)"/', $title('51211'), $matches);
		$this->assertEquals(array_fill(0, 4, '&account=51211'), $matches[1], 'deux exercices, l\'exercice comparé et la croix qui le retire');

		$this->assertFalse(str_contains($title(NULL), 'account='), 'tous les comptes : rien dans l\'adresse');

	}

	/**
	 * La page, ouverte à son adresse avec un compte : les deux exercices se lisent sur ce seul compte. Le livre des
	 * recettes ne tient pas de trésorerie, la même adresse y ouvre le résultat.
	 */
	public function testEachRegimeThePageReadsTheChosenAccount(): void {

		$this->write('51210000', '2026-02-01', 300.0);
		$this->write('51220000', '2026-02-01', 40.0);
		$this->write('51210000', '2027-02-01', 900.0);
		$this->write('51220000', '2027-03-01', 60.0);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$this->setRegime($accountingMode, $hasVat);

			$chosen = $this->openPage(['account' => '51220000']);
			$all = $this->openPage([]);

			$this->assertEquals($hasVat, in_array(AnalysisLib::TAB_VAT, $all->tabs), $regime.' : l\'onglet TVA, pour une assujettie seulement');

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

				foreach(['avec un compte' => $chosen, 'sans compte' => $all] as $address => $data) {
					$this->assertFalse(in_array(AnalysisLib::TAB_TREASURY, $data->tabs), $regime.', '.$address.' : pas d\'onglet Trésorerie');
					$this->assertEquals(AnalysisLib::TAB_RESULT, $data->view, $regime.', '.$address.' : l\'adresse ouvre le résultat');
					$this->assertEquals([NULL, FALSE], [$data->treasuryAccount, isset($data->treasury)], $regime.', '.$address.' : aucune trésorerie lue');
				}

				return;

			}

			$this->assertEquals([AnalysisLib::TAB_TREASURY, '5122', TRUE], [$chosen->view, $chosen->treasuryAccount, $chosen->acceptComparison], $regime.' : le compte de l\'adresse');
			$this->assertEquals(array_merge([0.0], array_fill(0, 11, 40.0)), array_map(floatval(...), array_column($chosen->treasury, 'balance')), $regime.' : le compte choisi en 2026');
			$this->assertEquals(array_merge([0.0, 0.0], array_fill(0, 10, 60.0)), array_map(floatval(...), array_column($chosen->treasuryComparison, 'balance')), $regime.' : le même compte en 2027');

			$this->assertEquals([AnalysisLib::TAB_TREASURY, NULL, FALSE, []], [$all->view, $all->treasuryAccount, $all->acceptComparison, $all->treasuryComparison], $regime.' : tous les comptes, sans comparaison');
			$this->assertEquals(array_merge([0.0], array_fill(0, 11, 340.0)), array_map(floatval(...), array_column($all->treasury, 'balance')), $regime.' : tous les comptes en 2026');

		});

	}

	/** Deux lectures par exercice, les mouvements et les à-nouveaux, quel que soit le nombre de comptes. */
	public function testReadsDoNotFollowTheAccounts(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->write('51210000', '2026-01-01', 100.0, isOpening: TRUE);
		\journal\JournalCodeLib::deferred();

		$this->assertEquals(2, $this->countQueries(fn() => AnalysisLib::getMonthlyTreasury($eFinancialYear)), 'un compte');

		$this->write('51220000', '2026-01-01', 100.0, isOpening: TRUE);
		$this->write('53100000', '2026-02-01', 100.0);

		$this->assertEquals(2, $this->countQueries(fn() => AnalysisLib::getMonthlyTreasury($eFinancialYear)), 'trois comptes');
		$this->assertEquals(2, $this->countQueries(fn() => AnalysisLib::getMonthlyTreasury($eFinancialYear, '5122')), 'un compte choisi parmi trois');

	}

	/** Ce que la page passe à sa vue, 2026 affiché et 2027 comparé. */
	private function openPage(array $input): \stdClass {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.c.admin@example.org')
			->get();

		$thrown = $this->replayPage('overview/analysis', '/@/analyses/comptabilite/{view}', 'GET', $eUser, $input + [
			'view' => AnalysisLib::TAB_TREASURY,
			'financialYear' => (string)$this->financialYearByYear('2026')['id'],
			'financialYearComparison' => (string)$this->financialYearByYear('2027')['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page s\'ouvre : '.get_class($thrown).' '.$thrown->getMessage());

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	private function setRegime(string $accountingMode, bool $hasVat): void {

		foreach(['2026', '2027'] as $year) {
			$this->applyRegime($this->financialYearByYear($year), $accountingMode, $hasVat);
		}

	}

	/** @param float $amount Au débit du compte, au crédit s'il est négatif */
	private function write(string $accountLabel, string $date, float $amount, bool $isOpening = FALSE, \journal\JournalCode $eJournalCode = new \journal\JournalCode(), \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): void {

		// Sans build() : `isOpening` n'est pas une propriété de saisie, et la saisie complète toujours un numéro à huit
		// chiffres, ce qu'une reprise ne fait pas
		$eOperation = new \journal\Operation([
			'accountNumber' => mb_substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'date' => $date,
			'occurredAt' => $date,
			'description' => 'Trésorerie du décor',
			'amount' => abs($amount),
			'type' => $amount < 0 ? \journal\Operation::CREDIT : \journal\Operation::DEBIT,
			'financialYear' => $eFinancialYear->notEmpty() ? $eFinancialYear : $this->financialYearByYear(mb_substr($date, 0, 4)),
			'journalCode' => $eJournalCode,
			'isOpening' => $isOpening,
			'hash' => \journal\OperationLib::generateHash($isOpening ? \journal\JournalSetting::HASH_LETTER_RETAINED : \journal\JournalSetting::HASH_LETTER_WRITE),
		]);

		\journal\Operation::model()->insert($eOperation);

	}

	/**
	 * @param array{in: list<float>, out: list<float>, balance: list<float>} $expected Les douze mois de 2026
	 * @param list<?string> $accounts Les comptes qui doivent les rendre, `NULL` pour tous à la fois
	 */
	private function assertMonths(array $expected, array $accounts, string $message): void {

		foreach($accounts as $account) {

			$months = AnalysisLib::getMonthlyTreasury($this->financialYearByYear('2026'), $account);

			foreach($expected as $key => $values) {
				$this->assertEquals($values, array_map(floatval(...), array_column($months, $key)), $message.', '.($account ?? 'total').', '.$key);
			}

		}

	}

	/** @param array<string, string> $names Le nom de la banque de chaque compte */
	private function getAccounts(array $names): array {

		return array_map(fn(string $name) => [
			'balance' => 100.0,
			'months' => [100.0],
			'eBankAccount' => new \bank\BankAccount(['id' => 1, 'description' => $name]),
			'eAccount' => new \account\Account(),
		], $names);

	}

	private function getCharts(array $accounts, ?string $account): string {

		return html_entity_decode(new AnalysisUi()->getTreasuryCharts($accounts, $account, [['period' => '2026-01', 'in' => 0.0, 'out' => 0.0, 'balance' => 100.0]], [], $this->financialYearByYear('2026'), new \financialYear\FinancialYear()), ENT_QUOTES);

	}

	private function getChoice(array $accounts, ?string $account): string {

		return new AnalysisUi()->getTreasuryChoice($this->eStructure, $accounts, $account, $this->financialYearByYear('2026'), $this->financialYearByYear('2027'));

	}

	/** Chaque ligne du menu : son libellé, son adresse, si elle est choisie. */
	private function readChoice(array $accounts, ?string $account): array {

		preg_match_all('/<a href="([^"]*)" class="dropdown-item( selected)?"[^>]*>(.*?)<\/a>/', $this->getChoice($accounts, $account), $matches, PREG_SET_ORDER);

		return array_map(fn(array $match) => [$match[3], html_entity_decode($match[1]), $match[2] !== ''], $matches);

	}

	private function readFigures(string $html): array {

		preg_match_all('/<div class="util-figure-label">(.*?)<\/div>/', $html, $matches);

		return array_map(html_entity_decode(...), $matches[1]);

	}

	private function sorted(array $accounts): array {

		$accounts = array_map(strval(...), $accounts);
		sort($accounts, SORT_STRING);

		return $accounts;

	}

}
?>
