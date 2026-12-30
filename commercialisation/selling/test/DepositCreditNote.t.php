<?php
namespace selling;

require_once __DIR__.'/DepositWithoutCreditNoteFixture.php';

/**
 * « Créer un avoir » sur la facture d'acompte d'une vente : l'acompte de 40 € (37,91 € hors taxes, 2,09 € de TVA) se rend
 * en entier ou par parts, chaque part ayant son avoir et son remboursement, à la date et au mode indiqués.
 *
 * Lancement : dev/test package=selling file=DepositCreditNote
 */
class DepositCreditNoteTest extends \pass\PassFixtureTest {

	use DepositWithoutCreditNoteFixture;
	use DepositSaleFixture;

	/** L'argent est parti avant l'avoir : le remboursement garde sa date, l'avoir a celle du jour. */
	public function testFullCreditNote(): void {

		$paidAt = \Clock::date();
		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		$this->setClock(date('Y-m-d H:i:s', strtotime('+3 days')));

		$answer = $this->creditDeposit($eInvoice, ['amount' => '40', 'paidAt' => $paidAt, 'comment' => 'Commande annulée']);
		$cInvoiceCredit = $this->getCredits($eInvoice);

		$this->assertEquals([[-40.0, -2.09, -37.91, \Clock::date(), 'Commande annulée', [-40.0, $paidAt, \payment\MethodLib::CHECK]]], $this->readCredits($cInvoiceCredit), $answer);
		$this->assertContains('/facture/'.$cInvoiceCredit->first()['id'].'?', $answer, 'L\'avoir créé ne s\'ouvre pas');
		$this->assertEquals([Sale::NOT_PAID, 0.0], [$this->readState($eSale)[0], $this->readDeposits($eSale)['paid']]);

		$this->assertRefused('depositCreditNote', $this->creditDeposit($eInvoice, ['amount' => '40']), $eInvoice, 1);

	}

	/** 15 € rendus, puis 25 € : les deux avoirs rendent au centime la TVA de l'acompte. */
	public function testPartialCreditNotes(): void {

		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		$answer = $this->creditDeposit($eInvoice, ['amount' => '15']);

		$this->assertEquals([[-15.0, -0.78, -14.22]], array_map(fn(array $credit) => array_slice($credit, 0, 3), $this->readCredits($this->getCredits($eInvoice))), $answer);
		$this->assertEquals([Sale::PARTIAL_PAID, 25.0], $this->readState($eSale));

		$this->assertRefused('depositRefund.amountMax', $this->creditDeposit($eInvoice, ['amount' => '25.01']), $eInvoice, 1);

		$answer = $this->creditDeposit($eInvoice, ['amount' => '25']);

		$this->assertEquals([[-15.0, -0.78, -14.22], [-25.0, -1.31, -23.69]], array_map(fn(array $credit) => array_slice($credit, 0, 3), $this->readCredits($this->getCredits($eInvoice))), $answer);
		$this->assertEquals(0.0, $this->readDeposits($eSale)['invoiced']);

		$this->assertRefused('depositCreditNote', $this->creditDeposit($eInvoice, ['amount' => '1']), $eInvoice, 2);

	}

	/** Un avoir de 15 € tient deux fois dans un acompte de 40 € : le second envoi du même panneau n'en crée pas un second. */
	public function testPartialCreditNoteSentTwice(): void {

		$eInvoice = $this->getDeposit($this->createSaleDeposited());

		$shown = $this->readShownToCredit($eInvoice);
		$this->assertEquals('40', $shown);

		$answer = $this->creditDeposit($eInvoice, ['amount' => '15', 'depositToCredit' => $shown]);
		$this->assertEquals(1, $this->getCredits($eInvoice)->count(), $answer);

		$this->assertRefused('depositCreditNote.changed', $this->creditDeposit($eInvoice, ['amount' => '15', 'depositToCredit' => $shown]), $eInvoice, 1);

		// Le panneau rouvert montre ce qui reste, et un second avoir de 15 € est alors voulu
		$shown = $this->readShownToCredit($eInvoice);
		$this->assertEquals('25', $shown);

		$answer = $this->creditDeposit($eInvoice, ['amount' => '15', 'depositToCredit' => $shown]);
		$this->assertEquals(2, $this->getCredits($eInvoice)->count(), $answer);

	}

	/** Chaque champ refusé à son tour, les autres justes, puis le même envoi accepté. */
	public function testRefusedFields(): void {

		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		$cases = [
			'depositRefund.amount' => [['amount' => ''], ['amount' => '0'], ['amount' => '0.001'], ['amount' => '-5'], ['amount' => 'abc']],
			'depositRefund.amountMax' => [['amount' => '40.01']],
			// Le client du décor n'a pas de cagnotte
			'method.allowed' => [['method' => (string)\payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET)['id']]],
			'depositRefund.paidAt' => [['paidAt' => date('Y-m-d', strtotime(\Clock::date().' -1 day'))]],
			'paidAt.future' => [['paidAt' => date('Y-m-d', strtotime(\Clock::date().' +1 day'))]],
			'method.empty' => [['method' => '']],
		];

		foreach($cases as $fail => $inputs) {
			foreach($inputs as $input) {
				$this->assertRefused($fail, $this->creditDeposit($eInvoice, $input), $eInvoice, 0);
			}
		}

		$answer = $this->creditDeposit($eInvoice, []);
		$this->assertEquals(1, $this->getCredits($eInvoice)->count(), $answer);

	}

	/** Un acompte ne se rend pas en cagnotte, même au client qui en a une : l'avoir noterait un argent qui reste à la structure. */
	public function testRefusedWallet(): void {

		$eInvoice = $this->getDeposit($this->createSaleDeposited());

		$eCustomer = CustomerLib::getById($eInvoice['customer']['id']);
		$eCustomer->merge(['structure' => $this->eStructure, 'type' => Customer::PRIVATE]);

		// Sans build() : seul un particulier a une cagnotte, et le client facturé du décor est un professionnel
		CustomerLib::update($eCustomer, ['type']);

		\payment\WalletLib::enable($eCustomer, 10.0);

		$wallet = ['method' => (string)\payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET)['id']];

		$this->assertRefused('depositRefund.wallet', $this->creditDeposit($eInvoice, $wallet), $eInvoice, 0);
		$this->assertEquals(10.0, CustomerLib::getById($eCustomer['id'])['wallet'], 'La cagnotte bouge malgré le refus');

	}

	/** L'acompte que la finale a déduit ne se rend plus par son avoir, qui la laisserait fausse. */
	public function testFinalInvoice(): void {

		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		$this->assertTrue($this->showsGesture($eInvoice), 'témoin : le geste est proposé avant la finale');

		SaleLib::updatePreparationStatus($eSale, Sale::DELIVERED);

		$answer = $this->postSale('selling/invoice', 'doCreate', [
			'customer' => (string)$eSale['customer']['id'],
			'sales' => [(string)$eSale['id']],
			'date' => \Clock::date(),
			'customerElectronicAddress' => '0225:000000059',
			'structureElectronicAddress' => '0225:000000034',
			'paymentCondition' => '',
			'dueDate' => date('Y-m-d', strtotime(\Clock::date().' +30 days')),
			'header' => '',
			'footer' => '',
			'status' => Invoice::CONFIRMED,
		]);

		$this->keepDocuments($eSale);
		$this->assertTrue(SaleLib::getById($eSale['id'])['invoice']->notEmpty(), 'décor : la finale. Réponse : '.$answer);

		$this->assertFalse($this->showsGesture($eInvoice), 'Le geste reste proposé après la finale');
		$this->assertRefused('depositCreditNote', $this->creditDeposit($eInvoice, []), $eInvoice, 0);

	}

	/** Un avoir d'acompte ne se corrige pas par un avoir, et sa page ne le propose pas. */
	public function testCreditNoteOfCreditNote(): void {

		$eInvoice = $this->getDeposit($this->createSaleDeposited());
		$this->creditDeposit($eInvoice, []);

		$eInvoiceCredit = $this->getCredits($eInvoice)->first();
		self::setGenerated(InvoiceLib::getById($eInvoiceCredit['id']));

		$this->assertFalse($this->showsGesture($eInvoiceCredit));
		$this->assertRefused('depositCreditNote', $this->creditDeposit($eInvoiceCredit, []), $eInvoiceCredit, 0);

	}

	/** Un règlement négatif noté sans avoir avant que le produit le refuse : l'avoir rendrait l'acompte deux fois. */
	public function testAlreadyRefunded(): void {

		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'customer' => $eSale['customer'],
				'method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER),
				'amountIncludingVat' => -15.0,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]));

		$this->assertEquals(25.0, $this->readDeposits($eSale)['paid'], 'décor : 15 € rendus sans avoir');
		$this->assertRefused('depositCreditNote.refunded', $this->creditDeposit($eInvoice, []), $eInvoice, 0);

	}

	/** Le droit de créer la facture d'acompte, celui de la gestion, est celui de son avoir. */
	public function testRights(): void {

		$eInvoice = $this->getDeposit($this->createSaleDeposited());

		$this->runAsReader(function() use($eInvoice) {

			$this->assertFalse($this->opensPanel($eInvoice), 'Le panneau s\'ouvre à qui n\'est pas membre');

			$this->creditDeposit($eInvoice, []);
			$this->assertEquals(0, $this->getCredits($eInvoice)->count(), 'Qui n\'est pas membre crée l\'avoir');

		});

		$this->runAsSeller(function() use($eInvoice) {

			$this->assertFalse($this->showsGesture($eInvoice), 'Le geste est montré à un salarié, que la page refuse');
			$this->assertFalse($this->opensPanel($eInvoice), 'Le panneau s\'ouvre à un salarié');

			$this->creditDeposit($eInvoice, []);
			$this->assertEquals(0, $this->getCredits($eInvoice)->count(), 'Un salarié crée l\'avoir');

		});

		$this->assertTrue($this->opensPanel($eInvoice), 'témoin : le panneau s\'ouvre à qui gère la structure');

		$answer = $this->creditDeposit($eInvoice, []);
		$this->assertEquals(1, $this->getCredits($eInvoice)->count(), $answer);

	}

	/**
	 * L'acompte entré en comptabilité se rend encore. La vente entrée à son tour, il ne se rend plus seul, ni par un avoir
	 * ni par un règlement négatif : la vente prend sa facture, puis l'avoir de celle-ci.
	 */
	public function testAccounted(): void {

		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		// Sans build() : l'import pose l'empreinte, aucun formulaire
		\payment\Payment::model()
			->whereSale($eSale)
			->update(['accountingHash' => '0000000000000000acpt']);

		$this->assertTrue($this->showsGesture($eInvoice), 'témoin : l\'acompte est en comptabilité, sa vente ne l\'est pas');

		$answer = $this->creditDeposit($eInvoice, ['amount' => '15']);
		$this->assertEquals(1, $this->getCredits($eInvoice)->count(), $answer);

		Sale::model()->update($eSale, ['accountingHash' => '0000000000000000vnte']);

		$this->assertFalse($this->showsGesture($eInvoice), 'le geste n\'est plus proposé');
		$this->assertFalse($this->opensPanel($eInvoice), 'le panneau ne s\'ouvre plus');
		$this->assertRefused('depositCreditNote.accounted', $this->creditDeposit($eInvoice, ['amount' => '10']), $eInvoice, 1);

		$this->assertContains('Payment::depositAccounted', stripslashes($this->noteOnScreen($eSale, -10.0)));
		$this->assertContains('Payment::depositAccounted', stripslashes($this->noteByApi($eSale, -10.0)));
		$this->assertEquals([Sale::PARTIAL_PAID, 25.0], $this->readState($eSale));

		Sale::model()->update($eSale, ['accountingHash' => NULL]);

		$answer = $this->creditDeposit($eInvoice, ['amount' => '10']);
		$this->assertEquals(2, $this->getCredits($eInvoice)->count(), $answer);

	}

	/** Une facture d'acompte que son avoir corrige, et cet avoir, ne s'annulent plus : l'argent rendu n'aurait plus de pièce. */
	public function testCancelCredited(): void {

		$eInvoice = $this->getDeposit($this->createSaleDeposited());

		$this->creditDeposit($eInvoice, ['amount' => '15']);

		$eInvoiceCredit = $this->getCredits($eInvoice)->first();
		self::setGenerated(InvoiceLib::getById($eInvoiceCredit['id']));

		foreach([[$eInvoice, 'Invoice::status.credited'], [$eInvoiceCredit, 'NotExpectedAction']] as [$eInvoiceCanceled, $refusal]) {

			$answer = $this->cancel($eInvoiceCanceled);

			$this->assertContains($refusal, $answer);
			$this->assertEquals(Invoice::GENERATED, InvoiceLib::getById($eInvoiceCanceled['id'])['status'], $answer);

		}

		$eInvoiceAlone = $this->getDeposit($this->createSaleDeposited());

		$answer = $this->cancel($eInvoiceAlone);
		$this->assertEquals(Invoice::CANCELED, InvoiceLib::getById($eInvoiceAlone['id'])['status'], 'témoin : sans avoir, elle s\'annule encore. Réponse : '.$answer);

	}

	/** Les factures d'acompte que le refus d'un règlement négatif nomme : celles qui restent à rendre. */
	public function testRefusalNamesTheInvoice(): void {

		$eSale = $this->createSaleDeposited();
		$eInvoice = $this->getDeposit($eSale);

		$this->assertContains('depositInvoiced', $this->noteOnScreen($eSale, -40.0));

		$answer = $this->noteByApi($eSale, -40.0);
		$this->assertContains('400 ', $answer);
		$this->assertContains($eInvoice['number'], $answer);

		$this->creditDeposit($eInvoice, ['amount' => '15']);
		$this->assertEquals([$eInvoice['id']], array_values(InvoiceLib::getDepositsToCredit($eSale)->getIds()));

		$this->creditDeposit($eInvoice, ['amount' => '25']);
		$this->assertEquals(0, InvoiceLib::getDepositsToCredit($eSale)->count());

	}

	private function assertContains(string $expected, string $actual, string $message = ''): void {
		$this->assertTrue(str_contains($actual, $expected), $message.' Attendu : '.$expected.'. Relu : '.$actual);
	}

	private function assertRefused(string $fail, string $answer, Invoice $eInvoice, int $credits): void {

		$this->assertTrue(str_contains($answer, '::'.$fail.'"'), 'Refus attendu : '.$fail.'. Réponse : '.$answer);
		$this->assertEquals($credits, $this->getCredits($eInvoice)->count(), 'Un avoir est écrit malgré le refus '.$fail);

	}

	private function getDeposit(Sale $eSale): Invoice {
		return InvoiceLib::getDepositsBySale($eSale)->first();
	}

	// Le panneau rouvert puis envoyé avec ses valeurs, celles de `$input` changées
	private function creditDeposit(Invoice $eInvoice, array $input): string {

		$answer = $this->postSale('selling/invoice', 'doCreateDepositCreditNote', $input + [
			'id' => (string)$eInvoice['id'],
			'depositToCredit' => (string)(40 + $this->getCredits($eInvoice)->sum('priceIncludingVat')),
			'amount' => '40',
			'method' => (string)\payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CHECK)['id'],
			'paidAt' => \Clock::date(),
			'comment' => '',
		]);

		return stripslashes($answer);

	}

	private function cancel(Invoice $eInvoice): string {
		return $this->postSale('selling/invoice', 'doUpdateCanceledCollection', ['ids' => [(string)$eInvoice['id']]]);
	}

	// Ce qui reste à rendre, tel que le formulaire du panneau le renvoie
	private function readShownToCredit(Invoice $eInvoice): string {

		$action = $this->runPage('selling/invoice', 'createDepositCreditNote', 'GET', ['id' => (string)$eInvoice['id']]);
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$panel = new InvoiceUi()->createDepositCreditNote($data->e, $data->cMethod);

		$this->assertEquals(1, preg_match('/<input[^>]* name="depositToCredit" type="hidden" value="([^"]*)"/', $panel->body, $match), 'le formulaire porte ce qui reste à rendre');

		return $match[1] ?? '';

	}

	private function opensPanel(Invoice $eInvoice): bool {
		return $this->runPage('selling/invoice', 'createDepositCreditNote', 'GET', ['id' => (string)$eInvoice['id']]) instanceof \ViewAction;
	}

	private function getCredits(Invoice $eInvoice): \Collection {
		return Invoice::model()
			->select(['id', 'priceIncludingVat', 'vat', 'priceExcludingVat', 'date', 'comment', 'depositPayment' => ['amountIncludingVat', 'paidAt', 'method' => ['fqn']]])
			->whereCreditNoteOf($eInvoice)
			->sort(['id' => SORT_ASC])
			->getCollection();
	}

	private function readCredits(\Collection $cInvoice): array {
		return $cInvoice->makeArray(fn(Invoice $eInvoice) => [
			$eInvoice['priceIncludingVat'], $eInvoice['vat'], $eInvoice['priceExcludingVat'], $eInvoice['date'], $eInvoice['comment'],
			[$eInvoice['depositPayment']['amountIncludingVat'], $eInvoice['depositPayment']['paidAt'], $eInvoice['depositPayment']['method']['fqn']]
		]);
	}

	// La page de la facture propose-t-elle l'avoir de l'acompte ?
	private function showsGesture(Invoice $eInvoice): bool {

		$eInvoice = InvoiceLib::getById($eInvoice['id']);
		$eInvoice['cSale'] = SaleLib::getByIds($eInvoice['sales']);
		SaleLib::fillItemsForInvoice($eInvoice);

		$html = new \ReflectionMethod(InvoiceUi::class, 'getCreditNoteAction')->invoke(new InvoiceUi(), $eInvoice);

		return str_contains($html, '/selling/invoice:createDepositCreditNote?id='.$eInvoice['id'].'"');

	}

}
?>
