<?php
namespace pass;

/**
 * Une facture d'abonnement dont la création échoue le dit au producteur (`\selling\Invoice::isGenerationFailed()`) : la
 * passe la retente d'heure en heure, et ses écrans disaient « Création en cours » pendant tout ce temps.
 *
 * - une heure après l'échec, la liste des factures, la page du client, la fiche de la facture et celle de l'abonnement le
 *   disent, avec ou sans numéro ;
 * - reprise et échouée de nouveau, elle le dit encore, avec l'heure de ce dernier essai ;
 * - avant cette heure, au premier essai, et pour un avoir que sa facture fait attendre, la création est toujours en cours ;
 * - réussie, plus rien ne parle d'échec ; un acompte, même validé des jours après sa création, et un avoir se lisent comme la
 *   finale ;
 * - une facture ordinaire garde « Validation échouée », puis « Création en cours » une fois validée de nouveau, et sa date de
 *   création.
 *
 * L'échec est un vrai refus du rendu : le verrou du PDF est tenu, et `\main\PdfLib::build()` lève `main\Pdf::fileLocked`. La
 * passe se joue facture par facture (`generateWaitingOne()`), `generateWaiting()` annulant la transaction du test.
 *
 * Lancement : dev/test package=pass file=InvoiceFailed
 */
class InvoiceFailedTest extends PassFixtureTest {

	const FAILED = 'Création échouée';
	const GENERATING = 'Création en cours';

	private array $hashes = [];

	public function setUp(): void {

		parent::setUp();

		$this->setContracts();
		$this->setClock('2026-12-10 23:00:00');

	}

	public function tearDown(): void {

		// Le PDF d'une facture générée s'écrit dans le stockage, que l'annulation de la transaction ne retire pas
		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

	}

	public function testList(): void {

		$eInvoice = $this->createFinal($this->subscribePaid());

		$this->assertGenerating($this->readList($eInvoice), 'avant la première tentative');

		$this->failOnce($eInvoice);

		$number = $this->load($eInvoice)['number'];
		$html = $this->readList($eInvoice);

		$this->assertDecorPresent($number !== NULL, 'l\'échec du rendu laisse un numéro');
		$this->assertTrue(str_contains($html, '<span class="btn btn-sm btn-readonly btn-outline-number">'.$number.'</span><div class="invoice-item-generation color-danger">Création<br/>échouée</div>'), 'au bureau, sous le numéro : '.$html);
		$this->assertTrue(str_contains($html, '<span class="hide-md-up">'.$number.' · <span class="color-danger">'.self::FAILED.'</span></span>'), 'au téléphone, à la suite du numéro : '.$html);
		$this->assertNotGenerating($html, 'la liste');

		$html = $this->readCustomer($eInvoice);

		$this->assertTrue(str_contains($html, $number.' · <span class="color-danger">'.self::FAILED.'</span>'), 'sur la page du client : '.$html);
		$this->assertNotGenerating($html, 'la page du client');

	}

	public function testRecord(): void {

		$eInvoice = $this->createFinal($this->subscribePaid());

		$this->failOnce($eInvoice);

		$html = $this->readRecord($eInvoice);

		$this->assertTrue(str_contains($html, '<span class="badge badge-danger badge-dot">'.self::FAILED.'</span><div class="util-annotation">Dernier essai le 10/12/2026 à 23:00, le suivant est automatique.</div>'), 'le statut et le dernier essai : '.$html);
		$this->assertNotGenerating($html, 'la fiche de la facture');

	}

	public function testPassRecord(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL], invoiced: FALSE);
		self::createInvoices($ePass['sale']);

		$eInvoice = $this->getFinal($ePass);

		$this->assertEquals(['Facture création en cours', 'Facture en cours de création', TRUE], $this->readPass($ePass), 'avant la première tentative');

		$this->failOnce($eInvoice);

		$number = $this->load($eInvoice)['number'];

		$this->assertEquals(['Facture '.$number.self::FAILED, 'Création de la facture échouée', TRUE], $this->readPass($ePass), 'échouée, le bouton reste éteint');
		$this->assertTrue(str_contains($this->renderPass($ePass), 'href="/facture/'.$eInvoice['id'].'">Facture '.$number.'</a><div class="util-annotation color-danger">'.self::FAILED.'</div>'), 'sous le lien de la facture');

	}

	/** La finale échouée, la facture d'avoir d'une livraison annulée et son avoir : chacun garde sa ligne et son état. */
	public function testPassRecordWithCreditNote(): void {

		$ePass = $this->subscribePaid();
		$eInvoice = $this->createFinal($ePass);

		// Le processus s'arrête avant le numéro, sans lequel l'avoir attend
		$this->stop($eInvoice);
		$eInvoiceCredit = $this->createCreditNote($ePass);

		$this->failLate($eInvoice);

		$document = \selling\Sale::model()
			->select(['document'])
			->whereDuplicateOf($ePass['sale'])
			->get()['document'];

		$failure = '<div class="util-annotation color-danger">'.self::FAILED.'</div>';

		$this->assertEquals('Facture'.self::FAILED.'Facture d\'avoir création en cours, Avoir n°'.$document, $this->readPass($ePass)[0], 'sans numéro, la facture n\'a pas de lien');
		$this->assertTrue(str_contains($this->renderPass($ePass), '<div><div>Facture'.$failure.'</div><div>Facture d\'avoir <span'), 'chacune sa ligne, au bureau aussi');

		// Plus d'une heure après sa création, l'avoir n'a pas encore été tenté
		$this->assertGenerating($this->readList($eInvoiceCredit), 'l\'avoir que sa facture fait attendre');

		$this->stop($eInvoiceCredit);
		$this->failLate($eInvoiceCredit, '2026-12-11 01:03:00');

		$this->assertTrue(str_contains($this->renderPass($ePass), '<div><div>Facture'.$failure.'</div><div>Facture d\'avoir'.$failure.'</div><div><a '), 'échoués ensemble, chacun porte le sien');

	}

	public function testWithoutNumber(): void {

		$eInvoice = $this->createFinal($this->subscribePaid());

		$this->stop($eInvoice);
		$this->failLate($eInvoice);

		$this->assertDecorPresent($this->load($eInvoice)['number'] === NULL, 'arrêtée avant son numéro');

		$html = $this->readList($eInvoice);

		$this->assertTrue(str_contains($html, '<td class="td-min-content hide-sm-down"><div class="invoice-item-generation color-danger">Création<br/>échouée</div></td>'), 'au bureau, l\'échec seul : '.$html);
		$this->assertTrue(str_contains($html, '<span class="hide-md-up"><span class="color-danger">'.self::FAILED.'</span></span>'), 'au téléphone aussi : '.$html);

	}

	/** La reprise échoue à son tour : la facture est en PROCESSING, l'état d'une première génération qui se passe bien. */
	public function testFailedAgain(): void {

		$eInvoice = $this->createFinal($this->subscribePaid());

		$this->failOnce($eInvoice);

		$this->setClock('2026-12-11 00:02:00');
		$this->refuse($eInvoice);
		$this->setClock('2026-12-11 00:07:00');

		$this->assertDecorPresent($this->readState($eInvoice) === [\selling\Invoice::CONFIRMED, \selling\Invoice::PROCESSING], 'échouée deux fois, la seconde depuis cinq minutes');
		$this->assertNotGenerating($this->readList($eInvoice), 'la liste');
		$this->assertTrue(str_contains($this->readList($eInvoice), self::FAILED), 'la liste dit encore l\'échec');
		$this->assertTrue(str_contains($this->readRecord($eInvoice), 'Dernier essai le 11/12/2026 à 00:02, '), 'et la fiche l\'heure du second');

	}

	/** Pendant l'heure qui suit, rien ne distingue l'échec d'une première génération encore en route. */
	public function testFirstHour(): void {

		$eInvoice = $this->createFinal($this->subscribePaid());

		$this->refuse($eInvoice);

		foreach(['2026-12-10 23:05:00', '2026-12-10 23:59:00'] as $datetime) {

			$this->setClock($datetime);
			\selling\InvoiceLib::generateFail();

			$this->assertEquals([\selling\Invoice::CONFIRMED, \selling\Invoice::PROCESSING], $this->readState($eInvoice), $datetime.' : la passe ne la relève pas encore');
			$this->assertGenerating($this->readList($eInvoice), $datetime);
			$this->assertTrue(str_contains($this->readRecord($eInvoice), self::GENERATING), $datetime.', la fiche');

		}

	}

	/** La borne de la reprise, sur une facture en PROCESSING : une heure après la création, une autre tentative a échoué. */
	public function testRetriedAfterOneHour(): void {

		$eInvoice = $this->createFinal($this->subscribePaid());

		foreach([
			'2026-12-10 23:59:59' => FALSE,
			'2026-12-11 00:00:00' => TRUE,
		] as $generationAt => $isFailed) {

			\selling\Invoice::model()->update($eInvoice, ['generation' => \selling\Invoice::PROCESSING, 'generationAt' => $generationAt]);

			$this->assertEquals($isFailed, $this->load($eInvoice)->isGenerationFailed(), 'tentée à '.$generationAt);

		}

	}

	public function testSuccessAfterFailure(): void {

		$ePass = $this->subscribePaid();
		$eInvoice = $this->createFinal($ePass);

		$this->failOnce($eInvoice);

		$number = $this->load($eInvoice)['number'];

		$this->setClock('2026-12-11 00:02:00');
		$this->generate($eInvoice);

		$this->assertEquals([\selling\Invoice::GENERATED, \selling\Invoice::SUCCESS], $this->readState($eInvoice), 'la reprise aboutit');
		$this->assertEquals([$number, '2026-12-10'], [$this->load($eInvoice)['number'], $this->load($eInvoice)['date']], 'sous son numéro et sa date');

		foreach([
			'la liste' => [$this->readList($eInvoice), $number],
			'la fiche' => [$this->readRecord($eInvoice), 'Pas encore envoyée'],
			'l\'abonnement' => [$this->renderPass($ePass), 'Facture '.$number],
		] as $screen => [$html, $witness]) {
			$this->assertTrue(str_contains($html, $witness), 'témoin : '.$screen.' montre la facture créée');
			$this->assertFalse(str_contains($html, 'échouée') or str_contains($html, 'Dernier essai'), $screen.' ne parle plus d\'échec');
			$this->assertNotGenerating($html, $screen);
		}

		// Un état posé : la facture d'un abonnement ne se régénère pas (`acceptRegenerate()`), et la règle ne tient pas à ce refus
		\selling\Invoice::model()->update($eInvoice, ['generation' => \selling\Invoice::PROCESSING, 'generationAt' => '2026-12-12 09:00:00']);

		$this->assertFalse($this->load($eInvoice)->isGenerationFailed(), 'créée, une tentative plus tardive n\'en fait pas un échec');

	}

	public function testDeposit(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 2] + $this->getPaid(\Clock::date()), invoiced: FALSE);
		self::createDeposits($ePass['sale'], generated: FALSE);

		$eInvoice = \selling\Invoice::model()
			->select('id')
			->whereDepositSale($ePass['sale'])
			->get();

		$this->assertDecorPresent($eInvoice->notEmpty(), 'l\'acompte du premier règlement');
		$this->failOnce($eInvoice);

		$html = $this->readList($eInvoice);

		$this->assertTrue(str_contains($html, $this->load($eInvoice)['number'].' · <span class="color-danger">'.self::FAILED.'</span>'), 'la liste : '.$html);
		$this->assertNotGenerating($html, 'la liste');
		$this->assertTrue(str_contains($this->readRecord($eInvoice), self::FAILED), 'la fiche');

	}

	/**
	 * Un acompte nait aussi en proforma, et se valide des jours plus tard : son premier essai se lit en cours comme celui d'une
	 * facture créée le jour même, puis l'échec tient pendant le suivant.
	 */
	public function testDepositConfirmedLate(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 2] + $this->getPaid(\Clock::date()), invoiced: FALSE);
		$eInvoice = $this->createDepositDraft($ePass);

		$this->assertDecorPresent($this->readState($eInvoice) === [\selling\Invoice::DRAFT, NULL], 'l\'acompte est en proforma');

		$this->setClock('2026-12-13 10:00:00');
		$this->confirm([$eInvoice]);

		$this->assertDecorPresent($this->readState($eInvoice) === [\selling\Invoice::CONFIRMED, \selling\Invoice::WAITING], 'validé trois jours plus tard');
		$this->assertGenerating($this->readList($eInvoice), 'validé, pas encore tenté');

		$this->setClock('2026-12-13 10:00:02');
		$this->refuse($eInvoice);

		$this->assertGenerating($this->readList($eInvoice), 'pendant son premier essai');
		$this->assertTrue(str_contains($this->readRecord($eInvoice), self::GENERATING), 'et sur sa fiche');

		$this->failLate($eInvoice, '2026-12-13 11:01:00');
		$this->assertTrue(str_contains($this->readList($eInvoice), self::FAILED), 'échoué');

		$this->setClock('2026-12-13 11:02:00');
		$this->refuse($eInvoice);

		$this->assertDecorPresent($this->readState($eInvoice) === [\selling\Invoice::CONFIRMED, \selling\Invoice::PROCESSING], 'un nouvel essai est en cours');
		$this->assertTrue(str_contains($this->readList($eInvoice), self::FAILED), 'l\'échec tient pendant le nouvel essai');

	}

	/**
	 * L'avoir de livraisons annulées porte aussi l'abonnement : il échoue comme la finale. Il attend le numéro de celle-ci,
	 * et une attente de plus d'une heure se lit comme un échec dès son premier essai, la borne de la règle.
	 */
	public function testCreditNote(): void {

		$ePass = $this->subscribePaid();
		$eInvoice = $this->createFinal($ePass);

		$this->generate($eInvoice);
		$eInvoiceCredit = $this->createCreditNote($ePass);

		$this->refuse($eInvoiceCredit);
		$this->assertGenerating($this->readList($eInvoiceCredit), 'son premier essai');

		$this->failLate($eInvoiceCredit);
		$this->assertDecorPresent($this->load($eInvoiceCredit)['number'] !== NULL, 'échoué avec son numéro');
		$this->assertTrue(str_contains($this->readList($eInvoiceCredit), self::FAILED), 'la liste le dit');
		$this->assertTrue(str_contains($this->renderPass($ePass), 'Facture '.$this->load($eInvoice)['number'].'</a></div><div>Facture d\'avoir<div class="util-annotation color-danger">'.self::FAILED.'</div></div><div><a '), 'et la fiche de l\'abonnement, entre la facture et l\'avoir');

		\selling\Invoice::model()->update($eInvoiceCredit, ['generation' => \selling\Invoice::WAITING, 'generationAt' => NULL]);

		$this->setClock('2026-12-11 02:00:00');
		$this->assertGenerating($this->readList($eInvoiceCredit), 'jamais tenté, il attend');

		$this->refuse($eInvoiceCredit);
		$this->assertTrue(str_contains($this->readList($eInvoiceCredit), self::FAILED), 'la borne : tenté plus d\'une heure après sa création');

	}

	/** Validées par l'écran, seules ou avec un acompte d'abonnement, les factures ordinaires gardent leur date de création. */
	public function testOrdinaryKeepsCreatedAt(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 2] + $this->getPaid(\Clock::date()), invoiced: FALSE);
		$eInvoiceDeposit = $this->createDepositDraft($ePass);

		$eInvoiceAlone = $this->createOrdinaryDraft();
		$eInvoiceTogether = $this->createOrdinaryDraft();

		$this->setClock('2026-12-13 10:00:00');
		$this->confirm([$eInvoiceAlone]);
		$this->confirm([$eInvoiceTogether, $eInvoiceDeposit]);

		foreach([
			'seule' => [$eInvoiceAlone, '2026-12-10 23:00:00'],
			'dans le lot' => [$eInvoiceTogether, '2026-12-10 23:00:00'],
			'l\'acompte du lot' => [$eInvoiceDeposit, '2026-12-13 10:00:00'],
		] as $case => [$eInvoice, $createdAt]) {
			$this->assertEquals([\selling\Invoice::CONFIRMED, \selling\Invoice::WAITING, $createdAt], [...$this->readState($eInvoice), $this->load($eInvoice)['createdAt']], $case);
		}

	}

	/** Une facture ordinaire échouée revient au brouillon, puis attend de nouveau la passe : les mêmes textes qu'avant. */
	public function testOrdinaryInvoice(): void {

		$eSale = $this->createOrdinarySale();
		self::createInvoices($eSale);

		$eInvoice = \selling\SaleLib::getById($eSale['id'])['invoice'];

		$this->refuse($eInvoice);
		$this->assertGenerating($this->readList($eInvoice), 'la première heure');

		$this->setClock('2026-12-11 00:01:00');
		\selling\InvoiceLib::generateFail();

		$number = $this->load($eInvoice)['number'];
		$html = $this->readList($eInvoice);

		$this->assertEquals([\selling\Invoice::DRAFT, \selling\Invoice::FAIL], $this->readState($eInvoice), 'revenue au brouillon');
		$this->assertTrue(str_contains($html, '<span class="btn btn-sm btn-readonly btn-outline-number">'.$number.'</span><div class="invoice-item-generation color-danger">Validation<br/>échouée</div>'), 'au bureau : '.$html);
		$this->assertTrue(str_contains($html, '<span class="hide-md-up">'.$number.' · <span class="color-danger">Validation échouée</span></span>'), 'au téléphone : '.$html);
		$this->assertTrue(str_contains($html, 'Valider la facture'), 'avec son geste');

		$createdAt = $this->load($eInvoice)['createdAt'];

		\selling\InvoiceLib::updateStatus($this->load($eInvoice), \selling\Invoice::CONFIRMED);

		$this->assertEquals($createdAt, $this->load($eInvoice)['createdAt'], 'la date de création d\'une facture ordinaire ne bouge pas');
		$this->assertDecorPresent($this->readState($eInvoice) === [\selling\Invoice::CONFIRMED, \selling\Invoice::WAITING] and $this->load($eInvoice)['generationAt'] !== NULL, 'validée de nouveau, déjà tentée');
		$this->assertGenerating($this->readList($eInvoice), 'validée de nouveau');
		$this->assertTrue(str_contains($this->readRecord($eInvoice), self::GENERATING), 'et sur sa fiche');

	}

	private function subscribePaid(): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()), invoiced: FALSE);
	}

	// La finale de l'abonnement, en attente de la passe
	private function createFinal(Pass $ePass): \selling\Invoice {

		self::createInvoices($ePass['sale']);

		return $this->getFinal($ePass);

	}

	private function createOrdinaryDraft(): \selling\Invoice {

		$eSale = $this->createOrdinarySale();
		self::createInvoices($eSale);

		$eInvoice = \selling\SaleLib::getById($eSale['id'])['invoice'];

		\selling\Invoice::model()->update($eInvoice, ['status' => \selling\Invoice::DRAFT, 'generation' => NULL]);

		return $eInvoice;

	}

	// « Valider » de la liste, qui poste une facture ou plusieurs
	private function confirm(array $invoices): void {

		$ids = array_map(fn(\selling\Invoice $eInvoice) => (string)$eInvoice['id'], $invoices);

		$this->assertDecorPresent($this->runOpen(fn() => $this->runPage('selling/invoice', 'doUpdateConfirmedCollection', 'POST', ['ids' => $ids])) instanceof \ReloadAction, 'la validation est acceptée');

	}

	// L'acompte du premier règlement, que l'écran laisse aussi créer en proforma
	private function createDepositDraft(Pass $ePass): \selling\Invoice {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$eInvoice = \selling\InvoiceLib::getNew(\structure\StructureLib::getById($this->eStructure['id']), \selling\Invoice::DEPOSIT)->merge([
			'customer' => \selling\CustomerLib::getById($eSale['customer']['id']),
			'depositSale' => $eSale,
			'depositPayment' => \payment\Payment::model()
				->select(['id', 'source', 'status', 'amountIncludingVat', 'paidAt', 'accountingHash'])
				->whereSale($eSale)
				->whereStatus(\payment\Payment::PAID)
				->get(),
		]);

		$fw = new \FailWatch();

		$eInvoice->build(array_values(array_diff(\selling\InvoiceLib::getPropertiesCreate()($eInvoice), ['header', 'footer'])), [
			'date' => \Clock::date(),
			'status' => \selling\Invoice::DRAFT,
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Proforma refusée : '.json_encode($fw->get())));

		\selling\InvoiceLib::create($eInvoice);

		return $eInvoice;

	}

	private function getFinal(Pass $ePass): \selling\Invoice {
		return \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];
	}

	// La facture d'avoir d'une livraison annulée
	private function createCreditNote(Pass $ePass): \selling\Invoice {

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : une livraison faite');
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::cancel(DeliveryLib::getById($this->getDeliveries($ePass)->last()['id']))), 'décor : la dernière annulée');

		return \selling\Sale::model()
			->select(['invoice'])
			->whereDuplicateOf($ePass['sale'])
			->get()['invoice'];

	}

	// Un premier échec le 10 à 23 h, que la passe relève le 11 à 0 h 01
	private function failOnce(\selling\Invoice $eInvoice): void {

		$this->refuse($eInvoice);
		$this->failLate($eInvoice);

	}

	private function failLate(\selling\Invoice $eInvoice, string $datetime = '2026-12-11 00:01:00'): void {

		$this->setClock($datetime);
		$this->expectWarning('Invoice #'.$eInvoice['id'].' of a subscription still processing');

		\selling\InvoiceLib::generateFail();

		$this->assertDecorPresent($this->readState($eInvoice) === [\selling\Invoice::CONFIRMED, \selling\Invoice::WAITING], 'échouée puis remise en attente');

	}

	// L'état que laisse un processus arrêté au début de `generate()`, avant le numéro
	private function stop(\selling\Invoice $eInvoice): void {

		\selling\Invoice::model()->update($eInvoice, [
			'generation' => \selling\Invoice::PROCESSING,
			'generationAt' => \Clock::datetime(),
		]);

	}

	// Le tour de la facture dans la passe, son PDF refusé
	private function refuse(\selling\Invoice $eInvoice): void {

		$lock = 'pdf-/selling/pdf:getInvoice?id='.$eInvoice['id'];
		$message = NULL;

		\Cache::redis()->add($lock, 1, 60);

		try {
			\selling\InvoiceLib::generateWaitingOne($eInvoice);
		} catch(\FailAction $action) {
			$message = $action->getMessage();
		} finally {
			\Cache::redis()->delete($lock);
		}

		$this->assertDecorPresent($message === 'main\Pdf::fileLocked', 'le rendu du PDF est refusé');

	}

	private function generate(\selling\Invoice $eInvoice): void {

		\selling\InvoiceLib::generateWaitingOne($eInvoice);

		$this->hashes[] = \selling\InvoiceLib::getById($eInvoice['id'], ['content' => ['hash']])['content']['hash'];

	}

	private function assertGenerating(string $html, string $case): void {
		$this->assertEquals([2, TRUE, FALSE], [substr_count($html, self::GENERATING), str_contains($html, 'Actualiser'), str_contains($html, 'échouée')], $case.' : la création est en cours');
	}

	private function assertNotGenerating(string $html, string $screen): void {
		$this->assertEquals([FALSE, FALSE, FALSE], [str_contains($html, self::GENERATING), str_contains($html, 'Actualiser'), str_contains($html, 'Confirmé')], $screen.' ne dit pas un autre état');
	}

	private function load(\selling\Invoice $eInvoice): \selling\Invoice {
		return \selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection());
	}

	private function readState(\selling\Invoice $eInvoice): array {

		$eInvoice = $this->load($eInvoice);

		return [$eInvoice['status'], $eInvoice['generation']];

	}

	private function readList(\selling\Invoice $eInvoice): string {
		return $this->findRow($this->renderView('selling/index', '/ferme/{id}/factures', ['id' => (string)$this->eStructure['id']])[1], $eInvoice);
	}

	private function readCustomer(\selling\Invoice $eInvoice): string {
		return $this->findRow($this->renderView('selling/customer', '/client/{id}', ['id' => (string)$this->load($eInvoice)['customer']['id']])[1], $eInvoice);
	}

	// Le rang de la facture, que le montant ouvre, aux deux largeurs
	private function findRow(string $html, \selling\Invoice $eInvoice): string {

		foreach(explode('<tr', $html) as $row) {
			if(str_contains($row, '<a href="/facture/'.$eInvoice['id'].'"><')) {
				return $row;
			}
		}

		throw new \Exception('La facture n\'est pas dans la liste');

	}

	private function readRecord(\selling\Invoice $eInvoice): string {
		return $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']])[1];
	}

	private function renderPass(Pass $ePass): string {
		return $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1];
	}

	/**
	 * La rangée Documents, la phrase au-dessus de « Noter le règlement », et si ce bouton est éteint.
	 *
	 * @return array{0: string, 1: ?string, 2: bool}
	 */
	private function readPass(Pass $ePass): array {

		$html = $this->renderPass($ePass);

		preg_match('#<div class="util-record-label">Documents</div><div class="util-record-value">(.*?)</div></li>#s', $html, $matches);
		$documents = str_replace("\u{A0}", ' ', html_entity_decode(strip_tags($matches[1])));

		$reason = (preg_match('#<div class="util-annotation(?: color-danger)? mt-1">([^<]*)</div>#', $html, $matches) === 1) ? $matches[1] : NULL;

		return [$documents, $reason, str_contains($html, 'disabled">'.s("Noter le règlement").'<')];

	}

}
?>
