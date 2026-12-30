<?php
namespace pass;

/**
 * Les relances d'une échéance passée et non réglée, envoyées par le producteur depuis la fiche (`pass/payment:doRemind`),
 * sur la règle des relances de facture (`Payment::getPendingReminder()`) : la 1re dès le lendemain, la 2e quand le délai
 * des réglages des ventes est passé depuis la 1re, jamais quand ce délai est vide. Chaque relance part une fois. Une fois
 * l'abonnement facturé, la facture relance à la place de ses échéances (`InvoiceRemind.t.php`).
 *
 * Lancement : dev/test package=pass file=PaymentRemind
 */
class PaymentRemindTest extends PassFixtureTest {

	public function testPendingReminder(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$cPayment = PaymentLib::getByPass($ePass);

		$this->setClock(date('Y-m-d', strtotime($cPayment[2]['dueAt'].' + 1 day')));

		$ePass = $this->getPass($ePass);

		$this->assertEquals(NULL, $ePass['cPayment'][1]->getPendingReminder(), 'réglée, l\'échéance n\'attend rien');
		$this->assertEquals(\selling\Invoice::REMINDER_FIRST, $ePass['cPayment'][2]->getPendingReminder(), 'passée et non réglée, la 1re relance');
		$this->assertEquals(NULL, $ePass['cPayment'][3]->getPendingReminder(), 'à venir, rien');

		// Le jour même, pas encore
		$this->setClock($cPayment[2]['dueAt']);
		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][2]->getPendingReminder(), 'le jour de l\'échéance, pas de relance');

		// Résilié après trois livraisons faites, il doit encore 5 € de cette échéance
		$this->setClock(date('Y-m-d', strtotime($cPayment[2]['dueAt'].' + 1 day')));

		$cDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= 3);

		foreach($cDelivery as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $cDelivery->last()['id']])), 'décor : résilié');

		$this->assertEquals([[10.0, TRUE], [5.0, FALSE]], $this->readPayments($ePass), 'témoin : résilié, 5 € restent à régler');
		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][2]->getPendingReminder(), 'un abonnement résilié n\'est pas relancé');

	}

	public function testRemind(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$dueAt = PaymentLib::getByPass($ePass)[2]['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')));

		$ePayment = $this->getPass($ePass)['cPayment'][2];

		// Un compte qui ne gère pas la structure ne relance pas
		$eUserInitial = \user\ConnectionLib::getOnline();

		try {

			\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail('decor.f1.planning@example.org')->get());
			$this->assertFalse($this->eStructure->canManage(), 'prémisse : la personne du planning ne gère pas la structure');

			$action = $this->remind($ePayment);
			$this->assertFalse($action instanceof \ReloadAction, 'la relance est refusée à qui ne gère pas la structure');

		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][2]['remindedAt']);

		// Structure fermée au package : la route n'existe pas
		$this->assertTrue($this->runPage('pass/payment', 'doRemind', 'POST', ['id' => $ePayment['id']]) instanceof \NotExistsAction, 'une structure fermée au package ne relance pas');

		$action = $this->remind($ePayment);
		$this->assertTrue($action instanceof \ReloadAction, get_class($action));
		$this->assertEquals(\Clock::date(), $this->getPass($ePass)['cPayment'][2]['remindedAt'], 'la 1re relance est datée');

		// Un second clic ne renvoie rien
		$this->assertTrue($this->remind($ePayment) instanceof \FailAction, 'la 1re relance ne part qu\'une fois');

		// Délai vide dans les réglages des ventes : pas de 2e relance
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceSecondReminderDays', NULL);

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 60 days')));
		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][2]->getPendingReminder(), 'sans délai, pas de 2e relance');

		// Délai de 15 jours : la 2e relance après lui
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceSecondReminderDays', 15);

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 15 days')));
		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][2]->getPendingReminder(), 'avant le délai, pas de 2e relance');

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 16 days')));
		$this->assertEquals(\selling\Invoice::REMINDER_SECOND, $this->getPass($ePass)['cPayment'][2]->getPendingReminder(), 'le délai passé, la 2e relance');

		$this->assertTrue($this->remind($ePayment) instanceof \ReloadAction);
		$this->assertEquals(\Clock::date(), $this->getPass($ePass)['cPayment'][2]['secondRemindedAt'], 'la 2e relance est datée');
		$this->assertTrue($this->remind($ePayment) instanceof \FailAction, 'après la 2e, plus de relance');

		// Réglée entre-temps, plus de relance
		$ePayment3 = $this->getPass($ePass)['cPayment'][3];
		$this->setClock(date('Y-m-d', strtotime($ePayment3['dueAt'].' + 1 day')));
		$this->assertEquals(\selling\Invoice::REMINDER_FIRST, $this->getPass($ePass)['cPayment'][3]->getPendingReminder());

		$cMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer());

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => $cMethod->first(),
				'amountIncludingVat' => 20.0,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]));

		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][3]->getPendingReminder(), 'réglée entre-temps, plus de relance');
		$this->assertTrue($this->remind($ePayment3) instanceof \FailAction, 'le geste est refusé');
		$this->assertTrue($this->remind($ePayment3) instanceof \FailAction, 'une échéance couverte n\'est pas relancée');

	}

	/**
	 * La 2e échéance passée, une fiche ouverte propose sa relance. L'abonnement facturé entre-temps, le geste est refusé et
	 * rien n'est daté. La facture en création ne relance pas non plus ; générée, elle relance le lendemain de sa date.
	 */
	public function testInvoiced(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()), invoiced: FALSE);
		$ePayment = PaymentLib::getByPass($ePass)[2];
		$dayAfter = fn(int $days): string => date('Y-m-d', strtotime($ePayment['dueAt'].' + '.$days.' days'));

		$this->setClock($dayAfter(1));

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : livraison faite');
		$this->assertTrue($this->getRecordData($ePass)['cPayment'][2]->acceptRemind(), 'témoin : sans facture, l\'échéance se relance');

		self::createInvoices($ePass['sale']);

		$invoiceId = \selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'];

		$readReminder = function() use($invoiceId): array {

			$eInvoice = \selling\InvoiceLib::getById($invoiceId);
			\selling\InvoiceLib::fillPassLate(new \Collection([$eInvoice]));

			return [$eInvoice['status'], $eInvoice->getPendingReminder()];

		};

		$this->assertRemindRefused($ePass, $ePayment, 'la facture en création');
		$this->assertEquals([\selling\Invoice::CONFIRMED, NULL], $readReminder(), 'en création, la facture ne relance pas');

		self::setGenerated(\selling\InvoiceLib::getById($invoiceId, \selling\Invoice::getSelection()));
		$this->setClock($dayAfter(2));

		$this->assertRemindRefused($ePass, $ePayment, 'la facture générée');
		$this->assertEquals([\selling\Invoice::GENERATED, \selling\Invoice::REMINDER_FIRST], $readReminder(), 'générée, la facture relance');

	}

	/** Une facture d'acompte n'est pas celle de l'abonnement : ses échéances se relancent encore. */
	public function testDeposit(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));
		$ePayment = PaymentLib::getByPass($ePass)[2];

		$this->assertDecorPresent(\selling\Invoice::model()->whereDepositSale($ePass['sale'])->count() === 1, 'un acompte facturé, sans finale');

		$this->setClock(date('Y-m-d', strtotime($ePayment['dueAt'].' + 1 day')));

		$this->assertEquals([\ReloadAction::class, 'Payment::reminded'], $this->describeAction($this->remind($ePayment)), 'la relance part');
		$this->assertEquals(\Clock::date(), $this->getPass($ePass)['cPayment'][2]['remindedAt'], 'et se date');

	}

	// Le client sans adresse : la relance échoue avec le texte de la relance de facture
	public function testNoEmail(): void {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Perrine',
			'lastName' => 'Sans adresse du décor',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], \selling\CustomerLib::getById($eCustomer['id']));
		$ePayment = PaymentLib::getByPass($ePass)[1];

		$this->setClock(date('Y-m-d', strtotime($ePayment['dueAt'].' + 1 day')));

		$action = $this->remind($ePayment);

		$this->assertTrue($action instanceof \FailAction, get_class($action));
		$this->assertTrue(str_contains(json_encode(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)->get()), 'noCustomerEmail'), 'le refus est celui de la relance de facture');
		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][1]['remindedAt'], 'rien n\'est réservé');

	}

	private function assertRemindRefused(Pass $ePass, Payment $ePayment, string $case): void {

		$this->assertEquals([\FailAction::class, ['Payment::noReminder']], $this->describeAction($this->remind($ePayment)), $case.' : la relance de l\'échéance est refusée');
		$this->assertEquals(NULL, $this->getPass($ePass)['cPayment'][2]['remindedAt'], $case.' : rien n\'est daté');

	}

	private function remind(Payment $ePayment): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => $ePayment['id']]));
	}

	private function getPass(Pass $ePass): Pass {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePass);

		return $ePass;

	}

}
?>
