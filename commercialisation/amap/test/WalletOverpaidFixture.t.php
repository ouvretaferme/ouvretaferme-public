<?php
namespace amap;

/**
 * Un contrat de 80 € réglé en deux échéances de 40 €, dont le montant baisse après la première : la
 * scène de ce que les échéances ont versé en trop, ce que chaque écran en dit (`WalletOverpaidTest`)
 * et ce que le producteur en rend (`WalletRefundTest`). Aucune méthode de test ici, comme
 * `SubscriptionFixtureTest` dont il hérite.
 */
class WalletOverpaidFixtureTest extends SubscriptionFixtureTest {

	const PRICE = 10.0;
	const DUE = 40.0;

	/** Même raison que `SheetTest::tearDown()` : les moyens se mémoïsent par processus. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache(new \structure\Structure(['id' => $this->structureFirst]));

	}

	/** Un contrat de huit distributions à 10 €, réglé en deux échéances, le jour de la 1re et de la 5e. */
	protected function overpaidScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(privatePrice: self::PRICE);

		// Sans `build()`, pour la raison de `ScheduleWalletTest::scheduleScene()`.
		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => [$this->getDeliveryDate($this->nth($cDistribution, 0)), $this->getDeliveryDate($this->nth($cDistribution, 4))]
		]);

		return [$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution];

	}

	/** La première échéance encore à régler, notée réglée par la route du producteur. */
	protected function payFirst(Subscription $eSubscription): void {

		$eSubscriptionPayment = SubscriptionPayment::model()
			->select(['id'])
			->whereSubscription($eSubscription)
			->wherePaidAt(NULL)
			->sort(['dueAt' => SORT_ASC])
			->getCollection()
			->first();

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doPay', ['id' => $eSubscriptionPayment['id'], 'method' => $this->methodCash()]), 'témoin : le producteur ne note pas l\'échéance réglée');
		$this->connect(self::USER);

	}

	/** La résiliation que le producteur poste, la dernière distribution prise étant celle d'avant. */
	protected function cancelBefore(Subscription $eSubscription, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => new \DateTimeImmutable($this->getDeliveryDate($eDistribution))->modify('-1 day')->format('Y-m-d'),
			'canceledReason' => 'zzTest trop-versé',
			'canceledBy' => Subscription::PRODUCER,
			'notify' => '0'
		]);

		$this->connect(self::USER);

	}

	/** L'argent que l'adhérent verse dans la cagnotte, hors de toute échéance. */
	protected function credit(Subscription $eSubscription, float $amount): void {
		$this->move($eSubscription, \payment\Wallet::IN_MANUAL, $amount);
	}

	protected function move(Subscription $eSubscription, string $source, float $amount): void {

		$eCustomer = $this->customerProducer($eSubscription);

		// Sans `build()`, pour la raison de `ScheduleWalletTest::creditFree()`.
		$this->inStructure($eCustomer['structure'], fn() => \payment\WalletLib::create(new \payment\Wallet([
			'customer' => $eCustomer,
			'structure' => $eCustomer['structure'],
			'source' => $source,
			'amount' => $amount,
			'description' => 'zzTest trop-versé',
			'createdAt' => \Clock::datetime()
		])));

	}

	/** Les ventes de la distribution créées comme la tâche de nuit, puis celle de la souscription livrée et relue. */
	protected function deliver(Contract $eContract, Distribution $eDistribution, Subscription $eSubscription): \selling\Sale {

		SaleLib::createByDistribution($this->producer($eContract), DistributionLib::getById($eDistribution['id']));

		$eCustomer = $this->customerProducer($eSubscription);

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDistribution['shopDate'])
			->whereCustomer($eCustomer)
			->get();

		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale)
			->get();

	}

	/** La fiche de l'adhérent chez le producteur, une ligne du producteur, qui la lit. */
	protected function customerProducer(Subscription $eSubscription): \selling\Customer {

		$customer = Subscription::model()->select(['customerProducer'])->whereId($eSubscription)->get()['customerProducer']['id'];

		return $this->inStructure($this->structureProducerOf($eSubscription), fn() => \selling\CustomerLib::getById($customer));

	}

	protected function coverage(Subscription $eSubscription): \selling\Customer {

		$eCustomer = $this->customerProducer($eSubscription);

		WalletLib::fillCoverage($eCustomer);

		return $eCustomer;

	}

	/**
	 * Ce que l'onglet Règlements du producteur a à rendre à l'adhérent : le montant de sa ligne, puis le
	 * groupe et le montant de son rang dans le tableau « Cagnotte », sans rang quand il n'y est pas.
	 */
	protected function toReturn(Contract $eContract, Subscription $eSubscription): array {

		$eProducer = $this->producer($eContract);
		$customer = $this->customerProducer($eSubscription)['id'];

		WalletLib::fillByProducer($eProducer);

		$cCustomer = SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE);
		$modes = SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE);

		$rows = [];

		foreach($modes['wallet']['groups'] ?? [] as $group) {
			foreach($group['rows'] as $row) {
				if($row['eCustomer']['id'] === $customer) {
					$rows[] = [$group['type'], $row['amount']];
				}
			}
		}

		return [$cCustomer->offsetExists($customer) ? $cCustomer[$customer]['toReturn'] : NULL, $rows];

	}

	/** Les chiffres en tête de l'historique des règlements de l'adhérent, chez le producteur. */
	protected function history(Contract $eContract, Subscription $eSubscription): string {

		$eProducer = $this->producer($eContract);

		WalletLib::fillByProducer($eProducer);

		$eCustomer = PaymentHistoryLib::getCustomer($eProducer, $this->customerProducer($eSubscription)['id'], FALSE);

		$html = new PaymentHistoryUi()->getPanel($eProducer, $eCustomer, PaymentHistoryLib::getByCustomer($eProducer, $eCustomer, FALSE))->body;

		return $this->read(strstr($html, '<table', TRUE) ?: $html);

	}

	protected function read(string $html): string {
		return preg_replace('#\s+#u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html))));
	}

	/** Les lignes du panneau « Résilier » du producteur pour cette dernière distribution, libellé puis valeur. */
	protected function panelCanceled(Subscription $eSubscription, string $endAt): array {

		$this->connect($this->userProducer);

		$action = $this->executePageAction('amap/subscription:cancel', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER, 'endAt' => $endAt], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$this->connect(self::USER);

		preg_match_all('#<dt>(.*?)</dt>\s*<dd>(.*?)</dd>#s', new SubscriptionUi()->cancel($data->e, $data->cDistribution)->body, $rows, PREG_SET_ORDER);

		return array_map(fn(array $row) => array_map(fn(string $html) => trim(preg_replace('#\s+#u', ' ', html_entity_decode(strip_tags($html)))), [$row[1], $row[2]]), $rows);

	}

	/** Le solde, ce que l'échéancier en réserve, et le solde libre. */
	protected function shares(Subscription $eSubscription): array {

		$eCustomer = $this->customerProducer($eSubscription);
		$envelope = WalletLib::getEnvelopesByCustomers(new \Collection([$eCustomer['id'] => $eCustomer]))[$eCustomer['id']];

		WalletLib::fillCoverage($eCustomer);

		return [$eCustomer['balance'], $envelope, $eCustomer['balanceFree']];

	}

}
?>
