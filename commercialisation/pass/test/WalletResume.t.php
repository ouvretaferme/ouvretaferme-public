<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/CronDatabaseFixture.php';

/**
 * La part d'une livraison faite que la cagnotte n'a pas réglée à l'instant d'un crédit, et la passe du matin qui la reprend
 * (`pass/cron/wallet:low`, `PaymentLib::resumeWallet()`).
 *
 * Un débit qui échoue ne retire rien au crédit, déjà validé, n'écrit rien sur la vente, et laisse leur tour aux abonnements
 * suivants (`PassLib::debitWalletCollection()`). Le matin, la passe règle les parts que le solde couvre, d'un abonnement en
 * cours, résilié ou terminé, puis l'e-mail de cagnotte basse se juge sur le solde qu'elle laisse.
 *
 * Chaque geste se joue sans transaction autour de lui, comme en production (`CronDatabaseFixture`), et la passe n'agit que
 * sur la structure du décor (`runOpen()`). Un crédit dont le débit n'a pas eu lieu s'écrit par `creditOnly()`.
 *
 * Lancement : dev/test package=pass file=WalletResume
 */
class WalletResumeTest extends WalletFixtureTest {

	use \structure\PageReplayFixture;

	// La passe du lendemain
	const MORNING = '2026-12-06 08:00:00';

	private CronDatabaseFixture $database;

	public function setUp(): void {

		$this->database = CronDatabaseFixture::install();

		parent::setUp();

		$this->setClock(self::TODAY);

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			CronDatabaseFixture::uninstall();
		}

	}

	/**
	 * Un interblocage quand la vente de la première part se signe, son règlement et son montant réglé déjà écrits : le crédit
	 * reste entier, la vente revient à son état d'avant, et l'abonnement suivant du même client règle la sienne.
	 */
	public function testCreditKeptWhenADebitFails(): void {

		$ePass = $this->subscribeDone('Premier panier', 1);
		$ePassNext = $this->subscribeDone('Second panier', 1);

		$before = $this->readSale($ePass);
		$signaturesNext = count($this->readSale($ePassNext)['signatures']);

		$this->expectWarning('Wallet parts of pass #'.$ePass['id'].' not settled: ');

		$this->failDebit(CronDatabaseFixture::DEADLOCK, \securing\Signature::model());
		$this->runAlone(fn() => $this->credit(20.0));

		$this->assertEquals('debitWallet', $this->database->failed, 'témoin : un débit a échoué');

		$this->assertEquals([0.0, 20.0, -5.0], $this->readWallet(), 'le crédit est gardé, et une seule part débitée');
		$this->assertEquals(15.0, $this->balance(), 'le solde suit ces deux lignes');

		$this->assertEquals($before, $this->readSale($ePass), 'la première vente n\'a ni règlement, ni montant réglé, ni signature de plus');

		$this->assertEquals(5.0, $this->paid($ePassNext), 'la part de l\'abonnement suivant est réglée');
		$this->assertEquals($signaturesNext + 1, count($this->readSale($ePassNext)['signatures']), 'sa vente est signée');

	}

	/**
	 * Les abonnements du client ne se lisent pas une fois le crédit validé : le crédit reste écrit sans erreur pour qui
	 * crédite, qui créditerait une seconde fois, et la passe du matin règle la part.
	 */
	public function testCreditKeptWhenTheListFails(): void {

		$ePass = $this->subscribeDone('Panier', 1);

		$this->expectWarning('Wallet parts of customer #'.$this->getCustomer()['id'].' not settled: ');

		$this->database->failIn(NULL, match: fn(string $query) => str_contains($query, '`'.Offer::model()->getTable().'`'));
		$this->runAlone(fn() => $this->credit(20.0));

		$this->assertEquals([0.0, [0.0, 20.0]], [$this->paid($ePass), $this->readWallet()], 'le crédit est écrit, la part reste due');

		$this->setClock(self::MORNING);
		$this->runAlone(fn() => PaymentLib::resumeWallet());

		$this->assertEquals([5.0, [0.0, 20.0, -5.0]], [$this->paid($ePass), $this->readWallet()], 'la passe du matin la règle');

	}

	/**
	 * Trois abonnements du même client, en cours, résilié et terminé, dont le solde couvre les parts : la passe les règle tous,
	 * et une seconde n'écrit rien.
	 */
	public function testMorningSettlesActiveCanceledAndClosed(): void {

		$ePassActive = $this->subscribeDone('Panier en cours', 1);
		$ePassClosed = $this->subscribeDone('Panier terminé', 6);

		$ePassCanceled = $this->subscribeWallet($this->createWalletOffer(['name' => 'Panier résilié']));
		$this->runOpen(fn() => $this->cancelDelivered($ePassCanceled, 2));

		$passes = [$ePassActive, $ePassCanceled, $ePassClosed];

		$this->assertEquals(
			[Pass::ACTIVE, Pass::CANCELED, Pass::CLOSED],
			array_map(fn(Pass $ePass) => PassLib::getById($ePass['id'])['status'], $passes),
			'témoin : l\'un est en cours, l\'autre résilié, le dernier terminé'
		);

		$this->creditOnly(50.0);

		$this->assertEquals([[0.0, 0.0, 0.0], 50.0], [array_map($this->paid(...), $passes), $this->balance()], 'témoin : le solde couvre des parts restées dues');

		$this->setClock(self::MORNING);
		$this->runAlone(fn() => PaymentLib::resumeWallet());

		$this->assertEquals([5.0, 10.0, 30.0], array_map($this->paid(...), $passes), 'chacun a réglé les parts de ses livraisons faites');
		$this->assertEquals(5.0, $this->balance());

		// 5 € restent, de quoi régler une part une seconde fois
		$before = [array_map($this->readSale(...), $passes), $this->readWallet()];

		$this->setClock('2026-12-07 08:00:00');
		$this->runAlone(fn() => PaymentLib::resumeWallet());

		$this->assertEquals($before, [array_map($this->readSale(...), $passes), $this->readWallet()], 'une seconde passe n\'écrit ni règlement, ni signature, ni ligne de cagnotte');

	}

	/** Une structure dont le seul abonnement est terminé : la passe la lit encore. */
	public function testMorningSettlesOnlyClosed(): void {
		$this->assertSettledAlone($this->subscribeDone('Panier terminé', 6), Pass::CLOSED, 30.0);
	}

	/** Et celle dont le seul abonnement est résilié. */
	public function testMorningSettlesOnlyCanceled(): void {

		$ePass = $this->subscribeWallet($this->createWalletOffer(['name' => 'Panier résilié']));
		$this->runOpen(fn() => $this->cancelDelivered($ePass, 2));

		$this->assertSettledAlone($ePass, Pass::CANCELED, 10.0);

	}

	/** Un solde plus petit qu'une part : la passe la laisse due, sans la régler en partie. */
	public function testShortBalanceMovesNothing(): void {

		$ePass = $this->subscribeDone('Panier', 2);
		$this->creditOnly(4.0);

		$before = [$this->readSale($ePass), $this->readWallet(), $this->balance()];

		$this->assertEquals([$ePass['id']], $this->getWalletDue([$ePass]), 'témoin : la passe prend cet abonnement');

		$this->setClock(self::MORNING);
		$this->runAlone(fn() => PaymentLib::resumeWallet());

		$this->assertEquals($before, [$this->readSale($ePass), $this->readWallet(), $this->balance()], 'ni règlement, ni signature, ni ligne de cagnotte');

	}

	/**
	 * La passe ne prend que les abonnements de la structure réglés par la cagnotte dont une part reste due :
	 * `PassLib::debitWallet()` verrouillerait pour rien la fiche des autres clients.
	 */
	public function testOnlyDuePassesAreTaken(): void {

		$ePassSettled = $this->subscribeDone('Panier à jour', 1);
		$this->credit(5.0);

		$ePassNeverPaid = $this->subscribeDone('Panier perdu', 1);
		// Par le Lib : la route et l'API refusent la marque à un tel abonnement
		$this->runOpen(fn() => \payment\PaymentTransactionLib::updateNeverPaid($this->getSale($ePassNeverPaid)));

		$ePassPlanned = $this->subscribeDone('Panier à livrer', 0);
		$ePassDue = $this->subscribeDone('Panier dû', 1);

		$ePassOnce = $this->runOpen(fn() => $this->subscribe($this->createOffer(['name' => 'Panier réglé en une fois', 'type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL]));
		$this->assertTrue($this->done($ePassOnce, 1), 'décor : une livraison faite hors cagnotte');

		$this->assertEquals([5.0, 0.0], [$this->paid($ePassSettled), $this->balance()], 'témoin : le premier a réglé sa part');

		$passes = [$ePassSettled, $ePassNeverPaid, $ePassPlanned, $ePassDue, $ePassOnce];

		$this->assertEquals([$ePassDue['id']], $this->getWalletDue($passes), 'ni l\'abonnement à jour, ni celui marqué « Ne sera pas payé », ni celui à livrer, ni celui réglé en une fois');
		$this->assertEquals([], $this->getWalletDue($passes, \structure\StructureLib::getById(\structure\FixtureLib::F2)), 'la passe d\'une autre structure n\'en prend aucun');

	}

	/**
	 * La passe prend une part due dans chaque état d'une vente qui se débite : sans règlement, réglée en partie, ou dont la
	 * part a été rendue par « Remettre à livrer » avant que la livraison soit refaite sur une cagnotte vide.
	 */
	public function testEachStateOfADebitableSaleIsTaken(): void {

		$ePassRefunded = $this->subscribeDone('Panier remis à livrer', 1);
		$this->credit(5.0);
		$this->assertTrue($this->undo($ePassRefunded, 1), 'décor : la part est rendue');

		// La part rendue règle la première livraison, la seconde trouve la cagnotte vide
		$ePassPartial = $this->subscribeDone('Panier réglé en partie', 2);

		$this->assertTrue($this->done($ePassRefunded, 1), 'décor : livraison refaite');

		$ePassUnpaid = $this->subscribeDone('Panier sans règlement', 1);

		$passes = [$ePassRefunded, $ePassPartial, $ePassUnpaid];

		$this->assertEquals([0.0, 5.0, 0.0], array_map($this->paid(...), $passes), 'témoin : chacun doit une part');
		$this->assertEquals(
			[\selling\Sale::NOT_PAID, \selling\Sale::PARTIAL_PAID, NULL],
			array_map(fn(Pass $ePass) => $this->getSale($ePass)['paymentStatus'], $passes),
			'témoin : les trois états d\'une vente qui se débite'
		);

		$this->assertEquals(array_map(fn(Pass $ePass) => $ePass['id'], $passes), $this->getWalletDue($passes), 'la passe les prend tous les trois');

	}

	/**
	 * La passe entière, par sa page. Le débit du premier abonnement échoue sur un verrou attendu trop longtemps, qui laisse sa
	 * transaction ouverte et son règlement écrit : les parts du résilié, après lui, se règlent quand même, et l'e-mail part. Le
	 * solde couvrait les prochaines livraisons du premier avant la passe, il ne les couvre plus après : l'e-mail se juge donc
	 * sur ce qu'elle laisse. Le lendemain, la première part se règle.
	 */
	public function testMorningPassGoesOnAfterAFailure(): void {

		$ePass = $this->subscribeDone('Panier en cours', 1);

		$ePassCanceled = $this->subscribeWallet($this->createWalletOffer(['name' => 'Panier résilié']));
		$this->runOpen(fn() => $this->cancelDelivered($ePassCanceled, 4));

		$this->creditOnly(30.0);

		$this->assertEquals([0.0, 0.0, NULL], [$this->paid($ePass), $this->paid($ePassCanceled), $this->getEmailedAt($ePass)], 'témoin : rien n\'est réglé, aucun e-mail n\'est parti');
		$this->assertEquals(0.0, $this->getMissing($ePass), 'témoin : avant la passe, 30 € couvrent la part due et les deux prochaines livraisons');

		// La table des e-mails se lit à partir du dernier : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->setClock(self::MORNING);
		$this->expectWarning('Wallet parts of pass #'.$ePass['id'].' not settled: ');
		$this->expectWarning('Wallet parts of pass #'.$ePass['id'].' left a transaction open');

		$this->failDebit(CronDatabaseFixture::LOCK_WAIT, \selling\Sale::model(), 'UPDATE ');
		$this->runMorning();

		$this->assertEquals('debitWallet', $this->database->failed, 'témoin : un débit a échoué');
		$this->assertEquals([0.0, 20.0, 10.0], [$this->paid($ePass), $this->paid($ePassCanceled), $this->balance()], 'la part en échec reste due, les quatre du résilié sont réglées');
		$this->assertEquals(5.0, $this->getMissing($ePass), 'il manque 5 € au premier, sa part due comprise');
		$this->assertEquals([self::MORNING, 1], [$this->getEmailedAt($ePass), $this->countEmails($eEmailLast)], 'l\'e-mail de cagnotte basse part, sur le solde d\'après la reprise');

		$this->setClock('2026-12-07 08:00:00');
		$this->runMorning();

		$this->assertEquals([5.0, 20.0, 5.0], [$this->paid($ePass), $this->paid($ePassCanceled), $this->balance()], 'le lendemain, la part se règle');
		$this->assertEquals(1, $this->countEmails($eEmailLast), 'et l\'e-mail ne repart pas');

	}

	/** Un abonnement réglé par la cagnotte dont les `$done` premières livraisons sont faites. */
	private function subscribeDone(string $name, int $done): Pass {

		$ePass = $this->subscribeWallet($this->createWalletOffer(['name' => $name]));

		for($position = 1; $position <= $done; $position++) {
			$this->assertTrue($this->done($ePass, $position), 'décor : livraison faite');
		}

		return $ePass;

	}

	/** `$ePass` est le seul abonnement de la structure, dans l'état `$status`, et la passe du matin règle les `$due` € de ses parts. */
	private function assertSettledAlone(Pass $ePass, string $status, float $due): void {

		$this->assertEquals([$status], Pass::model()->whereStructure($this->eStructure)->getColumn('status'), 'décor : le seul abonnement de la structure');

		$this->creditOnly(50.0);

		$this->assertEquals(0.0, $this->paid($ePass), 'témoin : ses parts restent dues');

		$this->setClock(self::MORNING);
		$this->runAlone(fn() => PaymentLib::resumeWallet());

		$this->assertEquals([$due, 50.0 - $due], [$this->paid($ePass), $this->balance()], 'la passe les règle');

	}

	/** Un crédit validé sans le débit qui le suit, comme si le processus s'arrêtait entre les deux : l'abonnement n'est pas prévenu. */
	private function creditOnly(float $amount): void {

		$observers = \Package::getObservers();

		$observersCredit = $observers;
		$observersCredit['lib']['payment']['walletCreated'] = array_values(array_diff($observers['lib']['payment']['walletCreated'], ['pass']));

		\Package::setObservers($observersCredit);

		try {
			$this->credit($amount);
		} finally {
			\Package::setObservers($observers);
		}

	}

	/** Le prochain débit d'une part échoue sur la première requête qui commence par `$start` et touche la table de `$mModule`. */
	private function failDebit(int $code, \ModuleModel $mModule, string $start = ''): void {

		$this->database->failIn('debitWallet', $code, match: fn(string $query) => (
			str_starts_with($query, $start) and
			str_contains($query, '`'.$mModule->getTable().'`')
		));

	}

	/** Un geste joué sans transaction autour de lui, sur la structure du décor. */
	private function runAlone(\Closure $gesture): void {
		$this->assertTrue($this->runOpen(fn() => $this->database->run($gesture)), 'le geste ferme toutes ses transactions');
	}

	/**
	 * La passe du matin par sa page, comme la crontab la joue : personne de connecté, aucune structure ouverte, et les seuls
	 * packages de la base commune. L'e-mail s'enregistre sans sortir de la machine.
	 */
	private function runMorning(): void {

		$packages = \Database::getPackages();

		\Database::setPackages(array_diff_key($packages, array_flip(\structure\StructureSetting::getPackages())));
		\ModuleModel::resetDatabases();

		try {

			$this->runListened($this->getCustomer()['email'], fn() => $this->runAlone(function(): void {

				$thrown = $this->replayPage('pass/cron/wallet', 'low', 'GET', new \user\User(), []);

				$this->assertTrue($thrown instanceof \structure\ReplayWithoutActionException, 'la passe va au bout : '.$thrown->getMessage());

			}));

		} finally {
			\Database::setPackages($packages);
			\ModuleModel::resetDatabases();
		}

	}

	/** Les abonnements que la passe du matin prend, parmi `$passes`, sur la structure du décor ou sur `$eStructure`. */
	private function getWalletDue(array $passes, \structure\Structure $eStructure = new \structure\Structure()): array {

		$due = PaymentLib::getWalletDue($eStructure->empty() ? $this->eStructure : $eStructure)->getIds();

		return array_values(array_filter(array_map(fn(Pass $ePass) => $ePass['id'], $passes), fn($id) => in_array($id, $due, TRUE)));

	}

	/** Ce qui manque à la cagnotte pour les parts dues et les deux prochaines livraisons, comme l'e-mail le calcule. */
	private function getMissing(Pass $ePass): float {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());

		PaymentLib::fillWalletLow($ePass);

		return $ePass['walletMissing'];

	}

	private function getEmailedAt(Pass $ePass): ?string {
		return Pass::model()->select('walletEmailedAt')->whereId($ePass)->get()['walletEmailedAt'];
	}

	private function countEmails(\mail\Email $eEmailLast): int {

		return \mail\Email::model()
			->whereId('>', $eEmailLast['id'])
			->whereTo($this->getCustomer()['email'])
			->count();

	}

	/** Les montants de la cagnotte du client, ligne à ligne, dans l'ordre où elles sont écrites : la première, à 0, l'ouvre à la souscription. */
	private function readWallet(): array {

		return \payment\Wallet::model()
			->select(['id', 'amount'])
			->whereCustomer($this->getCustomer())
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('amount');

	}

	/** Tout ce qu'un débit écrit sur la vente de la souscription : ce qu'elle porte, ses règlements et ses signatures. */
	private function readSale(Pass $ePass): array {

		return $this->getSale($ePass)->extracts(['paymentAmount', 'paymentStatus', 'paidAt', 'secured']) + [
			'payments' => \payment\Payment::model()
				->whereSale($ePass['sale'])
				->sort(['id' => SORT_ASC])
				->getColumn('id'),
			'signatures' => \securing\Signature::model()
				->whereSource(\securing\Signature::SALE)
				->whereReference($ePass['sale']['id'])
				->sort(['id' => SORT_ASC])
				->getColumn('id'),
		];

	}

}
?>
