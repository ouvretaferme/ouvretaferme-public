<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Une structure fermée ne débite plus la carte de ses abonnés et ne leur réclame plus d'échéance :
 * - ni débit du matin, ni e-mail du jour de l'échéance, ni e-mail de cagnotte basse ;
 * - la passe de nuit retire la carte d'un abonnement dont une échéance reste à régler, ici et chez le prestataire ;
 * - un débit parti avant la fermeture garde son issue tant que le prestataire est relié : abouti, il règle la vente et le
 *   client reçoit son montant ; refusé, le client l'apprend et voit avec le producteur, prévenu aussi, sans lien de
 *   paiement ; illisible, le client est prévenu de ne pas régler autrement ; libéré, il ne reçoit rien.
 * Chaque absence a son témoin sur la même structure, ouverte. Une vraie fermeture délie le prestataire
 * (`\payment\StructureObserverLib::closeStructure()`), ce que ces cas ne jouent pas.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=ClosedStructure
 */
class ClosedStructureTest extends WalletFixtureTest {

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		// Le prestataire de lien, relié à la structure du décor : un refus y crée un lien de paiement
		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();
		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testNoDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');
		$this->setStatus(\structure\Structure::CLOSED);

		$this->assertEquals([0, [], NULL], [$this->debit(), CardProviderFixture::$amounts, $this->getPayment($ePass)['card']], 'structure fermée : aucun débit ne part');

		$this->setStatus(\structure\Structure::ACTIVE);

		$this->assertEquals([1, [10.0], Payment::PAID], [$this->debit(), CardProviderFixture::$amounts, $this->getPayment($ePass)['card']], 'témoin : ouverte, l\'échéance se débite');

	}

	public function testNoDueEmail(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$this->setClock($this->getPayment($ePass)['dueAt'].' 08:00:00');
		$this->setStatus(\structure\Structure::CLOSED);

		$this->assertEquals([], $this->getEmails($ePass, fn() => $this->runOpen(fn() => PaymentLib::emailDue())), 'structure fermée : aucun e-mail d\'échéance');
		$this->assertEquals(NULL, $this->getPayment($ePass)['emailedAt'], 'et l\'échéance n\'en garde pas la date');

		$this->setStatus(\structure\Structure::ACTIVE);

		$this->assertEquals(1, count($this->getEmails($ePass, fn() => $this->runOpen(fn() => PaymentLib::emailDue()))), 'témoin : ouverte, l\'e-mail part');

	}

	public function testNoWalletEmail(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());

		$this->setStatus(\structure\Structure::CLOSED);

		$this->assertEquals([], $this->getEmails($ePass, fn() => $this->runOpen(fn() => PaymentLib::emailWalletLow())), 'structure fermée : aucun e-mail de cagnotte basse');

		$this->setStatus(\structure\Structure::ACTIVE);

		$this->assertEquals(1, count($this->getEmails($ePass, fn() => $this->runOpen(fn() => PaymentLib::emailWalletLow()))), 'témoin : ouverte, l\'e-mail part');

	}

	public function testCardForgotten(): void {

		[$ePass] = $this->subscribeWithCard();

		$read = function() use($ePass): array {

			$this->runOpen(fn() => PassLib::forgetCards());

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

			return [$ePassRead['cardStoppedAt'] !== NULL, $ePassRead['cardExternalId'], CardProviderFixture::$forgets];

		};

		$card = 'seti_carte'.$ePass['id'];

		$this->assertEquals([FALSE, $card, []], $read(), 'témoin : ouverte, la carte qui doit encore débiter reste');

		$this->setStatus(\structure\Structure::CLOSED);

		$this->assertEquals([TRUE, NULL, [$card]], $read(), 'structure fermée : la carte est retirée, ici et chez le prestataire');

	}

	// Un débit parti avant la fermeture aboutit après : la vente reçoit son règlement, et le client le montant débité
	public function testPaidAfterClosing(): void {

		[$ePass, $dueAt] = $this->subscribeDebiting();

		$this->setStatus(\structure\Structure::CLOSED);

		CardProviderFixture::$outcome = PassCardLib::PAID;

		$this->setClock($dueAt.' 09:05:00');

		$texts = $this->getEmails($ePass, fn() => $this->resume());

		$this->assertEquals([Payment::PAID, 10.0], [$this->getPayment($ePass)['card'], $this->paid($ePass)], 'le débit se conclut et règle la vente');
		$this->assertEquals([TRUE], array_map(fn(string $text) => str_contains($text, 'Le débit de '.\util\TextUi::money(10.0).' sur la carte'), $texts), 'le client reçoit le montant débité');

	}

	// Refusé après la fermeture, le client l'apprend et voit avec le producteur, sans lien de paiement ; le producteur est prévenu
	public function testFailedAfterClosing(): void {

		foreach([\structure\Structure::CLOSED => 0, \structure\Structure::ACTIVE => 1] as $status => $links) {

			[$ePass, $dueAt] = $this->subscribeDebiting();

			$this->setStatus($status);

			CardProviderFixture::$outcome = PassCardLib::FAILED;

			$this->setClock($dueAt.' 09:05:00');

			$texts = $this->getEmails($ePass, fn() => $this->runNotified(fn() => $this->resume()));

			$this->assertEquals(Payment::FAILED, $this->getPayment($ePass)['card'], $status.' : le débit se conclut en refus');
			$this->assertEquals([TRUE], array_map(fn(string $text) => str_contains($text, 'Aucune somme n\'a quitté votre compte.'), $texts), $status.' : le client apprend le refus');
			$this->assertEquals([$links === 0], array_map(fn(string $text) => str_contains($text, 'Vous pouvez régler cette échéance directement auprès de '.$this->eStructure['name'].'.'), $texts), $status.' : sans lien, il voit avec le producteur');
			$this->assertEquals(1, $this->countNotifications($ePass), $status.' : le producteur est prévenu');
			$this->assertEquals($links, \payment\Link::model()->whereSale($ePass['sale'])->count(), $status.' : le lien de paiement');

			// La carte retirée, l'échéance suivante de cet abonnement ne se débite pas pendant le cas suivant
			Pass::model()->update($ePass, ['cardExternalId' => NULL]);

			$this->setStatus(\structure\Structure::ACTIVE);

		}

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	// Illisible après la fermeture, la reprise de nuit prévient le client de ne pas régler autrement, comme avant elle
	public function testUnknownAfterClosing(): void {

		foreach([\structure\Structure::CLOSED, \structure\Structure::ACTIVE] as $status) {

			[$ePass, $dueAt] = $this->subscribeDebiting();

			$this->setStatus($status);

			CardProviderFixture::$outcome = PassCardLib::UNKNOWN;

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 06:05:00');

			$this->assertEquals([], $this->getEmails($ePass, fn() => $this->resume()), $status.' : illisible, le débit attend la reprise de nuit');
			$this->assertEquals(Payment::UNKNOWN, $this->getPayment($ePass)['card'], $status.', décor : le débit est illisible');

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 2 days')).' 04:25:00');

			$texts = $this->getEmails($ePass, fn() => $this->resume(Payment::UNKNOWN));

			$this->assertEquals([TRUE], array_map(fn(string $text) => str_contains($text, 'Un débit de votre carte n\'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.'), $texts), $status.' : le client est prévenu');

			// Sorti des débits à reprendre, il n'en envoie pas pendant le cas suivant
			Payment::model()->wherePass($ePass)->update(['card' => Payment::FAILED]);

			$this->setStatus(\structure\Structure::ACTIVE);

		}

	}

	// Un débit encore en cours quand la nuit retire la carte : la reprise le libère, et le client ne reçoit pas « à régler »
	public function testReleasedAfterClosing(): void {

		foreach([\structure\Structure::CLOSED => 0, \structure\Structure::ACTIVE => 1] as $status => $emails) {

			[$ePass, $dueAt] = $this->subscribeDebiting();

			$this->setStatus($status);

			// Ouverte, seul le client retire une carte qui doit encore débiter
			if($status === \structure\Structure::ACTIVE) {
				PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection()));
			}

			CardProviderFixture::$outcome = PassCardLib::PAID;

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 04:25:00');
			$this->runOpen(fn() => PassLib::forgetCards());

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 05:05:00');

			$texts = $this->getEmails($ePass, fn() => $this->resume());

			$this->assertEquals([NULL, 0.0], [$this->getPayment($ePass)['card'], $this->paid($ePass)], $status.' : la part se libère, rien n\'est débité');
			$this->assertEquals($emails, count($texts), $status.' : l\'e-mail de l\'échéance à régler');

			$this->setStatus(\structure\Structure::ACTIVE);

		}

	}

	// Écrit sans `StructureLib::close()`, qui délie aussi les prestataires et prévient les autres packages : seul compte ici
	// l'état que lisent les passes ; la transaction de la méthode le défait
	private function setStatus(string $status): void {

		\structure\Structure::model()->update($this->eStructure, ['status' => $status]);

		$this->assertEquals($status, \structure\StructureLib::getById($this->eStructure['id'])['status'], 'décor : l\'état de la structure');

	}

	// Un abonnement en trois échéances de 10 €, sa carte enregistrée la veille de la 1re, et la date de celle-ci
	private function subscribeWithCard(): array {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass)['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');

		$fw = new \FailWatch();
		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));
		$this->assertTrue($fw->ok(), 'décor : la carte enregistrée : '.json_encode($fw->get()));

		return [$ePass, $dueAt];

	}

	// Le même, le débit de sa 1re échéance parti le matin de son jour et resté en cours
	private function subscribeDebiting(): array {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->assertEquals(Payment::PROCESSING, $this->getPayment($ePass)['card'], 'décor : le débit est en cours');

		return [$ePass, $dueAt];

	}

	private function debit(): int {
		return $this->runOpen(fn() => PaymentLib::debitCards());
	}

	private function resume(string $card = Payment::PROCESSING): void {
		$this->runOpen(fn() => PaymentLib::resumeCards($card));
	}

	// Les notifications ouvertes à la structure, comme une structure qui a l'offre
	private function runNotified(\Closure $run): void {

		$enabled = \notification\NotificationSetting::$enabled;
		$pilotage = \notification\NotificationSetting::$pilotage;

		\notification\NotificationSetting::$enabled = fn() => TRUE;
		\notification\NotificationSetting::$pilotage = fn() => TRUE;

		try {
			$run();
		} finally {
			\notification\NotificationSetting::$enabled = $enabled;
			\notification\NotificationSetting::$pilotage = $pilotage;
		}

	}

	// Les notifications de refus posées pour la 1re échéance (`NotificationLib::cardFailed()`)
	private function countNotifications(Pass $ePass): int {

		return \queue\Task::model()
			->whereReference($this->eStructure['id'])
			->whereAction(\notification\NotificationLib::getAction(NotificationLib::CARD_FAILED))
			->whereElement($this->getPayment($ePass)['id'])
			->count();

	}

	// La 1re échéance de l'abonnement
	private function getPayment(Pass $ePass): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->wherePosition(1)
			->get();

	}

	// Le texte de chaque e-mail que `$run` envoie au client de l'abonnement
	private function getEmails(Pass $ePass, \Closure $run): array {

		$email = $ePass['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$emailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get()['id'] ?? 0;

		$this->runListened($email, $run);

		return \mail\Email::model()
			->select(['id', 'text'])
			->whereId('>', $emailLast)
			->whereTo($email)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\mail\Email $eEmail) => html_entity_decode($eEmail['text'], ENT_QUOTES));

	}

}
?>
