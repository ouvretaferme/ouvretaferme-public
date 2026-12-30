<?php
namespace selling;

/**
 * Le fichier du PDF d'un document manque au stockage, ou ne porte rien : l'envoi par e-mail refuse avant de marquer le
 * document envoyé (`PdfLib::getAttachmentByPdf()`), au lieu de faire partir une pièce jointe de 0 octet et de clôturer
 * une facture qui ne se renverrait plus. Facture, bon de livraison et devis passent par le même refus.
 *
 * En dev, un envoi dont l'adresse est dans `MailSetting::$devSendOnly` s'enregistre puis part chez le fournisseur : les
 * adresses du test sont en `example.org` et les requêtes HTTP fermées (`CurlLib::setLocked()`), le fournisseur n'est
 * jamais appelé. Tout s'annule avec la transaction de la méthode, sauf les fichiers du stockage, retirés au
 * `tearDown()`.
 *
 * Lancement : dev/test package=selling file=PdfSendMissingFile
 */
class PdfSendMissingFileTest extends \catalog\CatalogFixtureTest {

	const TO = 'zztest.pdf.introuvable@example.org';

	private array $devSendOnlyInitial = [];

	private array $hashes = [];

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;
		\util\CurlLib::setLocked(FALSE);

		// Le fichier du PDF s'écrit dans le stockage, que l'annulation de la transaction ne retire pas
		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

	}

	private function createCustomer(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::INDIVIDUAL,
			'commercialName' => 'Client du PDF introuvable '.uniqid(),
			'email' => self::TO,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	/**
	 * Un PDF minimal dans le stockage, dont le fichier est retiré, ou vidé, avant l'envoi.
	 */
	private function createContent(bool $empty): PdfContent {

		$ePdfContent = PdfLib::generateDocument(\invoicing\FacturxReadTest::getPdf());

		PdfContent::model()
			->select('hash')
			->get($ePdfContent);

		$this->hashes[] = $ePdfContent['hash'];

		$basename = new \media\PdfContentUi()->getBasenameByHash($ePdfContent['hash']);

		if($empty) {
			file_put_contents(\storage\DriverLib::directory().'/'.$basename, '');
		} else {
			\media\MediaSetting::$mediaDriver->delete($basename);
		}

		return $ePdfContent;

	}

	private function createInvoice(Customer $eCustomer, bool $empty): Invoice {

		// Sans build() ni InvoiceLib::generate(), dont le rendu demande Chrome : une facture émise, jamais envoyée
		$eInvoice = new Invoice([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'number' => 'AI-'.uniqid(),
			'profile' => Invoice::FINAL,
			'taxes' => Invoice::EXCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'date' => \Clock::date(),
			'dueDate' => \Clock::date(),
			'paymentStatus' => Invoice::NOT_PAID,
			'status' => Invoice::GENERATED,
			'content' => $this->createContent($empty),
		]);

		Invoice::model()->insert($eInvoice);

		return InvoiceLib::getById($eInvoice['id']);

	}

	private function createDocument(Sale $eSale, string $type, bool $empty): Pdf {

		// Sans build() ni PdfLib::generateBusiness(), dont le rendu demande Chrome : un document du jour, jamais envoyé
		$ePdf = new Pdf([
			'type' => $type,
			'sale' => $eSale,
			'name' => 'AI-'.uniqid(),
			'crc32' => $eSale['crc32'],
			'structure' => $eSale['structure'],
			'content' => $this->createContent($empty),
			'version' => 1,
			'emailedAt' => NULL,
			'createdAt' => Pdf::model()->now(),
		]);

		Pdf::model()->insert($ePdf);

		return $ePdf;

	}

	/**
	 * Joue un envoi avec l'adresse du test dans la liste de dev et les requêtes HTTP fermées, et rend les
	 * avertissements PHP : un e-mail remis au fournisseur fermé en laisse un, un fichier lu absent aussi.
	 */
	private function send(\Closure $send): array {

		\mail\MailSetting::$devSendOnly = [self::TO, $this->eStructure['legalEmail']];
		\util\CurlLib::setLocked(TRUE);

		$errors = [];

		set_error_handler(function(int $code, string $message) use(&$errors): bool {
			$errors[] = $message;
			return TRUE;
		});

		try {
			$send();
		} finally {
			restore_error_handler();
		}

		return $errors;

	}

	private function countEmails(Customer $eCustomer): int {

		return \mail\Email::model()
			->whereCustomer($eCustomer)
			->count();

	}

	private function assertInvoiceRefused(bool $empty): void {

		$eCustomer = $this->createCustomer();
		$eInvoice = $this->createInvoice($eCustomer, $empty);

		$fw = new \FailWatch();
		$errors = $this->send(fn() => PdfLib::sendEmailByInvoice($this->eStructure, $eInvoice));

		$this->assertEquals(['Invoice::fileMissing'], array_column($fw->get(), 1));
		$this->assertEquals([$eInvoice['number']], $fw->get()[0][2], 'le refus ne porte que le numéro, que le passage des commissions SumUp journalise');
		$this->assertEquals([], $errors, 'ni fichier lu absent ni e-mail remis au fournisseur');
		$this->assertEquals(0, $this->countEmails($eCustomer), 'aucun e-mail');

		$eInvoiceAfter = InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(NULL, $eInvoiceAfter['emailedAt'], 'la facture n\'est pas marquée envoyée');
		$this->assertFalse($eInvoiceAfter['closed'], 'la facture reste ouverte');
		$this->assertTrue($eInvoiceAfter->acceptSendEmail(), 'la facture reste à envoyer');
		$this->assertTrue($eInvoiceAfter->acceptRegenerate(), 'la facture se régénère, le geste que donne le refus');

	}

	public function testInvoiceWithoutFileIsRefused(): void {
		$this->assertInvoiceRefused(empty: FALSE);
	}

	public function testInvoiceWithEmptyFileIsRefused(): void {
		$this->assertInvoiceRefused(empty: TRUE);
	}

	/**
	 * La facture d'un abonnement s'envoie mais ne se régénère pas (`Invoice::acceptRegenerate()`) : son refus ne
	 * propose pas de la modifier.
	 */
	public function testLockedInvoiceIsRefusedWithoutRegeneration(): void {

		$eCustomer = $this->createCustomer();
		$eInvoice = $this->createInvoice($eCustomer, empty: FALSE);

		// Posé sur l'élément seul, sans vente d'abonnement en décor : l'envoi ne lit l'abonnement que par `acceptRegenerate()`
		$eInvoice['passSubscription'] = TRUE;
		$this->assertFalse($eInvoice->acceptRegenerate(), 'précondition : la facture ne se modifie plus');
		$this->assertTrue($eInvoice->acceptSendEmail(), 'précondition : la facture s\'envoie');

		$fw = new \FailWatch();
		$this->send(fn() => PdfLib::sendEmailByInvoice($this->eStructure, $eInvoice));

		$this->assertEquals(['Invoice::fileMissingLocked'], array_column($fw->get(), 1));
		$this->assertEquals(0, $this->countEmails($eCustomer), 'aucun e-mail');
		$this->assertEquals(NULL, InvoiceLib::getById($eInvoice['id'])['emailedAt'], 'la facture n\'est pas marquée envoyée');

	}

	private function assertDocumentRefused(string $type, bool $empty): void {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer);
		$ePdf = $this->createDocument($eSale, $type, $empty);

		$fw = new \FailWatch();
		$errors = $this->send(fn() => PdfLib::sendEmailBySale($this->eStructure, SaleLib::getById($eSale['id']), $type));

		$this->assertEquals(['Pdf::fileMissing'], array_column($fw->get(), 1));
		$this->assertEquals([$type], $fw->get()[0][2], 'le refus nomme le document');
		$this->assertEquals([], $errors, 'ni fichier lu absent ni e-mail remis au fournisseur');
		$this->assertEquals(0, $this->countEmails($eCustomer), 'aucun e-mail');
		$this->assertEquals(NULL, Pdf::model()->select('emailedAt')->whereId($ePdf['id'])->get()['emailedAt'], 'le document n\'est pas marqué envoyé');

	}

	public function testDeliveryNoteWithoutFileIsRefused(): void {
		$this->assertDocumentRefused(Pdf::DELIVERY_NOTE, empty: FALSE);
	}

	public function testDeliveryNoteWithEmptyFileIsRefused(): void {
		$this->assertDocumentRefused(Pdf::DELIVERY_NOTE, empty: TRUE);
	}

	public function testOrderFormWithoutFileIsRefused(): void {
		$this->assertDocumentRefused(Pdf::ORDER_FORM, empty: FALSE);
	}

	/**
	 * Le message de chaque refus se rend, sans clé manquante ni option absente.
	 */
	public function testMessages(): void {

		foreach([
			['Invoice::fileMissing', ['AI-0001']],
			['Invoice::fileMissingLocked', ['AI-0001']],
			['Pdf::fileMissing', [Pdf::ORDER_FORM]],
			['Pdf::fileMissing', [Pdf::DELIVERY_NOTE]],
		] as [$fqn, $options]) {

			$message = AlertUi::getError($fqn, $options);
			$message = ($message instanceof \Closure) ? $message() : $message;

			$this->assertTrue(is_string($message) and $message !== '', $fqn);

		}

	}

}
?>
