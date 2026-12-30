<?php
namespace amap;

/**
 * La pose d'une absence et son annulation (`SubscriptionDistributionLib::absent()`, `keep()`)
 * attendent le verrou de la date que la ligne sert et celui de sa date d'accueil, sous lequel
 * `SaleLib::createByDistribution()` crée les ventes d'une date et marque les lignes qu'elle sert.
 * Sans lui, une absence posée pendant la création ne trouvait aucune ligne de vente à reprendre, et
 * la vente naissait avec le panier absent.
 *
 * Chaque cas est une course (`assertWaitsForTheLock()`) : un processus à part tient le verrou d'une
 * des deux dates pendant que le geste s'exécute. Il joue sur un décor à lui (`seedAbsence()`), semé
 * hors de la transaction de la méthode pour que ce processus le voie : trois dates, un adhérent qui
 * les retient toutes, et un second dont la première est déjà une absence reportée sur la deuxième.
 * Les gestes du test se défont avec la transaction de la méthode.
 *
 * Le report d'une livraison par son producteur (`DistributionHolderLib::postponeDelivery()`)
 * attend de même le verrou de sa date d'accueil, et l'annulation de cette date d'accueil, par le
 * bureau ou par le producteur, celui de la date où part le panier qu'elle reçoit.
 *
 * Lancement : dev/test package=amap file=SubscriptionDistributionLock
 */
class SubscriptionDistributionLockTest extends SubscriptionFixtureTest {

	const NAME_AMAP_ABSENCE = 'zzTest AMAP des absences et reports';
	const NAME_PRODUCER_ABSENCE = 'zzTest Ferme des absences et reports';
	const EMAIL_ABSENCE = 'zztest.absences-reports@example.org';

	private int $absenceAmap;
	private int $absenceProducer;
	private int $absenceDistribution;
	private int $absenceDistributionHost;
	private int $absenceDistributionNext;
	private int $absenceLineKept;
	private int $absenceLineAbsent;
	private ?string $absenceFailure = NULL;

	private array $devSendOnly = [];

	public function init(): void {

		parent::init();

		$this->seedAbsence();

	}

	public function setUp(): void {

		parent::setUp();

		// Aucun courriel réel : le report d'une livraison prévient les adhérents après sa transaction.
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testAnAbsenceWaitsForTheDateItLeaves(): void {

		$this->assertAbsentWaitsFor(fn() => $this->absenceDistribution, 'la pose d\'une absence n\'attend pas la date qu\'elle quitte');

	}

	public function testAnAbsenceWaitsForItsHostDate(): void {

		$this->assertAbsentWaitsFor(fn() => $this->absenceDistributionHost, 'la pose d\'une absence n\'attend pas sa date d\'accueil');

	}

	public function testAnAbsenceCancelWaitsForTheDateItReturnsTo(): void {

		$this->assertKeepWaitsFor(fn() => $this->absenceDistribution, 'l\'annulation d\'une absence n\'attend pas la date qu\'elle retrouve');

	}

	public function testAnAbsenceCancelWaitsForItsHostDate(): void {

		$this->assertKeepWaitsFor(fn() => $this->absenceDistributionHost, 'l\'annulation d\'une absence n\'attend pas la date d\'accueil qu\'elle quitte');

	}

	/**
	 * Le report d'une livraison par son producteur (`DistributionHolderLib::postponeDelivery()`)
	 * attend le verrou de sa date d'accueil, dont il relit ensuite les ventes.
	 */
	public function testADeliveryPostponementWaitsForItsHostDate(): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$e = $this->holderOnFirstDate();

		$this->assertTrue($e['cDistributionHost']->offsetExists($this->absenceDistributionHost), 'témoin : la seconde date n\'accueille pas le report, le cas ne prouverait rien');

		$fw = new \FailWatch();

		$this->assertWaitsForTheLock(
			$this->holding($this->absenceDistributionHost),
			fn() => $this->inAmap(fn() => DistributionHolderLib::postponeDelivery($e, ['postponedTo' => (string)$this->absenceDistributionHost], 'producer')),
			'le report d\'une livraison n\'attend pas sa date d\'accueil'
		);

		$this->assertTrue($fw->ok(), 'témoin : le report est refusé : '.json_encode($fw->get()));

	}

	/**
	 * La page a lu le report sur une autre date que celle qu'il porte maintenant, comme après
	 * l'annulation de sa date d'accueil : l'annulation de l'absence se refuse sans rien écrire, ses
	 * ventes n'étant pas sous le verrou qu'elle a pris.
	 */
	public function testAnAbsenceCancelReadOnAnotherHostIsRefused(): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$e = $this->lineById($this->absenceLineAbsent);

		$this->assertEquals(SubscriptionDistribution::ABSENT, $e['status'], 'témoin : la ligne du décor n\'est pas une absence, le cas ne prouverait rien');

		$e['postponedTo'] = $e['distribution'];

		$fw = new \FailWatch();

		try {
			$this->inAmap(fn() => SubscriptionDistributionLib::keep($e));
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('SubscriptionDistribution::keep.moved'), 'l\'annulation d\'une absence lue sur une autre date d\'accueil passe');
		$this->assertEquals(SubscriptionDistribution::ABSENT, $this->lineById($this->absenceLineAbsent)['status'], 'l\'annulation refusée a écrit la ligne');

	}

	/**
	 * Le bureau annule la date d'accueil du report : le panier reporté part à la troisième date, dont
	 * l'annulation attend le verrou avant de relire les ventes qui le reçoivent.
	 */
	public function testABureauCancelWaitsForTheDateItsHostedBasketLeavesFor(): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$this->assertHostedBasketLeavesForTheNextDate();

		$fw = new \FailWatch();

		$this->assertWaitsForTheLock(
			$this->holding($this->absenceDistributionNext),
			fn() => $this->inAmap(function() {

				$c = DistributionLib::getByIds([$this->absenceDistributionHost]);

				DistributionLib::prepareCancelCollection($c);
				DistributionLib::cancelCollection($c);

			}),
			'l\'annulation d\'une date par le bureau n\'attend pas la date où part le panier qu\'elle reçoit'
		);

		$this->assertTrue($fw->ok(), 'témoin : l\'annulation est refusée : '.json_encode($fw->get()));

	}

	/**
	 * Le producteur annule sa livraison sur la date d'accueil du report : même attente, par la même
	 * déduction (`DistributionLib::deductCollection()`).
	 */
	public function testADeliveryCancelWaitsForTheDateItsHostedBasketLeavesFor(): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$this->assertHostedBasketLeavesForTheNextDate();

		$e = $this->inAmap(function() {

			$e = DistributionHolder::model()
				->select(DistributionHolder::getSelection())
				->whereProducer($this->absenceProducer)
				->whereDistribution($this->absenceDistributionHost)
				->get();

			DistributionHolderLib::fillCancel($e);

			return $e;

		});

		$fw = new \FailWatch();

		$this->assertWaitsForTheLock(
			$this->holding($this->absenceDistributionNext),
			fn() => $this->inAmap(fn() => DistributionHolderLib::cancelDelivery($e, ['message' => ''])),
			'l\'annulation d\'une livraison n\'attend pas la date où part le panier qu\'elle reçoit'
		);

		$this->assertTrue($fw->ok(), 'témoin : l\'annulation est refusée : '.json_encode($fw->get()));

	}

	/**
	 * Les dates verrouillées avant la transaction ne sont plus celles où partent les paniers reçus,
	 * comme quand une autre date est annulée entre les deux lectures : la déduction se refuse avant
	 * toute écriture, la date où part maintenant le panier n'étant pas sous le verrou du geste.
	 */
	public function testACancelWhoseHostedBasketMovedIsRefused(): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$this->assertHostedBasketLeavesForTheNextDate();

		$fw = new \FailWatch();

		$cSubscriptionDistributionMoved = $this->inAmap(function() {

			$c = DistributionLib::getByIds([$this->absenceDistributionHost]);

			return DistributionLib::deductCollection($c, new Producer(), $c->first(), new \Collection(), fn() => TRUE);

		});

		$this->assertTrue($cSubscriptionDistributionMoved === NULL, 'la déduction écrit vers une date qu\'elle n\'a pas verrouillée');
		$this->assertTrue($fw->has('Distribution::cancel.hostChanged'), 'la déduction se refuse sans le dire');

	}

	/** Le témoin des annulations de la date d'accueil : le panier reporté y part à la troisième date. */
	private function assertHostedBasketLeavesForTheNextDate(): void {

		$cDistributionNext = $this->inAmap(fn() => SubscriptionDistributionLib::getDistributionsNext(SubscriptionDistributionLib::getHostedNext(DistributionLib::getByIds([$this->absenceDistributionHost]))));

		$this->assertEquals([$this->absenceDistributionNext], $cDistributionNext->getIds(), 'témoin : le panier reporté ne part pas à la troisième date, le cas ne prouverait rien');

	}

	private function assertAbsentWaitsFor(\Closure $distribution, string $message): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$e = $this->lineById($this->absenceLineKept);

		$this->assertEquals(SubscriptionDistribution::KEPT, $e['status'], 'témoin : la ligne du décor n\'est pas retenue, le cas ne prouverait rien');

		$fw = new \FailWatch();

		$this->assertWaitsForTheLock(
			$this->holding($distribution()),
			fn() => $this->inAmap(fn() => SubscriptionDistributionLib::absent($e, ['postponedTo' => (string)$this->absenceDistributionHost])),
			$message
		);

		$this->assertTrue($fw->ok(), 'témoin : la pose est refusée : '.json_encode($fw->get()));

	}

	private function assertKeepWaitsFor(\Closure $distribution, string $message): void {

		if($this->assertAbsence() === FALSE) {
			return;
		}

		$e = $this->lineById($this->absenceLineAbsent);

		$this->assertEquals(SubscriptionDistribution::ABSENT, $e['status'], 'témoin : la ligne du décor n\'est pas une absence, le cas ne prouverait rien');

		$fw = new \FailWatch();

		$this->assertWaitsForTheLock(
			$this->holding($distribution()),
			fn() => $this->inAmap(fn() => SubscriptionDistributionLib::keep($e)),
			$message
		);

		$this->assertTrue($fw->ok(), 'témoin : l\'annulation est refusée : '.json_encode($fw->get()));

	}

	private function holding(int $distribution): string {
		return '\\amap\\Distribution::model()->select(\'id\')->whereId('.$distribution.')->getForUpdate();';
	}

	private function assertAbsence(): bool {

		if($this->absenceFailure !== NULL) {
			$this->assertFail('semis des absences refusé : '.$this->absenceFailure);
			return FALSE;
		}

		$this->connect(\user\UserLib::getByEmail(self::EMAIL_ABSENCE, ['id'])['id']);

		return TRUE;

	}

	private function inAmap(\Closure $closure): mixed {
		return $this->inStructure(\structure\StructureLib::getById($this->absenceAmap), $closure);
	}

	/** La livraison du producteur du décor sur la première date, préparée comme le panneau du report. */
	private function holderOnFirstDate(): DistributionHolder {

		return $this->inAmap(function() {

			$e = DistributionHolder::model()
				->select(DistributionHolder::getSelection())
				->whereProducer($this->absenceProducer)
				->whereDistribution($this->absenceDistribution)
				->get();

			DistributionHolderLib::fillPostpone($e, $this->absenceDistributionHost, Contract::PRODUCER);

			return $e;

		});

	}

	/** La ligne d'engagement relue entière, comme la page la lit. */
	private function lineById(int $id): SubscriptionDistribution {
		return $this->inAmap(fn() => SubscriptionDistributionLib::getById($id));
	}

	/**
	 * Une AMAP à elle, un producteur, trois dates et deux adhérents engagés sur toutes, validés hors
	 * de la transaction de chaque méthode pour que le processus à part les voie. Le second a posé une
	 * absence sur la première date, reportée sur la deuxième, par le geste lui-même. Semé une fois,
	 * repris aux lancements suivants tant qu'il reste trois dates à venir.
	 */
	private function seedAbsence(): void {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\structure\StructureLib::keepConnection(fn() => $this->seedAbsenceDecor());
		} catch(\Throwable $e) {
			$this->absenceFailure = $e->getMessage().' ('.$e->getFile().':'.$e->getLine().')';
		}

		$this->forgetSeed();

		\user\ConnectionLib::setOnline($eUserOnline);

	}

	private function seedAbsenceDecor(): void {

		$eUser = $this->seedUser(self::EMAIL_ABSENCE, 'Absences');

		$eStructureAmap = $this->seedStructure(\structure\Structure::AMAP, self::NAME_AMAP_ABSENCE, $eUser);
		$eStructureProducer = $this->seedStructure(\structure\Structure::PRODUCER, self::NAME_PRODUCER_ABSENCE, $eUser);

		$this->seedLegal($eStructureProducer);

		\structure\StructureLib::connectDatabase($eStructureAmap, migrate: FALSE);

		$this->connect($eUser['id']);

		$this->configure($eStructureAmap);

		$eShop = $this->shop($eStructureAmap);
		$ePoint = $this->point($eStructureAmap);

		$this->catalog($eStructureAmap, $eShop, $eStructureProducer);

		$eProducer = Producer::model()
			->select(Producer::getSelection())
			->whereAmap($eStructureAmap)
			->whereProducer($eStructureProducer)
			->get();

		if($eProducer->empty()) {

			$eProducer = new Producer([
				'amap' => $eStructureAmap,
				'producer' => $eStructureProducer,
				'user' => $eUser
			]);

			$this->createProducer($eProducer, $eUser);

			$eProducer = Producer::model()
				->select(Producer::getSelection())
				->whereId($eProducer['id'])
				->get();

		}

		// Trois jeudis à venir, que `deliveryDate >= CURRENT_DATE` compte : le décor en repose, avec un
		// contrat et ses deux adhérents, quand il ne lui en reste plus trois.
		if(DistributionHolderLib::getUpcomingByProducer($eProducer)->count() < 3) {

			$periodStart = new \DateTimeImmutable(\Clock::date())->modify('+30 days')->format('Y-m-d');
			$periodEnd = new \DateTimeImmutable($periodStart)->modify('+1 year -1 day')->format('Y-m-d');

			$thursdays = $this->thursdaysBetween($periodStart, $periodEnd);

			$fw = new \FailWatch();

			$cDate = $this->prepare($eStructureAmap, $eShop, $periodStart, $periodEnd, [$thursdays[0], $thursdays[1], $thursdays[count($thursdays) - 1]]);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('dates refusées : '.json_encode($fw->get())));

			$cDistribution = DistributionLib::createCollection($eStructureAmap, $cDate);

			DistributionHolderLib::synchronizeByProducer($eProducer, $cDistribution, $cDistribution);

			$cDistribution = DistributionHolderLib::getUpcomingByProducer($eProducer);

			$eContract = $this->contract(
				$eProducer,
				$cDistribution->first()['shopDate']['deliveryDate'],
				$cDistribution->last()['shopDate']['deliveryDate']
			);

			$eProduct = $this->product(3.5, $eStructureProducer);

			$eCatalog = $this->ownCatalog($eShop, $eStructureProducer);

			$this->offer($eCatalog, $eProduct, $eStructureProducer);
			$this->line($eContract, $eProduct, $eCatalog);
			$this->open($eContract);

			$eContract = ContractLib::getByProducerAndId($eProducer, $eContract['id']);

			$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Retenue'), $eProduct, $ePoint, $cDistribution);
			$eSubscriptionAbsent = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Absente'), $eProduct, $ePoint, $cDistribution);

			$eSubscriptionDistribution = SubscriptionDistribution::model()
				->select(SubscriptionDistribution::getSelection())
				->whereSubscription($eSubscriptionAbsent)
				->whereDistribution($cDistribution->first())
				->get();

			SubscriptionDistributionLib::absent($eSubscriptionDistribution, ['postponedTo' => (string)$this->nth($cDistribution, 1)['id']]);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('absence refusée : '.json_encode($fw->get())));

		}

		$cDistribution = DistributionHolderLib::getUpcomingByProducer($eProducer);

		$cSubscriptionDistribution = SubscriptionDistribution::model()
			->select(['id', 'status'])
			->whereDistribution($cDistribution->first())
			->whereSubscription('IN', new SubscriptionModel()->select('id')->whereContract('IN', new ContractModel()->select('id')->whereProducer($eProducer)->getSql())->getSql())
			->sort(['id' => SORT_ASC])
			->getCollection();

		$eSubscriptionDistributionKept = $cSubscriptionDistribution->find(fn(SubscriptionDistribution $e) => $e['status'] === SubscriptionDistribution::KEPT)->first();
		$eSubscriptionDistributionAbsent = $cSubscriptionDistribution->find(fn(SubscriptionDistribution $e) => $e['status'] === SubscriptionDistribution::ABSENT)->first();

		if($eSubscriptionDistributionKept === NULL or $eSubscriptionDistributionAbsent === NULL) {
			throw new \Exception('le décor ne porte pas une ligne retenue et une absence sur sa première date');
		}

		$this->absenceAmap = $eStructureAmap['id'];
		$this->absenceProducer = $eProducer['id'];
		$this->absenceDistribution = $cDistribution->first()['id'];
		$this->absenceDistributionHost = $this->nth($cDistribution, 1)['id'];
		$this->absenceDistributionNext = $cDistribution->last()['id'];
		$this->absenceLineKept = $eSubscriptionDistributionKept['id'];
		$this->absenceLineAbsent = $eSubscriptionDistributionAbsent['id'];

	}

}
?>
