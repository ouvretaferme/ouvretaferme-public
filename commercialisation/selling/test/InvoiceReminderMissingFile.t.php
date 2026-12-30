<?php
namespace selling;

/**
 * Le fichier du PDF d'une facture à relancer manque au stockage, ou ne porte rien : la relance refuse avant de se
 * réserver (`InvoiceLib::updateReminded()`), au lieu de partir avec une pièce jointe de 0 octet et de marquer la facture
 * relancée, ce qui l'empêcherait d'être relancée de nouveau. Le refus dit le geste qui le lève : modifier la facture puis
 * la relancer quand elle est encore modifiable, écrire à l'équipe quand elle est close, ce qu'est une facture partie par
 * e-mail. Le PDF présent, la relance part, ce qui prouve que le refus tient au fichier.
 *
 * L'envoi est ouvert aux seules adresses du test (`MailSetting::$devSendOnly`, en `example.org`) et les requêtes HTTP
 * sont fermées (`CurlLib::setLocked()`) : aucun e-mail ne quitte le poste. Tout s'annule avec la transaction de la
 * méthode, sauf les fichiers du stockage, retirés au `tearDown()`.
 *
 * Lancement : dev/test package=selling file=InvoiceReminderMissingFile
 */
class InvoiceReminderMissingFileTest extends \catalog\CatalogFixtureTest {

	const TO = 'zztest.relance.pdf.introuvable@example.org';

	/** Figé pour que l'échéance du décor soit passée et attende la première relance. */
	private const NOW = '2026-06-15 10:00:00';

	private array $devSendOnlyInitial = [];

	private array $hashes = [];

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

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
			'commercialName' => 'Client de la relance sans PDF '.uniqid(),
			'email' => self::TO,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	/**
	 * Un PDF minimal dans le stockage, laissé tel quel, retiré, ou vidé.
	 */
	private function createContent(?bool $empty): PdfContent {

		$ePdfContent = PdfLib::generateDocument(\invoicing\FacturxReadTest::getPdf());

		PdfContent::model()
			->select('hash')
			->get($ePdfContent);

		$this->hashes[] = $ePdfContent['hash'];

		$basename = new \media\PdfContentUi()->getBasenameByHash($ePdfContent['hash']);

		if($empty === TRUE) {
			file_put_contents(\storage\DriverLib::directory().'/'.$basename, '');
		} else if($empty === FALSE) {
			\media\MediaSetting::$mediaDriver->delete($basename);
		}

		return $ePdfContent;

	}

	/**
	 * Une facture émise, impayée, échue depuis deux semaines et jamais relancée. `$empty` à NULL laisse son PDF en place.
	 */
	private function createInvoice(?bool $empty, bool $closed): Invoice {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer);

		// Sans build() ni InvoiceLib::generate(), dont le rendu demande Chrome : une facture émise, dont la page n'a rien à
		// valider ; close comme l'est une facture partie par e-mail (`InvoiceLib::updateEmailed()`)
		$eInvoice = new Invoice([
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'sales' => [$eSale['id']],
			'number' => 'AI-'.uniqid(),
			'profile' => Invoice::FINAL,
			'taxes' => Invoice::EXCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'date' => '2026-05-15',
			'dueDate' => '2026-06-01',
			'paymentStatus' => Invoice::NOT_PAID,
			'status' => Invoice::GENERATED,
			'content' => $this->createContent($empty),
			'emailedAt' => $closed ? '2026-05-15 12:00:00' : NULL,
			'closed' => $closed,
		]);

		Invoice::model()->insert($eInvoice);

		Sale::model()->update($eSale, ['invoice' => $eInvoice]);

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$this->assertTrue($eInvoice->acceptReminder(), 'précondition : la facture attend sa première relance');
		$this->assertEquals($closed === FALSE, $eInvoice->acceptRegenerate(), 'précondition : la facture '.($closed ? 'close ne se modifie plus' : 'ouverte se modifie'));

		return $eInvoice;

	}

	/**
	 * Joue la relance avec l'adresse du test dans la liste de dev et les requêtes HTTP fermées, et rend les
	 * avertissements PHP : un fichier lu absent en laisse un.
	 */
	private function remind(Invoice $eInvoice): array {

		\mail\MailSetting::$devSendOnly = [self::TO, $this->eStructure['legalEmail']];
		\util\CurlLib::setLocked(TRUE);

		$errors = [];

		set_error_handler(function(int $code, string $message) use(&$errors): bool {
			$errors[] = $message;
			return TRUE;
		});

		try {
			InvoiceLib::reminder($this->eStructure, $eInvoice);
		} finally {
			restore_error_handler();
		}

		return $errors;

	}

	private function countEmails(Invoice $eInvoice): int {

		return \mail\Email::model()
			->whereCustomer($eInvoice['customer'])
			->count();

	}

	private function assertRefused(Invoice $eInvoice, string $fail): void {

		$fw = new \FailWatch();
		$this->remind($eInvoice);

		$this->assertEquals([$fail], array_column($fw->get(), 1));
		$this->assertEquals([$eInvoice['number']], $fw->get()[0][2], 'le refus porte le numéro de la facture');
		$this->assertEquals(0, $this->countEmails($eInvoice), 'aucun e-mail');

		$eInvoiceAfter = InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(NULL, $eInvoiceAfter['remindedAt'], 'la facture n\'est pas marquée relancée');
		$this->assertTrue($eInvoiceAfter->acceptReminder(), 'la facture attend toujours sa relance');

	}

	public function testOpenInvoiceWithoutFileIsRefusedWithRegeneration(): void {
		$this->assertRefused($this->createInvoice(empty: FALSE, closed: FALSE), 'Invoice::fileMissingReminder');
	}

	public function testOpenInvoiceWithEmptyFileIsRefusedWithRegeneration(): void {
		$this->assertRefused($this->createInvoice(empty: TRUE, closed: FALSE), 'Invoice::fileMissingReminder');
	}

	/**
	 * Une facture envoyée par e-mail est close : la régénérer ferait un autre document que celui du client.
	 */
	public function testEmailedInvoiceWithoutFileIsRefusedWithoutRegeneration(): void {
		$this->assertRefused($this->createInvoice(empty: FALSE, closed: TRUE), 'Invoice::fileMissingLocked');
	}

	/**
	 * Le témoin : le même décor avec son PDF relance, et marque la facture relancée.
	 */
	public function testInvoiceWithFileIsReminded(): void {

		$eInvoice = $this->createInvoice(empty: NULL, closed: TRUE);

		$fw = new \FailWatch();
		$this->remind($eInvoice);

		$this->assertEquals([], array_column($fw->get(), 1), 'aucun refus');
		$this->assertEquals(1, $this->countEmails($eInvoice), 'la relance est enregistrée pour le client');
		$this->assertEquals('2026-06-15', InvoiceLib::getById($eInvoice['id'])['remindedAt'], 'la facture est marquée relancée');

	}

	/**
	 * Le message de chaque refus se rend, sans clé manquante ni option absente.
	 */
	public function testMessages(): void {

		foreach(['Invoice::fileMissingReminder', 'Invoice::fileMissingLocked'] as $fqn) {

			$message = AlertUi::getError($fqn, ['AI-0001']);
			$message = ($message instanceof \Closure) ? $message() : $message;

			$this->assertTrue(is_string($message) and str_contains($message, 'AI-0001'), $fqn);

		}

	}

}
?>
