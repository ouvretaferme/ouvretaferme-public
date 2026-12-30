<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'envoi groupé de factures électroniques s'arrête en route quand la plateforme ne répond plus, ou retient une facture : les
 * premières sont parties, l'écran ne s'est pas rechargé, et le même lot se renvoie. Il reprend aux factures qui restent au
 * lieu de se refuser pour celles qui sont parties.
 *
 * Aucune plateforme n'est appelée : le lot s'arrête au contrôle du numéro de TVA du client, qui la précède, ou n'a plus rien
 * à envoyer.
 *
 * Lancement : dev/test package=selling file=InvoicingBatchResent
 */
class InvoicingBatchResentTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;

	const ELECTRONIC_ADDRESS = '0225:000000034';

	public function setUp(): void {

		parent::setUp();

		\structure\FeatureLib::updateFeature($this->eStructure, 'hasPdp', TRUE);
		\structure\FeatureLib::forget($this->eStructure);

		// Sans build() : la route exige un numéro de TVA d'une structure assujettie, le décor n'en a pas
		\structure\ConfigurationLib::updateProperty($this->eStructure, 'vatNumber', 'FR32000000034');

		\util\CurlLib::setLocked(TRUE);

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);

		parent::tearDown();

		\structure\FeatureLib::forget($this->eStructure);

	}

	public function testABatchResumesAtTheInvoicesLeft(): void {

		$eInvoiceSent = $this->createInvoiceToSend('000000034');
		$eInvoiceLeft = $this->createInvoiceToSend('000000034');

		$this->assertTrue($eInvoiceSent->acceptSendInvoicing() and $eInvoiceLeft->acceptSendInvoicing(), 'témoin : les deux factures sont prêtes à partir');

		$this->markSent($eInvoiceSent);

		$this->assertFalse(InvoiceLib::getById($eInvoiceSent['id'])->acceptSendInvoicing(), 'témoin : la première est partie');

		$action = $this->send([$eInvoiceSent, $eInvoiceLeft]);

		$this->assertEquals(['selling\Invoice::customerVatNumberKey'], $this->getFails($action), 'le lot va jusqu\'à la facture qui reste, dont le numéro de TVA du client est faux ('.$this->describeThrown($action).')');

	}

	public function testABatchAlreadySentIsDone(): void {

		$eInvoice = $this->createInvoiceToSend('000000034');
		$this->markSent($eInvoice);

		$action = $this->send([$eInvoice]);

		$this->assertTrue($action instanceof \ReloadAction, 'le lot est déjà parti, l\'écran se recharge ('.$this->describeThrown($action).')');

	}

	/** Une facture jamais partie, et qui ne peut pas partir, refuse toujours le lot. */
	public function testAnInvoiceThatCannotBeSentIsStillRefused(): void {

		$eInvoice = $this->createInvoiceToSend('000000034');

		// Sans build() : une fiche passée de professionnel à particulier depuis l'affichage de la liste
		Customer::model()->update($eInvoice['customer'], ['type' => Customer::PRIVATE]);

		$action = $this->send([$eInvoice]);

		$this->assertTrue($action instanceof \NotExpectedAction, 'le lot se refuse ('.$this->describeThrown($action).')');

	}

	private function send(array $invoices): \Throwable {

		return $this->replayPage('selling/invoice', 'doSendInvoicingCollection', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), [
			'ids' => array_map(fn(Invoice $eInvoice): string => (string)$eInvoice['id'], $invoices),
		]);

	}

	private function getFails(\Throwable $action): array {
		return ($action instanceof \FailAction) ? array_map(fn(array $fail): string => $fail[0].'\\'.$fail[1], $action->getFailWatch()->get()) : [];
	}

	/** Ce que l'envoi laisse sur la facture : sa facture électronique. Le script ne lit pas celle-ci, son lien suffit. */
	private function markSent(Invoice $eInvoice): void {
		Invoice::model()->update($eInvoice, ['invoicing' => new \invoicing\Invoicing(['id' => 1])]);
	}

	/** Une facture d'une vente livrée à un professionnel, adressée et prête à partir. Son numéro de TVA a une clé fausse. */
	private function createInvoiceToSend(string $siren): Invoice {

		$eCustomer = new Customer([
			'structure' => $this->getStructureFull(),
			'type' => Customer::PRO,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Épicerie du décor '.uniqid(),
			'legalName' => 'Épicerie du décor',
			'siret' => $siren.'00025',
			'vatNumber' => 'FR18'.$siren,
			'electronicAddress' => self::ELECTRONIC_ADDRESS,
			'invoiceStreet1' => '2 place du Décor',
			'invoicePostcode' => '63450',
			'invoiceCity' => 'Saint-Amant-Tallende',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : le formulaire refuse aujourd'hui cette clé, que les fiches d'avant portent encore
		CustomerLib::create($eCustomer);

		$eSale = $this->createSaleWithItems([[120.00, 20.0]], [
			'customer' => CustomerLib::getById($eCustomer['id']),
			'type' => Customer::PRO,
		], withPayment: FALSE);

		$eInvoice = $this->createInvoice($eSale);

		$ePdfContent = new PdfContent(['hash' => str_pad(uniqid(), 20, '0')]);
		PdfContent::model()->insert($ePdfContent);

		$eInvoice->merge([
			'dueDate' => $eInvoice['date'],
			'content' => $ePdfContent,
			'structureElectronicAddress' => self::ELECTRONIC_ADDRESS,
		]);

		// Sans build() : l'échéance est celle de la facture, et le contenu, que la génération pose, n'est lu par aucun cas
		InvoiceLib::update($eInvoice, ['dueDate', 'content', 'structureElectronicAddress']);

		$this->setInvoiceGenerated($eInvoice);

		return InvoiceLib::getById($eInvoice['id']);

	}

}
?>
