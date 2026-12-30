<?php
namespace journal;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le grand livre au téléphone : une carte par écriture, avec sa pièce, son sens et son solde progressif, le solde du compte
 * dans son intertitre, son débit et son crédit au pied. Le bureau garde ses colonnes et ses montants signés.
 *
 * Les comptes sont écrits à la main, tels qu'`OperationLib::groupForBook()` les rend, puis coupés en pages et en tranches par
 * `BookLib` : aucune écriture n'est lue en base. Le livre des recettes n'a pas de grand livre, et la trésorerie n'a pas de
 * lettre. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=journal file=PhoneBook
 */
class PhoneBookTest extends \Test {

	use \main\PhoneFixture;

	private \structure\Structure $eStructure;
	private \financialYear\FinancialYear $eFinancialYear;
	private array $rules;

	public function init(): void {

		$this->eFinancialYear = new \financialYear\FinancialYear(['id' => 91, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31']);

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F5);
		$this->eStructure['eFinancialYear'] = $this->eFinancialYear;

	}

	public function setUp(): void {
		\structure\Structure::setConnected($this->eStructure);
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	/** Le solde d'un compte peut changer de sens d'une écriture à l'autre : le mot suit, et zéro n'en a pas. */
	public function testEachAmountSaysItsSense(): void {

		$html = $this->getBook(['45510000' => ['Compte courant', [
			$this->operation('Avance', 500.0),
			$this->operation('Apport', -1045680.0),
			$this->operation('Remboursement', 1045180.0),
			$this->operation('Frais', 40.5),
		]]]);

		$this->assertEquals([
			['45510000 Compte courant', 'débiteur 40,50 €'],
			['05/11/2026', 'Avance', 'débit 500,00 €', 'débiteur 500,00 €'],
			['05/11/2026', 'Apport', 'crédit 1 045 680,00 €', 'créditeur 1 045 180,00 €'],
			['05/11/2026', 'Remboursement', 'débit 1 045 180,00 €', '0,00 €'],
			['05/11/2026', 'Frais', 'débit 40,50 €', 'débiteur 40,50 €'],
			['Total du compte 45510000', 'Débit 1 045 720,50 €', 'Crédit 1 045 680,00 €'],
			['Solde', 'débiteur 40,50 €'],
		], $this->getRows($this->getPhoneDocument($html)), 'au téléphone, le mot au lieu du signe');

		$this->assertEquals([
			['45510000 Compte courant'],
			['05/11/2026', '', '', 'Avance', '500,00 €', '', '500,00 €'],
			['05/11/2026', '', '', 'Apport', '', '1 045 680,00 €', '-1 045 180,00 €'],
			['05/11/2026', '', '', 'Remboursement', '1 045 180,00 €', '', '0,00 €'],
			['05/11/2026', '', '', 'Frais', '40,50 €', '', '40,50 €'],
			['Total du compte 45510000', '1 045 720,50 €', '1 045 680,00 €', '40,50 €'],
			['Solde débiteur du compte 45510000', '', '', '40,50 €'],
			['Solde', '40,50 €', ''],
		], $this->getRows($this->getTableDocument($html), withLabels: FALSE), 'au bureau, les colonnes et le signe');

	}

	/** Un compte créditeur, puis un compte soldé : l'intertitre et le solde du livre. */
	public function testAccountsAndBookBalances(): void {

		$sales = ['70100000' => ['Ventes', [$this->operation('Panier', -10.0), $this->operation('Panier', -5.0)]]];
		$closed = ['41100000' => ['Clients', [$this->operation('Facture', 15.0), $this->operation('Règlement', -15.0)]]];

		$titles = fn(array $accounts) => array_values(array_filter($this->getRows($this->getPhoneDocument($this->getBook($accounts))), fn(array $row) => count($row) <= 2));

		$this->assertEquals([['70100000 Ventes', 'créditeur 15,00 €'], ['Solde', 'créditeur 15,00 €']], $titles($sales), 'créditeur');
		$this->assertEquals([['41100000 Clients', '0,00 €'], ['Solde', '0,00 €']], $titles($closed), 'soldé');

		$this->assertEquals([['70100000 Ventes', 'créditeur 15,00 €']], array_values(array_filter($this->getRows($this->getPhoneDocument($this->getBook($sales, hasBalance: FALSE))), fn(array $row) => count($row) <= 2)), 'le solde du livre ne ferme que sa dernière page, sans filtre de compte');

	}

	/** La pièce se lit une fois, avec le lien que porte sa colonne au bureau. */
	public function testEachDocumentIsReadOnceWithItsLink(): void {

		foreach([
			['Vente de légumes', 'FA-12', 'Vente de légumes · FA-12', 'absente du libellé'],
			['FA-12', 'FA-12', 'FA-12', 'égale au libellé'],
			['Vente FA-12', 'FA-12', 'Vente FA-12', 'à la fin du libellé'],
			['Avoir FA-12 du marché', 'FA-12', 'Avoir FA-12 du marché', 'dans le libellé'],
			['Vente FA-123', 'FA-12', 'Vente FA-123 · FA-12', 'début d\'un autre numéro'],
			['Achat <b>', '<i>&2', 'Achat <b> · <i>&2', 'échappée'],
			['Virement', NULL, 'Virement', 'sans pièce'],
		] as [$description, $document, $expected, $case]) {

			$html = $this->getBook(['41100000' => ['Clients', [$this->operation($description, 12.0, document: $document), $this->operation('Autre', 1.0)]]]);

			$phone = $this->getPhoneDocument($html);
			$desktop = $this->getTableDocument($html);

			$this->assertEquals(['05/11/2026', $expected, 'débit 12,00 €', 'débiteur 12,00 €'], $this->getRows($phone)[1], $case.' : au téléphone');
			$this->assertEquals([$document ?? '', '', $description], array_slice($this->getRows($desktop, withLabels: FALSE)[1], 1, 3), $case.' : au bureau, la pièce dans sa colonne et le libellé tel quel');

			$links = array_values(array_filter($this->getLinks($phone), fn(array $link) => str_contains($link[1], '/livre-journal?')));

			if($document === NULL) {
				$this->assertEquals([], $links, $case.' : aucun lien');
			} else {
				$this->assertEquals(1, count($links), $case.' : un seul lien');
				$this->assertEquals($document, $links[0][0], $case.' : le lien porte le numéro');
				parse_str(parse_url($links[0][1], PHP_URL_QUERY), $query);
				$this->assertEquals(['document' => $document, 'financialYear' => '91'], $query, $case.' : la pièce, dans l\'exercice du livre');
			}

		}

	}

	/** Le tiers garde son lien ; sans tiers, la date est seule. */
	public function testThirdPartyKeepsItsLink(): void {

		$phone = $this->getPhoneDocument($this->getBook(['41100000' => ['Clients', [
			$this->operation('Vente', 12.0, thirdParty: [7, 'Épicerie & fils']),
			$this->operation('Vente', 3.0),
		]]]));

		$rows = $this->getRows($phone);

		$this->assertEquals(['05/11/2026', 'Épicerie & fils', 'Vente', 'débit 12,00 €', 'débiteur 12,00 €'], $rows[1], 'avec un tiers');
		$this->assertEquals(['05/11/2026', 'Vente', 'débit 3,00 €', 'débiteur 15,00 €'], $rows[2], 'sans tiers');

		$links = array_values(array_filter($this->getLinks($phone), fn(array $link) => str_contains($link[1], '/thirdParty/')));

		$this->assertEquals('Épicerie & fils', $links[0][0], 'le nom porte le lien');
		$this->assertTrue(str_ends_with($links[0][1], '&id=7'), 'vers sa fiche');
		$this->assertEquals(1, count($links), 'un seul tiers');

	}

	/** À l'engagement, la lettre garde son nom, son étoile et son menu. En trésorerie, aucune écriture n'en a. */
	public function testLetteringKeepsItsMenu(): void {

		$lettering = fn(string $letter, bool $isLate) => [
			'group' => ['lettering' => $letter, 'letteredAt' => '2026-11-20', 'count' => 2, 'due' => 0.0, 'name' => 'Épicerie', 'key' => 7, 'side' => ThirdPartyBalanceLib::CUSTOMER, 'eFinancialYear' => $this->eFinancialYear],
			'isLate' => $isLate, 'eFinancialYear' => $this->eFinancialYear, 'isThirdPartyAccount' => TRUE,
		];

		$accounts = ['41100000' => ['Clients', [
			['lettering' => $lettering('AB', FALSE)] + $this->operation('Vente', 12.0),
			['lettering' => $lettering('AC', TRUE)] + $this->operation('Vente', 3.0),
			['lettering' => ['group' => NULL]] + $this->operation('Vente', 1.0),
		]]];

		$phone = $this->getPhoneDocument($this->getBook($accounts, withLettering: TRUE));

		$menus = array_map($this->getPhoneText(...), iterator_to_array($phone->querySelectorAll('.dropdown-list')));

		$this->assertEquals(2, count($menus), 'un menu par lettre');
		$this->assertTrue(str_contains($menus[0], ThirdPartyBalanceUi::getLetteringGroup($lettering('AB', FALSE)['group'])), 'le menu dit le groupe');
		$this->assertTrue(str_contains($menus[0], s("Voir le compte de tiers")), 'et mène au compte de tiers');

		$rows = $this->getRows($phone);

		$this->assertEquals(['05/11/2026', 'Vente', 'lettre AB', 'débit 12,00 €', 'débiteur 12,00 €'], $rows[1], 'lettrée');
		$this->assertEquals(['05/11/2026', 'Vente', 'lettre AC*', 'débit 3,00 €', 'débiteur 15,00 €'], $rows[2], 'lettrée après la date');
		$this->assertEquals(['05/11/2026', 'Vente', 'débit 1,00 €', 'débiteur 16,00 €'], $rows[3], 'sans lettre');
		$this->assertEquals(['05/11/2026', 'Vente', 'débit 12,00 €', 'débiteur 12,00 €'], $this->getRows($this->getPhoneDocument($this->getBook($accounts)))[1], 'en trésorerie');

	}

	/** Le montant de la seule écriture d'un compte ne se lit pas trois fois au téléphone. Le bureau garde tout. */
	public function testAnAccountWithOneOperationIsNotSummed(): void {

		$accounts = ['10100000' => ['Capital', [$this->operation('Apport', -900.0)]], '51200000' => ['Banque', [$this->operation('Apport', 900.0), $this->operation('Frais', -1.0)]]];

		$rows = $this->getRows($this->getPhoneDocument($this->getBook($accounts)));

		$this->assertEquals([
			['10100000 Capital', 'créditeur 900,00 €'],
			['05/11/2026', 'Apport', 'crédit 900,00 €'],
			['51200000 Banque', 'débiteur 899,00 €'],
		], array_slice($rows, 0, 3), 'ni solde progressif ni pied, puis le compte suivant');
		$this->assertEquals(['Total du compte 51200000', 'Débit 900,00 €', 'Crédit 1,00 €'], $rows[5], 'le pied du compte à deux écritures');

		$this->assertEquals([
			['10100000 Capital'],
			['05/11/2026', '', '', 'Apport', '', '900,00 €', '-900,00 €'],
			['Total du compte 10100000', '0,00 €', '900,00 €', '-900,00 €'],
			['Solde créditeur du compte 10100000', '', '', '-900,00 €'],
		], array_slice($this->getRows($this->getTableDocument($this->getBook($accounts)), withLabels: FALSE), 0, 4), 'au bureau');

	}

	/** Au bout d'un libellé, le numéro d'une pièce passe à la ligne d'un bloc : il ne se coupe pas à son tiret. */
	public function testADocumentIsNotSplit(): void {

		$phone = $this->getPhoneDocument($this->getBook(['41100000' => ['Clients', [$this->operation('Facture du matériel', 12.0, document: 'ZZ-2026-401'), $this->operation('Autre', 1.0)]]]));

		$blocks = [];

		foreach($this->getSocleRules('') as $rule) {
			if($rule['property'] === 'display' and $rule['value'] === 'inline-block' and str_contains($rule['selector'], 'util-unit')) {
				$blocks = array_merge($blocks, array_map($this->getPhoneText(...), iterator_to_array($phone->querySelectorAll($rule['selector']))));
			}
		}

		$this->assertEquals(['ZZ-2026-401'], $blocks, 'la pièce, et elle seule');

	}

	/** Toutes les cartes serrent leurs rangées, celle d'un compte à une écriture comprise : sans solde à montrer, elle gardait un vide sous sa date. */
	public function testAnOperationAloneIsAsTightAsTheOthers(): void {

		$document = $this->getServedDocument($this->getBook(['10100000' => ['Capital', [$this->operation('Seule', -900.0)]], '51200000' => ['Banque', [$this->operation('Première', 900.0), $this->operation('Seconde', -1.0)]]]));

		foreach(['@media not all and (min-width: 768px)', '@media (min-width: 768px) @media not all and (min-width: 992px)'] as $media) {

			$tight = [];

			foreach($this->getSocleRules($media) as $rule) {
				// Le document de PHP ne lit pas « :has(> …) » : le rang et sa cellule se cherchent l'un après l'autre
				if($rule['property'] === 'row-gap' and $rule['value'] === '0' and preg_match('/^(\.util-table-stack-compact.*):has\(> (.*)\)$/', $rule['selector'], $selector) === 1) {
					foreach($document->querySelectorAll($selector[1]) as $row) {
						if(array_any(iterator_to_array($row->children), fn(\Dom\Element $cell) => $cell->matches($selector[2]))) {
							$tight[] = $this->getPhoneText($row->querySelector('.util-list-subject'));
						}
					}
				}
			}

			$this->assertEquals(['Seule', 'Première', 'Seconde'], array_values(array_intersect($tight, ['Seule', 'Première', 'Seconde'])), $media);

		}

	}

	/** Les colonnes ne tiennent pas sous 992 px : de 768 à 991, l'écran montre les cartes du téléphone, sans en-tête ni rang de réglage. */
	public function testCardsStayUntilTheColumnsFit(): void {

		$book = fn(int $count) => $this->getBook(['41100000' => ['Clients', array_map(fn(int $position) => $this->operation('Vente '.$position, 1.0, document: 'P'.$position, thirdParty: [7, 'Épicerie']), range(1, $count))], '10100000' => ['Capital', [$this->operation('Apport', -900.0)]]]);

		foreach(['entière' => $book(2), 'confinée' => $book(BookLib::CONFINED), 'l\'extrait' => new BookUi()->getExtract($this->eStructure, $this->eFinancialYear, $this->getAccount('60600000', 'Fournitures', [$this->operation('Achat', 1.0), $this->operation('Achat', 2.0)]))] as $case => $html) {

			$tablet = $this->getServedDocument($html);

			foreach($tablet->querySelectorAll('.hide-md-down') as $node) {
				$node->remove();
			}

			// Une cellule vide n'écrit rien, et un pseudo-élément n'est pas dans le document
			foreach($this->getSocleRules('@media (min-width: 768px) @media not all and (min-width: 992px)') as $rule) {
				if($rule['property'] === 'display' and str_starts_with($rule['value'], 'none') and preg_match('/:empty|::/', $rule['selector']) === 0) {
					foreach($tablet->querySelectorAll($rule['selector']) as $node) {
						$node->remove();
					}
				}
			}

			$this->assertEquals([], iterator_to_array($tablet->querySelectorAll('.util-table-head, .journal-book-sizer')), $case.' : ni en-tête ni réglage');
			$this->assertEquals($this->getRows($this->getPhoneDocument($html)), $this->getRows($tablet), $case.' : les cartes du téléphone');

		}

	}

	/** Un compte coupé en tranches a une tête et un pied, et une page confinée ne montre pas au téléphone les rangs qui règlent ses colonnes. */
	public function testAChunkedAccountIsReadOnce(): void {

		foreach([BookLib::CHUNK + 1 => FALSE, BookLib::CONFINED => TRUE] as $count => $confined) {

			$html = $this->getBook(['41100000' => ['Clients', array_map(fn(int $position) => $this->operation('Vente '.$position, 1.0, document: 'P'.$position, thirdParty: [7, 'Épicerie']), range(1, $count))]]);

			$this->assertEquals($confined, str_contains($html, '--journal-book-rows'), $count.' écritures : confinée ou non');

			$rows = $this->getRows($this->getPhoneDocument($html));

			$this->assertEquals($count + 3, count($rows), $count.' écritures : une tête, un pied et le solde du livre');
			$this->assertEquals('41100000 Clients', $rows[0][0], $count.' écritures : la tête d\'abord');
			$this->assertEquals(array_map(fn(int $position) => 'Vente '.$position.' · P'.$position, range(1, $count)), array_column(array_slice($rows, 1, $count), 2), $count.' écritures : toutes, une fois, dans leur ordre');
			$this->assertEquals('Total du compte 41100000', $rows[$count + 1][0], $count.' écritures : le pied ensuite');

		}

	}

	/** Au bureau, chaque écriture a le même fond que le livre soit confiné ou non, et deux rangs voisins n'ont jamais le même : les rangs de réglage, sans hauteur, comptent dans l'alternance de chaque tranche. */
	public function testAConfinedBookKeepsItsBands(): void {

		foreach([1, 2, 3] as $documents) {

			$operations = fn(int $count) => array_map(fn(int $position) => $this->operation('Vente '.$position, 1.0, document: str_repeat('P', $position % $documents + 1)), range(1, $count));

			$accounts = [
				'10100000' => ['Capital', $operations(1)],
				'41100000' => ['Clients', $operations(2 * BookLib::CHUNK + 1)],
				'51200000' => ['Banque', $operations(4)],
			];

			$bands = $this->getBands($this->getBook($accounts, isConfined: TRUE));

			$this->assertEquals($this->getBands($this->getBook($accounts, isConfined: FALSE)), $bands, $documents.' largeurs de pièce : comme un livre qui n\'est pas confiné');
			$this->assertEquals(array_map(fn(int $position) => ($position + 1) % 2, array_keys($bands)), $bands, $documents.' largeurs de pièce : un rang sur deux');
			$this->assertEquals(1 + 2 * BookLib::CHUNK + 1 + 4 + 3 * 2 + 1, count($bands), 'les écritures, deux rangs au pied de chaque compte et le solde du livre');

		}

	}

	/** Les emprunts d'un compte restent dans son intertitre, avec leur lien. */
	public function testLoansStayInTheTitle(): void {

		$loans = ['16400000' => ['cLoan' => new \Collection([new \loan\Loan(['id' => 4, 'name' => 'Tracteur & remorque'])]), 'remaining' => 1200.0, 'date' => '2026-12-31']];

		$phone = $this->getPhoneDocument($this->getBook(['16400000' => ['Emprunts', [$this->operation('Prêt', -1500.0), $this->operation('Échéance', 300.0)]]], loans: $loans));

		$this->assertEquals(['16400000 Emprunts '.s("{loans}, {value} restant dû au {date}", ['loans' => 'Tracteur & remorque', 'value' => '1 200,00 €', 'date' => '31/12/2026']), 'créditeur 1 200,00 €'], $this->getRows($phone)[0], 'après le nom du compte');
		$this->assertEquals('Tracteur & remorque', $this->getLinks($phone)[0][0], 'le lien de l\'emprunt');

	}

	/** Le raccourci d'une question de revue : trois écritures, le nombre des autres, les deux dernières et le pied. */
	public function testExtract(): void {

		$account = fn(int $count) => $this->getAccount('60600000', 'Fournitures', array_map(fn(int $position) => $this->operation('Achat '.$position, 1.0), range(1, $count)));
		$rows = fn(int $count) => $this->getRows($this->getPhoneDocument(new BookUi()->getExtract($this->eStructure, $this->eFinancialYear, $account($count))));

		$this->assertEquals(['Achat 1', 'Achat 2', 'Achat 3', NULL, 'Achat 7', 'Achat 8', 'Débit 8,00 €'], array_map(fn(array $row) => $row[1] ?? NULL, $rows(8)), 'huit écritures');
		$this->assertEquals([p("{value} autre écriture", "{value} autres écritures", 3)], $rows(8)[3], 'les autres se comptent');
		$this->assertEquals(6, count($rows(5)), 'cinq écritures et le pied');
		$this->assertEquals([['05/11/2026', 'Achat 1', 'débit 1,00 €']], $rows(1), 'une seule écriture');

	}

	/** Les déclarations du socle sous une largeur, « '' » pour celles qui valent partout. */
	private function getSocleRules(string $media): array {

		$this->rules ??= \dev\CssLib::parse(file_get_contents(LIME_DIRECTORY.'/main/main/static/css/component.css'));

		return array_filter($this->rules, fn(array $rule) => $rule['media'] === $media);

	}

	/** Le livre en colonnes, dès 992 px : la liste reste en cartes jusque-là, et ce qu'elle leur réserve part à cette largeur, pas à 768. */
	private function getTableDocument(string $html): \Dom\HTMLDocument {

		$document = $this->getDesktopDocument($html);

		foreach($document->querySelectorAll('.util-table-stack-md-down .util-table-stack-card-only') as $node) {
			$node->remove();
		}

		return $document;

	}

	private function getBook(array $accounts, bool $withLettering = FALSE, bool $hasBalance = TRUE, array $loans = [], ?bool $isConfined = NULL): string {

		$book = ['accounts' => [], 'debit' => 0.0, 'credit' => 0.0];

		foreach($accounts as $number => [$label, $operations]) {

			$account = $this->getAccount((string)$number, $label, $operations);

			$book['accounts'][] = $account;
			$book['debit'] += $account['debit'];
			$book['credit'] += $account['credit'];

		}

		$book['balance'] = round($book['debit'] - $book['credit'], 2);
		$book['hasBalance'] = $hasBalance;

		$book = BookLib::prepareChunks(BookLib::paginate($book, 0));
		$book['confined'] = $isConfined ?? $book['confined'];
		$book['widest'] = $book['confined'] ? BookLib::getWidest($book, $withLettering) : [];
		$book['loans'] = $loans;

		return new BookUi()->getBook($this->eStructure, $book, $this->eFinancialYear, $withLettering);

	}

	private function getAccount(string $number, string $label, array $operations): array {

		$balance = 0.0;

		foreach($operations as $key => $operation) {
			$balance = round($balance + ($operation['debit'] ?? 0.0) - ($operation['credit'] ?? 0.0), 2);
			$operations[$key]['balance'] = $balance;
			$operations[$key]['accountLabel'] = $number;
		}

		return [
			'class' => $number, 'account' => $number, 'label' => $label,
			'debit' => (float)array_sum(array_column($operations, 'debit')),
			'credit' => (float)array_sum(array_column($operations, 'credit')),
			'balance' => $balance,
			'operations' => $operations,
		];

	}

	/** Un montant positif va au débit, négatif au crédit. */
	private function operation(string $description, float $amount, ?string $document = NULL, array $thirdParty = [NULL, NULL]): array {

		return [
			'id' => 1, 'date' => '2026-11-05', 'document' => $document, 'description' => $description,
			'thirdParty' => $thirdParty[0], 'thirdPartyName' => $thirdParty[1],
			'debit' => ($amount > 0.0) ? $amount : NULL,
			'credit' => ($amount < 0.0) ? -$amount : NULL,
		];

	}

	/** La parité de chaque rang qui se voit au bureau dans sa tranche, d'où vient son fond : la feuille compte tous les rangs, ceux de réglage compris. */
	private function getBands(string $html): array {

		$bands = [];

		foreach($this->getTableDocument($html)->querySelectorAll('.journal-book-account') as $chunk) {

			foreach(array_values(array_filter(iterator_to_array($chunk->children), fn(\Dom\Element $child) => $child->classList->contains('util-table-row'))) as $position => $row) {
				if($row->classList->contains('journal-book-sizer') === FALSE) {
					$bands[] = ($position + 1) % 2;
				}
			}

		}

		return $bands;

	}

	/** Les intertitres et les rangs, cellule par cellule, chacune après son nom. Le téléphone n'écrit pas une cellule vide. */
	private function getRows(\Dom\HTMLDocument $document, bool $withLabels = TRUE): array {

		foreach($document->querySelectorAll('.dropdown-list, .journal-book-sizer') as $node) {

			// Le téléphone les cache par une classe du socle, qui les a déjà retirés ; le bureau leur ôte toute hauteur.
			if($withLabels and $node->classList->contains('journal-book-sizer')) {
				continue;
			}

			$node->remove();

		}

		$rows = [];

		foreach($document->querySelectorAll('.util-table-title > div, .util-table-row') as $row) {

			$cells = [];

			foreach($row->children as $cell) {

				$text = trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $this->getPhoneText($cell)));

				if($withLabels === FALSE) {
					$cells[] = $text;
				} else if($text !== '') {
					$cells[] = trim($cell->getAttribute('data-label').' '.$text);
				}

			}

			$rows[] = $cells;

		}

		return $rows;

	}

	/** @return array<array{string, string}> Le texte et l'adresse de chaque lien. */
	private function getLinks(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $link) => [$this->getPhoneText($link), $link->getAttribute('href')], iterator_to_array($document->querySelectorAll('.util-table a[href]')));
	}

}
?>
