<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * Les abonnements que lisent la reprise des débits (`PaymentLib::resumeCards()`) et la passe de nuit des cartes
 * (`PassLib::forgetCards()`). Un débit en cours ou illisible a son issue quel que soit l'état de son abonnement, résilié ou
 * terminé compris, et chaque reprise ne prend que les siens. Une liste de structures borne la passe de nuit.
 *
 * Les e-mails s'enregistrent sans partir, l'instance étant coupée le temps de la méthode.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=CardResumed
 */
class CardResumedTest extends PassFixtureTest {

	private \ReflectionProperty $cutOff;
	private bool $cutOffBefore;
	private array $devSendOnlyBefore;

	public function setUp(): void {

		$this->cutOff = new \ReflectionProperty(\main\MainSetting::class, 'cutOff');
		$this->cutOffBefore = $this->cutOff->getValue();
		$this->devSendOnlyBefore = \mail\MailSetting::$devSendOnly;

		$this->cutOff->setValue(NULL, TRUE);
		\mail\MailSetting::$devSendOnly = [];

		parent::setUp();

		CardProviderFixture::install();

	}

	public function tearDown(): void {

		try {
			CardProviderFixture::uninstall();
			parent::tearDown();
		} finally {
			$this->cutOff->setValue(NULL, $this->cutOffBefore);
			\mail\MailSetting::$devSendOnly = $this->devSendOnlyBefore;
		}

	}

	public function testProcessing(): void {
		$this->assertResumed(Payment::PROCESSING, PassCardLib::WAITING, Payment::UNKNOWN);
	}

	public function testUnknown(): void {
		$this->assertResumed(Payment::UNKNOWN, PassCardLib::UNKNOWN, Payment::PROCESSING);
	}

	public function testForgetBounded(): void {

		$ePass = $this->subscribeWithCard()[0];

		PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection()));

		$card = 'seti_carte'.$ePass['id'];

		// La liste est vide hors de `runOpen()`
		PassLib::forgetCards();
		$this->assertEquals([[], $card], [CardProviderFixture::$forgets, $this->readCard($ePass)], 'hors de la liste, la carte retirée reste');

		$this->runOpen(fn() => PassLib::forgetCards());
		$this->assertEquals([[$card], NULL], [CardProviderFixture::$forgets, $this->readCard($ePass)], 'témoin : dans la liste, elle s\'oublie chez le prestataire et ici');

	}

	/**
	 * Un débit resté à l'état `$card`, que laisse l'issue `$outcome`, se conclut à sa reprise pour chaque état de
	 * l'abonnement. Le résilié passe le premier et l'abonnement en cours le dernier : aucun ne doit à un autre que sa
	 * structure soit lue.
	 */
	private function assertResumed(string $card, string $outcome, string $cardOther): void {

		foreach([Pass::CANCELED, Pass::CLOSED, Pass::ACTIVE] as $status) {

			[$ePass, $dueAt] = $this->subscribeWithCard();

			CardProviderFixture::$outcome = $outcome;

			$this->setClock($dueAt.' 07:00:00');
			$this->runOpen(fn() => PaymentLib::debitCards());

			$this->assertEquals([$card, 0.0], $this->readDebit($ePass), $status.', décor : le débit attend son issue');

			// Écrit sans build() : seul compte l'état que lit la passe
			Pass::model()->update($ePass, ['status' => $status]);

			CardProviderFixture::$outcome = PassCardLib::PAID;

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 05:05:00');

			$this->runResume($cardOther);
			$this->assertEquals([$card, 0.0], $this->readDebit($ePass), $status.' : l\'autre reprise ne le prend pas');

			$this->runResume($card);

			// Le résilié ne doit plus rien : son débit se conclut sans rien prendre
			if($status === Pass::CANCELED) {
				$this->assertDiffer($card, $this->readDebit($ePass)[0], $status.' : la reprise le conclut');
			} else {
				$this->assertEquals([Payment::PAID, 10.0], $this->readDebit($ePass), $status.' : la reprise le conclut et règle la vente');
			}

		}

	}

	private function runResume(string $card): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::resumeCards($card)));
	}

	/** @return array{0: ?string, 1: float} L'état du débit de la première échéance, et ce que la vente a reçu */
	private function readDebit(Pass $ePass): array {

		return [
			PaymentLib::getByPass($ePass)->first()['card'],
			PaymentLib::getPaid(\selling\SaleLib::getById($ePass['sale']['id']))
		];

	}

	private function readCard(Pass $ePass): ?string {
		return PassLib::getById($ePass['id'], Pass::getSelection())['cardExternalId'];
	}

	/**
	 * Un abonnement en trois échéances de 10 €, sa carte enregistrée la veille de la première.
	 *
	 * @return array{0: Pass, 1: string} L'abonnement et la date de la première échéance
	 */
	private function subscribeWithCard(): array {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = PaymentLib::getByPass($ePass)->first()['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');

		$fw = new \FailWatch();
		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));
		$this->assertTrue($fw->ok(), 'décor : la carte enregistrée : '.json_encode($fw->get()));

		return [$ePass, $dueAt];

	}

}
?>
