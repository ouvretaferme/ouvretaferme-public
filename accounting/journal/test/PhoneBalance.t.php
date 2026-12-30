<?php
namespace journal;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La balance au téléphone : un montant par compte, son sens au lieu d'un signe, ce qui reste à justifier, la classe au-dessus
 * de ses comptes, et les totaux. Le bureau garde ses colonnes, que BalanceColumns lit.
 *
 * Les montants sont écrits à la main, tels que TrialBalanceLib les rend : aucune base n'est lue. Le rendu à 360 px se juge
 * dans Chrome.
 *
 * Lancement : dev/test package=journal file=PhoneBalance
 */
class PhoneBalanceTest extends \Test {

	use \main\PhoneFixture;

	public function setUp(): void {
		\structure\Structure::setConnected(new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]));
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	/** Un compte absent de l'exercice affiché y vaut zéro, et un cumul qui solde au centime près n'a pas de sens. */
	public function testEachBalanceSaysItsSense(): void {

		$phone = $this->getPhoneDocument($this->getList([
			'101' => $this->line('101', 'Capital', 0.0, 1234567.89),
			'411' => $this->line('411', 'Clients', 15264.90, 4354.50),
			'445' => $this->line('445', 'Taxes', 0.1 + 0.2, 0.3),
		], ['512' => $this->line('512', 'Banques', 80.0, 0.0)]));

		$this->assertEquals([
			['101', 'Capital', 'créditeur 1 234 567,89 €'],
			['411', 'Clients', 'débiteur 10 910,40 €'],
			['445', 'Taxes', '0,00 €'],
			['512', 'Banques', '0,00 €'],
			['Totaux', 'Débit 15 265,20 €', 'Crédit 1 238 922,69 €', 'créditeur 1 223 657,49 €'],
		], $this->getRows($phone), 'le sens devant chaque solde, rien devant zéro, puis les totaux');

		$this->assertEquals(['Compte Libellé', 'Solde 2026'], $this->getPhoneHead($phone), 'la tête nomme le compte, le libellé et l\'exercice');

	}

	/** De 576 à 767 px, chaque compte garde ses mouvements et son solde de l'exercice d'avant, avec le sens et l'année. */
	public function testAWidePhoneKeepsTheMovementsAndThePreviousYear(): void {

		$html = $this->getList([
			'411' => $this->line('411', 'Clients', 15264.90, 4354.50),
			'512' => $this->line('512', 'Banques', 10.0, 4.0),
			'601' => $this->line('601', 'Achats', 7.0, 0.0),
		], [
			'411' => $this->line('411', 'Clients', 5455.20, 0.0),
			'512' => $this->line('512', 'Banques', 0.0, 2187.0),
		]);

		$this->assertEquals([
			['411', 'Clients', 'débit 15 264,90 €', 'crédit 4 354,50 €', 'débiteur 10 910,40 €', 'débiteur 5 455,20 € en 2025'],
			['512', 'Banques', 'débit 10,00 €', 'crédit 4,00 €', 'débiteur 6,00 €', 'créditeur 2 187,00 € en 2025'],
			['601', 'Achats', 'débit 7,00 €', 'crédit 0,00 €', 'débiteur 7,00 €', '0,00 € en 2025'],
			['Totaux', 'Débit 15 281,90 €', 'Crédit 4 358,50 €', 'débiteur 10 923,40 €', 'débiteur 3 268,20 € en 2025'],
		], $this->getRows($this->getPhoneDocument(str_replace('hide-xs-down', '', $html))), 'les valeurs que seul un téléphone étroit cache');

	}

	/** Une balance filtrée ne s'équilibre pas : son solde total est ce qu'on y cherche. Celui de la balance entière, nul, ne s'écrit pas au téléphone. */
	public function testAFilteredBalanceKeepsItsTotal(): void {

		$clients = $this->line('411', 'Clients', 15264.90, 4354.50);
		$suppliers = $this->line('401', 'Fournisseurs', 100.0, 5552.90);

		foreach([
			[['411' => $clients], [], ['Totaux', 'Débit 15 264,90 €', 'Crédit 4 354,50 €', 'débiteur 10 910,40 €'], ['15 264,90 €', '4 354,50 €', '10 910,40 €', '']],
			[['401' => $suppliers], [], ['Totaux', 'Débit 100,00 €', 'Crédit 5 552,90 €', 'créditeur 5 452,90 €'], ['100,00 €', '5 552,90 €', '', '5 452,90 €']],
			[['411' => $clients], ['411' => $this->line('411', 'Clients', 10.0, 30.0)], ['Totaux', 'Débit 15 264,90 €', 'Crédit 4 354,50 €', 'débiteur 10 910,40 €'], ['15 264,90 €', '4 354,50 €', '10 910,40 €', '', '', '20,00 €']],
			[['401' => $this->line('401', 'Fournisseurs', 0.0, 8.0), '512' => $this->line('512', 'Banques', 8.0, 0.0)], [], ['Totaux', 'Débit 8,00 €', 'Crédit 8,00 €'], ['8,00 €', '8,00 €', '0,00 €', '']],
		] as [$balance, $previous, $phone, $desktop]) {

			$html = $this->getList($balance, $previous);

			$this->assertEquals($phone, array_last($this->getRows($this->getPhoneDocument($html))), 'au téléphone : '.implode(' ', array_keys($balance)));

			$cells = array_map(fn(\Dom\Element $cell) => preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $this->getPhoneText($cell)), iterator_to_array($this->getDesktopDocument($html)->querySelector('tbody > tr:last-child')->children));

			$this->assertEquals(['', '', 'Totaux', ...$desktop], array_values($cells), 'au bureau, chaque total dans sa colonne : '.implode(' ', array_keys($balance)));

		}

	}

	/** Le solde total de chaque exercice s'écrit selon ce qu'il vaut, sans regarder l'autre : un filtre peut solder l'un et pas l'autre. */
	public function testEachYearDecidesOfItsOwnTotal(): void {

		$settled = ['401' => $this->line('401', 'Fournisseurs', 0.0, 8.0), '512' => $this->line('512', 'Banques', 8.0, 0.0)];
		$owed = ['401' => $this->line('401', 'Fournisseurs', 10.0, 30.0), '512' => $this->line('512', 'Banques', 0.0, 0.0)];

		foreach([
			'année soldée' => [$settled, $owed, ['Totaux', 'Débit 8,00 €', 'Crédit 8,00 €', 'créditeur 20,00 € en 2025']],
			'exercice d\'avant soldé' => [$owed, $settled, ['Totaux', 'Débit 10,00 €', 'Crédit 30,00 €', 'créditeur 20,00 €']],
		] as $case => [$balance, $previous, $expected]) {
			$this->assertEquals($expected, array_last($this->getRows($this->getPhoneDocument(str_replace('hide-xs-down', '', $this->getList($balance, $previous))))), $case.', de 576 à 767 px');
		}

	}

	/** Le montant à justifier se lit quand on le demande, sur les seuls comptes qui en ont un. */
	public function testWhatIsLeftToJustify(): void {

		$balance = [
			'101' => $this->line('101', 'Capital', 0.0, 500.0),
			'606' => $this->line('606', 'Fournitures', 1184.50, 0.0, ['isControlled' => TRUE, 'nonJustified' => 300.50, 'share' => 25.4]),
			'616' => $this->line('616', 'Assurance', 200.0, 0.0, ['isControlled' => TRUE, 'nonJustified' => 0.0, 'share' => 0.0]),
			'627' => $this->line('627', 'Services bancaires', 96.0, 0.0, ['isControlled' => TRUE, 'nonJustified' => 96.0, 'share' => 100.0, 'isAboveThreshold' => TRUE]),
		];

		$this->assertEquals([
			['101', 'Capital', 'créditeur 500,00 €'],
			['606', 'Fournitures', 'débiteur 1 184,50 €', 'à justifier 300,50 €', '25,4 %'],
			['616', 'Assurance', 'débiteur 200,00 €'],
			['627', 'Services bancaires'.s("Au-delà du seuil"), 'débiteur 96,00 €', 'à justifier 96,00 €', '100,0 %'],
			['Totaux', 'Débit 1 480,50 €', 'Crédit 500,00 €', 'débiteur 980,50 €', 'À justifier 396,50 €'],
		], $this->getRows($this->getPhoneDocument($this->getList($balance, proof: 396.50))), 'demandé');

		$this->assertEquals([
			['606', 'Fournitures', 'débiteur 1 184,50 €'],
			['Totaux', 'Débit 1 184,50 €', 'Crédit 0,00 €', 'débiteur 1 184,50 €'],
		], $this->getRows($this->getPhoneDocument($this->getList(['606' => $balance['606']]))), 'non demandé');

	}

	/** La classe ouvre ses comptes au téléphone et les ferme au bureau : chaque largeur ne lit qu'un des deux rangs, au même solde. */
	public function testAClassOpensItsAccountsOnThePhoneAndClosesThemOnTheDesktop(): void {

		$html = $this->getList([
			'101' => $this->line('101', 'Capital', 0.0, 900.0),
			'401' => $this->line('401', 'Fournisseurs', 0.0, 50.0),
			'411' => $this->line('411', 'Clients', 50.0, 0.0),
			'601' => $this->line('601', 'Achats', 250.0, 0.0),
			'606' => $this->line('606', 'Fournitures', 650.0, 0.0),
		], ['701' => $this->line('701', 'Ventes', 0.0, 40.0)], summary: '1');

		$this->assertEquals([
			['1', s("Comptes de capitaux"), 'créditeur 900,00 €'], ['101', 'Capital', 'créditeur 900,00 €'],
			['4', s("Comptes de tiers"), '0,00 €'], ['401', 'Fournisseurs', 'créditeur 50,00 €'], ['411', 'Clients', 'débiteur 50,00 €'],
			['6', s("Comptes de charges"), 'débiteur 900,00 €'], ['601', 'Achats', 'débiteur 250,00 €'], ['606', 'Fournitures', 'débiteur 650,00 €'],
			['7', s("Comptes de produits"), '0,00 €'], ['701', 'Ventes', '0,00 €'],
			['Totaux', 'Débit 950,00 €', 'Crédit 950,00 €'],
		], $this->getRows($this->getPhoneDocument($html)), 'au téléphone');

		$titles = [];

		foreach($this->getPhoneDocument(str_replace('hide-xs-down', '', $html))->querySelectorAll('tbody > tr.tr-title') as $row) {
			$titles[] = preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $this->getPhoneText($row));
		}

		$this->assertEquals([
			'1'.s("Comptes de capitaux").'débit 0,00 € · crédit 900,00 €créditeur 900,00 €0,00 € en 2025',
			'4'.s("Comptes de tiers").'débit 50,00 € · crédit 50,00 €0,00 €0,00 € en 2025',
			'6'.s("Comptes de charges").'débit 900,00 € · crédit 0,00 €débiteur 900,00 €0,00 € en 2025',
			'7'.s("Comptes de produits").'débit 0,00 € · crédit 0,00 €0,00 €créditeur 40,00 € en 2025',
		], $titles, 'un téléphone large ajoute les mouvements de la classe et son solde de l\'exercice d\'avant');

		$names = array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('td:nth-child(2)[colspan]')) ?: $this->getPhoneText($row->querySelector('td:nth-child(3)')), iterator_to_array($this->getDesktopDocument($html)->querySelectorAll('tbody > tr')));

		$this->assertEquals([
			'Capital', s("Comptes de capitaux"), 'Fournisseurs', 'Clients', s("Comptes de tiers"), 'Achats', 'Fournitures', s("Comptes de charges"), 'Ventes', s("Comptes de produits"), 'Totaux',
		], $names, 'au bureau, une fois chacune, après ses comptes');

	}

	/** Le badge garde le menu du compte, et le numéro détaillé son lien, qu'il soit court ou long. */
	public function testEveryNumberKeepsItsGesture(): void {

		foreach(['120', '12000000'] as $detail) {

			$phone = $this->getPhoneDocument($this->getList(['12' => ['accountDetail' => $detail] + $this->line('12', 'Résultat', 0.0, 10.0)]));

			$menu = array_map(fn(\Dom\Element $link) => parse_url($link->getAttribute('href'), PHP_URL_QUERY), iterator_to_array($phone->querySelectorAll('tbody .dropdown-list a')));

			$this->assertEquals(['accountLabel=12', 'accountLabel=12', 'accountLabel=12'], $menu, $detail.' : journal, grand livre et balance du compte');

			$links = array_filter(iterator_to_array($phone->querySelectorAll('tbody td > span > a')), fn(\Dom\Element $link) => $this->getPhoneText($link) === $detail);

			$this->assertEquals(['accountLabel='.$detail], array_values(array_map(fn(\Dom\Element $link) => parse_url($link->getAttribute('href'), PHP_URL_QUERY), $links)), $detail.' : le numéro détaillé mène à ses écritures');

		}

	}

	/** Les cellules de chaque rang que l'écran montre, chacune avec le nom que la carte écrit devant elle ; un menu ne se lit pas. */
	private function getRows(\Dom\HTMLDocument $document): array {

		foreach($document->querySelectorAll('.dropdown-list') as $menu) {
			$menu->remove();
		}

		$rows = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {

			$cells = [];

			foreach($row->children as $cell) {

				$text = preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $this->getPhoneText($cell));

				if($text !== '') {
					$cells[] = trim($cell->getAttribute('data-label').' '.$text);
				}

			}

			$rows[] = $cells;

		}

		return $rows;

	}

	private function getList(array $balance, array $previous = [], string $summary = '', ?float $proof = NULL): string {

		$search = new \Search();
		$search->set('summary', $summary);

		$searchYear = new \Search();
		$searchYear->set('startDate', '');
		$searchYear->set('endDate', '');

		return new BalanceUi()->list(
			$this->getFinancialYear(2026),
			$previous === [] ? new \financialYear\FinancialYear() : $this->getFinancialYear(2025),
			$balance,
			$previous,
			$search,
			['current' => $searchYear, 'previous' => $searchYear],
			hasProof: $proof !== NULL,
			showProof: $proof !== NULL,
			nonJustified: $proof ?? 0.0
		);

	}

	private function line(string $account, string $label, float $debit, float $credit, array $proof = []): array {
		return $proof + ['account' => $account, 'accountLabel' => $label, 'accountDetail' => '', 'debit' => $debit, 'credit' => $credit, 'isControlled' => FALSE, 'isAboveThreshold' => FALSE];
	}

	private function getFinancialYear(int $year): \financialYear\FinancialYear {

		return new \financialYear\FinancialYear([
			'id' => $year,
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
		]);

	}

}
?>
