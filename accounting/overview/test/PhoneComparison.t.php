<?php
namespace overview;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/../../../main/main/test/OmniboxFixture.php';

/**
 * Deux exercices comparés au téléphone, dans les soldes, le compte de résultat, le bilan et le dossier de gestion : chaque
 * rang garde le montant des deux, le sien au bout et l'autre dessous, et la tête dit lequel est lequel. L'écart des soldes
 * prend la teinte de son sens, une charge en hausse étant défavorable. Le bilan montre le net, et le brut sur demande. Le
 * dossier compare au premier exercice celui de l'adresse.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), ou ce que le bureau garde. Un exercice seul et le PDF ne
 * prennent rien de cette lecture. Les montants et les exercices sont écrits à la main, aucune base n'est lue. Le rendu à
 * 360 px et la tête qui colle se jugent dans Chrome.
 *
 * Lancement : dev/test package=overview file=PhoneComparison
 */
class PhoneComparisonTest extends \Test {

	use \main\PhoneFixture;
	use \main\OmniboxFixture;

	/** Un espace insécable sépare les milliers et l'unité, et un tiret insécable les deux années d'un exercice. */
	private const string NOW = 'Exercice 2026';
	private const string BEFORE = '2025';

	private \structure\Structure $eStructure;

	public function setUp(): void {

		$this->eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER, 'legalName' => 'EARL du décor']);
		\structure\Structure::setConnected($this->eStructure);

	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	public function testBalances(): void {

		$html = $this->getBalances($this->getFinancialYear(2025));
		$document = $this->getPhoneDocument($html);

		$this->assertEquals([['', '', self::NOW, self::BEFORE]], $this->getPhoneCompareHeads($document), 'la tête nomme les deux exercices');

		$rows = array_column($this->getRows($document), NULL, 0);

		$this->assertEquals(count(SigLib::ACCOUNTS_ORDER), count($rows), 'un rang par solde');
		$this->assertEquals([
			['Chiffre d\'affaires', '1 200 €', '+20 % 1 000 €', ''],
			['- Charges externes', '300 €', '+50 % 200 €', ''],
			['- Coût d\'achat des marchandises', '90 €', '-10 % 100 €', ''],
			// D'un déficit à un excédent, aucun pourcentage n'a de sens
			['= Résultat net', '-50 €', '400 €', ''],
			['+ Produits financiers', '500 €', 'n.s. 1 €', ''],
		], [
			$rows['Chiffre d\'affaires'],
			$rows['- Charges externes'],
			$rows['- Coût d\'achat des marchandises'],
			array_values(array_filter($rows, fn(string $name) => str_contains($name, 'Résultat net'), ARRAY_FILTER_USE_KEY))[0],
			$rows['+ Produits financiers'],
		], 'le montant de l\'exercice, et celui d\'avant après son écart');

		$tones = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {
			$variation = $row->querySelector('.util-variation');
			if($variation !== NULL) {
				$tones[$this->getPhoneText($row->querySelector('.util-list-subject'))] = $variation->classList->contains('util-variation-up') ? 'bon' : ($variation->classList->contains('util-variation-down') ? 'mauvais' : 'neutre');
			}
		}

		$this->assertEquals(['bon', 'mauvais', 'bon'], [$tones['Chiffre d\'affaires'], $tones['- Charges externes'], $tones['- Coût d\'achat des marchandises']], 'une charge qui monte est défavorable, une charge qui baisse favorable');

		$text = $this->getPhoneText($this->getDesktopDocument($html)->querySelector('table'));

		foreach(['Répartition (%)', 'Variation (€)', 'Variation (%)', '200 €'] as $value) {
			$this->assertTrue(str_contains($this->normalize($text), $value), 'le bureau garde '.$value);
		}

		$this->assertFalse(str_contains($this->getPhoneText($document->body), 'Répartition'), 'le téléphone laisse la répartition au bureau');

	}

	/** Un montant négatif se lit en rouge, dans l'exercice comme dans celui d'avant, et lui seul. */
	public function testNegativeBalancesAreRed(): void {

		$html = $this->getBalances($this->getFinancialYear(2025));

		foreach(['au téléphone' => $this->getPhoneDocument($html), 'à l\'ordinateur' => $this->getDesktopDocument($html)] as $screen => $document) {

			$red = array_map(fn(\Dom\Element $amount) => $this->normalize($this->getPhoneText($amount)), iterator_to_array($document->querySelectorAll('tbody .color-danger')));

			$this->assertEquals(['-20 €', '-50 €'], $red, $screen);

		}

	}

	/** Les lignes à zéro restent repérées : c'est ce que « Masquer les lignes à zéro » cache. */
	public function testEmptyBalancesCanStillBeHidden(): void {

		$css = \dev\CssLib::parse(file_get_contents(LIME_DIRECTORY.'/accounting/overview/static/css/sig.css'));
		$selectors = array_column(array_filter($css, fn(array $rule) => $rule['property'] === 'display' and $rule['value'] === 'none'), 'selector');

		$this->assertEquals(1, count($selectors), 'contrôle du décor : la feuille des soldes ne cache que ces lignes');

		$document = $this->getPhoneDocument('<div class="sig-hide-empty">'.$this->getBalances($this->getFinancialYear(2025)).'</div>');
		$hidden = array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('td')), iterator_to_array($document->querySelectorAll($selectors[0])));

		$this->assertTrue(in_array('+ Production vendue', $hidden, TRUE), 'une ligne sans montant se cache');
		$this->assertFalse(in_array('Chiffre d\'affaires', $hidden, TRUE), 'une ligne qui en porte un reste');

	}

	public function testIncomeStatement(): void {

		$document = $this->getPhoneDocument($this->getIncomeStatement($this->getFinancialYear(2025)));

		$this->assertEquals([
			['Charges', '', self::NOW, self::BEFORE],
			['Produits', '', self::NOW, self::BEFORE],
		], $this->getPhoneCompareHeads($document), 'chaque tableau dit son côté et ses deux exercices');

		$rows = $this->getRows($document);

		$this->assertTrue(in_array(['Achats de semences', '300 €', '250 €', ''], $rows, TRUE), 'une charge');
		$this->assertTrue(in_array(['Ventes de légumes', '900 €', '700 €', ''], $rows, TRUE), 'un produit');
		$this->assertEquals([['300 €', '250 €'], ['900 €', '700 €']], array_map(fn(array $row) => [$row[1], $row[2]], array_values(array_filter($rows, fn(array $row) => str_starts_with($row[0], 'Total') and str_contains($row[0], 'exploitation')))), 'les totaux d\'exploitation');
		$this->assertEquals([['Résultat de l\'exercice (bénéfice)', '600 €', '450 €', '']], array_values(array_filter($rows, fn(array $row) => str_starts_with($row[0], 'Résultat'))), 'le résultat, du côté qui équilibre les deux');

		foreach($rows as $row) {
			$this->assertDiffer('', $row[0], 'chaque rang a son nom : '.implode(', ', $row));
		}

		$numbers = array_map(fn(\Dom\Element $cell) => mb_substr($this->getPhoneText($cell), 0, 4), iterator_to_array($document->querySelectorAll('.util-table-stack-lead > td:first-child')));

		$this->assertEquals(['6011', '7011'], $numbers, 'le numéro du compte précède son libellé');

	}

	public function testBalanceSheet(): void {

		$eFinancialYearBefore = $this->getFinancialYear(2025);

		$html = $this->getBalanceSheet($eFinancialYearBefore);
		$document = $this->getPhoneDocument($html);

		$this->assertEquals([
			['Actif', 'Net', self::NOW, self::BEFORE],
			['Passif', 'Net', self::NOW, self::BEFORE],
		], $this->getPhoneCompareHeads($document), 'la tête dit que les montants sont nets');

		$rows = $this->getRows($document);

		$this->assertEquals(2, count(array_filter($rows, fn(array $row) => $row[1] === '7 000 €' and $row[2] === '8 000 €' and $row[3] === '' and str_contains($row[0], 'Total') === FALSE)), 'l\'immobilisation à l\'actif, le capital au passif, au net des deux exercices');

		$desktop = $this->normalize($this->getPhoneText($this->getDesktopDocument($html)->body));

		foreach(['Brut', 'Amort. et dépr.', '10 000 €', '-3 000 €'] as $value) {
			$this->assertFalse(str_contains($this->normalize($this->getPhoneText($document->body)), $value), 'le téléphone ne montre pas '.$value);
			$this->assertTrue(str_contains($desktop, $value), 'le bureau garde '.$value);
		}

		foreach([[$eFinancialYearBefore, '8 000 €'], [new \financialYear\FinancialYear(), '']] as [$eFinancialYearComparison, $before]) {

			$html = $this->getBalanceSheet($eFinancialYearComparison, gross: TRUE);
			$details = array_filter($this->getRows($this->getPhoneDocument($html)), fn(array $row) => $row[3] !== '');

			$this->assertEquals(1, count(array_filter($details, fn(array $row) => array_slice($row, 1) === ['7 000 €', $before, 'Brut 10 000 € · Amort. et dépr. -3 000 €'] and str_contains($row[0], 'Total') === FALSE)), 'demandés, le brut et les amortissements se lisent sous l\'immobilisation, avec leur nom');
			$this->assertFalse(str_contains($this->getPhoneText($this->getDesktopDocument($html)->body), '·'), 'le bureau les garde en colonnes, sans les redire');

		}

	}

	/** La part des dettes à plus et à moins d'un an se lit pour les deux exercices, un tiret quand elle n'est pas saisie. */
	public function testDebtTerm(): void {

		$current = ['beyond' => 200.0, 'below' => 300.0, 'isAuto' => FALSE];

		foreach([
			[['beyond' => 150.0, 'below' => 450.0, 'isAuto' => FALSE], '150 €', '450 €'],
			[['beyond' => NULL, 'below' => NULL, 'isAuto' => FALSE], '—', '—'],
		] as [$comparison, $beyond, $below]) {

			$sheet = $this->getSheet(['164' => [500.0, 600.0]]);
			$sheet['debtTerm'] = ['isShown' => TRUE, 'current' => $current, 'comparison' => $comparison];

			$html = $this->getBalanceSheet($this->getFinancialYear(2025), sheet: $sheet, debtTermCurrent: $current + ['prefill' => NULL, 'eFinancialYearNext' => new \financialYear\FinancialYear(), 'loans' => []]);
			$rows = array_values(array_filter($this->getRows($this->getPhoneDocument($html)), fn(array $row) => str_starts_with($row[0], 'Dont à')));

			$this->assertEquals([
				['Dont à plus d\'un an', '200 €', $beyond, ''],
				['Dont à moins d\'un an', '300 €', $below, ''],
			], $rows);

		}

	}

	/** Un exercice seul garde son tableau, au net sous 768 px : la recherche y propose le brut, et non de le retirer. */
	public function testABalanceSheetAlone(): void {

		$html = $this->getBalanceSheet(new \financialYear\FinancialYear());

		foreach(['au téléphone' => [$this->getPhoneDocument($html), FALSE], 'à l\'ordinateur' => [$this->getServedDocument($html), TRUE]] as $screen => [$document, $hasGross]) {

			$text = $this->normalize($this->getPhoneText($document->body));

			$this->assertTrue(str_contains($text, '7 000 €'), $screen.' : le net');
			$this->assertEquals([$hasGross, $hasGross], [str_contains($text, 'Brut'), str_contains($text, '10 000 €')], $screen.' : le brut');

		}

	}

	/** De 576 à 767 px, l'en-tête et les montants d'un exercice seul quittent ensemble le brut et les amortissements. */
	public function testABalanceSheetAloneBelowTheDesktop(): void {

		$document = $this->getServedDocument($this->getBalanceSheet(new \financialYear\FinancialYear()));

		// Ce que reboot.css cache à ces largeurs, où hide-xs-down ne cache plus rien
		foreach($document->querySelectorAll('.hide-sm-down, .hide-md-down, .hide-lg-down, .hide-sm-up') as $node) {
			$node->remove();
		}

		$rows = array_map(fn(\Dom\Element $row) => array_map(fn(\Dom\Element $cell) => $this->normalize($this->getPhoneText($cell)), iterator_to_array($row->children)), iterator_to_array($document->querySelector('table')->querySelectorAll('tr')));

		$this->assertEquals([['Actif', 'Exercice 2026'], ['Net']], array_slice($rows, 0, 2), 'la tête ne garde que le net');

		$amounts = array_values(array_filter($rows, fn(array $row) => array_any($row, fn(string $cell) => str_ends_with($cell, '€'))));

		$this->assertTrue(in_array('7 000 €', array_column($amounts, 1), TRUE), 'contrôle du décor : un poste amorti, dont le net diffère du brut');

		foreach($amounts as $row) {
			$this->assertEquals(2, count($row), $row[0].' : un seul montant, le net');
		}

	}

	/** « Net uniquement » l'emporte : aucun brut, même demandé, à aucune largeur. */
	public function testNetOnlyKeepsTheGrossAway(): void {

		$html = $this->getBalanceSheet($this->getFinancialYear(2025), gross: TRUE, netOnly: TRUE);

		$this->assertTrue(str_contains($this->normalize($html), '7 000 €'), 'contrôle du décor : le bilan porte ses montants nets');
		$this->assertFalse(str_contains($this->normalize($html), '10 000 €'), 'aucun brut');

	}

	/** Le panneau d'un poste d'actif montre toujours son brut : c'est là qu'on vient le lire. */
	public function testPostPanel(): void {

		$sheet = $this->getSheet();
		$getPost = fn(string $side) => array_values(array_filter($sheet[$side], fn(array $row) => $row['type'] === 'post' and $row['currentNet'] !== 0.0))[0];
		$getBody = fn(string $side, \financialYear\FinancialYear $eFinancialYearComparison) => new BalanceSheetModelUi()->getPost($this->eStructure, $this->getFinancialYear(2026), $eFinancialYearComparison, BalanceSheetModelLib::AGRICULTURAL, $side, $getPost($side), new \Collection())->body;

		foreach([[$this->getFinancialYear(2025), '8 000 €', 'Net 2025'], [new \financialYear\FinancialYear(), '', '']] as [$eFinancialYearComparison, $before, $head]) {

			$document = $this->getPhoneDocument($getBody(BalanceSheetModelLib::ASSETS, $eFinancialYearComparison));

			$this->assertEquals([['Compte', '', 'Net 2026', $head]], $this->getPhoneCompareHeads($document));

			$rows = $this->getRows($document);

			$this->assertEquals(2, count($rows), 'le compte et le total du poste');

			foreach($rows as $row) {
				$this->assertEquals(['7 000 €', $before, 'Brut 10 000 € · Amort. et dépr. -3 000 €'], array_slice($row, 1));
			}

		}

		$rows = $this->getRows($this->getPhoneDocument($getBody(BalanceSheetModelLib::LIABILITIES, $this->getFinancialYear(2025))));

		$this->assertTrue($rows !== [], 'contrôle du décor : un poste de passif');

		foreach($rows as $row) {
			$this->assertEquals(['7 000 €', '8 000 €', ''], array_slice($row, 1), 'un poste de passif n\'a pas de brut');
		}

	}

	public function testManagementFile(): void {

		// Hors de la liste, l'exercice qui suit le premier
		foreach([1 => 1, 2 => 2, 0 => 1, 3 => 1, -1 => 1] as $asked => $shown) {

			$html = $this->getReceipts(3, $asked);
			$document = $this->getPhoneDocument($html);
			$row = $document->querySelector('.util-table-compare > thead > .util-table-stack-head');

			$this->assertEquals((2026 - $shown).', 12 mois', $this->getPhoneText($row->querySelector('.dropdown-toggle')), $asked.' : l\'exercice comparé, dans la tête');
			$this->assertTrue(str_starts_with($this->getPhoneText($row), 'Exercice 2026, 12 mois'), $asked.' : le premier exercice');

			$this->assertEquals([
				['Recettes', '1 000 €', (1000 + $shown).' €'],
				['Dépenses', '400 €', (400 + $shown).' €'],
			], array_map(fn(array $cells) => [$cells[0], $cells[1], str_replace(' ', '', mb_substr($cells[2], 0, -2)).' €'], array_slice($this->getRows($document), 0, 2)), $asked.' : ses montants');

			$desktop = $this->normalize($this->getPhoneText($this->getDesktopDocument($html)->querySelector('table')));

			foreach(['1 000 €', '1 001 €', '1 002 €', 'Exercice 2024'] as $value) {
				$this->assertTrue(str_contains($desktop, $value), $asked.' : le bureau garde '.$value);
			}

		}

		$links = [];

		foreach($this->getPhoneDocument($this->getReceipts(3, 2))->querySelectorAll('.dropdown-item') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY) ?? '', $query);
			$links[$this->getPhoneText($link)] = [$query['comparison'] ?? NULL, $link->classList->contains('selected')];
		}

		$this->assertEquals(['Exercice 2025, 12 mois' => ['1', FALSE], 'Exercice 2024, 12 mois' => ['2', TRUE]], $links, 'le menu propose chaque exercice à comparer, celui qu\'on lit marqué');

		$this->assertEquals([['', '', 'Exercice 2026, 12 mois', '2025, 12 mois']], $this->getPhoneCompareHeads($this->getPhoneDocument($this->getReceipts(2, 1))), 'deux exercices n\'ont rien à choisir');
		$this->assertEquals(0, $this->getServedDocument($this->getReceipts(2, 1))->querySelectorAll('.dropdown-item')->length, 'et aucun menu');

	}

	/**
	 * Un exercice dont l'assujettissement à la TVA change ne se compare à aucun autre (`ManagementFileLib::getHistory()`) :
	 * il garde son tableau, et l'en-tête de sa colonne dit la base de ses montants. `hasVat` est le régime qui suit la date.
	 */
	public function testVatChangeOfAnExerciseAlone(): void {

		$document = $this->getPhoneDocument($this->getReceipts(1, 1, [['date' => '2026-05-31', 'hasVat' => TRUE]]));

		$this->assertEquals(['Exercice 202612 moisTTC jusqu\'au 31/05/2026, HT ensuite'], $this->getPhoneHead($document));

	}

	/** Les amortissements à venir n'ont que des exercices sans fiche : leur rang les choisit comme les autres. */
	public function testProjection(): void {

		$getHtml = fn(int $comparison) => new ManagementFileUi()->display($this->getStructure(), [
			'cFinancialYearHistory' => new \Collection(),
			'values' => [],
			'historyStop' => NULL,
			'loanStatement' => NULL,
			'projection' => [
				'empty' => NULL,
				'periods' => array_map(fn(int $year) => new \financialYear\FinancialYear(['id' => NULL, 'startDate' => $year.'-01-01', 'endDate' => $year.'-12-31']), range(2027, 2031)),
				'accounts' => ['21540000' => ['accountLabel' => '21540000', 'accountDescription' => 'Matériel <b>', 'amounts' => [240.0, 230.0, 220.0, 210.0, 0.0]]],
				'totals' => [240.0, 230.0, 220.0, 210.0, 0.0],
			],
		], [ManagementFileLib::PAGE_PROJECTION], ManagementFileLib::PAGE_PROJECTION, FALSE, FALSE, $comparison);

		foreach([1 => ['2028', '230 €'], 4 => ['2031', '0 €'], 5 => ['2028', '230 €']] as $asked => [$year, $amount]) {

			$document = $this->getPhoneDocument($getHtml($asked));

			$this->assertEquals($year, $this->getPhoneText($document->querySelector('thead .dropdown-toggle')), $asked.' : l\'exercice comparé');
			$this->assertEquals([
				['21540000 Matériel <b>', '240 €', $amount, ''],
				['= Total des dotations', '240 €', $amount, ''],
			], $this->getRows($document), $asked.' : ses dotations');

		}

	}

	/** Un exercice seul n'a rien à comparer : ni tête ni rang du téléphone. */
	public function testAnExerciseAlone(): void {

		$eFinancialYearEmpty = new \financialYear\FinancialYear();

		foreach([
			'les soldes' => $this->getBalances($eFinancialYearEmpty),
			'le compte de résultat' => $this->getIncomeStatement($eFinancialYearEmpty),
			'le bilan' => $this->getBalanceSheet($eFinancialYearEmpty),
			'le dossier' => $this->getReceipts(1, 1),
		] as $name => $html) {

			$document = $this->getServedDocument($html);

			$this->assertTrue(preg_match('/[0-9] €/', $this->normalize($this->getPhoneText($document->body))) === 1, 'contrôle du décor : '.$name.' porte des montants');
			$this->assertEquals([], $this->getPhoneCompareHeads($document), $name);
			$this->assertEquals(0, $document->querySelectorAll('.util-table-stack, .util-table-stack-card-only')->length, $name.' : aucun rang du téléphone');

		}

	}

	/** Le PDF rend les mêmes tableaux sans rien de la lecture au téléphone. */
	public function testThePdfHasNoneOfIt(): void {

		$ui = new SigUi();

		$balances = '<table>'.$ui->getTHead($this->getFinancialYear(2026), $this->getFinancialYear(2025), 'pdf').$ui->getTBody($this->getFinancialYear(2026), $this->getFinancialYear(2025), $this->getBalancesValues(), 'pdf').'</table>';

		$receipts = new \ReflectionMethod(ManagementFileUi::class, 'getReceipts')->invoke(new ManagementFileUi(), ...$this->getReceiptsArguments(3), isPdf: TRUE);

		foreach(['les soldes' => [$balances, '1 000 €'], 'le dossier' => [$receipts, '1 002 €']] as $name => [$html, $amount]) {

			$this->assertTrue(str_contains($this->normalize($html), $amount), 'contrôle du décor : '.$name.' porte '.$amount);

			foreach(['util-table-', 'util-list-', 'util-variation', 'dropdown'] as $class) {
				$this->assertFalse(str_contains($html, $class), $name.' : '.$class);
			}

		}

	}

	/**
	 * Le brut se retire à l'ordinateur et s'ajoute au téléphone : chaque largeur propose le choix qui change ce qu'elle
	 * montre.
	 */
	public function testTheSearchProposesWhatChangesTheScreen(): void {

		$getHtml = fn(array $search, bool $hasModel = TRUE) => new BalanceSheetUi()->getOmnibox(new \Search($search), new \Collection(), $this->getFinancialYear(2026), new \financialYear\FinancialYear(), FALSE, $hasModel);

		$getScreens = fn(string $html) => array_column(json_decode($this->getServedDocument($html)->querySelector('.util-omnibox')->getAttribute('data-suggestions'), TRUE), 'screen', 'label');
		$getTokens = fn(string $html) => array_map(fn(\Dom\Element $token) => $token->getAttribute('data-label'), iterator_to_array($this->getServedDocument($html)->querySelectorAll('.util-omnibox-token')));

		$this->assertEquals(['Net uniquement' => 'desktop', 'Brut et amortissements' => 'phone'], $getScreens($getHtml([])), 'chacun son choix');
		$this->assertEquals([], $getScreens($getHtml([], FALSE)), 'sans modèle, « Net uniquement » vaut partout');

		$html = $getHtml(['gross' => TRUE]);

		$this->assertEquals([[], ['Brut et amortissements']], [$getScreens($html), $getTokens($html)], 'le brut demandé est un jeton');

		foreach([TRUE, FALSE] as $isPhone) {
			$this->assertTrue(array_key_exists('Net uniquement', $this->typeOmnibox($html, [''], $isPhone)[0]['lines'] ?? []), '« Net uniquement » le retire, '.($isPhone ? 'au téléphone' : 'à l\'ordinateur'));
		}

		$this->assertEquals(['Net uniquement'], $getTokens($getHtml(['netOnly' => TRUE, 'gross' => TRUE])), '« Net uniquement » l\'emporte');

		foreach(['Net uniquement' => FALSE, 'Brut et amortissements' => TRUE] as $label => $isPhone) {

			$lines = array_keys($this->typeOmnibox($getHtml([]), [''], $isPhone)[0]['lines'] ?? []);

			$this->assertEquals([$label], array_values(array_intersect($lines, ['Net uniquement', 'Brut et amortissements'])), $isPhone ? 'au téléphone' : 'à l\'ordinateur');

		}

	}

	/** @return array[] Par rang du téléphone, son nom, son montant, ce qui se lit dessous, et le détail de sa dernière rangée. */
	private function getRows(\Dom\HTMLDocument $document): array {

		return array_map(fn(\Dom\Element $row) => array_map(
			fn(string $selector) => $this->normalize($this->getPhoneText($row->querySelector($selector))),
			['.util-list-subject', '.util-table-stack-action-text', '.util-table-compare-before', '.util-table-row-detail']
		), array_values(array_filter(
			iterator_to_array($document->querySelectorAll('.util-table-compare > tbody > tr')),
			fn(\Dom\Element $row) => $row->querySelector('.util-table-stack-action-text') !== NULL
		)));

	}

	/** Les espaces insécables d'un montant s'écrivent ici comme les autres. */
	private function normalize(string $text): string {
		return preg_replace('/[\x{00A0}\x{202F}]|&nbsp;/u', ' ', $text);
	}

	private function getBalances(\financialYear\FinancialYear $eFinancialYearComparison): string {

		$values = $this->getBalancesValues();

		if($eFinancialYearComparison->empty()) {
			unset($values[2025]);
		}

		return new SigUi()->display($this->getStructure(), $values, $this->getFinancialYear(2026), $eFinancialYearComparison);

	}

	private function getBalancesValues(): array {

		$values = [];

		foreach([
			2026 => [SigLib::CHIFFRE_AFFAIRES => 1200.0, SigLib::CHARGES_EXTERNES => 300.0, SigLib::COUT_ACHAT_MARCHANDISES => 90.0, SigLib::PRODUITS_FINANCIERS => 500.0, SigLib::EBE => 30.0, SigLib::RESULTAT_NET => -50.0],
			2025 => [SigLib::CHIFFRE_AFFAIRES => 1000.0, SigLib::CHARGES_EXTERNES => 200.0, SigLib::COUT_ACHAT_MARCHANDISES => 100.0, SigLib::PRODUITS_FINANCIERS => 1.0, SigLib::EBE => -20.0, SigLib::RESULTAT_NET => 400.0],
		] as $year => $amounts) {
			$values[$year] = $amounts + array_fill_keys(SigLib::ACCOUNTS_ORDER, 0.0);
		}

		return $values;

	}

	private function getIncomeStatement(\financialYear\FinancialYear $eFinancialYearComparison): string {

		$getLines = fn(string $class, float $current, float $comparison) => ['operating' => [['class' => $class, 'current' => $current, 'comparison' => $comparison]], 'financial' => [], 'exceptional' => []];

		$cAccount = new \Collection();
		$cAccount['6011'] = new \account\Account(['id' => 1, 'class' => '6011', 'description' => 'Achats de semences']);
		$cAccount['7011'] = new \account\Account(['id' => 2, 'class' => '7011', 'description' => 'Ventes de légumes']);

		return new IncomeStatementUi()->getTable($this->getStructure(), $eFinancialYearComparison, $this->getFinancialYear(2026), ['expenses' => $getLines('6011', 300.0, 250.0), 'incomes' => $getLines('7011', 900.0, 700.0)], $cAccount);

	}

	private function getBalanceSheet(\financialYear\FinancialYear $eFinancialYearComparison, bool $gross = FALSE, bool $netOnly = FALSE, ?array $sheet = NULL, ?array $debtTermCurrent = NULL): string {

		return new BalanceSheetModelUi()->getTable(
			$this->getStructure(), $this->getFinancialYear(2026), $eFinancialYearComparison, BalanceSheetModelLib::AGRICULTURAL, $sheet ?? $this->getSheet(), new \Collection(),
			\financialYear\DocumentLib::CLOSING, FALSE, $netOnly, FALSE, $debtTermCurrent, FALSE, $gross
		);

	}

	/**
	 * Un tracteur de 10 000 € amorti de 3 000 €, 8 000 € l'exercice d'avant, face au capital.
	 *
	 * @param array<int, array{0: float, 1: float}> $debts Par compte, son solde et celui d'avant
	 */
	private function getSheet(array $debts = []): array {

		$getLine = fn(string $class, float $brut, float $depreciation, float $comparison) => [$class => [
			'class' => $class, 'description' => 'Compte '.$class,
			'currentBrut' => $brut, 'currentDepreciation' => $depreciation, 'currentNet' => $brut + $depreciation,
			'comparisonBrut' => $comparison, 'comparisonDepreciation' => 0.0, 'comparisonNet' => $comparison,
		]];

		return BalanceSheetModelLib::distribute(BalanceSheetModelLib::AGRICULTURAL, $this->getFinancialYear(2026), [
			'fixedAssets' => $getLine('215', 10000.0, -3000.0, 8000.0),
			'currentAssets' => [],
			'equity' => $getLine('101', 7000.0, 0.0, 8000.0),
			'provisions' => [],
			'debts' => array_merge([], ...array_map(fn(int $class, array $amounts) => $getLine((string)$class, $amounts[0], 0.0, $amounts[1]), array_keys($debts), $debts)),
		], ['current' => NULL, 'comparison' => NULL]) + ['debtTerm' => NULL];

	}

	private function getReceipts(int $count, int $comparison, array $vatChanges = []): string {

		[$cFinancialYearHistory, $values, $historyStop] = $this->getReceiptsArguments($count, $vatChanges);

		// La page de l'argent du livre des recettes : la même forme, sans la présentation de l'exercice que porte « Les recettes »
		$ui = new ManagementFileUi();
		new \ReflectionProperty(ManagementFileUi::class, 'comparison')->setValue($ui, $comparison);

		return new \ReflectionMethod(ManagementFileUi::class, 'getReceipts')->invoke($ui, $cFinancialYearHistory, $values, $historyStop, FALSE);

	}

	/** L'exercice de rang N porte N euros de plus que le premier. */
	private function getReceiptsArguments(int $count, array $vatChanges = []): array {

		$cFinancialYearHistory = new \Collection();
		$values = [];

		for($rank = 0; $rank < $count; $rank++) {

			$cFinancialYearHistory[2026 - $rank] = $this->getFinancialYear(2026 - $rank);
			$values[2026 - $rank] = ['months' => 12, 'hasVat' => TRUE, 'vatChanges' => $vatChanges, 'receipts' => 1000.0 + $rank, 'expenses' => 400.0 + $rank, 'balance' => 600.0, 'aids' => 0.0, 'aidsShare' => NULL];

		}

		return [$cFinancialYearHistory, $values, NULL];

	}

	private function getStructure(): \structure\Structure {
		return new \structure\Structure($this->eStructure->getArrayCopy() + ['eFinancialYear' => $this->getFinancialYear(2026)]);
	}

	private function getFinancialYear(int $year): \financialYear\FinancialYear {

		return new \financialYear\FinancialYear([
			'id' => $year,
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'legalCategory' => 5499,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'status' => \financialYear\FinancialYear::OPEN,
		]);

	}

}
?>
