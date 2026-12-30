<?php
namespace amap;

/**
 * Ce qui supprime ou récrit les échéances non réglées d'une souscription les lit sous verrou, celui
 * que la note (`SubscriptionPaymentLib::payCollection()`) et la recharge en ligne (`payByRefill()`)
 * prennent avant de régler une échéance :
 * 1. la repose d'une souscription dont le calendrier change (`synchronizeUpcomingBySubscription()`) ;
 * 2. la repose des souscriptions d'un contrat dont le calendrier change (`synchronizeByContract()`) ;
 * 3. le partage des montants (`recalculateBySubscriptions()`) ;
 * 4. le retrait des échéances non réglées (`deleteUnpaidBySubscription()`) ;
 * 5. le passage des échéances marquées à la nouvelle formule (`moveMarkedBySubscription()`) ;
 * 6. le retrait des échéances après la fin d'une résiliation (`deleteAfterBySubscription()`).
 * Lue sans verrou, une échéance réglée entre la lecture et l'écriture serait supprimée, ou repartagée
 * comme encore due.
 *
 * Les courses jouent sur deux échéances semées hors transaction : un processus à part tient celle que
 * le geste n'écrit pas, comme la note la tient, et seule une lecture sous verrou l'attend. La marquée,
 * un chèque reçu, à un montant que le partage ne change pas, sert aux gestes qui la gardent ; la
 * simple, au passage des marquées, qui la laisse. Ce que le geste écrit reste dans la transaction de
 * la méthode, que `tearDown()` défait.
 *
 * Décor : `SubscriptionFixtureTest`, ses courses, et un second brouillon du contrat des courses qui
 * porte les deux échéances, semés hors transaction. Le brouillon se retrouve d'un lancement à
 * l'autre, ses échéances se reposent à l'identique à chaque lancement.
 *
 * Lancement : dev/test package=amap file=SubscriptionPaymentLock
 */
class SubscriptionPaymentLockTest extends SubscriptionFixtureTest {

	const FIRST_NAME_MARKED = 'Échéance';

	/** Les jours des deux échéances du décor, après toute date du contrat des courses */
	const DUE_PLAIN = '2099-12-30';
	const DUE_MARKED = '2099-12-31';

	private int $markedSubscription = 0;
	private int $plainPayment = 0;
	private int $markedPayment = 0;

	/** La raison du refus, quand le semis de l'échéance marquée n'a pas pu aller au bout */
	private ?string $markedFailure = NULL;

	public function init(): void {

		parent::init();

		$this->seedRace();

		if($this->assertRace()) {
			$this->seedMarked();
		}

	}

	public function testTheResyncOfASubscriptionWaitsForThePayment(): void {

		if($this->assertMarked() === FALSE) {
			return;
		}

		$eSubscription = $this->markedSubscription();
		$eContract = ContractLib::getById($this->raceContract, ['id', 'startAt', 'paymentDates', 'paymentMode', 'invoicing']);

		$this->assertWaitsForTheLock(
			$this->holdPayment($this->markedPayment),
			fn() => SubscriptionPaymentLib::synchronizeUpcomingBySubscription($eSubscription, $eContract),
			'la repose de la souscription lit ses échéances sans attendre celle que la note verrouille'
		);

		$this->assertTrue(SubscriptionPayment::model()->whereId($this->markedPayment)->exists(), 'témoin : la repose supprime l\'échéance marquée');

	}

	public function testTheResyncOfAContractWaitsForThePayment(): void {

		if($this->assertMarked() === FALSE) {
			return;
		}

		$this->markedSubscription();

		// Un calendrier d'avant qui diffère de celui du contrat, pour que la repose ait lieu
		$eContractBefore = new Contract([
			'paymentDates' => [\Clock::date()],
			'paymentMode' => Contract::SCHEDULE,
			'invoicing' => NULL
		]);

		$this->assertWaitsForTheLock(
			$this->holdPayment($this->markedPayment),
			fn() => SubscriptionPaymentLib::synchronizeByContract(new Contract(['id' => $this->raceContract]), $eContractBefore),
			'la repose du contrat lit les échéances sans attendre celle que la note verrouille'
		);

	}

	public function testTheRecalculationWaitsForThePayment(): void {

		if($this->assertMarked() === FALSE) {
			return;
		}

		$eSubscription = $this->markedSubscription();

		$this->assertWaitsForTheLock(
			$this->holdPayment($this->markedPayment),
			fn() => SubscriptionPaymentLib::recalculateBySubscriptions(new \Collection([$eSubscription['id'] => $eSubscription])),
			'le partage lit les échéances sans attendre celle que la note verrouille'
		);

	}

	public function testTheDeletionOfTheUnpaidWaitsForThePayment(): void {

		if($this->assertMarked() === FALSE) {
			return;
		}

		$eSubscription = $this->markedSubscription();

		$this->assertWaitsForTheLock(
			$this->holdPayment($this->markedPayment),
			fn() => SubscriptionPaymentLib::deleteUnpaidBySubscription($eSubscription, keepMarked: TRUE),
			'le retrait des échéances non réglées les lit sans attendre celle que la note verrouille'
		);

		$this->assertEquals(
			[FALSE, TRUE],
			[SubscriptionPayment::model()->whereId($this->plainPayment)->exists(), SubscriptionPayment::model()->whereId($this->markedPayment)->exists()],
			'témoin : le retrait garde l\'échéance non marquée ou retire la marquée'
		);

	}

	public function testTheMoveOfTheMarkedWaitsForThePayment(): void {

		if($this->assertMarked() === FALSE) {
			return;
		}

		$eSubscription = $this->markedSubscription();

		$eSubscriptionNew = Subscription::model()
			->select(['id', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']])
			->whereId($this->raceSubscription)
			->get();

		// L'échéance tenue est celle que le passage ne déplace pas : seule une lecture sous verrou l'attend.
		$this->assertWaitsForTheLock(
			$this->holdPayment($this->plainPayment),
			fn() => SubscriptionPaymentLib::moveMarkedBySubscription($eSubscription, $eSubscriptionNew),
			'le passage des échéances marquées les lit sans attendre celle que la note verrouille'
		);

		$this->assertTrue(SubscriptionPayment::model()->whereId($this->markedPayment)->whereSubscription($eSubscriptionNew)->exists(), 'témoin : l\'échéance marquée ne passe pas à la nouvelle souscription');

	}

	public function testTheDeletionAfterTheEndWaitsForThePayment(): void {

		if($this->assertMarked() === FALSE) {
			return;
		}

		$eSubscription = $this->markedSubscription();

		// Une borne après les deux échéances : la résiliation n'en retire aucune, et seule une lecture
		// sous verrou attend l'échéance tenue.
		$this->assertWaitsForTheLock(
			$this->holdPayment($this->markedPayment),
			fn() => SubscriptionPaymentLib::deleteAfterBySubscription($eSubscription, '2100-01-01'),
			'la résiliation lit les échéances après la borne sans attendre celle que la note verrouille'
		);

	}

	private function assertMarked(): bool {

		if($this->assertRace() === FALSE) {
			return FALSE;
		}

		if($this->markedFailure !== NULL) {
			$this->assertFail('semis de l\'échéance marquée refusé : '.$this->markedFailure);
			return FALSE;
		}

		return TRUE;

	}

	/**
	 * Le brouillon qui porte l'échéance marquée, avec ce que la repose attend de lui.
	 *
	 * Le partage est lu une fois sans rien écrire ni verrouiller : la course compare des instants, et
	 * le premier chargement des classes du geste suffirait à le faire finir après la libération.
	 */
	private function markedSubscription(): Subscription {

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$eSubscription = Subscription::model()
			->select(['id', 'paymentMode', 'invoicing', 'contract' => ['paymentMode', 'invoicing']])
			->whereId($this->markedSubscription)
			->get();

		$this->assertFalse(SubscriptionPaymentLib::getChangedBySubscriptions(new \Collection([$eSubscription['id'] => $eSubscription]))->offsetExists($this->markedPayment), 'témoin : le partage récrirait l\'échéance marquée, et l\'attendrait sans verrou');

		return $eSubscription;

	}

	/** Ce que joue le processus à part : une échéance du décor, verrouillée comme la note la verrouille. */
	private function holdPayment(int $payment): string {
		return '\\amap\\SubscriptionPayment::model()->select(\'id\')->whereId('.$payment.')->getForUpdate();';
	}

	private function seedMarked(): void {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\structure\StructureLib::keepConnection(fn() => $this->seedMarkedDecor());
		} catch(\Throwable $e) {
			$this->markedFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
		}

		\user\ConnectionLib::setOnline($eUserOnline);

	}

	/**
	 * Le second brouillon et son échéance, retrouvés ou créés hors de toute transaction : le processus
	 * à part ne verrouille qu'une ligne validée. Un brouillon à lui, et non celui des courses, que
	 * d'autres classes signent et dont elles comptent les échéances.
	 */
	private function seedMarkedDecor(): void {

		$eStructureAmap = $this->getStructure($this->raceAmap);

		\structure\StructureLib::connectDatabase($eStructureAmap, migrate: FALSE);

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_RACE, ['id'])['id']);

		$eContract = ContractLib::getById($this->raceContract, Contract::getSelection());

		$eCustomer = \selling\Customer::model()
			->select('id')
			->whereStructure($eStructureAmap)
			->whereFirstName(self::FIRST_NAME_MARKED)
			->whereLastName('zzTest G2')
			->sort(['id' => SORT_ASC])
			->get();

		if($eCustomer->empty()) {
			$eCustomer = $this->customer($eStructureAmap, self::FIRST_NAME_MARKED);
		}

		$eSubscription = Subscription::model()
			->select('id')
			->whereContract($eContract)
			->whereCustomer($eCustomer)
			->whereStatus(Subscription::DRAFT)
			->sort(['id' => SORT_ASC])
			->get();

		if($eSubscription->empty()) {

			$kept = DistributionHolderLib::getUpcomingByProducer($this->producer($eContract))
				->find(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate'] <= $eContract['endAt'])
				->getIds();

			$eSubscription = $this->subscribe(
				$eStructureAmap,
				$eContract,
				$this->post($eContract, $eCustomer, ContractProductLib::getByContract($eContract)->first()['product'], $this->point($eStructureAmap), $kept)
			);

		}

		// Reprises à l'identique à chaque lancement : celles d'un lancement précédent sortent, puis les
		// deux se reposent.
		foreach(SubscriptionPayment::model()->select('id')->whereSubscription($eSubscription)->getCollection() as $eSubscriptionPayment) {
			SubscriptionPaymentLib::delete($eSubscriptionPayment);
		}

		// Sans `build()` : aucune page ne pose une échéance, la pose (`createBySubscription()`) l'écrit
		// de la même façon, et le chèque reçu se marque ici sans le parcours de la note.
		$eSubscriptionPaymentPlain = new SubscriptionPayment([
			'subscription' => $eSubscription,
			'position' => 1,
			'dueAt' => self::DUE_PLAIN,
			'amount' => 1.0,
			'amountCalled' => 1.0
		]);

		$eSubscriptionPaymentMarked = new SubscriptionPayment([
			'subscription' => $eSubscription,
			'position' => 2,
			'dueAt' => self::DUE_MARKED,
			'amount' => 1.0,
			'amountCalled' => 1.0,
			'checkReceivedAt' => \Clock::date()
		]);

		SubscriptionPaymentLib::create($eSubscriptionPaymentPlain);
		SubscriptionPaymentLib::create($eSubscriptionPaymentMarked);

		$this->markedSubscription = $eSubscription['id'];
		$this->plainPayment = $eSubscriptionPaymentPlain['id'];
		$this->markedPayment = $eSubscriptionPaymentMarked['id'];

	}

}
?>
