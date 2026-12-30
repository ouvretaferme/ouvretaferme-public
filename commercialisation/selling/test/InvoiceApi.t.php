<?php
namespace selling;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * Test bout-en-bout de l'API publique selling\Invoice
 * (commercialisation/selling/api/Invoice_0_1beta.a.php).
 *
 * Lancement : dev/test package=selling file=InvoiceApi
 */
class InvoiceApiTest extends \catalog\CatalogFixtureTest {

	use \mail\RefusedMailFixture;

	/** L'adresse du client à qui une facture part. */
	const TO = 'zztest.facture.api@example.org';

	/** Les documents écrits dans le stockage par le cas, que l'annulation de la transaction ne retire pas. */
	private array $hashes = [];

	private array $devSendOnlyInitial = [];

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	/**
	 * Le PDF d'une facture rend une page vide (`\main\PdfLib::setBlank()`) : son rendu passe par une adresse de
	 * www.dev, qui ne voit pas la facture restée dans la transaction de la méthode, et pdf.js refuse d'imprimer la
	 * page d'erreur qu'elle rend. Le téléchargement rend ce PDF tel que la génération l'a produit.
	 */
	public function setUp(): void {

		parent::setUp();

		\main\PdfLib::setBlank(TRUE);

		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;

	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;
		\util\CurlLib::setLocked(FALSE);

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

	}

	/** Le fichier de la facture, retiré du stockage à la fin du cas. Une facture restée sans document n'a rien à retirer. */
	private function deleteContentAfter(Invoice $eInvoice): void {

		if($eInvoice['content']->empty()) {
			return;
		}

		$this->hashes[] = PdfContent::model()
			->whereId($eInvoice['content']['id'])
			->getValue('hash');

	}

	/**
	 * Une facture générée, ouverte et sans règlement, posée par l'API.
	 *
	 * La génération est jouée sans son PDF : `InvoiceLib::generate()` passe par le moteur de rendu et
	 * dépose le fichier hors de la base, deux effets que la transaction du test n'annulerait pas. On en
	 * reprend les écritures que l'API observe : le numéro (`associateDocument()`), un document sans
	 * fichier, que la route de téléchargement ne lit pas, et le statut.
	 */
	private function getInvoice(): Invoice {

		return $this->once('invoiceGenerated', function() {

			$ePdfContent = new PdfContent();
			PdfContentCrud::create($ePdfContent);

			return $this->generateInvoice($this->createInvoice(), $ePdfContent);

		});

	}

	/** Une facture générée, dont le document est dans le stockage et dont le client a une adresse e-mail. */
	private function getInvoiceWithDocument(string $pdf): Invoice {

		$eInvoice = $this->generateInvoice($this->createInvoice(customerOverride: ['email' => self::TO]), PdfLib::generateDocument($pdf));

		$this->deleteContentAfter($eInvoice);

		return $eInvoice;

	}

	/** La génération d'une facture confirmée, comme la tâche la joue, son document compris. */
	private function generateDocument(int $id): Invoice {

		$eInvoice = InvoiceLib::getById($id);
		$eInvoice['cSale'] = SaleLib::getByIds($eInvoice['sales']);

		InvoiceLib::generate($eInvoice);

		$eInvoice = $this->readInvoice($id);

		$this->deleteContentAfter($eInvoice);

		return $eInvoice;

	}

	private function generateInvoice(array $create, PdfContent $ePdfContent): Invoice {

		$this->assertEquals(201, $create['status']);

		$eInvoice = InvoiceLib::getById($create['body']['id']);

		InvoiceLib::associateDocument($eInvoice);

		// Sans build() : aucun formulaire ne poste le document, que la génération pose
		$eInvoice['content'] = $ePdfContent;
		InvoiceLib::update($eInvoice, ['content']);

		InvoiceLib::updateStatus($eInvoice, Invoice::GENERATED);

		$eInvoice = $this->readInvoice($create['body']['id']);

		$this->assertEquals(Invoice::GENERATED, $eInvoice['status']);
		$this->assertFalse($eInvoice['closed'], 'la facture générée reste ouverte');

		return $eInvoice;

	}

	/** La facture telle que la base la porte. */
	private function readInvoice(int $id): Invoice {

		return Invoice::model()
			->select(['id', 'number', 'status', 'generation', 'closed', 'customer', 'sales', 'content', 'date', 'comment', 'paymentStatus', 'emailedAt', 'remindedAt'])
			->whereId($id)
			->get();

	}

	/**
	 * Un appel qui envoie un e-mail. En dev, un e-mail ne s'enregistre que si son adresse est dans
	 * `MailSetting::$devSendOnly`, puis il part chez le fournisseur : l'adresse du client y est seule et le réseau est
	 * fermé, l'e-mail s'enregistre et le fournisseur n'est jamais appelé. Le cas qui envoie déclare le refus que l'envoi signale.
	 */
	private function callApiMail(string $route, int $id): array {

		\mail\MailSetting::$devSendOnly = [self::TO];
		\util\CurlLib::setLocked(TRUE);

		return $this->callApi('PATCH', $route, body: [], get: ['id' => $id]);

	}

	/** Le destinataire de chaque e-mail enregistré pour le client de la facture. */
	private function getEmails(Invoice $eInvoice): array {

		return \mail\Email::model()
			->select('to')
			->whereCustomer($eInvoice['customer'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('to');

	}

	/**
	 * Un client particulier, fabriqué par l'API : Customer::acceptInvoice() ne refuse que le point de
	 * vente, et getInvoiceErrors() ne contrôle siret et adresse que sur un professionnel.
	 */
	private function createCustomer(array $override = []): int {

		$country = $this->eStructure['legalCountry']['id'];

		$create = $this->callApi('POST', 'customer', body: $override + [
			'category' => Customer::PRIVATE,
			'firstName' => 'TEST API',
			'lastName' => 'Facture '.uniqid(),
			'commercialName' => NULL,
			'name' => NULL,
			'legalName' => NULL,
			'contactName' => NULL,
			'deliveryCountry' => $country,
			'invoiceCountry' => $country,
			'walletEnabled' => FALSE,
			'invoiceStreet1' => NULL,
			'invoiceStreet2' => NULL,
			'invoicePostcode' => NULL,
			'invoiceCity' => NULL,
			'deliveryStreet1' => NULL,
			'deliveryStreet2' => NULL,
			'deliveryPostcode' => NULL,
			'deliveryCity' => NULL,
			'siret' => NULL,
			'vatNumber' => NULL,
			'vatApplication' => Customer::NORMAL,
			'electronicAddress' => NULL,
			'email' => NULL,
			'phone' => NULL,
			'defaultPaymentMethod' => NULL
		]);

		$this->assertEquals(201, $create['status']);

		return $create['body']['id'];

	}

	/**
	 * Une vente facturable, fabriquée pour le test : livrée, non facturée, d'un montant positif.
	 *
	 * Elle n'est plus cherchée en base. La dernière vente livrée non facturée y est un avoir aussi
	 * bien qu'une vente, et la facture qui en découle porte alors un total négatif : mesuré sur une
	 * copie de la production, la première retenue était à -17,94 €.
	 *
	 * @return array{sale: int, customer: int}
	 */
	private function createSaleToInvoice(array $customerOverride = [], Customer $eCustomer = new Customer()): array {

		$customer = $eCustomer->empty() ? $this->createCustomer($customerOverride) : $eCustomer['id'];

		$create = $this->callApi('POST', 'sale', body: [
			'customer' => $customer,
			'deliveredAt' => date('Y-m-d'),
			'shipping' => NULL,
			'preparationStatus' => Sale::DELIVERED,
			'productsList' => [
				[
					'product' => NULL,
					'nature' => Item::SERVICE,
					'organic' => Item::NO,
					'qualities' => [],
					'name' => 'TEST API prestation',
					'packaging' => NULL,
					'locked' => Item::PRICE,
					'unit' => NULL,
					'unitPrice' => 10.0,
					'unitPriceInitial' => NULL,
					'number' => 1,
					'price' => NULL,
					'vatRate' => 20.0
				]
			]
		]);

		$this->assertEquals(201, $create['status']);

		return ['sale' => $create['body']['id'], 'customer' => $customer];

	}

	private function createInvoice(array $override = [], array $customerOverride = []): array {

		['sale' => $sale, 'customer' => $customer] = $this->createSaleToInvoice($customerOverride);

		return $this->callApi('POST', 'invoice', body: $override + [
			'customer' => $customer,
			'sales' => [$sale],
			'date' => date('Y-m-d'),
			// Requise dès que la facture porte un montant positif ('dueDate.check')
			'dueDate' => date('Y-m-d', strtotime('+ 30 days')),
			'paymentCondition' => NULL,
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		]);

	}

	public function testList(): void {

		$this->getInvoice();

		$expected = Invoice::model()
			->whereStructure($this->eStructure)
			->count();

		$this->assertTrue($expected > 0);

		$response = $this->callApi('GET', 'invoiceList', get: ['limit' => 0]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($expected, $response['body']['count']);

	}

	/**
	 * Une facture de la seconde structure du décor, et son client. Les deux sont insérés par le modèle
	 * et non par leur Lib : `CustomerLib::create()` connecterait la base de cette structure et la
	 * migrerait hors de la transaction du test, et une facture ne se crée par le Lib que depuis des
	 * ventes de la structure connectée. `build()` n'a ici aucune saisie à valider.
	 */
	private function createInvoiceOther(): Invoice {

		$eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		$eCustomer = new Customer([
			'structure' => $eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Client de la seconde structure '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		$this->inStructure($eStructure, fn() => Customer::model()->insert($eCustomer));

		$eInvoice = new Invoice([
			'structure' => $eStructure,
			'customer' => $eCustomer,
			'profile' => Invoice::FINAL,
			'sales' => [],
			'deposits' => [],
			'taxes' => Invoice::INCLUDING,
			'hasVat' => TRUE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 0.0,
			'priceIncludingVat' => 0.0,
			'netPriceIncludingVat' => 0.0,
			'date' => \Clock::date(),
			'status' => Invoice::DRAFT,
		]);

		$this->inStructure($eStructure, fn() => Invoice::model()->insert($eInvoice));

		return $eInvoice;

	}

	public function testListExcludesOtherStructures(): void {

		$this->getInvoice();

		$eInvoiceOther = $this->createInvoiceOther();

		$response = $this->callApi('GET', 'invoiceList', get: ['limit' => 100]);

		$ids = array_column($response['body']['list'], 'id');

		$this->assertTrue(count($ids) > 0);

		$nOther = Invoice::model()
			->whereId('IN', $ids)
			->whereStructure('!=', $this->eStructure)
			->count();

		$this->assertEquals(0, $nOther);
		$this->assertFalse(in_array($eInvoiceOther['id'], $ids), 'la facture de la seconde structure est écartée de la liste');

	}

	/** Chaque filtre garde la facture qui y répond et écarte l'autre. */
	public function testListFilters(): void {

		$eInvoice = $this->getInvoice();
		$draft = $this->createInvoice();

		$this->assertEquals(201, $draft['status']);

		// Écrite en base : l'API refuse une date antérieure à celle de la dernière facture comme une date à venir
		Invoice::model()
			->whereId($draft['body']['id'])
			->update(['date' => date('Y-m-d', strtotime('- 3 days'))]);

		$this->callApi('PATCH', 'invoice/{id}/neverPaid', body: [], get: ['id' => $eInvoice['id']]);

		foreach([
			['status', Invoice::GENERATED, TRUE, FALSE],
			['status', Invoice::DRAFT, FALSE, TRUE],
			['customer', $eInvoice['customer']['id'], TRUE, FALSE],
			['paymentStatus', Invoice::NEVER_PAID, TRUE, FALSE],
			['profile', Invoice::FINAL, TRUE, TRUE],
			['profile', Invoice::DEPOSIT, FALSE, FALSE],
			['dateFrom', date('Y-m-d'), TRUE, FALSE],
			['dateTo', date('Y-m-d', strtotime('- 3 days')), FALSE, TRUE],
		] as [$filter, $value, $generatedExpected, $draftExpected]) {

			$response = $this->callApi('GET', 'invoiceList', get: ['limit' => 500, 'afterId' => $eInvoice['id'] - 1, $filter => $value]);
			$ids = array_column($response['body']['list'] ?? [], 'id');

			$this->assertEquals([200, $generatedExpected, $draftExpected], [$response['status'], in_array($eInvoice['id'], $ids), in_array($draft['body']['id'], $ids)], $filter.' = '.$value);

		}

	}

	/** L'historique et les règlements alourdiraient la liste : ils n'accompagnent qu'une facture. */
	public function testListHasNoEventsNorPayments(): void {

		$this->getInvoice();

		$response = $this->callApi('GET', 'invoiceList', get: ['limit' => 20]);

		$this->assertTrue(count($response['body']['list']) > 0);

		foreach($response['body']['list'] as $invoice) {
			$this->assertFalse(array_key_exists('events', $invoice));
			$this->assertFalse(array_key_exists('payments', $invoice));
			$this->assertTrue(array_key_exists('number', $invoice));
		}

	}

	public function testRead(): void {

		$eInvoice = $this->getInvoice();

		$this->assertTrue($eInvoice->notEmpty());

		// Sans build() : aucun formulaire ne pose la mention, que la création tire des lignes d'une vente dans l'Union
		Invoice::model()->update($eInvoice, ['mentionArticle262Ter' => TRUE]);

		$response = $this->callApi('GET', 'invoice/{id}', get: ['id' => $eInvoice['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals($eInvoice['id'], $response['body']['id'] ?? NULL);
		$this->assertEquals([TRUE, FALSE], [$response['body']['mentionArticle262Ter'] ?? NULL, $response['body']['mentionAutoliquidation'] ?? NULL], 'la mention d\'exonération, et elle seule');
		$this->assertEquals(Invoice::GENERATED, $response['body']['status'] ?? NULL);

		// Les ventes facturées sortent comme la liste d'ids qu'elles sont
		$this->assertEquals($eInvoice['sales'], $response['body']['sales'] ?? NULL);

		$this->assertTrue(is_array($response['body']['events'] ?? NULL));
		$this->assertTrue(is_array($response['body']['payments'] ?? NULL));

		// La facturation électronique reste hors de cette ressource
		$this->assertFalse(array_key_exists('invoicing', $response['body']));
		$this->assertFalse(array_key_exists('content', $response['body']));
		$this->assertFalse(array_key_exists('createdAt', $response['body']));

	}

	/**
	 * Le PDF se télécharge sous la clé, sans session sur le site. La facture est confirmée par l'API
	 * plutôt que prise à getInvoice(), dont le document n'a pas de fichier : confirmée, elle n'a pas
	 * encore de document, et la génération se joue ensuite comme le cron la joue.
	 */
	public function testDownload(): void {

		$create = $this->createInvoice();

		$id = $create['body']['id'];

		$this->callApi('PATCH', 'invoice/{id}/confirm', body: [], get: ['id' => $id]);

		$waiting = $this->callApi('GET', 'invoice/{id}/download', get: ['id' => $id]);

		$this->assertEquals(412, $waiting['status']);
		$this->assertEquals('no_document', $waiting['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['GET invoice/{id}/download']['precondition']['no_document'], $waiting['body'][0]['message'] ?? NULL);

		$this->generateDocument($id);

		$response = $this->callApi('GET', 'invoice/{id}/download', get: ['id' => $id]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(str_starts_with($response['body'] ?? '', '%PDF'));

	}

	/** Chaque facture rend son document, et non celui d'une autre. */
	public function testDownloadServesItsOwnDocument(): void {

		$documents = [];

		foreach(['première', 'seconde'] as $name) {

			$pdf = \invoicing\FacturxReadTest::getPdf().'% '.$name.' '.uniqid()."\n";
			$documents[$this->getInvoiceWithDocument($pdf)['id']] = $pdf;

		}

		$this->assertEquals(2, count($documents));

		foreach($documents as $id => $pdf) {

			$response = $this->callApi('GET', 'invoice/{id}/download', get: ['id' => $id]);

			$this->assertEquals(200, $response['status']);
			$this->assertTrue($pdf === $response['body'], 'le document rendu est celui que la facture porte');

		}

	}

	/** Un brouillon n'a pas de document enregistré : son PDF se construit à la demande. */
	public function testDownloadDraft(): void {

		$create = $this->createInvoice();

		$this->assertEquals(201, $create['status']);

		$response = $this->callApi('GET', 'invoice/{id}/download', get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertTrue(str_starts_with($response['body'] ?? '', '%PDF'));

	}

	/**
	 * Le cycle complet d'un brouillon : créé, lu, puis supprimé. Une facture ne se crée pas vide — la
	 * liste des ventes est ce qui la définit.
	 */
	public function testCreateReadDelete(): void {

		$create = $this->createInvoice();

		$this->assertEquals(201, $create['status']);
		$this->assertEquals(Invoice::DRAFT, $create['body']['status'] ?? NULL);
		$this->assertEquals(1, count($create['body']['sales'] ?? []));

		// La prestation du décor, 10,00 € TTC à 20 %
		$this->assertEquals([10.0, 8.33, 1.67], [$create['body']['priceIncludingVat'] ?? NULL, $create['body']['priceExcludingVat'] ?? NULL, $create['body']['vat'] ?? NULL], 'la facture porte le montant de la vente');

		$id = $create['body']['id'];

		$this->assertEquals(200, $this->callApi('GET', 'invoice/{id}', get: ['id' => $id])['status']);

		$delete = $this->callApi('DELETE', 'invoice/{id}', get: ['id' => $id]);

		$this->assertEquals(200, $delete['status']);
		$this->assertTrue($this->readInvoice($id)->empty(), 'la facture n\'est plus en base');
		$this->assertEquals(404, $this->callApi('GET', 'invoice/{id}', get: ['id' => $id])['status']);

	}

	/** Confirmer, c'est demander le document : la facture attend le passage de la tâche de génération. */
	public function testConfirm(): void {

		$create = $this->createInvoice();

		$this->assertEquals(201, $create['status']);

		$response = $this->callApi('PATCH', 'invoice/{id}/confirm', body: [], get: ['id' => $create['body']['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals([Invoice::CONFIRMED, Invoice::WAITING], [$response['body']['status'] ?? NULL, $response['body']['generation'] ?? NULL], 'la facture est confirmée, et son document en attente');

		$eInvoice = $this->readInvoice($create['body']['id']);

		$this->assertEquals([Invoice::CONFIRMED, Invoice::WAITING], [$eInvoice['status'], $eInvoice['generation']], 'la tâche de génération la trouvera');

	}

	/** Annulée, la facture garde son numéro et reste lisible, et ses ventes se facturent de nouveau. */
	public function testCancel(): void {

		$eInvoice = $this->getInvoice();

		$this->assertDiffer(NULL, $eInvoice['number'], 'témoin : la facture générée porte un numéro');
		$this->assertEquals($eInvoice['id'], Sale::model()->select('invoice')->whereId($eInvoice['sales'][0])->get()['invoice']['id'], 'témoin : sa vente est facturée');

		$response = $this->callApi('PATCH', 'invoice/{id}/cancel', body: [], get: ['id' => $eInvoice['id']]);

		$this->assertEquals([200, Invoice::CANCELED, $eInvoice['number']], [$response['status'], $response['body']['status'] ?? NULL, $response['body']['number'] ?? NULL], 'la facture est rendue annulée, avec son numéro');
		$this->assertEquals(Invoice::CANCELED, $this->readInvoice($eInvoice['id'])['status'], 'l\'annulation est écrite');
		$this->assertTrue(Sale::model()->select('invoice')->whereId($eInvoice['sales'][0])->get()['invoice']->empty(), 'sa vente n\'est plus facturée');

	}

	/** Une facture part une seule fois, à l'adresse de son client, et l'envoi la ferme. */
	public function testSend(): void {

		$this->expectRefusedMail();

		$eInvoice = $this->getInvoiceWithDocument(\invoicing\FacturxReadTest::getPdf());

		$response = $this->callApiMail('invoice/{id}/send', $eInvoice['id']);

		$this->assertEquals([200, TRUE], [$response['status'], $response['body']['closed'] ?? NULL], 'la facture part, et se ferme');
		$this->assertDiffer(NULL, $this->readInvoice($eInvoice['id'])['emailedAt'], 'l\'envoi est écrit sur la facture');
		$this->assertEquals([self::TO], $this->getEmails($eInvoice), 'un e-mail, à l\'adresse du client');

		$response = $this->callApiMail('invoice/{id}/send', $eInvoice['id']);

		$this->assertEquals([412, 'accept_send_email'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'une facture partie ne se renvoie pas');
		$this->assertEquals([self::TO], $this->getEmails($eInvoice), 'aucun second e-mail');

	}

	/** Une facture se relance une fois son échéance passée, et pas deux fois le même jour. */
	public function testRemind(): void {

		$this->expectRefusedMail();

		$eInvoice = $this->getInvoiceWithDocument(\invoicing\FacturxReadTest::getPdf());

		$response = $this->callApiMail('invoice/{id}/remind', $eInvoice['id']);

		$this->assertEquals([412, 'accept_reminder'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'l\'échéance n\'est pas passée');
		$this->assertEquals([], $this->getEmails($eInvoice), 'aucun e-mail avant l\'échéance');

		// L'échéance du décor est à trente jours
		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+ 31 days')));

		$response = $this->callApiMail('invoice/{id}/remind', $eInvoice['id']);

		$this->assertEquals([200, \Clock::date()], [$response['status'], $response['body']['remindedAt'] ?? NULL], 'l\'échéance passée, la relance part');
		$this->assertEquals(\Clock::date(), $this->readInvoice($eInvoice['id'])['remindedAt'], 'la relance est écrite sur la facture');
		$this->assertEquals([self::TO], $this->getEmails($eInvoice), 'un e-mail, à l\'adresse du client');

		$response = $this->callApiMail('invoice/{id}/remind', $eInvoice['id']);

		$this->assertEquals([412, 'accept_reminder'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'une facture relancée le jour même ne se relance pas');
		$this->assertEquals([self::TO], $this->getEmails($eInvoice), 'aucun second e-mail');

	}

	/** Une facture qui ne sera jamais payée n'attend plus de règlement. */
	public function testNeverPaid(): void {

		$eInvoice = $this->getInvoice();

		$response = $this->callApi('PATCH', 'invoice/{id}/neverPaid', body: [], get: ['id' => $eInvoice['id']]);

		$this->assertEquals([200, Invoice::NEVER_PAID], [$response['status'], $response['body']['paymentStatus'] ?? NULL], 'la facture est rendue jamais payée');
		$this->assertEquals(Invoice::NEVER_PAID, $this->readInvoice($eInvoice['id'])['paymentStatus'], 'l\'état est écrit sur la facture');

	}

	/**
	 * Régénérer reprend le formulaire « Modifier la facture », prérempli des valeurs de la facture : un champ absent du
	 * corps garde la sienne, un champ envoyé la remplace.
	 */
	public function testRegenerateKeepsAbsentFields(): void {

		$dueDate = date('Y-m-d', strtotime('+ 30 days'));

		$create = $this->createInvoice([
			'dueDate' => $dueDate,
			'paymentCondition' => '<p>Paiement à réception</p>',
			'header' => '<p>En-tête de la facture</p>',
			'footer' => '<p>Pied de la facture</p>'
		]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$id = $create['body']['id'];
		$read = $this->callApi('GET', 'invoice/{id}', get: ['id' => $id])['body'];

		foreach(['dueDate', 'paymentCondition', 'header', 'footer'] as $property) {
			$this->assertDiffer(NULL, $read[$property] ?? NULL, 'le décor porte une valeur : '.$property);
		}

		$response = $this->callApi('PATCH', 'invoice/{id}/regenerate', get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'sans corps : '.json_encode($response['body']));

		foreach(['dueDate', 'paymentCondition', 'header', 'footer'] as $property) {
			$this->assertEquals($read[$property], $response['body'][$property] ?? NULL, 'sans corps : '.$property);
		}

		$dueDateOther = date('Y-m-d', strtotime('+ 45 days'));

		$response = $this->callApi('PATCH', 'invoice/{id}/regenerate', body: ['dueDate' => $dueDateOther, 'footer' => NULL], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'avec deux champs : '.json_encode($response['body']));
		$this->assertEquals($dueDateOther, Invoice::model()->whereId($id)->getValue('dueDate'), 'l\'échéance envoyée');
		$this->assertEquals(NULL, Invoice::model()->whereId($id)->getValue('footer'), 'le pied retiré');
		$this->assertEquals($read['header'], $response['body']['header'] ?? NULL, 'l\'en-tête absent du corps reste');

	}

	/** Régénérer refait le document d'une facture qui en a déjà un : elle garde son numéro, et ne rend plus l'ancien PDF. */
	public function testRegenerateReplacesTheDocument(): void {

		$create = $this->createInvoice();

		$this->assertEquals(201, $create['status']);

		$id = $create['body']['id'];

		$this->callApi('PATCH', 'invoice/{id}/confirm', body: [], get: ['id' => $id]);

		$eInvoice = $this->generateDocument($id);

		$this->assertEquals([Invoice::SUCCESS, TRUE], [$eInvoice['generation'], $eInvoice['content']->notEmpty()], 'témoin : la facture est générée, avec son document');

		$response = $this->callApi('PATCH', 'invoice/{id}/regenerate', body: ['footer' => '<p>Pied corrigé</p>'], get: ['id' => $id]);

		$eInvoiceRegenerated = $this->readInvoice($id);

		$this->deleteContentAfter($eInvoiceRegenerated);

		$this->assertEquals([200, Invoice::SUCCESS, $eInvoice['number']], [$response['status'], $eInvoiceRegenerated['generation'], $eInvoiceRegenerated['number']], 'la facture est générée de nouveau, sous son numéro');
		$this->assertDiffer($eInvoice['content']['id'], $eInvoiceRegenerated['content']['id'], 'la facture porte un nouveau document');

	}

	/**
	 * Le formulaire « Modifier la facture » exige l'échéance d'une facture ordinaire : la route refuse de l'effacer, sous
	 * le refus de la création (`dueDate.credit`), et la facture garde la sienne.
	 */
	public function testRegenerateRejectsNullDueDate(): void {

		$dueDate = date('Y-m-d', strtotime('+ 30 days'));

		$create = $this->createInvoice(['dueDate' => $dueDate]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$id = $create['body']['id'];

		$response = $this->callApi('PATCH', 'invoice/{id}/regenerate', body: ['dueDate' => NULL], get: ['id' => $id]);

		$this->assertEquals(400, $response['status'], json_encode($response['body']));
		$this->assertEquals(['Invoice::dueDate.credit'], array_column($response['body'], 'code'));
		$this->assertEquals($dueDate, Invoice::model()->whereId($id)->getValue('dueDate'), 'l\'échéance gardée');

		$response = $this->callApi('PATCH', 'invoice/{id}/regenerate', body: ['dueDate' => date('Y-m-d', strtotime('+ 45 days'))], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], 'une échéance écrite : '.json_encode($response['body']));

	}

	/** Une facture d'avoir n'a pas d'échéance à tenir : la route efface la sienne, que le même envoi garde sur une facture ordinaire. */
	public function testRegenerateAcceptsNullDueDateOnCreditNote(): void {

		['sale' => $sale, 'customer' => $customer] = $this->createSaleToInvoice();

		$eSale = SaleLib::getById($sale);
		$eSale['cItem'] = ItemLib::getBySaleForCreditNote($eSale);

		$eItem = $eSale['cItem']->first();

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::DELIVERED,
		];

		foreach([
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCredit = SaleLib::buildCreditNote($eSale, $input);
		SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		$dueDate = date('Y-m-d', strtotime('+ 30 days'));

		$create = $this->createInvoice(['customer' => $customer, 'sales' => [$eSaleCredit['id']], 'dueDate' => $dueDate]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$id = $create['body']['id'];

		$this->assertTrue(Invoice::model()->whereId($id)->getValue('priceExcludingVat') < 0.0, 'témoin : la facture est un avoir');
		$this->assertEquals($dueDate, Invoice::model()->whereId($id)->getValue('dueDate'), 'témoin : l\'avoir porte une échéance');

		$response = $this->callApi('PATCH', 'invoice/{id}/regenerate', body: ['dueDate' => NULL], get: ['id' => $id]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals(NULL, Invoice::model()->whereId($id)->getValue('dueDate'), 'l\'échéance effacée');

	}

	/** Une facture générée ne se supprime plus : elle porte un numéro, qui ne se libère pas. */
	public function testDeleteRejectsGenerated(): void {

		$eInvoice = $this->getInvoice();

		$response = $this->callApi('DELETE', 'invoice/{id}', get: ['id' => $eInvoice['id']]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_delete', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['DELETE invoice/{id}']['precondition']['accept_delete'], $response['body'][0]['message'] ?? NULL);
		$this->assertEquals($eInvoice['number'], $this->readInvoice($eInvoice['id'])['number'] ?? NULL, 'la facture reste en base, avec son numéro');

	}

	/** Une facture déjà générée ne se confirme pas une seconde fois. */
	public function testConfirmRejectsGenerated(): void {

		$eInvoice = $this->getInvoice();

		$response = $this->callApi('PATCH', 'invoice/{id}/confirm', body: [], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_status_confirmed', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['PATCH invoice/{id}/confirm']['precondition']['accept_status_confirmed'], $response['body'][0]['message'] ?? NULL);

	}

	/**
	 * Un brouillon n'a pas encore de document : il ne s'annule, ne s'envoie, ne se relance ni ne reçoit de règlement.
	 * Chaque refus rend la raison que sa route déclare.
	 */
	public function testDraftRefusesGeneratedGestures(): void {

		$create = $this->createInvoice();

		$this->assertEquals(201, $create['status']);

		foreach([
			'cancel' => 'accept_status_canceled',
			'send' => 'accept_send_email',
			'remind' => 'accept_reminder',
			'neverPaid' => 'accept_never_paid',
		] as $action => $code) {

			$response = $this->callApi('PATCH', 'invoice/{id}/'.$action, body: [], get: ['id' => $create['body']['id']]);

			$this->assertEquals(412, $response['status'], $action);
			$this->assertEquals($code, $response['body'][0]['code'] ?? NULL, $action);
			$this->assertEquals(DevObserverUi::apiRoutes()['PATCH invoice/{id}/'.$action]['precondition'][$code], $response['body'][0]['message'] ?? NULL, $action);

		}

		$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => []], get: ['id' => $create['body']['id']]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_update_payment', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['PATCH invoice/{id}/payments']['precondition']['accept_update_payment'], $response['body'][0]['message'] ?? NULL);

	}

	/**
	 * F2 se déclare juridique sans ses informations légales (`legal` à NULL dans le décor) : aucune facture ne
	 * s'y crée, quel qu'en soit le client. Le refus tombe avant la lecture du corps, d'où un client absent.
	 */
	public function testCreateRejectsStructureWithoutLegalInfo(): void {

		$eStructureOther = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(\structure\FixtureLib::F2)
			->get();

		$this->assertFalse($eStructureOther->isLegalInfo(), 'F2 se déclare juridique sans ses informations légales');

		$tokenInitial = \api\ApiSetting::$devAccessToken;
		$eStructureInitial = $this->eStructure;

		try {

			\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken(\structure\FixtureLib::F2);
			$this->openStructure($eStructureOther);

			$response = $this->callApi('POST', 'invoice', body: [
				'customer' => NULL,
				'sales' => [],
				'date' => date('Y-m-d'),
				'dueDate' => NULL,
				'paymentCondition' => NULL,
				'header' => NULL,
				'footer' => NULL,
				'status' => Invoice::DRAFT
			]);

		} finally {
			\api\ApiSetting::$devAccessToken = $tokenInitial;
			$this->openStructure($eStructureInitial);
		}

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('structure_not_legal', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST invoice']['precondition']['structure_not_legal'], $response['body'][0]['message'] ?? NULL);

	}

	/** Une facture annulée ne se modifie ni ne se régénère plus, même jamais envoyée. */
	public function testCanceledRefusesUpdateAndRegenerate(): void {

		$eInvoice = $this->getInvoice();

		InvoiceLib::updateStatus(InvoiceLib::getById($eInvoice['id']), Invoice::CANCELED);

		$update = $this->callApi('PUT', 'invoice/{id}', body: [
			'comment' => 'TEST API commentaire'
		], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(412, $update['status']);
		$this->assertEquals('accept_update', $update['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['PUT invoice/{id}']['precondition']['accept_update'], $update['body'][0]['message'] ?? NULL);
		$this->assertEquals(NULL, $this->readInvoice($eInvoice['id'])['comment'], 'le commentaire n\'est pas écrit');

		$regenerate = $this->callApi('PATCH', 'invoice/{id}/regenerate', body: [], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(412, $regenerate['status']);
		$this->assertEquals('accept_regenerate', $regenerate['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['PATCH invoice/{id}/regenerate']['precondition']['accept_regenerate'], $regenerate['body'][0]['message'] ?? NULL);
		$this->assertEquals($eInvoice['generation'], $this->readInvoice($eInvoice['id'])['generation'], 'aucun nouveau document n\'est demandé');

	}

	/** Une vente facturée garde son client et ses règlements : ceux-ci se changent sur la facture. */
	public function testInvoicedSaleRefusesCustomerAndPayments(): void {

		$eInvoice = $this->getInvoice();
		$sale = $eInvoice['sales'][0];

		$customer = $this->callApi('PATCH', 'sale/{id}/customer', body: ['customer' => $this->createCustomer()], get: ['id' => $sale]);

		$this->assertEquals(412, $customer['status']);
		$this->assertEquals('accept_update_customer', $customer['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['PATCH sale/{id}/customer']['precondition']['accept_update_customer'], $customer['body'][0]['message'] ?? NULL);
		$this->assertEquals($eInvoice['customer']['id'], Sale::model()->select('customer')->whereId($sale)->get()['customer']['id'], 'la vente garde son client');

		$payments = $this->callApi('PATCH', 'sale/{id}/payments', body: ['payments' => []], get: ['id' => $sale]);

		$this->assertEquals(412, $payments['status']);
		$this->assertEquals('accept_update_payment', $payments['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['PATCH sale/{id}/payments']['precondition']['accept_update_payment'], $payments['body'][0]['message'] ?? NULL);

	}

	/** Une vente déjà facturée ne se refacture pas, et une liste qui en contient une se refuse au lieu de se facturer sans elle. */
	public function testCreateRejectsInvoicedSale(): void {

		$eInvoice = $this->getInvoice();
		$sale = $this->createSaleToInvoice(eCustomer: $eInvoice['customer'])['sale'];

		foreach([
			'Invoice::sales.accepted' => $eInvoice['sales'],
			'Invoice::sales.complete' => [...$eInvoice['sales'], $sale],
		] as $code => $sales) {

			$response = $this->callApi('POST', 'invoice', body: [
				'customer' => $eInvoice['customer']['id'],
				'sales' => $sales,
				'date' => date('Y-m-d'),
				'dueDate' => date('Y-m-d', strtotime('+ 30 days')),
				'paymentCondition' => NULL,
				'header' => NULL,
				'footer' => NULL,
				'status' => Invoice::DRAFT
			]);

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], count($sales).' vente(s), dont une facturée');
			$this->assertEquals(1, Invoice::model()->whereCustomer($eInvoice['customer'])->count(), 'aucune seconde facture n\'est écrite');

		}

	}

	public function testCreateRejectsMissingCustomer(): void {

		$response = $this->callApi('POST', 'invoice', body: [
			'sales' => [],
			'date' => date('Y-m-d'),
			'status' => Invoice::DRAFT
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('missing_customer', $response['body'][0]['code'] ?? NULL);

	}

	/** Un point de vente ne se facture pas (Customer::acceptInvoice()). */
	public function testCreateRejectsCollectiveCustomer(): void {

		$eCustomer = $this->getCustomerOther();

		$this->assertEquals(Customer::COLLECTIVE, $eCustomer['destination']);

		$response = $this->callApi('POST', 'invoice', body: [
			'customer' => $eCustomer['id'],
			'sales' => [],
			'date' => date('Y-m-d'),
			'dueDate' => date('Y-m-d', strtotime('+ 30 days')),
			'paymentCondition' => NULL,
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_invoice', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST invoice']['precondition']['accept_invoice'], $response['body'][0]['message'] ?? NULL);

	}

	/**
	 * Le message du SIRET manquant est écrit pour l'écran, avec un saut de ligne et un bouton qui mène à
	 * la fiche du client : sous une clé, il sort en texte, sans le bouton.
	 */
	public function testCreateRejectsProCustomerWithoutSiret(): void {

		$this->assertEquals(\user\UserSetting::FR, $this->eStructure['legalCountry']['id'], 'le décor est une structure française, seule à exiger le SIRET');

		['sale' => $sale, 'customer' => $customer] = $this->createSaleToInvoice([
			'category' => Customer::PRO,
			'firstName' => NULL,
			'lastName' => NULL,
			'commercialName' => 'TEST API sans SIRET '.uniqid(),
			'invoiceStreet1' => '1 rue du Test',
			'invoicePostcode' => '35000',
			'invoiceCity' => 'Rennes'
		]);

		$response = $this->callApi('POST', 'invoice', body: [
			'customer' => $customer,
			'sales' => [$sale],
			'date' => date('Y-m-d'),
			'dueDate' => date('Y-m-d', strtotime('+ 30 days')),
			'paymentCondition' => NULL,
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		]);

		$this->assertEquals(400, $response['status']);

		$errors = array_column($response['body'], 'message', 'code');
		$message = $errors['Customer::siret.invoice'] ?? NULL;

		$this->assertTrue(is_string($message) and str_contains($message, 'SIRET'), 'le refus du SIRET manquant porte son message');
		$this->assertEquals(strip_tags((string)$message), $message, 'le message ne porte aucune balise');
		$this->assertFalse(str_contains((string)$message, 'Modifier le client'), 'le bouton de l\'écran tombe avec son libellé');

	}

	/** Une facture émise ne se réécrit pas : seul le commentaire reste modifiable. */
	public function testUpdateOnlyComment(): void {

		$eInvoice = $this->getInvoice();

		$update = $this->callApi('PUT', 'invoice/{id}', body: [
			'comment' => 'TEST API commentaire'
		], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(200, $update['status']);
		$this->assertEquals('TEST API commentaire', $update['body']['comment'] ?? NULL);
		$this->assertEquals('TEST API commentaire', $this->readInvoice($eInvoice['id'])['comment'], 'le commentaire est écrit');

		$rejected = $this->callApi('PUT', 'invoice/{id}', body: [
			'properties' => ['date'],
			'date' => date('Y-m-d', strtotime('+ 1 day'))
		], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(400, $rejected['status']);
		$this->assertEquals('property_not_allowed', $rejected['body'][0]['code'] ?? NULL);
		$this->assertEquals($eInvoice['date'], $this->readInvoice($eInvoice['id'])['date'], 'la date de la facture ne change pas');

	}

	/**
	 * Une vente confirmée de 21,10 € et un règlement de 5 € posé par l'API, encaissé ou non selon
	 * `$status`.
	 *
	 * @return array{sale: int, payment: int}
	 */
	private function createSaleWithPayment(string $status): array {

		$sale = $this->callApi('POST', 'sale', body: [
			'customer' => $this->createCustomer(),
			'deliveredAt' => date('Y-m-d'),
			'shipping' => NULL,
			'preparationStatus' => Sale::CONFIRMED,
			'productsList' => [
				[
					'product' => $this->getProduct()['id'],
					'nature' => Item::GOOD,
					'organic' => Item::NO,
					'qualities' => [],
					'name' => NULL,
					'packaging' => NULL,
					'locked' => Item::PRICE,
					'unit' => NULL,
					'unitPrice' => 10.0,
					'unitPriceInitial' => NULL,
					'number' => 2,
					'price' => NULL,
					'vatRate' => 5.5
				]
			]
		]);

		$this->assertEquals(201, $sale['status']);

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		$payments = $this->callApi('PATCH', 'sale/{id}/payments', body: [
			'payments' => [
				[
					'method' => $eMethod['id'],
					'amountIncludingVat' => 5.0,
					'status' => $status,
					'paidAt' => ($status === \payment\Payment::PAID) ? \Clock::date() : NULL
				]
			]
		], get: ['id' => $sale['body']['id']]);

		$this->assertEquals(200, $payments['status']);

		// Un acompte encaissé, moindre que le total, laisse la vente partiellement payée
		if($status === \payment\Payment::PAID) {
			$this->assertEquals(Sale::PARTIAL_PAID, $payments['body']['paymentStatus'] ?? NULL);
		}

		return ['sale' => $sale['body']['id'], 'payment' => $payments['body']['payments'][0]['id']];

	}

	/**
	 * La facture d'acompte, de bout en bout par l'API : une vente confirmée, un règlement encaissé
	 * d'avance qui la laisse partiellement payée, puis la facture adossée à ce règlement.
	 */
	public function testCreateDeposit(): void {

		['sale' => $sale, 'payment' => $payment] = $this->createSaleWithPayment(\payment\Payment::PAID);

		// La forme que la réécriture du serveur transmet : le nom de la route arrive comme un identifiant.
		$deposit = $this->callApi('POST', 'invoice/{id}', body: [
			'payment' => $payment,
			'date' => date('Y-m-d'),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		], get: ['id' => 'deposit']);

		$this->assertEquals(201, $deposit['status']);
		$this->assertEquals(Invoice::DEPOSIT, $deposit['body']['profile'] ?? NULL);
		$this->assertEquals($sale, $deposit['body']['depositSale'] ?? NULL);
		$this->assertEquals($payment, $deposit['body']['depositPayment'] ?? NULL);
		$this->assertEquals(5.0, $deposit['body']['priceIncludingVat'] ?? NULL, 'la facture d\'acompte porte le montant du règlement, pas celui de la vente');

	}

	/** Un règlement qui n'a pas été encaissé ne se facture pas en acompte (Payment::acceptDeposit()). */
	public function testCreateDepositRejectsUnpaidPayment(): void {

		['payment' => $payment] = $this->createSaleWithPayment(\payment\Payment::NOT_PAID);

		$response = $this->callApi('POST', 'invoice/deposit', body: [
			'payment' => $payment,
			'date' => date('Y-m-d'),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		]);

		$this->assertEquals(412, $response['status']);
		$this->assertEquals('accept_deposit', $response['body'][0]['code'] ?? NULL);
		$this->assertEquals(DevObserverUi::apiRoutes()['POST invoice/deposit']['precondition']['accept_deposit'], $response['body'][0]['message'] ?? NULL);

	}

	/**
	 * Un règlement d'une autre structure est inconnu, quel que soit son état : refusé en 412 parce
	 * qu'il n'est pas encaissé, il attesterait qu'un règlement porte cet identifiant ailleurs.
	 */
	public function testCreateDepositRejectsOtherStructurePayment(): void {

		['payment' => $payment] = $this->createSaleWithPayment(\payment\Payment::NOT_PAID);

		// Le décor déplace le règlement sans build() : aucun formulaire ne change la structure d'un
		// règlement, c'est précisément la situation qu'aucun chemin du produit ne fabrique.
		$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		$this->inStructure($eStructureOther, fn() => \payment\Payment::model()->update(
			new \payment\Payment(['id' => $payment]),
			['structure' => $eStructureOther]
		));

		$response = $this->callApi('POST', 'invoice/deposit', body: [
			'payment' => $payment,
			'date' => \Clock::date(),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		]);

		$this->assertEquals(404, $response['status']);
		$this->assertEquals('unknown_payment', $response['body'][0]['code'] ?? NULL);

	}

	public function testCreateDepositRejectsMissingPayment(): void {

		$response = $this->callApi('POST', 'invoice/deposit', body: [
			'date' => date('Y-m-d'),
			'status' => Invoice::DRAFT
		]);

		$this->assertEquals(400, $response['status']);
		$this->assertEquals('missing_payment', $response['body'][0]['code'] ?? NULL);

	}

	/** Les règlements se remplacent en bloc, comme sur une vente. */
	public function testPayments(): void {

		$eInvoice = $this->getInvoice();

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		$this->assertTrue($eMethod->notEmpty());

		$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: [
			'payments' => [
				[
					'method' => $eMethod['id'],
					'amountIncludingVat' => 1.0,
					'status' => \payment\Payment::PAID,
					'paidAt' => date('Y-m-d')
				]
			]
		], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(200, $response['status']);
		$this->assertEquals(1, count($response['body']['payments'] ?? []));
		$this->assertEquals(1.0, $response['body']['payments'][0]['amountIncludingVat'] ?? NULL);
		$this->assertEquals([[1.0, \payment\Payment::PAID, $eMethod['id']]], $this->readPayments($eInvoice), 'le règlement est écrit sur la facture');
		$this->assertEquals(Invoice::PARTIAL_PAID, $this->readInvoice($eInvoice['id'])['paymentStatus'], 'réglée de 1 € sur 10 €');

		// Le second envoi remplace le premier, il ne s'y ajoute pas
		$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: [
			'payments' => [
				[
					'method' => $eMethod['id'],
					'amountIncludingVat' => 10.0,
					'status' => \payment\Payment::PAID,
					'paidAt' => date('Y-m-d')
				]
			]
		], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(200, $response['status'], 'le second envoi passe');
		$this->assertEquals([[10.0, \payment\Payment::PAID, $eMethod['id']]], $this->readPayments($eInvoice), 'le premier règlement est remplacé');
		$this->assertEquals(Invoice::PAID, $this->readInvoice($eInvoice['id'])['paymentStatus'], 'réglée en entier');

	}

	/** Les règlements d'une facture se lisent comme ceux d'une vente (`SaleApi`, `testUpdatePaymentsRefusesAnotherShape()`). */
	public function testPaymentsRefusesAnotherShape(): void {

		$eInvoice = $this->getInvoice();

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 1.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => date('Y-m-d')
		];

		$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => [$payment]], get: ['id' => $eInvoice['id']]);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		$ids = \payment\Payment::model()->whereInvoice($eInvoice)->getColumn('id');
		$this->assertEquals(1, count($ids), 'le décor porte un règlement');

		foreach([TRUE, 'abc', [['id' => [$ids[0]]] + $payment], [['id' => $ids[0].'abc'] + $payment]] as $list) {

			$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => $list], get: ['id' => $eInvoice['id']]);

			$this->assertEquals([400, ['Payment::payments.list']], [$response['status'], array_column($response['body'], 'code')], json_encode($list));

		}

		$this->assertEquals($ids, \payment\Payment::model()->whereInvoice($eInvoice)->getColumn('id'), 'le règlement enregistré reste');

	}

	/** « 05 » désigne le règlement 5 d'une facture comme d'une vente (`SaleApi`, `testUpdatePaymentsReadsLeadingZero()`). */
	public function testPaymentsReadsLeadingZero(): void {

		$eInvoice = $this->getInvoice();

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 1.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		];

		$update = fn(array $payment): array => $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => [$payment]], get: ['id' => $eInvoice['id']]);
		$read = fn(): array => [\payment\Payment::model()->whereInvoice($eInvoice)->getColumn('id'), Invoice::model()->whereId($eInvoice)->getValue('paymentAmount')];

		$this->assertEquals(200, $update($payment)['status']);

		$before = $read();
		[$ids, $amount] = $before;

		$this->assertEquals([1, 1.0], [count($ids), $amount], 'le décor porte un règlement');

		$payment['id'] = '0'.$ids[0];

		\payment\PaymentLib::lock(new \payment\Payment(['id' => $ids[0]]));

		$response = $update($payment);

		$this->assertEquals([400, ['Payment::notUpdatable']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
		$this->assertEquals($before, $read(), 'le règlement verrouillé reste seul');

		\payment\PaymentLib::unlock(new \payment\Payment(['id' => $ids[0]]));

		$this->assertEquals(200, $update($payment)['status']);
		$this->assertEquals($before, $read(), 'le règlement libre reste le même');

	}

	/** Une entrée désigne un règlement de la facture par son `id`, comme sur une vente (`SaleApi`, `testUpdatePaymentsDesignatesItsOwn()`). */
	public function testPaymentsDesignatesItsOwn(): void {

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 1.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		];

		$eInvoice = $this->getInvoice();
		$idOther = $this->createSaleWithPayment(\payment\Payment::PAID)['payment'];

		$update = fn(array $payments): array => $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => $payments], get: ['id' => $eInvoice['id']]);

		$this->assertEquals(200, $update([$payment])['status']);

		$id = \payment\Payment::model()->whereInvoice($eInvoice)->getValue('id');
		$before = $this->readPayments($eInvoice);

		$this->assertEquals([[1.0, \payment\Payment::PAID, $payment['method']]], $before, 'le décor porte un règlement');

		$changed = ['amountIncludingVat' => 2.0] + $payment;

		foreach([
			'Payment::payments.unknown' => [['id' => $idOther] + $changed],
			'Payment::payments.repeated' => [['id' => $id] + $changed, ['id' => $id] + $changed],
			'property_unknown' => [['ID' => $id] + $changed],
		] as $code => $payments) {

			$response = $update($payments);

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
			$this->assertEquals([$before, $id], [$this->readPayments($eInvoice), \payment\Payment::model()->whereInvoice($eInvoice)->getValue('id')], $code.' : le règlement enregistré reste, seul');

		}

		$this->assertTrue(\payment\Payment::model()->whereId($idOther)->exists(), 'celui d\'une vente aussi');

		$this->assertEquals(200, $update([['id' => $id] + $changed])['status'], 'le règlement désigné par son id se modifie');
		$this->assertEquals([[2.0, \payment\Payment::PAID, $payment['method']]], $this->readPayments($eInvoice));

	}

	/** Un règlement incomplet se refuse sur une facture comme sur une vente (`SaleApi`, `testUpdatePaymentsRefusesAnIncompleteEntry()`). */
	public function testPaymentsRefusesAnIncompleteEntry(): void {

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 10.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		];

		$eInvoice = $this->getInvoice();

		$update = fn(array $payments): array => $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => $payments], get: ['id' => $eInvoice['id']]);
		$read = fn(): array => [$this->readPayments($eInvoice), \payment\Payment::model()->whereInvoice($eInvoice)->getColumn('id'), $this->readInvoice($eInvoice['id'])['paymentStatus']];

		$this->assertEquals(200, $update([$payment])['status']);

		$before = $read();
		$kept = ['id' => $before[1][0] ?? NULL] + $payment;

		$this->assertEquals([[[10.0, \payment\Payment::PAID, $payment['method']]], Invoice::PAID], [$before[0], $before[2]], 'le décor : une facture réglée en entier');

		foreach([
			'sans statut' => [array_diff_key($kept, ['status' => NULL]), 'Payment::status.missing', 'La propriété payments[0].status manque dans le corps de la requête'],
			'neuve, sans montant' => [array_diff_key($payment, ['amountIncludingVat' => NULL]), 'Payment::amountIncludingVat.empty', 'Veuillez saisir un montant'],
		] as $case => [$entry, $code, $message]) {

			$response = $update([$entry]);

			$this->assertEquals([400, [[$code, $message]]], [$response['status'], array_map(fn(array $error): array => [$error['code'], $error['message']], $response['body'])], $case);
			$this->assertEquals($before, $read(), $case.' : la facture garde son règlement');

		}

	}

	/**
	 * La liste relue par `GET` se renvoie telle quelle, et rien ne change : facture soldée, réglée en partie ou en deux fois,
	 * non payée, payée à 0, ou non payée avec un montant (`SaleApi`, `testUpdatePaymentsAcceptsTheListItReads()`).
	 */
	public function testPaymentsAcceptsTheListItReads(): void {

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 10.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		];

		$eInvoice = $this->getInvoice();

		$update = fn(array $payments): array => $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => $payments], get: ['id' => $eInvoice['id']]);
		$read = fn(): array => [$this->readPayments($eInvoice), $this->readInvoice($eInvoice['id'])['paymentStatus']];

		$twice = [['amountIncludingVat' => 4.0] + $payment, ['amountIncludingVat' => 6.0] + $payment];
		$notPaid = ['status' => \payment\Payment::NOT_PAID, 'paidAt' => NULL];

		foreach([
			'soldée' => [Invoice::PAID, [$payment], []],
			'réglée en partie' => [Invoice::PARTIAL_PAID, [['amountIncludingVat' => 4.0] + $payment], []],
			'soldée en deux fois' => [Invoice::PAID, $twice, []],
			'non payée' => [Invoice::NOT_PAID, [['method' => $payment['method'], 'status' => \payment\Payment::NOT_PAID]], []],
			'payée à 0' => [Invoice::NOT_PAID, [$payment], [['amountIncludingVat' => 0.0]]],
			'non payée, avec un montant' => [Invoice::NOT_PAID, [$payment], [$notPaid]],
			'non payée, avec un montant, après un règlement payé' => [Invoice::PARTIAL_PAID, $twice, [[], $notPaid]],
			'soldée, le mode renommé depuis' => [Invoice::PAID, [$payment], [['methodName' => 'Ancien nom']]],
		] as $case => [$paymentStatus, $payments, $recorded]) {

			$this->assertEquals([200, 200], [$update([])['status'], $update($payments)['status']], $case.' : le décor');

			// Écrits hors du Lib : l'API n'enregistre pas ces règlements, que la facture tient d'ailleurs
			foreach(\payment\Payment::model()->whereInvoice($eInvoice)->sort(['id' => SORT_ASC])->getColumn('id') as $position => $id) {
				if(($recorded[$position] ?? []) !== []) {
					\payment\Payment::model()->whereId($id)->update($recorded[$position]);
				}
			}

			\payment\PaymentTransactionLib::recalculate(InvoiceLib::getById($eInvoice['id']));

			$before = $read();
			$list = $this->callApi('GET', 'invoice/{id}', get: ['id' => $eInvoice['id']])['body']['payments'];

			$this->assertEquals([$paymentStatus, count($payments)], [$before[1], count($list)], $case.' : l\'état de la facture');

			$response = $update($list);

			$this->assertEquals([200, $list], [$response['status'], $response['body']['payments'] ?? NULL], $case.' : '.json_encode($response['body'][0] ?? NULL));
			$this->assertEquals($before, $read(), $case.' : rien ne change');

		}

	}

	/**
	 * À côté d'un règlement neuf, un règlement payé à 0 reste s'il revient tel quel. S'il change, ou s'il n'est pas payé, il se
	 * supprime sans faire refuser le neuf.
	 */
	public function testPaymentsKeepOnlyAnUnchangedZeroPaymentBesideANewOne(): void {

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 4.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		];

		$cash = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH)['id'];
		$eInvoice = $this->getInvoice();

		$update = fn(array $payments): array => $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => $payments], get: ['id' => $eInvoice['id']]);

		foreach([
			'payé, renvoyé tel quel' => [[], [], [0.0, 4.0]],
			'payé, renvoyé sans date' => [[], ['paidAt' => NULL], [4.0]],
			'payé, renvoyé avec un autre mode' => [[], ['method' => $cash], [4.0]],
			'non payé, renvoyé tel quel' => [['status' => \payment\Payment::NOT_PAID, 'paidAt' => NULL], [], [4.0]],
		] as $case => [$recorded, $values, $amounts]) {

			$this->assertEquals([200, 200], [$update([])['status'], $update([$payment])['status']], $case.' : le décor');

			// Écrit hors du Lib : l'API n'enregistre pas un règlement neuf envoyé à 0
			\payment\Payment::model()->whereInvoice($eInvoice)->update($recorded + ['amountIncludingVat' => 0.0]);

			$read = $this->callApi('GET', 'invoice/{id}', get: ['id' => $eInvoice['id']])['body']['payments'];

			$this->assertEquals([0.0], array_column($read, 'amountIncludingVat'), $case.' : le décor');

			$response = $update([$values + $read[0], $payment]);

			$this->assertEquals([200, $amounts], [$response['status'], array_column($response['body']['payments'] ?? [], 'amountIncludingVat')], $case.' : '.json_encode($response['body'][0] ?? NULL));

		}

	}

	/**
	 * L'acompte est un règlement de la vente que sa facture d'acompte cite. Un `id` inconnu ne l'efface pas et n'en ajoute pas
	 * un second. La facture d'acompte elle-même refuse tout remplacement avant de lire la liste.
	 */
	public function testPaymentsKeepTheDeposit(): void {

		['sale' => $sale, 'payment' => $id] = $this->createSaleWithPayment(\payment\Payment::PAID);

		$deposit = $this->callApi('POST', 'invoice/{id}', body: [
			'payment' => $id,
			'date' => \Clock::date(),
			'header' => NULL,
			'footer' => NULL,
			'status' => Invoice::DRAFT
		], get: ['id' => 'deposit']);

		$this->assertEquals(201, $deposit['status'], json_encode($deposit['body']));

		$payment = [
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER)['id'],
			'amountIncludingVat' => 5.0,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		];

		$read = function() use ($sale, $deposit): array {

			$eSale = SaleLib::getById($sale);

			return [
				\payment\Payment::model()->whereSale($sale)->sort(['id' => SORT_ASC])->getColumn('id'),
				$eSale['paymentStatus'],
				$eSale['paymentAmount'],
				InvoiceLib::getById($deposit['body']['id'])['depositPayment']['id'] ?? NULL
			];

		};

		$before = $read();
		$this->assertEquals([[$id], Sale::PARTIAL_PAID, 5.0, $id], $before, 'le décor : un acompte de 5 €, cité par sa facture');

		foreach([
			'Payment::payments.unknown' => [['id' => (int)\Filter::MAX_INT32] + $payment],
			'Payment::payments.repeated' => [['id' => $id] + $payment, ['id' => $id] + $payment],
			'property_unknown' => [['ID' => $id] + $payment],
		] as $code => $payments) {

			$response = $this->callApi('PATCH', 'sale/{id}/payments', body: ['payments' => $payments], get: ['id' => $sale]);

			$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
			$this->assertEquals($before, $read(), $code.' : l\'acompte, le montant réglé et la facture d\'acompte restent');

			$response = $this->callApi('PATCH', 'invoice/{id}/payments', body: ['payments' => $payments], get: ['id' => $deposit['body']['id']]);

			$this->assertEquals([412, ['accept_update_payment']], [$response['status'], array_column($response['body'], 'code')], $code.', sur la facture d\'acompte');

		}

	}

	/** Le montant, l'état et le moyen de chaque règlement de la facture, lus en base. */
	private function readPayments(Invoice $eInvoice): array {

		return \payment\Payment::model()
			->select(['amountIncludingVat', 'status', 'method'])
			->whereInvoice($eInvoice)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn($ePayment) => [$ePayment['amountIncludingVat'], $ePayment['status'], $ePayment['method']['id']]);

	}

}
?>
