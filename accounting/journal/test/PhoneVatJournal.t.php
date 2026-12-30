<?php
namespace journal;

require_once __DIR__.'/VatJournalFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * L'onglet TVA du livre-journal au téléphone et au bureau : ce que chaque ligne et chaque total y disent.
 *
 * Au téléphone, le TTC d'une ligne se déduit de sa base et de sa taxe. Il ne reste que là où il ne s'en déduit pas, un achat
 * autoliquidé ou une taxe déduite en partie. Le bureau garde toutes ses colonnes. Le livre des recettes n'a pas cet onglet.
 *
 * La page est jouée et sa vue rendue, sur des pièces que le cas écrit. Le rendu à 360 px se juge dans Chrome.
 *
 * Décor : F5, exercice 2026 vidé de ses écritures.
 *
 * Lancement : dev/test package=journal file=PhoneVatJournal
 */
class PhoneVatJournalTest extends \account\AccountingTest {

	use VatJournalFixture;
	use \main\PhoneFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	/** La taxe, la base, le taux, la date, le tiers et la pièce ; la pièce s'écrit une fois, même quand le libellé la cite. */
	public function testALineSaysItsTaxItsBaseAndItsPiece(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$eThirdParty = $this->createThirdParty('Graines <b>');

			$this->createPiece('FOUR-1', [['60614', 100.00, 5.5], ['44566', 5.50, 0, 0], ['401', -105.50]], '2026-03-01', 'Semences', $eThirdParty);
			$this->createPiece('CARB-2', [['60614', 50.00, 20.0], ['44566', 10.00, 0, 0], ['401', -60.00]], '2026-03-02', 'Carburant CARB-2');
			$this->createPiece('ZZ-3', [['60614', 40.00, 20.0], ['44566', 8.00, 0, 0], ['401', -48.00]], '2026-03-03', 'ZZ-3');
			$this->createPiece(NULL, [['626', 30.00, 20.0], ['44566', 6.00, 0, 0], ['401', -36.00]], '2026-03-04', 'Internet', $eThirdParty);
			// La fin du libellé n'est pas la pièce : « 5 » finit « BL-5 »
			$this->createPiece('5', [['60614', 20.00, 2.1], ['44566', 0.42, 0, 0], ['401', -20.42]], '2026-03-05', 'Bon BL-5');
			// La ligne porte la date de l'écriture qu'elle taxe, et non celle de sa taxe
			Operation::model()
				->whereDescription('Bon BL-5')
				->whereAccountLabel('44566000')
				->update(['date' => '2026-03-20']);

			$html = $this->renderJournal(['journalCode' => 'vat-buy', 'sort' => 'date'], $label);

			// Le livre des recettes n'a pas l'onglet TVA, et une structure non assujettie n'y a aucune ligne
			if($hasVat === FALSE or $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([], $this->getRows($this->getServedDocument($html)), $label.' : aucune ligne de TVA');
				return;
			}

			$phone = $this->getPhoneDocument($html);

			$this->assertEquals([
				['01/03/2026', 'Semences · FOUR-1', 'Graines <b>', '5,5 % de 100,00 €', 'TVA 5,50 €'],
				['02/03/2026', 'Carburant CARB-2', '20 % de 50,00 €', 'TVA 10,00 €'],
				['03/03/2026', 'ZZ-3', '20 % de 40,00 €', 'TVA 8,00 €'],
				['04/03/2026', 'Internet', 'pièce non renseignée · Graines <b>', '20 % de 30,00 €', 'TVA 6,00 €'],
				['05/03/2026', 'Bon BL-5 · 5', '2,1 % de 20,00 €', 'TVA 0,42 €'],
				['Total de la période', 'TTC 269,92 €', 'HT 240,00 €', 'TVA 29,92 €'],
			], $this->getRows($phone), $label.' : au téléphone');

			$this->assertEquals(['FOUR-1', 'CARB-2', 'ZZ-3', '5'], $this->getDocumentLinks($phone), $label.' : un lien par pièce au téléphone');
			$this->assertEquals(['FOUR-1', 'CARB-2', 'ZZ-3', '5'], $this->getDocumentLinks($this->getDesktopDocument($html)), $label.' : et au bureau');

			$desktop = $this->getRows($this->getDesktopDocument($html));

			$this->assertEquals(['04/03/2026', 'non renseigné', 'Internet', 'Graines <b>'], array_slice($desktop[3], 0, 4), $label.' : le bureau dit la pièce absente dans sa colonne');
			$this->assertEquals('05/03/2026', $desktop[4][0], $label.' : et la date de l\'écriture taxée');

		});

	}

	/** Là où la base et la taxe ne disent pas le TTC, la ligne le dit, à la place du tiers. Sans pièce, elle dit les trois. */
	public function testAPriceThatCannotBeDeducedIsSaid(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$eThirdParty = $this->createThirdParty('Station');

			$this->createPiece('CARB-1', [['60614', 113.50, 20.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]], '2026-03-01', 'Carburant', $eThirdParty);
			$this->createPiece(NULL, [['60614', 113.50, 20.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]], '2026-03-02', 'Plein');
			$this->createPiece('FA-3', [['6011', 400.00, 20.0], ['445662', 80.00, 0, 0], ['4452', -80.00, 0, 0], ['401', -400.00]], '2026-03-03', 'Filets', $eThirdParty);
			// La part non déduite est dans la charge : la ligne garde le taux enregistré, et son TTC se déduit
			$this->createPiece('CARB-4', [['60614', 118.04, 20.0], ['44566', 18.16, 0, 0], ['401', -136.20]], '2026-03-04', 'Fioul', $eThirdParty);
			$this->createPiece(NULL, [['6011', 50.00, 20.0], ['445662', 10.00, 0, 0], ['4452', -10.00, 0, 0], ['401', -50.00]], '2026-03-05', 'Voiles', $eThirdParty);
			$this->createPiece(NULL, [['60614', 113.50, 20.0], ['44566', 18.16, 0, 0], ['60614', 4.54], ['401', -136.20]], '2026-03-06', 'Gazole', $eThirdParty);

			$html = $this->renderJournal(['journalCode' => 'vat-buy', 'sort' => 'date'], $label);

			// Le livre des recettes n'a pas l'onglet TVA, et une structure non assujettie n'y a aucune ligne
			if($hasVat === FALSE or $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([], $this->getRows($this->getServedDocument($html)), $label.' : aucune ligne de TVA');
				return;
			}

			$this->assertEquals([
				['01/03/2026', 'Carburant · CARB-1', 'TTC 136,20 €', '16 % de 113,50 €', 'TVA 18,16 €'],
				['02/03/2026', 'Plein', 'pièce non renseignée · TTC 136,20 €', '16 % de 113,50 €', 'TVA 18,16 €'],
				['04/03/2026', 'Fioul · CARB-4', 'Station', '20 % de 118,04 €', 'TVA 18,16 €'],
				['06/03/2026', 'Gazole', 'pièce non renseignée · TTC 136,20 € · Station', '16 % de 113,50 €', 'TVA 18,16 €'],
				['Total de la période', 'TTC 544,80 €', 'HT 458,54 €', 'TVA 72,64 €'],
				['03/03/2026', 'Filets · FA-3', 'TVA autoliquidée', '20 % de 400,00 €', 'TVA 80,00 €'],
				['05/03/2026', 'Voiles', 'pièce non renseignée · TVA autoliquidée · Station', '20 % de 50,00 €', 'TVA 10,00 €'],
				['Total de la période', 'TTC 450,00 €', 'HT 450,00 €', 'TVA 90,00 €'],
			], $this->getRows($this->getPhoneDocument($html)), $label.' : au téléphone');

			$desktop = $this->getRows($this->getDesktopDocument($html));

			$this->assertEquals(['01/03/2026', 'CARB-1', 'Carburant', 'Station', '20', '136,20 €', '113,50 €', '18,16 €'], array_map(fn(string $text) => preg_replace('/^(TTC|TVA) /', '', $text), $desktop[0]), $label.' : le bureau garde le tiers et le taux enregistré');
			$this->assertEquals(['03/03/2026', 'FA-3', 'Filets', 'Station', '20', '400,00 €', '400,00 €', '80,00 €'], array_map(fn(string $text) => preg_replace('/^(TTC|TVA) /', '', $text), $desktop[6]), $label.' : et le TTC d\'un achat autoliquidé');

		});

	}

	/** Une TVA sans écriture d'origine ne montre que sa taxe ; un mois a son total dès que la période en compte deux. */
	public function testATaxWithoutBaseAndTheMonths(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->pose($accountingMode, $hasVat);

			$this->createPiece('REPRISE', [['44566', 514.65], ['401', -514.65]], '2026-01-01', 'TVA sur achats - REPRISE');
			$this->createPiece('A-1', [['60614', 100.00, 20.0], ['44566', 20.00, 0, 0], ['401', -120.00]], '2026-04-02', 'Achat');
			$this->createPiece('B-1', [['445662', 7.00], ['4452', -7.00]], '2026-10-02', 'Seule');

			$html = $this->renderJournal(['journalCode' => 'vat-buy', 'sort' => 'date'], $label);

			// Le livre des recettes n'a pas l'onglet TVA, et une structure non assujettie n'y a aucune ligne
			if($hasVat === FALSE or $accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([], $this->getRows($this->getServedDocument($html)), $label.' : aucune ligne de TVA');
				return;
			}

			$phone = $this->getPhoneDocument($html);

			$this->assertEquals([
				['01/01/2026', 'TVA sur achats - REPRISE', 'TVA 514,65 €'],
				['Mois de janvier 2026', 'TTC 0,00 €', 'HT 0,00 €', 'TVA 514,65 €'],
				['02/04/2026', 'Achat · A-1', '20 % de 100,00 €', 'TVA 20,00 €'],
				['Mois d\'avril 2026', 'TTC 120,00 €', 'HT 100,00 €', 'TVA 20,00 €'],
				['Total de la période', 'TTC 120,00 €', 'HT 100,00 €', 'TVA 534,65 €'],
				['02/10/2026', 'Seule · B-1', 'TVA 7,00 €'],
				['Total de la période', 'TVA 7,00 €'],
			], $this->getRows($phone), $label.' : au téléphone');

			$accounts = array_map($this->getPhoneText(...), iterator_to_array($phone->querySelectorAll('.badge-reference')));

			$this->assertEquals(['44566000', '44566200'], $accounts, $label.' : le numéro de chaque compte');

			$desktop = $this->getRows($this->getDesktopDocument($html));

			$this->assertEquals(['01/01/2026', 'REPRISE', 'TVA sur achats - REPRISE', '—', '—', '—', '—', 'TVA 514,65 €'], $desktop[0], $label.' : le bureau dit au tiret le taux et la base qui manquent');

			// Le bureau garde le total du mois, même seul
			$labels = array_column(array_filter($desktop, fn(array $row) => $row[0] === 'Total TVA'), 1);

			$this->assertEquals(['Mois de janvier 2026', 'Mois d\'avril 2026', 'Total de la période', 'Mois d\'octobre 2026', 'Total de la période'], $labels, $label.' : les totaux du bureau');

		});

	}

	private function createThirdParty(string $name): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $name]);

		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return $eThirdParty;

	}

	/** Chaque rang : ses cellules remplies, chacune derrière le nom que la carte écrit devant elle. */
	private function getRows(\Dom\HTMLDocument $document): array {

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

	/** La pièce que chaque lien vers le livre-journal cherche, sous le texte qu'il montre. */
	private function getDocumentLinks(\Dom\HTMLDocument $document): array {

		$documents = [];

		foreach($document->querySelectorAll('tbody a[href*="/livre-journal?"]') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
			$this->assertEquals($query['document'] ?? NULL, $this->getPhoneText($link), 'le lien cherche la pièce qu\'il montre');
			$documents[] = $query['document'] ?? NULL;
		}

		return $documents;

	}

}
?>
