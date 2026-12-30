<?php
namespace journal;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/../../../main/main/test/ListPressFixture.php';

/**
 * Les comptes de tiers au téléphone et au bureau : le sens de chaque solde, d'un client comme d'un fournisseur, les
 * tranches de retard, les écritures d'un tiers, leur menu et leur case, et le grand livre des tiers.
 *
 * Un signe et un sens ne se lisent pas ensemble : au téléphone un solde inverse dit son sens sans le signe moins, que le
 * bureau garde.
 *
 * Les lignes et les livres sont posés en mémoire, tels que ThirdPartyBalanceLib les rend (ThirdPartyBalance) : rien
 * n'est lu ni écrit en base que la structure du décor. Le script de la sélection
 * tourne dans node, sur des cases simulées. Le rendu à 360 px et l'appui long se jugent dans Chrome.
 *
 * Lancement : dev/test package=journal file=PhoneThirdPartyBalance
 */
class PhoneThirdPartyBalanceTest extends \Test {

	use \main\PhoneFixture;
	use \main\ListPressFixture;

	const DATE = '2026-06-30';

	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F5);
		$this->eStructure['eFinancialYear'] = new \financialYear\FinancialYear(['id' => 91, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31']);

	}

	/** Un client est débiteur d'ordinaire, un fournisseur créditeur ; un solde inverse dit l'autre mot, un solde nul aucun. */
	public function testEachBalanceSaysItsSense(): void {

		$rows = [
			$this->row(11, 'Alpha', ['41100000'], 150.00, 49.50),
			$this->row(12, 'Bravo', ['41100000'], 20.00, 70.00),
			$this->row(13, 'Charlie', ['41100000'], 80.00, 80.00),
		];

		$phone = $this->getPhoneDocument($this->getList(ThirdPartyBalanceLib::CUSTOMER, ThirdPartyBalanceLib::VIEW_BALANCE, $rows));

		$this->assertEquals(['Tiers', 'Soldes au 30/06/2026'], $this->getPhoneHead($phone), 'la tête nomme le tiers et la date, une fois');
		$this->assertEquals([
			['Alpha', '41100000', 'débiteur 100,50 €'],
			['Bravo', '41100000', 'créditeur 50,00 €'],
			['Charlie', '41100000', '0,00 €'],
			['Total', 'débit 250,00 €', 'crédit 199,50 €', 'débiteur 100,50 €', 'créditeur 50,00 €'],
		], $this->getLines($phone), 'clients : normal, inverse, soldé, puis les mouvements et les deux soldes');

		// Le même solde dans le sens du compte est positif chez un fournisseur créditeur.
		$rows = [
			$this->row(21, 'Delta', ['40100000', '40400000'], 10.00, 310.25, ThirdPartyBalanceLib::SUPPLIER),
			$this->row(22, 'Echo', ['40100000'], 35.00, 5.00, ThirdPartyBalanceLib::SUPPLIER),
		];

		$this->assertEquals([
			['Delta', '40100000 40400000', 'créditeur 300,25 €'],
			['Echo', '40100000', 'débiteur 30,00 €'],
			['Total', 'débit 45,00 €', 'crédit 315,25 €', 'débiteur 30,00 €', 'créditeur 300,25 €'],
		], $this->getLines($this->getPhoneDocument($this->getList(ThirdPartyBalanceLib::SUPPLIER, ThirdPartyBalanceLib::VIEW_BALANCE, $rows))), 'fournisseurs : normal puis inverse');

	}

	/** Un total montre toujours ses mouvements, mais ne montre que les soldes qui ont un montant, et un zéro quand tout est soldé. */
	public function testATotalShowsOnlyTheSensesItHas(): void {

		$total = fn(string $side, float $debit, float $credit) => array_last($this->getLines($this->getPhoneDocument($this->getList($side, ThirdPartyBalanceLib::VIEW_BALANCE, [$this->row(11, 'Alpha', ['41100000'], $debit, $credit, $side)]))));

		$this->assertEquals(['Total', 'débit 60,00 €', 'crédit 0,00 €', 'débiteur 60,00 €'], $total(ThirdPartyBalanceLib::CUSTOMER, 60.00, 0.0), 'débiteur seul');
		$this->assertEquals(['Total', 'débit 0,00 €', 'crédit 60,00 €', 'créditeur 60,00 €'], $total(ThirdPartyBalanceLib::SUPPLIER, 0.0, 60.00), 'créditeur seul');
		$this->assertEquals(['Total', 'débit 60,00 €', 'crédit 60,00 €', '0,00 €'], $total(ThirdPartyBalanceLib::CUSTOMER, 60.00, 60.00), 'soldé');

	}

	/** Le compte d'un tiers mène au grand livre de ce compte, chez ce tiers, et celui d'un compte sans fiche au compte entier. */
	public function testAnAccountOpensTheLedgerOfItsThirdParty(): void {

		$rows = [
			$this->row(11, 'Alpha', ['41100000', '41600000'], 100.00, 0.0),
			['eThirdParty' => new \thirdParty\ThirdParty(), 'key' => 'account-41109999', 'name' => NULL] + $this->row(12, 'Bravo', ['41109999'], 40.00, 0.0),
		];

		foreach([ThirdPartyBalanceLib::VIEW_BALANCE, ThirdPartyBalanceLib::VIEW_AGED] as $view) {

			$links = [];

			foreach($this->getPhoneDocument($this->getList(ThirdPartyBalanceLib::CUSTOMER, $view, $rows))->querySelectorAll('tbody a[href*="/grand-livre?"]') as $link) {
				parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
				$links[] = [$this->getPhoneText($link), $query];
			}

			$this->assertEquals([
				['41100000', ['accountLabel' => '41100000', 'thirdParty' => '11']],
				['41600000', ['accountLabel' => '41600000', 'thirdParty' => '11']],
				['41109999', ['accountLabel' => '41109999']],
			], $links, $view.' : chaque compte ouvre le sien');

		}

	}

	/** Les tranches vides ne se lisent pas au téléphone, et celles qui restent font le solde ; le bureau les garde toutes. */
	public function testTheAgesOfABalanceAddUpToIt(): void {

		$rows = [
			['ages' => [0.0, 1153.80, 0.0, 0.0, 2238.40]] + $this->row(11, 'Alpha', ['41100000'], 3392.20, 0.0),
			['ages' => [-50.00, 0.0, 0.0, 0.0, 0.0]] + $this->row(12, 'Bravo', ['41100000'], 0.0, 50.00),
		];

		$html = $this->getList(ThirdPartyBalanceLib::CUSTOMER, ThirdPartyBalanceLib::VIEW_AGED, $rows);
		$phone = $this->getPhoneDocument($html);

		$this->assertEquals(['Tiers', 'Solde au 30/06/2026'], $this->getPhoneHead($phone), 'la tête nomme le tiers et la date');
		$this->assertEquals([
			['Alpha', '41100000', '1 à 30 j 1 153,80 €', 'plus de 90 j 2 238,40 €', 'débiteur 3 392,20 €'],
			['Bravo', '41100000', 'non échu 50,00 €', 'créditeur 50,00 €'],
			['Total', 'non échu, créditeur 50,00 €', '1 à 30 j 1 153,80 €', 'plus de 90 j 2 238,40 €', 'débiteur 3 342,20 €'],
		], $this->getLines($phone), 'chaque tranche qui a un montant, puis le solde et son sens');

		$this->assertEquals([
			['Alpha', '41100000', '0,00 €', '1 153,80 €', '0,00 €', '0,00 €', '2 238,40 €', '3 392,20 €'],
			['Bravo Solde créditeur', '41100000', '-50,00 €', '0,00 €', '0,00 €', '0,00 €', '0,00 €', '-50,00 €'],
			['Total', '', '-50,00 €', '1 153,80 €', '0,00 €', '0,00 €', '2 238,40 €', '3 342,20 €'],
		], $this->getDesktopLines($html), 'au bureau, les cinq tranches et le solde signé');

		$this->assertEquals(
			['Foxtrot', '40100000', 'non échu 1,00 €', '1 à 30 j 2,00 €', '31 à 60 j 3,00 €', '61 à 90 j 4,00 €', 'plus de 90 j 5,00 €', 'créditeur 15,00 €'],
			array_first($this->getLines($this->getPhoneDocument($this->getList(ThirdPartyBalanceLib::SUPPLIER, ThirdPartyBalanceLib::VIEW_AGED, [
				['ages' => [1.00, 2.00, 3.00, 4.00, 5.00]] + $this->row(23, 'Foxtrot', ['40100000'], 0.0, 15.00, ThirdPartyBalanceLib::SUPPLIER),
			])))),
			'chaque tranche sous son nom'
		);

		$supplier = $this->getList(ThirdPartyBalanceLib::SUPPLIER, ThirdPartyBalanceLib::VIEW_AGED, [
			['ages' => [0.0, 0.0, 80.00, 0.0, 0.0]] + $this->row(21, 'Delta', ['40100000'], 0.0, 80.00, ThirdPartyBalanceLib::SUPPLIER),
			['ages' => [0.0, 0.0, -30.00, 0.0, 0.0]] + $this->row(22, 'Echo', ['40100000'], 30.00, 0.0, ThirdPartyBalanceLib::SUPPLIER),
		]);

		$this->assertEquals(['créditeur 80,00 €', 'débiteur 30,00 €', 'créditeur 50,00 €'], array_map(array_last(...), $this->getLines($this->getPhoneDocument($supplier))), 'chez un fournisseur, les sens s\'inversent');

	}

	/** Une écriture dit son mouvement et le solde qu'elle laisse, dans le sens du compte et non dans celui du calcul. */
	public function testAnOperationSaysItsMovementAndTheBalanceItLeaves(): void {

		$customer = $this->book('41100000', 'Clients', [
			$this->line(1, '2026-01-05', 'Vente de janvier', 'FA-1', 100.00, NULL, 100.00, ['dueDate' => '2026-02-04', 'lettering' => 'AA']),
			$this->line(2, '2026-02-03', 'Virement reçu', 'VIR-2', NULL, 130.00, -30.00),
			$this->line(3, '2026-03-01', 'Report', NULL, 30.00, NULL, 0.0, ['dueDate' => '2026-03-31']),
		], ['AA' => ['count' => 1, 'letteredAt' => '2026-02-03']]);

		$html = $this->getOperations(ThirdPartyBalanceLib::CUSTOMER, $customer, FALSE, ['lettered' => '1']);

		$this->assertEquals([
			['41100000 Clients'],
			['05/01/2026', 'FA-1', 'Vente de janvier', 'échéance 04/02/2026', 'AA', 'débit 100,00 €', 'solde débiteur 100,00 €'],
			['03/02/2026', 'VIR-2', 'Virement reçu', 'crédit 130,00 €', 'solde créditeur 30,00 €'],
			['01/03/2026', 'Report', 'échéance 31/03/2026', 'débit 30,00 €', 'solde 0,00 €'],
			['Soldé', '0,00 €'],
		], $this->getLines($this->getPhoneDocument($html)), 'client au téléphone');

		$muted = $this->getPhoneDocument($html)->querySelectorAll('tbody > tr:nth-child(2) > .util-table-stack-muted');
		$this->assertEquals(['05/01/2026', '04/02/2026'], array_map($this->getPhoneText(...), iterator_to_array($muted)), 'la date et l\'échéance s\'atténuent, elles seules');

		$desktop = $this->getDesktopLines($html);

		$this->assertEquals(['05/01/2026', 'FA-1', 'Vente de janvier', '04/02/2026', 'AA', '100,00 €', '', '100,00 €'], array_slice($desktop[1], 0, 8), 'au bureau, chaque valeur dans sa colonne');
		$this->assertEquals(['', '130,00 €', '-30,00 €'], array_slice($desktop[2], 5, 3), 'et le solde inverse garde son signe');
		$this->assertEquals(['', 'Soldé', '130,00 €', '130,00 €', '0,00 €'], array_slice($desktop[4], 0, 5), 'le pied garde ses deux mouvements');
		$this->assertDeskColumns($html, 'un tiers');

		$supplier = $this->book('40100000', NULL, [
			$this->line(4, '2026-01-05', 'Achat', 'AC-4', NULL, 51.00, 51.00),
			$this->line(5, '2026-02-05', 'Acompte', 'AC-5', 60.00, NULL, -9.00),
		]);

		$this->assertEquals([
			['40100000'],
			['05/01/2026', 'AC-4', 'Achat', 'crédit 51,00 €', 'solde créditeur 51,00 €'],
			['05/02/2026', 'AC-5', 'Acompte', 'débit 60,00 €', 'solde débiteur 9,00 €'],
			['Solde débiteur', '9,00 €'],
		], $this->getLines($this->getPhoneDocument($this->getOperations(ThirdPartyBalanceLib::SUPPLIER, $supplier, FALSE))), 'fournisseur au téléphone, un compte sans intitulé');

	}

	/** La pièce ouvre les écritures à toutes les largeurs ; le menu n'est là que s'il a autre chose à ouvrir, ou si la pièce manque. */
	public function testTheMenuOpensWhatTheDocumentDoesNot(): void {

		$book = $this->book('41100000', 'Clients', [
			$this->line(1, '2026-01-05', 'Vente', 'FA-1', 100.00, NULL, 100.00, ['eInvoice' => new \selling\Invoice(['id' => 71])]),
			$this->line(2, '2026-01-06', 'Règlement', 'VIR-2', NULL, 40.00, 60.00),
			$this->line(3, '2026-01-07', 'Sans pièce', NULL, NULL, 10.00, 50.00),
		]);

		$rows = $this->getPhoneDocument($this->getOperations(ThirdPartyBalanceLib::CUSTOMER, $book, FALSE))->querySelectorAll('tbody > tr');

		$found = [];

		foreach([1, 2, 3] as $position) {

			$menu = $rows[$position]->querySelector('.dropdown-list');

			$found[] = [
				count($rows[$position]->querySelectorAll('td > a[href$="/livre-journal?hash=hash-'.$position.'"]')),
				$menu === NULL ? NULL : array_map($this->getPhoneText(...), iterator_to_array($menu->querySelectorAll('a'))),
				$menu?->querySelectorAll('a[href="/facture/71"]')->length,
			];

		}

		$this->assertEquals([
			[1, ['Voir les écritures comptables', 'Voir la facture'], 1],
			[1, NULL, NULL],
			[0, ['Voir les écritures comptables'], 0],
		], $found, 'pièce et facture, pièce seule, ni l\'une ni l\'autre');

	}

	/** Une case par écriture ouverte, une par compte qui en a, aucune sans le droit ; les rangs sans case se disent. */
	public function testOnlyAnOpenOperationIsTicked(): void {

		$lines = [
			$this->line(1, '2026-01-05', 'Lettrée', 'FA-1', 100.00, NULL, 100.00, ['lettering' => 'AA'], '2026-02-01'),
			$this->line(2, '2026-01-06', 'Ouverte', 'FA-2', 40.00, NULL, 140.00),
			$this->line(3, '2026-01-07', 'Ouverte aussi', 'FA-3', 60.00, NULL, 200.00),
		];

		$book = $this->book('41100000', 'Clients', $lines, ['AA' => ['count' => 1, 'letteredAt' => '2026-02-01']]);
		$book['accounts']['41600000'] = ['accountLabel' => '41600000', 'name' => 'Douteux', 'lines' => [$this->line(4, '2026-01-08', 'Lettrée ailleurs', 'FA-4', 5.00, NULL, 5.00, ['lettering' => 'AA'], '2026-02-01')], 'hasOpen' => FALSE, 'balance' => 5.00];

		$html = $this->getOperations(ThirdPartyBalanceLib::CUSTOMER, $book, TRUE, ['lettered' => '1']);

		$ticked = [];

		foreach($this->getServedDocument($html)->querySelectorAll('[name="batch[]"]') as $field) {
			$ticked[] = $field->getAttribute('value');
		}

		$this->assertEquals(['2', '3'], $ticked, 'les deux écritures ouvertes');
		// Les deux écritures lettrées et le total n'ont pas de case.
		$this->assertIdleRows(3, 2, $html, 'les autres rangs disent qu\'ils n\'en ont pas');
		$this->assertGroupHeads(1, $html, 'seul le compte qui a une écriture ouverte se coche entier');
		$this->assertDeskColumns($html, 'avec les cases');

		$reader = $this->getServedDocument($this->getOperations(ThirdPartyBalanceLib::CUSTOMER, $book, FALSE, ['lettered' => '1']));

		$this->assertEquals([0, 6], [$reader->querySelectorAll('input[type="checkbox"]')->length, $reader->querySelectorAll('tbody > tr')->length - 1], 'sans le droit, les mêmes rangs et aucune case');

	}

	/** Un libellé égal à la pièce ne s'écrit qu'une fois au téléphone, avec son lien ; le bureau garde ses deux colonnes. */
	public function testADescriptionEqualToItsDocumentIsWrittenOnce(): void {

		$html = $this->getOperations(ThirdPartyBalanceLib::SUPPLIER, $this->book('40100000', 'Fournisseurs', [
			$this->line(1, '2026-01-05', 'FA-1', 'FA-1', NULL, 100.00, 100.00),
			$this->line(2, '2026-01-06', 'FA-2 plants', 'FA-2', NULL, 30.00, 130.00),
		]), FALSE);

		$phone = $this->getPhoneDocument($html);
		$links = array_map(fn(\Dom\Element $link) => $link->textContent, iterator_to_array($phone->querySelectorAll('tbody a[href*="hash="]')));
		$lines = $this->getLines($phone);

		$this->assertEquals(['05/01/2026', 'FA-1', 'crédit 100,00 €', 'solde créditeur 100,00 €'], $lines[1], 'la valeur une fois');
		$this->assertEquals(['06/01/2026', 'FA-2', 'FA-2 plants', 'crédit 30,00 €', 'solde créditeur 130,00 €'], $lines[2], 'deux valeurs qui diffèrent restent');
		$this->assertEquals(['FA-1', 'FA-2'], $links, 'chaque pièce garde son lien vers l\'écriture');

		$desk = $this->getDesktopLines($html);
		$this->assertEquals(['FA-1', 'FA-1'], array_values(array_filter($desk[1], fn(string $text) => $text === 'FA-1')), 'au bureau, la pièce et la description');

	}

	/** Les mouvements de chaque tiers restent lisibles dès 576 px, comme au bureau ; sous cette largeur, la carte ne montre que le solde. */
	public function testTheMovementsOfEachBalanceStayFrom576(): void {

		$html = $this->getList(ThirdPartyBalanceLib::CUSTOMER, ThirdPartyBalanceLib::VIEW_BALANCE, [$this->row(11, 'Alpha', ['41100000'], 150.00, 49.50)]);
		$cells = iterator_to_array($this->getServedDocument($html)->querySelectorAll('tbody > tr:first-child > td.hide-xs-down:not(.util-table-stack-table-only)'));

		$this->assertEquals(['débit 150,00 €', 'crédit 49,50 €'], array_map(fn(\Dom\Element $cell) => $cell->getAttribute('data-label').' '.$this->getPhoneText($cell), $cells), 'les deux mouvements, nommés');

	}

	/** Cocher une écriture grise celles des autres comptes, leur case et leur « tout cocher », et tout décocher les rend. */
	public function testCheckingALineIdlesTheOtherAccounts(): void {

		$script = strtr(<<<'JS'
const vm = require('node:vm');
const { readFileSync } = require('node:fs');

const getRow = () => {
	const classes = new Set();
	return {classes, classList: {toggle: (name, force) => force ? classes.add(name) : classes.delete(name)}};
};

const getField = (account) => {
	const row = getRow();
	return {row, checked: false, disabled: false, dataset: {account, lettering: '', batchAmount: '10'}, closest: () => row};
};

const fields = [getField('401'), getField('401'), getField('404')];
const fieldsAll = [getField('401'), getField('404')];
const table = {querySelectorAll: selector => (selector === '.batch-all') ? fieldsAll : fields};

const context = vm.createContext({
	qs: selector => (selector === '#journal-third-party-lettering') ? table : {},
	Batch: {changeSelection: () => {}},
});

const script = vm.runInContext(readFileSync(__FILE__, 'utf8') + ';JournalThirdPartyLettering', context);

const read = () => ({
	idle: fields.map(field => field.row.classes.has('util-list-press-idle')),
	disabled: fields.map(field => field.disabled),
	all: fieldsAll.map(field => field.disabled),
});

fields[0].checked = true;
script.update();
const checked = read();

fields[0].checked = false;
script.update();

console.log(JSON.stringify({checked, released: read()}));
JS, ['__FILE__' => json_encode(LIME_DIRECTORY.'/accounting/journal/static/js/thirdPartyBalance.js')]);

		$result = \scene\NodeTest::run($this, $script, 'ce test éprouve le grisé des écritures d\'un autre compte');

		$this->assertEquals(['idle' => [FALSE, FALSE, TRUE], 'disabled' => [FALSE, FALSE, TRUE], 'all' => [FALSE, TRUE]], $result['checked'] ?? NULL, 'une case du 401 cochée');
		$this->assertEquals(['idle' => [FALSE, FALSE, FALSE], 'disabled' => [FALSE, FALSE, FALSE], 'all' => [FALSE, FALSE]], $result['released'] ?? NULL, 'plus aucune case cochée');

	}

	/** Le libellé qui est aussi la pièce laisse le toucher au menu du rang, dont un geste mène à la même adresse. */
	public function testADescriptionThatIsItsDocumentLeavesTheTouchToTheMenu(): void {

		$html = $this->getOperations(ThirdPartyBalanceLib::SUPPLIER, $this->book('40100000', 'Fournisseurs', [
			$this->line(1, '2026-01-05', 'FA-1', 'FA-1', NULL, 100.00, 100.00, ['eInvoice' => new \selling\Invoice(['id' => 71])]),
		]), FALSE);

		$row = $this->getServedDocument($html)->querySelector('tr.util-table-row-open');
		$getUrls = fn(string $selector) => array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row?->querySelectorAll($selector) ?? []));

		$document = $getUrls('td:not(.util-list-subject).util-table-stack-table-only a');

		$this->assertEquals(1, count($document), 'au bureau, la pièce a son lien');
		$this->assertEquals([], $getUrls('.util-list-subject a'), 'le libellé est du texte');
		$this->assertTrue(in_array($document[0] ?? '', $getUrls('.dropdown-list a'), TRUE), 'le menu du rang mène où menait la pièce');

	}

	/** Au téléphone, une tranche n'a jamais de signe : elle dit son sens quand il n'est pas celui du solde, des deux côtés. */
	public function testAnAgeOppositeToItsBalanceSaysItsSense(): void {

		$cases = [
			ThirdPartyBalanceLib::CUSTOMER => [
				'solde inverse, tranches du même sens' => [[-20.00, 0.0, -30.00, 0.0, 0.0], ['non échu 20,00 €', '31 à 60 j 30,00 €', 'créditeur 50,00 €']],
				'solde normal, une tranche contraire' => [[-50.00, 80.00, 0.0, 0.0, 0.0], ['non échu, créditeur 50,00 €', '1 à 30 j 80,00 €', 'débiteur 30,00 €']],
				'solde inverse, une tranche contraire' => [[10.00, 0.0, 0.0, 0.0, -60.00], ['non échu, débiteur 10,00 €', 'plus de 90 j 60,00 €', 'créditeur 50,00 €']],
				'solde nul, tranches qui se compensent' => [[-40.00, 0.0, 0.0, 40.00, 0.0], ['non échu, créditeur 40,00 €', '61 à 90 j, débiteur 40,00 €', '0,00 €']],
			],
			ThirdPartyBalanceLib::SUPPLIER => [
				'solde inverse, tranches du même sens' => [[-20.00, 0.0, -30.00, 0.0, 0.0], ['non échu 20,00 €', '31 à 60 j 30,00 €', 'débiteur 50,00 €']],
				'solde normal, une tranche contraire' => [[-50.00, 80.00, 0.0, 0.0, 0.0], ['non échu, débiteur 50,00 €', '1 à 30 j 80,00 €', 'créditeur 30,00 €']],
				'solde inverse, une tranche contraire' => [[10.00, 0.0, 0.0, 0.0, -60.00], ['non échu, créditeur 10,00 €', 'plus de 90 j 60,00 €', 'débiteur 50,00 €']],
				'solde nul, tranches qui se compensent' => [[-40.00, 0.0, 0.0, 40.00, 0.0], ['non échu, débiteur 40,00 €', '61 à 90 j, créditeur 40,00 €', '0,00 €']],
			],
		];

		foreach($cases as $side => $casesSide) {

			foreach($casesSide as $case => [$ages, $expected]) {

				$balance = array_sum($ages);
				$isDebit = (($balance > 0) === ($side === ThirdPartyBalanceLib::CUSTOMER));
				$row = ['ages' => $ages] + $this->row(11, 'Alpha', ['41100000'], $isDebit ? abs($balance) : 0.0, $isDebit ? 0.0 : abs($balance), $side);

				$html = $this->getList($side, ThirdPartyBalanceLib::VIEW_AGED, [$row]);
				[$line, $total] = $this->getLines($this->getPhoneDocument($html));

				$this->assertEquals(['Alpha', '41100000', ...$expected], $line, $side.', '.$case);
				$this->assertEquals(['Total', ...$expected], $total, $side.', '.$case.', au total');
				$this->assertEquals(array_map(fn(float $age) => preg_replace('/\s+/u', ' ', \util\TextUi::money($age)), $ages), array_slice($this->getDesktopLines($html)[0], 2, 5), $side.', '.$case.', signé au bureau');

			}

		}

	}

	/** Le grand livre des tiers dit chaque solde comme la vue d'un tiers, et son total dit son sens. */
	public function testTheBookOfASideReadsLikeEachThirdParty(): void {

		$rows = [
			'thirdParty-11' => $this->row(11, 'Alpha', ['41100000'], 100.00, 0.0),
			'thirdParty-12' => $this->row(12, 'Bravo', ['41100000'], 0.0, 130.00),
		];

		$books = [
			'thirdParty-11' => $this->book('41100000', 'Clients', [$this->line(1, '2026-01-05', 'Vente', 'FA-1', 100.00, NULL, 100.00)]),
			'thirdParty-12' => $this->book('41100000', 'Clients', [$this->line(2, '2026-01-06', 'Avance', 'VIR-2', NULL, 130.00, -130.00)]),
		];

		$html = new ThirdPartyBalanceUi()->getList($this->eStructure, ThirdPartyBalanceLib::CUSTOMER, ThirdPartyBalanceLib::VIEW_BOOK, self::DATE, [], $rows, $books, ThirdPartyBalanceLib::getBooksTotals(ThirdPartyBalanceLib::CUSTOMER, $books), []);

		$this->assertEquals([
			['Alpha 41100000'],
			['05/01/2026', 'FA-1', 'Vente', 'débit 100,00 €', 'solde débiteur 100,00 €'],
			['Solde débiteur', '100,00 €'],
			['Bravo 41100000'],
			['06/01/2026', 'VIR-2', 'Avance', 'crédit 130,00 €', 'solde créditeur 130,00 €'],
			['Solde créditeur', '130,00 €'],
			['Total des clients', 'créditeur 30,00 €'],
		], $this->getLines($this->getPhoneDocument($html)), 'chaque tiers, puis le côté');
		$this->assertDeskColumns($html, 'le grand livre des tiers');

		// Du côté des fournisseurs, le même mouvement a le signe contraire et le même sens.
		$rows = ['thirdParty-21' => $this->row(21, 'Delta', ['40100000'], 0.0, 80.00, ThirdPartyBalanceLib::SUPPLIER)];
		$books = ['thirdParty-21' => $this->book('40100000', 'Fournisseurs', [$this->line(3, '2026-01-07', 'Achat', 'FF-1', NULL, 80.00, 80.00)])];

		$html = new ThirdPartyBalanceUi()->getList($this->eStructure, ThirdPartyBalanceLib::SUPPLIER, ThirdPartyBalanceLib::VIEW_BOOK, self::DATE, [], $rows, $books, ThirdPartyBalanceLib::getBooksTotals(ThirdPartyBalanceLib::SUPPLIER, $books), []);

		$this->assertEquals([
			['07/01/2026', 'FF-1', 'Achat', 'crédit 80,00 €', 'solde créditeur 80,00 €'],
			['Solde créditeur', '80,00 €'],
			['Total des fournisseurs', 'créditeur 80,00 €'],
		], array_slice($this->getLines($this->getPhoneDocument($html)), 1), 'un fournisseur, puis le côté');

		$this->assertEquals(0, $this->getPhoneDocument($html)->querySelectorAll('.tr-upper, .text-upper')->length, 'au téléphone, le total du côté n\'est pas en capitales');
		$this->assertEquals('Total des fournisseurs', $this->getServedDocument($html)->querySelector('.util-table-stack-total:last-child .util-table-stack-table-only.text-upper')?->textContent, 'à l\'ordinateur, il l\'est toujours');

	}

	/**
	 * Sur le fond d'une écriture cochée, le gris atténué ne tient pas 4,5:1 : la date, l'échéance et le nom de chaque montant
	 * prennent l'encre intermédiaire, et une écriture non cochée garde le gris. Les règles sont celles du socle, posées sur
	 * l'écran servi : au téléphone, et de 768 à 991 px pour une liste qui y garde ses cartes.
	 */
	public function testACheckedLineDarkensItsMutedTexts(): void {

		$html = $this->getOperations(ThirdPartyBalanceLib::CUSTOMER, $this->book('41100000', 'Clients', [
			$this->line(1, '2026-01-05', 'Cochée', 'FA-1', 100.00, NULL, 100.00, ['dueDate' => '2026-02-04']),
			$this->line(2, '2026-01-06', 'Non cochée', 'FA-2', 40.00, NULL, 140.00, ['dueDate' => '2026-02-05']),
		]), TRUE);

		$rules = \dev\CssLib::parse(file_get_contents(LIME_DIRECTORY.'/main/main/static/css/component.css'));

		foreach([
			'@media not all and (min-width: 768px)' => 'util-table-stack',
			'@media (min-width: 768px) @media not all and (min-width: 992px)' => 'util-table-stack util-table-stack-md-down',
		] as $media => $class) {

			$document = $this->getServedDocument(str_replace('util-table-stack util-table-stack-bands', $class.' util-table-stack-bands', $html));
			$document->querySelector('[name="batch[]"][value="1"]')->setAttribute('checked', '');

			$muted = [];
			$inked = [];
			$named = [];

			foreach($rules as $rule) {

				if($rule['media'] !== $media) {
					continue;
				}

				if($rule['property'] === 'color' and $rule['value'] === 'var(--text-intermediate)' and str_contains($rule['selector'], '.util-table-stack-muted')) {
					$muted = array_merge($muted, array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll($rule['selector']))));
				} else if($rule['property'] === '--list-label-ink' and $rule['value'] === 'var(--text-intermediate)') {
					$inked = array_merge($inked, array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('.util-list-subject')), iterator_to_array($document->querySelectorAll($rule['selector']))));
				} else if($rule['property'] === 'color' and str_starts_with($rule['value'], 'var(--list-label-ink,')) {
					$named = array_merge($named, array_map(fn(\Dom\Element $cell) => $cell->getAttribute('data-label'), iterator_to_array($document->querySelectorAll(str_replace('::before', '', $rule['selector'])))));
				}

			}

			$this->assertEquals(['05/01/2026', '04/02/2026'], $muted, $media.' : la date et l\'échéance de l\'écriture cochée');
			$this->assertEquals(['Cochée'], $inked, $media.' : elle seule pose l\'encre des noms');
			$this->assertEquals(['débit', 'solde débiteur'], array_values(array_intersect(['débit', 'solde débiteur'], $named)), $media.' : que lit le nom de chaque montant');

		}

	}

	private function getList(string $side, string $view, array $rows): string {
		return new ThirdPartyBalanceUi()->getList($this->eStructure, $side, $view, self::DATE, $rows, $rows, [], ThirdPartyBalanceLib::getTotals($rows), []);
	}

	private function getOperations(string $side, array $book, bool $canLetter, array $filters = []): string {
		return new ThirdPartyBalanceUi()->getOperations($this->eStructure, $side, ThirdPartyBalanceLib::VIEW_BALANCE, self::DATE, $filters, $this->row(11, 'Alpha', ['41100000'], 0.0, 0.0), $book, $canLetter);
	}

	/** Un tiers de la liste, son solde positif dans le sens normal de son côté. */
	private function row(int $id, string $name, array $accounts, float $debit, float $credit, string $side = ThirdPartyBalanceLib::CUSTOMER): array {

		$balance = round($debit - $credit, 2);

		return [
			'key' => 'thirdParty-'.$id,
			'eThirdParty' => new \thirdParty\ThirdParty(['id' => $id]),
			'name' => $name,
			'accounts' => $accounts,
			'debit' => $debit,
			'credit' => $credit,
			'balanceDebit' => max($balance, 0.0),
			'balanceCredit' => max(-1 * $balance, 0.0),
			'balance' => ($side === ThirdPartyBalanceLib::CUSTOMER ? $balance : -1 * $balance) + 0.0,
			'ages' => [0.0, 0.0, 0.0, 0.0, 0.0],
		];

	}

	private function book(string $accountLabel, ?string $name, array $lines, array $letterings = []): array {

		$debit = array_sum(array_column($lines, 'debit'));
		$credit = array_sum(array_column($lines, 'credit'));

		return [
			'accounts' => [
				$accountLabel => ['accountLabel' => $accountLabel, 'name' => $name, 'lines' => $lines, 'hasOpen' => TRUE, 'balance' => array_last($lines)['balance']],
			],
			'count' => count($lines),
			'hasLettered' => ($letterings !== []),
			'hasOpen' => TRUE,
			'hasPartial' => FALSE,
			'letterings' => $letterings,
			'debit' => (float)$debit,
			'credit' => (float)$credit,
			'balanceDebit' => max($debit - $credit, 0.0),
			'balanceCredit' => max($credit - $debit, 0.0),
			'balance' => array_last($lines)['balance'],
		];

	}

	private function line(int $id, string $date, string $description, ?string $document, ?float $debit, ?float $credit, float $balance, array $values = [], ?string $letteredAt = NULL): array {

		return $values + [
			'eOperation' => new Operation([
				'id' => $id,
				'date' => $date,
				'description' => $description,
				'document' => $document,
				'hash' => 'hash-'.$id,
				'lettering' => $values['lettering'] ?? NULL,
				'letteredAt' => $letteredAt,
			]),
			'eSale' => new \selling\Sale(),
			'eInvoice' => new \selling\Invoice(),
			'eInvoicing' => new \invoicing\Invoicing(),
			'dueDate' => NULL,
			'lettering' => NULL,
			'amount' => ($debit ?? 0.0) - ($credit ?? 0.0),
			'debit' => $debit,
			'credit' => $credit,
			'balance' => $balance,
		];

	}

	/** Chaque rang du téléphone : ses cellules remplies, chacune derrière le nom que la carte écrit devant elle. */
	private function getLines(\Dom\HTMLDocument $document): array {

		// Un menu est servi fermé : ce qu'il propose ne se lit pas dans le rang.
		foreach($document->querySelectorAll('.dropdown-list') as $menu) {
			$menu->remove();
		}

		return array_map(
			fn(\Dom\Element $row) => array_values(array_filter(array_map(
				function(\Dom\Element $cell): string {
					$text = $this->getPhoneText($cell);
					return ($text === '') ? '' : trim($cell->getAttribute('data-label').' '.$text);
				},
				iterator_to_array($row->children)
			), fn(string $text) => $text !== '')),
			iterator_to_array($document->querySelectorAll('tbody > tr'))
		);

	}

	/** Chaque rang du bureau, cellules vides comprises. */
	private function getDesktopLines(string $html): array {

		return array_map(
			fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)),
			iterator_to_array($this->getDesktopDocument($html)->querySelectorAll('tbody > tr'))
		);

	}

	/** Au bureau, chaque rang occupe autant de colonnes que l'en-tête. */
	private function assertDeskColumns(string $html, string $message): void {

		$columns = [];

		foreach($this->getDesktopDocument($html)->querySelectorAll('tr') as $row) {
			$columns[] = array_sum(array_map(fn(\Dom\Element $cell) => (int)($cell->getAttribute('colspan') ?? 1), iterator_to_array($row->children)));
		}

		$this->assertTrue(count($columns) > 2, $message.' : la table a des rangs');
		$this->assertEquals(array_fill(0, count($columns), $columns[0]), $columns, $message.' : chaque rang a les colonnes de l\'en-tête');

	}

}
?>
