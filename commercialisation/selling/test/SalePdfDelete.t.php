<?php
namespace selling;

/**
 * Les documents d'une vente (bon de livraison, devis) partent avec leur contenu quand la vente change de client ou
 * se supprime : un contenu qui reste garde son fichier au stockage (le ménage des médias suit `selling\PdfContent`),
 * avec le nom et l'adresse de l'ancien client, sans plus aucune ligne qui y mène.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). Le fichier du PDF s'écrit dans le stockage, que
 * l'annulation ne retire pas : tearDown() le retire.
 *
 * Lancement : dev/test package=selling file=SalePdfDelete
 */
class SalePdfDeleteTest extends \catalog\CatalogFixtureTest {

	private array $hashes = [];

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function tearDown(): void {

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

	}

	public function testCustomerChangeDeletesTheDocumentsWithTheirContent(): void {

		$eSale = $this->createSale($this->getCustomer(), ['preparationStatus' => Sale::DRAFT]);
		$ePdf = $this->createDeliveryNote($eSale);

		SaleLib::updateCustomer(SaleLib::getById($eSale['id']), $this->getCustomerOther());

		$this->assertFalse(Pdf::model()->whereId($ePdf['id'])->exists(), 'le bon de l\'ancien client est retiré');
		$this->assertFalse(PdfContent::model()->whereId($ePdf['content']['id'])->exists(), 'avec son contenu');

	}

	public function testSaleDeletionDeletesTheDocumentsWithTheirContent(): void {

		$eSale = $this->createSale($this->getCustomer(), ['preparationStatus' => Sale::DRAFT]);
		$ePdf = $this->createDeliveryNote($eSale);

		$fw = new \FailWatch();

		SaleLib::delete(SaleLib::getById($eSale['id']));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertFalse(Sale::model()->whereId($eSale['id'])->exists(), 'la vente en préparation se supprime');
		$this->assertFalse(Pdf::model()->whereId($ePdf['id'])->exists(), 'son bon de livraison avec elle');
		$this->assertFalse(PdfContent::model()->whereId($ePdf['content']['id'])->exists(), 'et son contenu');

	}

	private function createDeliveryNote(Sale $eSale): Pdf {

		// Sans build() ni PdfLib::generateBusiness(), dont le rendu demande Chrome : un bon de livraison dont le
		// contenu est un PDF minimal
		$ePdf = new Pdf([
			'type' => Pdf::DELIVERY_NOTE,
			'sale' => $eSale,
			'name' => 'BL-AI-'.uniqid(),
			'crc32' => $eSale['crc32'],
			'structure' => $eSale['structure'],
			'content' => PdfLib::generateDocument(\invoicing\FacturxReadTest::getPdf()),
			'version' => 1,
			'emailedAt' => NULL,
			'createdAt' => Pdf::model()->now(),
		]);

		Pdf::model()->insert($ePdf);

		PdfContent::model()
			->select('hash')
			->get($ePdf['content']);

		$this->hashes[] = $ePdf['content']['hash'];

		return $ePdf;

	}

}
?>
