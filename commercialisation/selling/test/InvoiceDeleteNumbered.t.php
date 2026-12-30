<?php
namespace selling;

/**
 * Un brouillon revenu d'une génération échouée garde le numéro qu'elle lui a donné (`InvoiceLib::associateDocument()`
 * tire le numéro avant le rendu, `failGeneration()` remet au brouillon sans le retirer). L'effacer laisserait un trou dans
 * la numérotation, qui doit rester continue (CGI, ann. II, art. 242 nonies A, I, 7°). Ce que le fichier tient :
 * - le brouillon numéroté ne se supprime pas, seul ou dans une suppression groupée, et le refus dit le geste : valider de
 *   nouveau, puis créer un avoir ; un brouillon sans numéro se supprime toujours ;
 * - la facture d'une vente dont l'acompte est un brouillon numéroté est refusée sans rien écrire, au lieu d'effacer
 *   l'acompte d'office (`handleDepositsBeforeCreate()`) ; un acompte au brouillon sans numéro est effacé comme avant ;
 * - la validation suivante reprend le même numéro sans en tirer un autre, et la date de la facture ne change pas.
 *
 * Lancement : dev/test package=selling file=InvoiceDeleteNumbered
 */
class InvoiceDeleteNumberedTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	private function createCustomer(): Customer {

		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::INDIVIDUAL,
			'commercialName' => 'Client du brouillon numéroté '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	/**
	 * Un brouillon, numéroté ou non. Sans build() ni InvoiceLib::generate(), dont le rendu demande Chrome : le numéro est
	 * celui qu'une génération échouée laisse, ce que la page ne sait pas fabriquer.
	 */
	private function createDraft(Customer $eCustomer, bool $numbered, array $properties = []): Invoice {

		$document = $numbered ? 900000 + random_int(0, 99999) : NULL;

		$eInvoice = new Invoice($properties + [
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'document' => $document,
			'number' => $numbered ? 'AI-'.$document : NULL,
			'profile' => Invoice::FINAL,
			'taxes' => Invoice::EXCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 100.0,
			'netPriceIncludingVat' => 100.0,
			'date' => '2026-05-15',
			'status' => Invoice::DRAFT,
			'generation' => $numbered ? Invoice::FAIL : NULL,
		]);

		Invoice::model()->insert($eInvoice);

		return InvoiceLib::getById($eInvoice['id']);

	}

	private function exists(Invoice $eInvoice): bool {
		return Invoice::model()->whereId($eInvoice['id'])->exists();
	}

	public function testNumberedDraftIsNotDeleted(): void {

		$eInvoice = $this->createDraft($this->createCustomer(), numbered: TRUE);

		$this->assertFalse($eInvoice->acceptDelete(), 'l\'écran ne propose pas de supprimer le brouillon numéroté');

		$fw = new \FailWatch();
		InvoiceLib::delete($eInvoice);

		$this->assertEquals(['Invoice::deleteNumbered'], array_column($fw->get(), 1));
		$this->assertEquals([$eInvoice['number']], $fw->get()[0][2], 'le refus nomme la facture');
		$this->assertTrue($this->exists($eInvoice), 'le brouillon numéroté reste');

	}

	public function testDraftWithoutNumberIsDeleted(): void {

		$eInvoice = $this->createDraft($this->createCustomer(), numbered: FALSE);

		$this->assertTrue($eInvoice->acceptDelete(), 'l\'écran propose de supprimer le brouillon');

		$fw = new \FailWatch();
		InvoiceLib::delete($eInvoice);

		$this->assertEquals([], array_column($fw->get(), 1), 'aucun refus');
		$this->assertFalse($this->exists($eInvoice), 'le brouillon est supprimé');

	}

	/**
	 * La suppression groupée passe facture par facture : le brouillon sans numéro part, le numéroté reste et le dit.
	 */
	public function testNumberedDraftIsKeptByBatchDelete(): void {

		$eCustomer = $this->createCustomer();
		$eInvoiceFree = $this->createDraft($eCustomer, numbered: FALSE);
		$eInvoiceNumbered = $this->createDraft($eCustomer, numbered: TRUE);

		$fw = new \FailWatch();
		InvoiceLib::deleteCollection(new \Collection([
			$eInvoiceFree['id'] => $eInvoiceFree,
			$eInvoiceNumbered['id'] => $eInvoiceNumbered,
		]));

		$this->assertEquals(['Invoice::deleteNumbered'], array_column($fw->get(), 1));
		$this->assertFalse($this->exists($eInvoiceFree), 'le brouillon sans numéro est supprimé');
		$this->assertTrue($this->exists($eInvoiceNumbered), 'le brouillon numéroté reste');

	}

	/**
	 * La facture d'une vente telle que la page la construit, au brouillon pour qu'aucun rendu ne parte.
	 */
	private function createFinal(Sale $eSale): Invoice {

		$this->createItem($eSale);

		$cSale = SaleLib::getAcceptedForInvoice($eSale['customer'], [$eSale['id']]);

		if($this->assertDecorPresent($cSale->count() === 1, 'la vente du décor est facturable (SaleLib::getAcceptedForInvoice())') === FALSE) {
			return new Invoice();
		}

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		$eInvoice->merge([
			'customer' => CustomerLib::getById($eSale['customer']['id']),
			'status' => Invoice::DRAFT,
			'date' => '2026-05-20',
			'cSale' => $cSale,
			'sales' => $cSale->getIds(),
		]);

		InvoiceLib::create($eInvoice);

		return $eInvoice;

	}

	/**
	 * Un acompte au brouillon de la vente, porté par un règlement de la vente comme le pose `createDeposit()`.
	 */
	private function createDepositDraft(Sale $eSale, bool $numbered): Invoice {

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER),
			'methodName' => 'Virement',
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => 30.0,
			'paidAt' => '2026-05-10',
		]);

		\payment\PaymentTransactionLib::createForTransaction($eSale, $ePayment);

		$eInvoice = $this->createDraft($eSale['customer'], $numbered, [
			'profile' => Invoice::DEPOSIT,
			'depositSale' => $eSale,
			'depositPayment' => $ePayment,
			'priceExcludingVat' => 30.0,
			'priceIncludingVat' => 30.0,
			'netPriceIncludingVat' => 30.0,
		]);

		\payment\Payment::model()->update($ePayment, [
			'source' => \payment\Payment::INVOICE,
			'invoiceProfile' => \payment\Payment::DEPOSIT,
			'invoice' => $eInvoice,
		]);

		return $eInvoice;

	}

	public function testFinalIsRefusedWhenItsDepositIsANumberedDraft(): void {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer);
		$eInvoiceDeposit = $this->createDepositDraft($eSale, numbered: TRUE);

		$fw = new \FailWatch();
		$this->createFinal($eSale);

		$this->assertEquals(['Invoice::depositNumbered'], array_column($fw->get(), 1));
		$this->assertEquals([$eInvoiceDeposit['number']], $fw->get()[0][2], 'le refus nomme l\'acompte');
		$this->assertTrue($this->exists($eInvoiceDeposit), 'l\'acompte numéroté reste');
		$this->assertEquals(0, Invoice::model()->whereSales('LIKE', '%'.$eSale['id'].'%')->whereProfile(Invoice::FINAL)->count(), 'aucune facture de la vente n\'est créée');
		$this->assertTrue(SaleLib::getById($eSale['id'])['invoice']->empty(), 'la vente reste à facturer');

	}

	/** Le PDF de l'acompte se crée encore, ou a échoué depuis moins d'une heure : la facture de la vente attend. */
	public function testFinalWaitsForItsDepositInCreation(): void {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer);
		$eInvoiceDeposit = $this->createDepositDraft($eSale, numbered: FALSE);

		// L'état que laisse « Valider la facture » tant que le PDF n'est pas rendu
		Invoice::model()->update($eInvoiceDeposit, ['status' => Invoice::CONFIRMED, 'generation' => Invoice::PROCESSING]);

		$fw = new \FailWatch();
		$this->createFinal($eSale);

		$this->assertEquals(['Invoice::depositWaiting'], array_column($fw->get(), 1));
		$this->assertTrue($this->exists($eInvoiceDeposit), 'l\'acompte reste');
		$this->assertTrue(SaleLib::getById($eSale['id'])['invoice']->empty(), 'la vente reste à facturer');

		Invoice::model()->update($eInvoiceDeposit, ['status' => Invoice::GENERATED, 'generation' => Invoice::SUCCESS]);

		$fw = new \FailWatch();
		$eInvoice = $this->createFinal($eSale);

		$this->assertEquals([], array_column($fw->get(), 1), 'l\'acompte créé, la vente se facture');
		$this->assertEquals([$eInvoiceDeposit['id']], InvoiceLib::getById($eInvoice['id'])['deposits'], 'et sa facture le déduit');

	}

	public function testFinalDeletesItsDepositDraftWithoutNumber(): void {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer);
		$eInvoiceDeposit = $this->createDepositDraft($eSale, numbered: FALSE);

		$fw = new \FailWatch();
		$eInvoice = $this->createFinal($eSale);

		$this->assertEquals([], array_column($fw->get(), 1), 'aucun refus');
		$this->assertFalse($this->exists($eInvoiceDeposit), 'l\'acompte au brouillon est effacé');
		$this->assertTrue(SaleLib::getById($eSale['id'])['invoice']->is($eInvoice), 'la vente porte sa facture');

	}

	/**
	 * Valider de nouveau, le geste que donne le refus : la génération reprend le numéro du brouillon sans en tirer un
	 * autre, et la date que la facture portera reste celle du brouillon.
	 */
	public function testRegenerationKeepsNumberAndDate(): void {

		$eInvoice = $this->createDraft($this->createCustomer(), numbered: TRUE);

		$next = Configuration::model()
			->whereStructure($this->eStructure)
			->getValue('documentInvoices');

		// Le geste du bouton « Valider la facture » (`doUpdateConfirmedCollection`), puis ce que la génération fait
		// du numéro avant de rendre le PDF (`generate()`)
		InvoiceLib::updateStatusCollection(new \Collection([$eInvoice['id'] => clone $eInvoice]), Invoice::CONFIRMED);

		$eInvoiceConfirmed = Invoice::model()
			->select(Invoice::getSelection())
			->whereId($eInvoice['id'])
			->get();

		$this->assertEquals(Invoice::CONFIRMED, $eInvoiceConfirmed['status'], 'la facture est validée');
		$this->assertEquals($eInvoice['document'], $eInvoiceConfirmed['document'], 'la validation garde le numéro');
		$this->assertEquals('2026-05-15', $eInvoiceConfirmed['date'], 'la validation garde la date');

		InvoiceLib::associateDocument($eInvoiceConfirmed);

		$eInvoiceAfter = Invoice::model()
			->select(['document', 'number', 'date'])
			->whereId($eInvoice['id'])
			->get();

		$this->assertEquals($eInvoice['document'], $eInvoiceAfter['document'], 'le numéro reste celui du brouillon');
		$this->assertEquals($eInvoice['number'], $eInvoiceAfter['number']);
		$this->assertEquals('2026-05-15', $eInvoiceAfter['date'], 'la date reste celle du brouillon');
		$this->assertEquals($next, Configuration::model()->whereStructure($this->eStructure)->getValue('documentInvoices'), 'aucun numéro n\'est tiré');

	}

	/**
	 * Le message de chaque refus se rend, sans clé manquante ni option absente.
	 */
	public function testMessages(): void {

		foreach(['Invoice::deleteNumbered', 'Invoice::depositNumbered'] as $fqn) {

			$message = AlertUi::getError($fqn, ['AI-0001']);
			$message = ($message instanceof \Closure) ? $message() : $message;

			$this->assertTrue(is_string($message) and str_contains($message, 'AI-0001'), $fqn);

		}

	}

}
?>
