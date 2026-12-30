<?php
namespace financialYear;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les archives et l'inventaire des stocks au téléphone. Une archive y dit sa période et chaque document garde son
 * empreinte et son téléchargement ; un compte de stock garde son solde, et chacun de ses champs porte un libellé qui
 * l'ouvre, jusque dans la ligne que l'écran ajoute sans se recharger.
 *
 * L'archive et le compte de stock sont écrits à la main. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=financialYear file=PhoneLists
 */
class PhoneListsTest extends \account\AccountingTest {

	use \main\PhoneFixture;

	public function testAnArchiveSaysItsPeriodAndDownloadsItsDocuments(): void {

		$document = $this->getPhoneDocument(new ArchiveUi()->getList($this->getArchives(), isCashReceipts: FALSE));

		$this->assertEquals(['PériodeArchive · Exercice · Création'], $this->getPhoneHead($document));

		$row = $document->querySelector('tbody > tr');

		$this->assertEquals(['12', '2025', '01/01/2025 au 31/12/2025', '02/01/2026 à 14:05', 'À la clôture'], array_map($this->getPhoneText(...), iterator_to_array($row->children)));

		$documents = [];

		foreach($document->querySelectorAll('.archive-documents-table tr') as $line) {
			parse_str(parse_url($line->querySelector('a[data-ajax-download]')?->getAttribute('href') ?? '', PHP_URL_QUERY) ?? '', $query);
			$documents[] = [...array_map($this->getPhoneText(...), iterator_to_array($line->children)), $query['id'] ?? NULL];
		}

		$this->assertEquals([
			['FEC', hash('sha256', 'fec'), 'Télécharger', '31'],
			['Balance', hash('sha256', 'balance'), 'Télécharger', '32'],
		], $documents, 'chaque document télécharge le sien');

	}

	public function testTheCashReceiptsArchiveNamesItsYear(): void {
		$this->assertEquals(['PériodeArchive · Année · Création'], $this->getPhoneHead($this->getPhoneDocument(new ArchiveUi()->getList($this->getArchives(), isCashReceipts: TRUE))));
	}

	/** Chaque libellé ouvre le champ de sa ligne, le solde reste lu, et un refus ne s'écrit pas dans un libellé que le bureau cache. */
	public function testEachStockFieldIsNamed(): void {

		$html = $this->getInventory();
		$document = $this->getPhoneDocument($html);

		$this->assertEquals(['Compte', 'Solde actuel'], $this->getPhoneHead($document));

		$rows = $document->querySelectorAll('#account-inventory table > tbody > tr');
		$this->assertEquals(3, $rows->length, 'les deux comptes et la ligne d\'ajout');

		$this->assertEquals('600,00 €', strtr($this->getPhoneText($rows[0]->children[1]), ["\u{A0}" => ' ', "\u{202F}" => ' ']), 'le solde que l\'enregistrement annule');

		$this->assertEquals([
			['Compté au 31/12/2026', 'value[31100000]'],
			['Contrepartie', 'variationAccountLabel[31100000]'],
		], $this->readFields($document, $rows[0]));

		$this->assertEquals([
			['Compte de stock', 'accountLabel'],
			['Compté au 31/12/2026', 'newValue'],
		], $this->readFields($document, $rows[2]), 'la contrepartie et son libellé attendent le choix du compte');

		$this->assertEquals([[], ['9'], []], array_map(
			fn(\Dom\Element $row) => array_map(fn(\Dom\Element $link) => $link->getAttribute('post-id'), iterator_to_array($row->querySelectorAll('a[data-ajax*="/financialYear/inventory:doDelete"]'))),
			iterator_to_array($rows)
		), 'seul un compte enregistré se retire, par son identifiant');

		$served = $this->getServedDocument($html);

		$this->assertEquals([['Contrepartie', 'variationAccountLabel[new]']], $this->readFields($served, $served->querySelector('[data-inventory-variation]')));

		$this->assertEquals(0, $served->querySelectorAll('#account-inventory [data-wrapper] .form-control-label')->length, 'aucun libellé de carte où un refus s\'écrirait');

	}

	/** Le gabarit sert à chaque ligne ajoutée : le libellé et le champ y prennent l'identifiant du compte. */
	public function testAnAddedStockRowNamesItsOwnField(): void {

		preg_match('#<template id="account-inventory-template">(.*?)</template>#s', $this->getInventory(), $matches);

		$html = '<table>';
		foreach(['31100000', '32100000'] as $accountLabel) {
			$html .= str_replace('__account__', $accountLabel, $matches[1] ?? '');
		}
		$html .= '</table>';

		$document = $this->getPhoneDocument($html);

		foreach(['31100000', '32100000'] as $accountLabel) {
			$row = $document->querySelector('[data-inventory-row="'.$accountLabel.'"]');
			$this->assertEquals([['Compté au 31/12/2026', 'value['.$accountLabel.']']], $this->readFields($document, $row), 'la ligne du '.$accountLabel);
			$this->assertTrue($row->querySelector('a[onclick="FinancialYearInventory.removeRow(this)"]') !== NULL, 'et elle se retire');
		}

	}

	/** Chaque libellé d'un rang et le `data-wrapper` du champ qu'il ouvre. */
	private function readFields(\Dom\HTMLDocument $document, \Dom\Element $row): array {

		$fields = [];

		foreach($row->querySelectorAll('label') as $label) {
			$fields[] = [$this->getPhoneText($label), $document->getElementById($label->getAttribute('for'))?->closest('[data-wrapper]')?->getAttribute('data-wrapper')];
		}

		return $fields;

	}

	private function getInventory(): string {

		return new InventoryUi()->index($this->eStructure, $this->getFinancialYear('2026'), ['31100000' => [
			'accountLabel' => '31100000',
			'description' => 'Engrais',
			'eAccount' => new \account\Account(),
			'eAccountVariation' => new \account\Account(),
			'eInventory' => new Inventory(),
			'current' => 600.0,
			'value' => NULL,
			'variationClass' => '603',
		], '37100000' => [
			'accountLabel' => '37100000',
			'description' => 'Marchandises',
			'eAccount' => new \account\Account(),
			'eAccountVariation' => new \account\Account(),
			'eInventory' => new Inventory(['id' => 9]),
			'current' => 250.0,
			'value' => 180.0,
			'variationClass' => '603',
		]], []);

	}

	private function getArchives(): \Collection {

		return new \Collection([new Archive([
			'id' => 12,
			'financialYear' => $this->getFinancialYear('2025'),
			'from' => '2025-01-01',
			'to' => '2025-12-31',
			'createdAt' => '2026-01-02 14:05:00',
			'reason' => Archive::CLOSING,
			'cDocument' => new \Collection([
				new ArchiveDocument(['id' => 31, 'type' => ArchiveSetting::FEC, 'sha256' => hash('sha256', 'fec')]),
				new ArchiveDocument(['id' => 32, 'type' => ArchiveSetting::BALANCE, 'sha256' => hash('sha256', 'balance')]),
			]),
		])]);

	}

	private function getFinancialYear(string $year): FinancialYear {
		return new FinancialYear(['id' => (int)$year, 'startDate' => $year.'-01-01', 'endDate' => $year.'-12-31']);
	}

}
?>
