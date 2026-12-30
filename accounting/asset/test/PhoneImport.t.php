<?php
namespace asset;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * L'aperçu d'un import d'immobilisations au téléphone : chaque valeur du fichier s'y lit avec le mot qui la nomme, sauf le
 * numéro de compte, que sa pastille désigne ; la tête ne nomme que l'immobilisation et sa valeur, et le motif d'une ligne
 * refusée suit la ligne qu'il concerne.
 *
 * Les lignes sont écrites à la main, aucune base n'est lue. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=asset file=PhoneImport
 */
class PhoneImportTest extends \Test {

	use \main\PhoneFixture;

	private \structure\Structure $eStructure;

	public function setUp(): void {

		$this->eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]);
		\structure\Structure::setConnected($this->eStructure);

	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	public function testEachValueIsNamed(): void {

		$document = $this->getPhoneDocument($this->getPreview());

		$this->assertEquals(['Immobilisation', 'Valeur'], $this->getPhoneHead($document));

		$rows = $this->readRows($document);

		$this->assertEquals(['Herse rotative', '2154', '6 348,00 €', 'résiduelle 100,00 €', 'acquis le 14/03/2024', 'en service le 01/04/2024', 'éco/fiscal L/D', '60/48 mois', 'déjà amorti 1 328,29 €'], $rows[0]);
		$this->assertEquals(['Compteur sans date', 'compte 9999', '900,00 €', 'résiduelle 0,00 €', 'acquis le 02/05/2025', 'éco/fiscal L/L', '36/36 mois', 'déjà amorti 0,00 €'], $rows[1], 'sans date de mise en service, la carte n\'en dit rien');
		$this->assertTrue(str_starts_with($rows[2][0], 'Le numéro de compte n\'a pas été retrouvé.'), 'le motif suit la ligne refusée : '.$rows[2][0]);
		$this->assertEquals(['Tracteur', '2182', '30 000,00 €', 'résiduelle 0,00 €', 'acquis le 03/01/2022', 'en service le 03/01/2022', 'éco/fiscal L/L', '60/60 mois', 'déjà amorti 9 000,00 €'], $rows[3]);
		$this->assertTrue(str_contains($rows[4][0] ?? '', 'amortissement théorique attendu à la reprise ≈ 24 000,00 €'), 'un avertissement s\'écrit aussi');
		$this->assertTrue(str_starts_with($rows[6][0] ?? '', 'Le compte 2111 n\'est pas amortissable'), 'et celui d\'un compte sans amortissement');
		$this->assertEquals(7, count($rows));

	}

	/** La carte ne nomme pas un compte accepté : sa pastille le désigne. Un compte refusé garde son mot, sans pastille. */
	public function testAnAcceptedAccountIsBadged(): void {

		$badges = [];

		foreach($this->getPhoneDocument($this->getPreview())->querySelectorAll('tbody > tr:has(> .util-list-subject)') as $row) {
			$badges[$this->getPhoneText($row->querySelector('.util-list-subject'))] = $this->getPhoneText($row->querySelector('.badge-reference'));
		}

		$this->assertEquals(['Herse rotative' => '2154', 'Compteur sans date' => '', 'Tracteur' => '2182', 'Terrain' => '2111'], $badges);

	}

	/** Le cadre d'une ligne à corriger est posé par csv.css sur ces deux classes, et entoure le rang suivant, son motif. */
	public function testARowToCorrectIsFramed(): void {

		$frames = array_map(
			fn(\Dom\Element $row) => array_values(array_intersect(iterator_to_array($row->classList), ['csv-error', 'csv-warning'])),
			iterator_to_array($this->getPhoneDocument($this->getPreview())->querySelectorAll('tbody > tr'))
		);

		$this->assertEquals([[], ['csv-error'], [], ['csv-warning'], [], ['csv-warning'], []], $frames);

	}

	/** Le bureau garde ses neuf colonnes, sans les mots de la carte. */
	public function testTheDeskKeepsItsColumns(): void {

		$document = $this->getServedDocument($this->getPreview());

		// La liste passe en tableau à 992 px (util-table-stack-md-down), et getDesktopDocument() lit le palier de 768
		foreach($document->querySelectorAll('.util-table-stack-card-only') as $node) {
			$node->remove();
		}

		$this->assertEquals(9, $document->querySelectorAll('thead > tr > th')->length);
		$this->assertEquals(['Herse rotative', '2154', '6 348,00 €', '100,00 €', '14/03/2024', '01/04/2024', 'L/D', '60/48', '1 328,29 €'], $this->readRows($document)[0]);
		$this->assertEquals('-', $this->readRows($document)[1][5], 'une date absente garde son tiret dans sa colonne');

	}

	private function getPreview(): string {

		return new CsvUi()->getImportFile($this->eStructure, [
			'eImportDuplicate' => new Import(),
			'errorsCount' => 1,
			'resumeDate' => '2026-01-01',
			'warningsCount' => 1,
			'nonAmortizableCount' => 1,
			'resumedCount' => 1,
			'import' => [
				$this->getAsset('Herse rotative', '2154', 6348.0, 100.0, '2024-03-14', '2024-04-01', AssetElement::DEGRESSIVE, 60, 48, 1328.29, []),
				$this->getAsset('Compteur sans date', '9999', 900.0, 0.0, '2025-05-02', NULL, AssetElement::LINEAR, 36, 36, 0.0, ['accountId']),
				$this->getAsset('Tracteur', '2182', 30000.0, 0.0, '2022-01-03', '2022-01-03', AssetElement::LINEAR, 60, 60, 9000.0, []) + ['amortizationWarning' => 24000.0],
				$this->getAsset('Terrain', '2111', 5000.0, 0.0, '2022-01-03', '2022-01-03', AssetElement::WITHOUT, 0, 0, 0.0, []) + ['nonAmortizableAccount' => '2111'],
			],
		]);

	}

	private function getAsset(string $description, string $account, float $value, float $residualValue, string $acquisitionDate, ?string $startDate, string $fiscalMode, int $economicDuration, int $fiscalDuration, float $economicAmortization, array $errors): array {

		return [
			'description' => $description,
			'account' => $account,
			'value' => $value,
			'residualValue' => $residualValue,
			'acquisitionDate' => $acquisitionDate,
			'startDate' => $startDate,
			'economicMode' => AssetElement::LINEAR,
			'fiscalMode' => $fiscalMode,
			'economicDuration' => $economicDuration,
			'fiscalDuration' => $fiscalDuration,
			'economicAmortization' => $economicAmortization,
			'errors' => $errors,
		];

	}

	private function readRows(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $row) => array_map(fn(\Dom\Element $cell) => strtr($this->getPhoneText($cell), ["\u{A0}" => ' ', "\u{202F}" => ' ']), iterator_to_array($row->children)), iterator_to_array($document->querySelectorAll('tbody > tr')));
	}

}
?>
