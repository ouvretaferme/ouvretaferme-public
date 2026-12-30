<?php
namespace financialYear;

/**
 * Un document de l'exercice régénéré ne remplace l'ancien qu'une fois rendu.
 *
 * La file régénère les documents d'un exercice hors de toute transaction : `overview\PdfLib::generate()` supprimait la ligne
 * de l'ancien document et validait avant le rendu, si bien qu'un rendu en échec laissait une ligne sans contenu à sa place.
 *
 * Sur F5, exercice 2026. Un rendu en échec se provoque par un type sans page, que `generateDocument()` refuse, et un rendu
 * réussi se rend vide (`\main\PdfLib::setBlank()`), Chromium lisant sinon une adresse qui ne voit pas la transaction.
 *
 * Lancement : dev/test package=financialYear file=DocumentReplace
 */
class DocumentReplaceTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const TYPE_WITHOUT_PAGE = 'fec-attestation';

	/** Les fichiers écrits, que l'annulation de la transaction laisse dans le stockage. */
	private array $hashes = [];

	public function tearDown(): void {

		parent::tearDown();

		\main\PdfLib::setBlank(FALSE);

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\FinancialYearPdfUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

	}

	public function testFailedRenderingKeepsThePreviousDocument(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$ePdfBefore = $this->createPdf($eFinancialYear, self::TYPE_WITHOUT_PAGE);

		try {
			\overview\PdfLib::generate(\structure\StructureLib::getById(self::STRUCTURE), $eFinancialYear, self::TYPE_WITHOUT_PAGE);
			$this->assertFail('le rendu d\'un type sans page a rendu un document au lieu de lever');
		} catch(\Exception $e) {
			$this->assertEquals('Unknown document type', $e->getMessage(), 'le rendu lève');
		}

		$cPdf = $this->getPdfs($eFinancialYear, self::TYPE_WITHOUT_PAGE);

		$this->assertEquals([$ePdfBefore['id']], $cPdf->getIds(), 'l\'ancien document reste seul');
		$this->assertTrue($cPdf->first()['content']->is($ePdfBefore['content']), 'avec son contenu');

	}

	public function testRenderedDocumentReplacesOnlyThePreviousOne(): void {

		\main\PdfLib::setBlank(TRUE);

		$eFinancialYear = $this->financialYearByYear('2026');

		$ePdfBefore = $this->createPdf($eFinancialYear, DocumentLib::BALANCE);
		$ePdfOtherType = $this->createPdf($eFinancialYear, DocumentLib::BOOK);
		$ePdfOtherYear = $this->createPdf($this->financialYearByYear('2025'), DocumentLib::BALANCE);

		$ePdf = \overview\PdfLib::generate(\structure\StructureLib::getById(self::STRUCTURE), $eFinancialYear, DocumentLib::BALANCE);
		$this->hashes[] = PdfContent::model()->select('hash')->whereId($ePdf['content'])->get()['hash'];

		$cPdf = $this->getPdfs($eFinancialYear, DocumentLib::BALANCE);

		$this->assertEquals([$ePdf['id']], $cPdf->getIds(), 'le nouveau document est seul');
		$this->assertDiffer($ePdfBefore['id'], $ePdf['id'], 'l\'ancien est parti');
		$this->assertTrue($cPdf->first()['content']->is($ePdf['content']), 'le nouveau désigne son contenu en base');
		$this->assertTrue(\overview\PdfLib::getContentByPdf(PdfContent::model()->select(PdfContent::getSelection())->whereId($ePdf['content'])->get()) !== NULL, 'dont le fichier se lit');

		$this->assertEquals([$ePdfOtherType['id']], $this->getPdfs($eFinancialYear, DocumentLib::BOOK)->getIds(), 'un autre type ne bouge pas');
		$this->assertEquals([$ePdfOtherYear['id']], $this->getPdfs($this->financialYearByYear('2025'), DocumentLib::BALANCE)->getIds(), 'un autre exercice non plus');

	}

	/** Sans build() : ni `Pdf` ni `PdfContent` ne déclarent de propriétés de création, et le décor veut un document déjà rendu. */
	private function createPdf(FinancialYear $eFinancialYear, string $type): Pdf {

		$ePdfContent = new PdfContent();
		PdfContentLib::create($ePdfContent);

		// Le décor retire ce que la structure aurait déjà généré, pour compter les seules lignes du cas
		Pdf::model()
			->whereFinancialYear($eFinancialYear)
			->whereType($type)
			->delete();

		$ePdf = new Pdf([
			'name' => $type,
			'type' => $type,
			'financialYear' => $eFinancialYear,
			'content' => $ePdfContent,
		]);

		Pdf::model()->insert($ePdf);

		return $ePdf;

	}

	private function getPdfs(FinancialYear $eFinancialYear, string $type): \Collection {

		return Pdf::model()
			->select(['id', 'content'])
			->whereFinancialYear($eFinancialYear)
			->whereType($type)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

}
?>
