<?php
namespace journal;

require_once __DIR__.'/JournalListFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le livre des recettes et le registre des achats, au téléphone et au bureau : chaque mention du livre s'y lit, le numéro,
 * le règlement et la TVA compris, et ce qui manque se dit.
 *
 * Une recette sans TVA n'a qu'un montant : ni HT, ni TTC ne la nomment. Une somme rendue garde son signe et diminue les
 * totaux. La page est jouée puis sa vue rendue, et ce qu'elle montre se compare à ce que le cas a écrit. Le rendu se juge
 * dans Chrome.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=PhoneCashReceiptsBook
 */
class PhoneCashReceiptsBookTest extends \account\AccountingTest {

	use JournalListFixture;
	use \main\PhoneFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Le même livre dans les deux tenues, avec et sans TVA : le compte des lignes, leurs mentions, leurs montants. */
	public function testEachRegimeReadsItsBook(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';
			$isCashReceipts = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			// Sans le Lib, comme le décor : chaque régime ne compte que son écriture
			Operation::model()->whereFinancialYear($this->eFinancialYear)->delete();

			$this->entry('701', -100.0, $hasVat ? 5.5 : 0.0, $hasVat ? 5.5 : 0.0, ['description' => 'Marché', 'document' => 'R-1', 'paymentMethod' => $this->method(\payment\MethodLib::CASH)]);

			$html = $this->renderJournal($isCashReceipts ? ['journalCode' => CashReceiptsBookLib::RECEIPTS] : [], $label);

			if($isCashReceipts === FALSE) {
				$this->assertEquals([], iterator_to_array($this->getServedDocument($html)->querySelectorAll('.journal-receipts')), $label.'pas de livre des recettes');
				return;
			}

			$this->assertEquals($hasVat ? [
				['Recettes 1'],
				['15/06/2026', 'R-1', 'Marché', 'Espèces', 'HT 100,00 €', 'TVA 5,50 € à 5,5 %', 'TTC 105,50 €'],
				['Total', 'HT 100,00 €', 'TVA 5,50 €', 'TTC 105,50 €'],
			] : [
				['Recettes 1'],
				['15/06/2026', 'R-1', 'Marché', 'Espèces', '100,00 €'],
				['Total', '100,00 €'],
			], $this->getLines($this->getPhoneDocument($html)), $label.'le téléphone');

			$this->assertEquals($hasVat ?
				['Date', 'N° de facture ou de ticket', 'Libellé', 'Règlement', 'Taux TVA', 'HT (€)', 'TVA (€)', 'TTC (€)'] :
				['Date', 'N° de facture ou de ticket', 'Libellé', 'Règlement', 'Montant (€)'],
				$this->getPhoneHead($this->getDesktopDocument($html)), $label.'les colonnes du bureau'
			);

			$this->assertEquals($hasVat ? ['Recettes HT', 'Dépenses HT', 'Recettes moins dépenses'] : ['Recettes', 'Dépenses', 'Recettes moins dépenses'],
				array_map($this->getPhoneText(...), iterator_to_array($this->getServedDocument($html)->querySelectorAll('.util-figure-label'))), $label.'les tuiles'
			);

		});

	}

	/** Une mention absente se dit par son nom au téléphone, où aucune colonne ne la nomme, dans les deux livres. */
	public function testAMissingMentionSaysItsName(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		foreach([
			[CashReceiptsBookLib::RECEIPTS, '701', -40.0, 'Recettes 1'],
			[CashReceiptsBookLib::PURCHASES, '6063', 40.0, 'Dépenses 1'],
			[CashReceiptsBookLib::ASSETS, '2154', 40.0, 'Dépenses 1'],
		] as [$section, $account, $amount, $title]) {

			$this->entry($account, $amount, 20.0, 8.0, ['document' => NULL]);

			$html = $this->renderJournal(['journalCode' => $section], $section);

			$this->assertEquals([
				[$title],
				['15/06/2026', 'numéro non renseigné', 'Ligne du livre', 'règlement non renseigné', 'HT 40,00 €', 'TVA 8,00 € à 20 %', 'TTC 48,00 €'],
				['Total', 'HT 40,00 €', 'TVA 8,00 €', 'TTC 48,00 €'],
			], $this->getLines($this->getPhoneDocument($html)), $section);

		}

	}

	/** Une recette sans TVA n'a qu'un montant ; une TVA sans taux et un taux dont la TVA s'annule gardent les leurs. */
	public function testOnlyALineWithoutVatHasASingleAmount(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$this->entry('6063', 30.0, 0.0, 0.0, ['description' => 'Sans TVA']);
		$this->entry('6063', 50.0, 0.0, 3.0, ['description' => 'TVA sans taux']);

		$reversed = $this->entry('6063', 70.0, 20.0, 14.0, ['description' => 'Autoliquidée']);
		$this->vat($reversed, '4452', -14.0);

		$html = $this->renderJournal(['journalCode' => CashReceiptsBookLib::PURCHASES], 'registre');

		$this->assertEquals([
			['Dépenses 3'],
			['15/06/2026', 'PIECE', 'Sans TVA', 'règlement non renseigné', '30,00 €'],
			['15/06/2026', 'PIECE', 'TVA sans taux', 'règlement non renseigné', 'HT 50,00 €', 'TVA 3,00 €', 'TTC 53,00 €'],
			['15/06/2026', 'PIECE', 'Autoliquidée', 'règlement non renseigné', 'HT 70,00 €', 'TVA 0,00 € à 20 %', 'TTC 70,00 €'],
			['Par taux de TVA'],
			['Total à 20 %', 'HT 70,00 €', 'TVA 0,00 €', 'TTC 70,00 €'],
			['Total sans TVA', 'HT 80,00 €', 'TVA 3,00 €', 'TTC 83,00 €'],
			['Total', 'HT 150,00 €', 'TVA 3,00 €', 'TTC 153,00 €'],
		], $this->getLines($this->getPhoneDocument($html)), 'chaque ligne');

		$this->assertEquals(['—', '30,00', '—', '30,00'], $this->getDesktopAmounts($html, 'Sans TVA'), 'au bureau, le HT et le TTC restent sous leur colonne');

	}

	/** Un livre assujetti dont aucune ligne n'a de TVA : son total n'a qu'un montant, comme ses lignes. */
	public function testABookWithoutVatHasASingleTotal(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$this->entry('74', -30.0, 0.0, 0.0, ['description' => 'Subvention']);

		$this->assertEquals(['Total', '30,00 €'], array_last($this->getLines($this->getPhoneDocument($this->renderJournal(['journalCode' => CashReceiptsBookLib::RECEIPTS], 'recettes')))), 'le total');

	}

	/** Une seule facture autoliquidée : sa TVA s'annule, et son total garde le HT, la TVA et le TTC que sa ligne montre. */
	public function testACancelledVatKeepsTheThreeAmountsOfTheTotal(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$reversed = $this->entry('6063', 70.0, 20.0, 14.0, ['description' => 'Autoliquidée']);
		$this->vat($reversed, '4452', -14.0);

		$this->assertEquals([
			['Dépenses 1'],
			['15/06/2026', 'PIECE', 'Autoliquidée', 'règlement non renseigné', 'HT 70,00 €', 'TVA 0,00 € à 20 %', 'TTC 70,00 €'],
			['Total', 'HT 70,00 €', 'TVA 0,00 €', 'TTC 70,00 €'],
		], $this->getLines($this->getPhoneDocument($this->renderJournal(['journalCode' => CashReceiptsBookLib::PURCHASES], 'registre'))), 'la ligne et le total');

	}

	/** Une somme rendue à un client et un achat remboursé viennent en moins, dans la ligne, les totaux et les tuiles. */
	public function testAReturnedAmountIsDeducted(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		$this->entry('701', -200.0, 5.5, 11.0, ['description' => 'Paniers']);
		$this->entry('701', 40.0, 5.5, 2.2, ['description' => 'Somme rendue']);
		$this->entry('6063', 90.0, 20.0, 18.0, ['description' => 'Terreau']);
		$this->entry('6063', -10.0, 20.0, 2.0, ['description' => 'Remboursement']);

		$receipts = $this->renderJournal(['journalCode' => CashReceiptsBookLib::RECEIPTS], 'recettes');
		$purchases = $this->renderJournal(['journalCode' => CashReceiptsBookLib::PURCHASES], 'achats');

		$this->assertEquals([
			['15/06/2026', 'PIECE', 'Somme rendue', 'règlement non renseigné', 'HT -40,00 €', 'TVA -2,20 € à 5,5 %', 'TTC -42,20 €'],
			['Total', 'HT 160,00 €', 'TVA 8,80 €', 'TTC 168,80 €'],
		], array_slice($this->getLines($this->getPhoneDocument($receipts)), 2), 'les recettes');

		$this->assertEquals([
			['15/06/2026', 'PIECE', 'Remboursement', 'règlement non renseigné', 'HT -10,00 €', 'TVA -2,00 € à 20 %', 'TTC -12,00 €'],
			['Total', 'HT 80,00 €', 'TVA 16,00 €', 'TTC 96,00 €'],
		], array_slice($this->getLines($this->getPhoneDocument($purchases)), 2), 'les achats');

		foreach([$receipts, $purchases] as $html) {
			$this->assertEquals(['160,00 €', '80,00 €', '80,00 €'], array_map($this->getPhoneText(...), iterator_to_array($this->getServedDocument($html)->querySelectorAll('.util-figure-value'))), 'les tuiles');
		}

	}

	/** La colonne du tiers n'existe que si une ligne en porte un ; un nom saisi ne passe pas en balisage. */
	public function testTheThirdPartyIsReadWhereItIs(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		foreach([
			[CashReceiptsBookLib::RECEIPTS, '701', -10.0, 'Client'],
			[CashReceiptsBookLib::PURCHASES, '6063', 10.0, 'Fournisseur'],
		] as [$section, $account, $amount, $column]) {

			$this->entry($account, $amount, 0.0, 0.0, ['description' => 'Sans tiers']);

			$this->assertFalse(in_array($column, $this->getPhoneHead($this->getDesktopDocument($this->renderJournal(['journalCode' => $section], $section)))), $section.' : sans tiers, pas de colonne');

			$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Épicerie <b> '.$section]);
			\thirdParty\ThirdPartyLib::create($eThirdParty);

			$this->entry($account, $amount, 0.0, 0.0, ['description' => 'Avec tiers', 'thirdParty' => $eThirdParty['id']]);

			$html = $this->renderJournal(['journalCode' => $section], $section);

			$this->assertEquals($column, $this->getPhoneHead($this->getDesktopDocument($html))[3], $section.' : la colonne, après le libellé');
			$this->assertEquals([
				['15/06/2026', 'PIECE', 'Sans tiers', 'règlement non renseigné', '10,00 €'],
				['15/06/2026', 'PIECE', 'Avec tiers', 'Épicerie <b> '.$section, 'règlement non renseigné', '10,00 €'],
			], array_slice($this->getLines($this->getPhoneDocument($html)), 1, 2), $section.' : chaque ligne');

		}

	}

	/** Le rang ouvre les gestes de son écriture dans les quatre onglets ; sans geste, il ne s'ouvre pas. */
	public function testARowOpensItsMenu(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, TRUE);

		foreach([
			[CashReceiptsBookLib::RECEIPTS, '701', -10.0, 'Recette du 15/06/2026 de 10,00 €', FALSE],
			[CashReceiptsBookLib::PURCHASES, '6063', 10.0, 'Dépense du 15/06/2026 de 10,00 €', FALSE],
			[CashReceiptsBookLib::ASSETS, '2154', 10.0, 'Dépense du 15/06/2026 de 10,00 €', TRUE],
			[CashReceiptsBookLib::OTHERS, '108', 10.0, 'Sortie du 15/06/2026 de 10,00 €', FALSE],
		] as [$section, $account, $amount, $title, $hasAsset]) {

			$operation = $this->entry($account, $amount, 0.0, 0.0);

			$row = $this->getPhoneDocument($this->renderJournal(['journalCode' => $section], $section))->querySelector('.journal-receipts tr.util-table-row-open');

			if($this->assertTrue($row !== NULL, $section.' : le rang s\'ouvre') === FALSE) {
				continue;
			}

			$this->assertEquals($title, $this->getPhoneText($row->querySelector('.util-table-row-menu ~ .dropdown-list > .dropdown-title')), $section.' : le titre du menu');

			$urls = array_map(fn(\Dom\Element $link) => $link->getAttribute('href') ?? '', iterator_to_array($row->querySelectorAll('.dropdown-list a')));

			foreach(['/journal/operation:update', '/journal/operation:delete'] as $url) {
				$this->assertEquals(1, count(array_filter($urls, fn(string $href) => str_contains($href, $url) and str_ends_with($href, 'id='.$operation))), $section.' : '.$url);
			}

			$this->assertEquals($hasAsset, array_any($urls, fn(string $href) => str_contains($href, '/asset/')), $section.' : la fiche d\'immobilisation');

			$eUserOnline = \user\ConnectionLib::getOnline();
			\user\ConnectionLib::setOnline(new \user\User());

			$book = CashReceiptsBookLib::getBookByFinancialYear($this->eFinancialYear, CashReceiptsBookLib::buildSearch($this->eFinancialYear, []), withActions: TRUE);
			$document = $this->getServedDocument(new CashReceiptsBookUi()->getSection($this->eStructure, $book, $section, TRUE, FALSE));

			\user\ConnectionLib::setOnline($eUserOnline);

			$this->assertEquals([0, 0], [$document->querySelectorAll('.util-table-row-open')->length, $document->querySelectorAll('.dropdown-list')->length], $section.' : sans droit, ni menu ni rang à ouvrir');
			$this->assertTrue(str_contains($this->getPhoneText($document->body), '15/06/2026'), $section.' : la ligne se lit quand même');

		}

	}

	/** Hors recettes et dépenses : ce qui entre et ce qui sort, chacun sous son nom et sans signe. */
	public function testOthersSayWhatEntersAndWhatLeaves(): void {

		$this->setRegime(\financialYear\FinancialYear::CASH_RECEIPTS, FALSE);

		$this->entry('108', -500.0, 0.0, 0.0, ['description' => 'Apport', 'document' => NULL]);
		$this->entry('108', 120.0, 0.0, 0.0, ['description' => 'Prélèvement']);
		$this->entry('164', -900.0, 0.0, 0.0, ['description' => 'Emprunt']);

		$html = $this->renderJournal(['journalCode' => CashReceiptsBookLib::OTHERS], 'hors recettes');

		$this->assertEquals([
			['Apports et prélèvements 2'],
			['15/06/2026', 'numéro non renseigné', 'Apport', 'Entrée 500,00 €'],
			['15/06/2026', 'PIECE', 'Prélèvement', 'Sortie 120,00 €'],
			['Emprunts, parts, prêts et cautions 1'],
			['15/06/2026', 'PIECE', 'Emprunt', 'Entrée 900,00 €'],
		], $this->getLines($this->getPhoneDocument($html)), 'chaque mouvement');

		$this->assertEquals(['Date', 'N° de facture ou de ticket', 'Libellé', 'Entrée (€)', 'Sortie (€)'], $this->getPhoneHead($this->getDesktopDocument($html)), 'les colonnes du bureau');

	}

	/** Une écriture du livre et sa TVA, dans le sens de l'écriture : un débit positif, un crédit négatif. */
	private function entry(string $account, float $amount, float $rate, float $vat, array $values = []): int {

		$operation = $this->create($account, $amount, $values + ['description' => 'Ligne du livre', 'document' => 'PIECE', 'vatRate' => $rate]);

		if($vat !== 0.0) {
			$this->vat($operation, ($account[0] === '7') ? '44571' : '44566', ($amount > 0) ? $vat : -1 * $vat);
		}

		return $operation;

	}

	private function vat(int $operation, string $account, float $amount): void {

		$eOperation = OperationLib::getById($operation);

		$this->create($account, $amount, ['description' => 'TVA', 'operation' => $operation, 'hash' => $eOperation['hash'], 'vatRate' => 0.0]);

	}

	private function create(string $account, float $amount, array $values): int {

		return OperationLib::createFromValues($values + [
			'financialYear' => $this->eFinancialYear['id'],
			'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
			'accountNumber' => $account,
			'accountLabel' => \account\AccountLabelLib::pad($account),
			'date' => self::DATE,
			'type' => ($amount > 0) ? Operation::DEBIT : Operation::CREDIT,
			'amount' => abs($amount),
		])['id'];

	}

	private function method(string $fqn): int {
		return \payment\MethodLib::getByFqn($this->eStructure, $fqn)['id'];
	}

	/** Les lignes d'un tableau, chaque cellule précédée du nom que la carte lui donne et suivie de son unité. */
	private function getLines(\Dom\HTMLDocument $document): array {

		// Un menu est servi fermé : ce qu'il propose ne se lit pas dans le rang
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
			iterator_to_array($document->querySelectorAll('.journal-receipts > tbody > tr'))
		);

	}

	/** Les montants d'une ligne au bureau, du taux au TTC. */
	private function getDesktopAmounts(string $html, string $description): array {

		$document = $this->getDesktopDocument($html);

		// La liste reste en cartes jusqu'à 991 px : ce qu'elle réserve aux cartes part à 992, pas à 768
		foreach($document->querySelectorAll('.util-table-stack-md-down .util-table-stack-card-only') as $node) {
			$node->remove();
		}

		foreach($document->querySelectorAll('.journal-receipts > tbody > tr') as $row) {

			$cells = array_map($this->getPhoneText(...), iterator_to_array($row->children));

			if(in_array($description, $cells)) {
				return array_slice($cells, -5, 4);
			}

		}

		return [];

	}

}
?>
