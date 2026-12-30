<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Jusqu'à quand la carte d'un abonnement prend une échéance : à sa date ou le lendemain (`PaymentLib::getCardDebitLimit()`),
 * pour tout abonnement à carte. Plus tard, l'échéance reste à régler, avec son e-mail :
 * - une passe manquée se rattrape le lendemain. Manquée deux matins, l'échéance ne se débite plus, son e-mail part une fois,
 *   et la suivante se débite à sa date une fois la passée réglée ;
 * - un débit libéré le lendemain se retente ce matin-là. Libéré plus tard, il ne se retente pas, et l'e-mail part au matin
 *   suivant ;
 * - un débit resté en cours ou sans réponse se conclut quel que soit son âge, sans second débit ;
 * - une échéance déjà réclamée par e-mail n'est pas prise par une carte enregistrée ensuite, le jour même ;
 * - un client sans adresse n'est ni débité ni prévenu, et l'échéance reste à régler sur la console et sur la fiche. L'e-mail
 *   part au matin qui suit l'adresse saisie ;
 * - la console et la fiche disent l'échéance à régler dès que la carte ne la prend plus, sans aucun jour de débit, y compris
 *   derrière un débit sans réponse, que la suivante n'attend plus.
 *
 * L'offre du décor, 30 € en trois échéances de 10 €, la deuxième deux semaines après la première. Le prestataire de carte est
 * celui des tests (`CardProviderFixture`) : la borne se lit dans `PaymentLib::startCard()`, le premier temps du débit de tout
 * prestataire. L'échéance passée d'un abonnement dont la marque « Ne sera pas payé » est défaite est jugée par
 * `CardNeverPaidTest`.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=CardLate
 */
class CardLateTest extends PassFixtureTest {

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		// Comme `CardDebitTest::setUp()` : sans compte de paiement en ligne, aucun lien ne ferme le débit
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();
		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testMissedMorning(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		[$debited] = $this->runMorning($ePass, self::addDays($dueAt, 1));

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'la passe du jour manquée, le lendemain débite l\'échéance');

	}

	// L'e-mail de 08:00 attend le débit, le jour même comme le lendemain : c'est la passe du surlendemain qui l'envoie
	public function testMissedTwoMornings(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		foreach(['le jour même' => $dueAt, 'le lendemain' => self::addDays($dueAt, 1)] as $case => $date) {
			$this->setClock($date.' 08:00:00');
			$this->assertEquals(0, $this->emailDue($ePass), $case.', l\'e-mail attend le débit');
		}

		[$debited, $texts] = $this->runMorning($ePass, self::addDays($dueAt, 2));

		$this->assertEquals([0, []], [$debited, CardProviderFixture::$amounts], 'le surlendemain, la carte ne prend plus l\'échéance');
		$this->assertEquals([TRUE], $this->findDue($texts, $dueAt), 'son e-mail part à la place, et lui seul');

		$this->assertEquals([0, []], $this->runMorning($ePass, self::addDays($dueAt, 3)), 'le matin suivant, ni débit ni second e-mail');

		$this->payByHand($ePass, 10.0);

		[$debited] = $this->runMorning($ePass, $this->getPayment($ePass, 2)['dueAt']);

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'la 1re réglée, la 2e se débite à sa date');

	}

	public function testReleasedNextDay(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::WAITING, Payment::PROCESSING);
		$this->releaseAt($ePass, self::addDays($dueAt, 1).' 06:05:00');

		[$debited] = $this->runMorning($ePass, self::addDays($dueAt, 1));

		$this->assertEquals([1, [10.0, 10.0]], [$debited, CardProviderFixture::$amounts], 'libéré avant la passe du lendemain, le débit se retente');

	}

	public function testReleasedLate(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::WAITING, Payment::PROCESSING);

		// Après la passe du matin, qui enverrait l'e-mail dès ce jour-là
		$this->releaseAt($ePass, self::addDays($dueAt, 2).' 10:05:00');
		$this->assertOwed([10.0, 10.0, $dueAt], $ePass, 'libéré le surlendemain, l\'échéance est à régler');

		[$debited, $texts] = $this->runMorning($ePass, self::addDays($dueAt, 3));

		$this->assertEquals([0, [10.0]], [$debited, CardProviderFixture::$amounts], 'le débit ne se retente pas');
		$this->assertEquals([TRUE], $this->findDue($texts, $dueAt), 'l\'e-mail de l\'échéance part, et lui seul');

	}

	public function testWaitingResumedLate(): void {
		$this->assertResumedLate(PassCardLib::WAITING, Payment::PROCESSING);
	}

	public function testUnknownResumedLate(): void {
		$this->assertResumedLate(PassCardLib::UNKNOWN, Payment::UNKNOWN);
	}

	// La carte enregistrée le jour même : l'accord et la borne lui laisseraient l'échéance, l'e-mail parti la lui ferme
	public function testSavedAfterEmail(): void {

		$ePass = $this->subscribeInstalments();
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(1, $this->emailDue($ePass), 'décor : sans carte, l\'e-mail part le jour de l\'échéance');

		$this->setClock($dueAt.' 10:00:00');
		$this->saveCard($ePass);

		// Le jugement sous verrou, que la liste de la passe devance (`getCardDue()`)
		$this->setClock(self::addDays($dueAt, 1).' 07:00:00');
		$this->assertTrue($this->runOpen(fn() => PaymentLib::startCard($this->getPayment($ePass, 1)))->empty(), 'le débit sous verrou refuse l\'échéance réclamée');

		$this->assertEquals([0, []], $this->runMorning($ePass, self::addDays($dueAt, 1)), 'le lendemain, elle ne se débite pas, et aucun second e-mail ne part');
		$this->assertEquals([], CardProviderFixture::$amounts, 'rien n\'est présenté au prestataire');

		$this->payByHand($ePass, 10.0);

		[$debited] = $this->runMorning($ePass, $this->getPayment($ePass, 2)['dueAt']);

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'la 1re réglée, la carte prend la 2e à sa date');

	}

	// Deux matins manqués : tant qu'un matin reste à la carte, rien n'est à régler
	public function testShownOwed(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock(self::addDays($dueAt, 1).' 06:30:00');
		$this->assertOwed([0.0, 0.0, NULL], $ePass, 'témoin : le lendemain, avant l\'heure du débit');

		foreach(['le lendemain, après l\'heure du débit' => self::addDays($dueAt, 1).' 07:30:00', 'le surlendemain' => self::addDays($dueAt, 2).' 12:00:00'] as $case => $datetime) {

			$this->setClock($datetime);

			$this->assertOwed([10.0, 10.0, $dueAt], $ePass, $case);
			$this->assertEquals([s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueAt), TRUE], $this->renderRecordHead($ePass)[0], $case.' : la fiche la réclame');

			$ePassRecord = $this->getRecordData($ePass);

			$this->assertEquals([0, FALSE, TRUE], [
				count($ePassRecord['cPayment']->getColumn('cardDebitAt')),
				$ePassRecord['cPayment'][1]->isCardHeld(),
				$ePassRecord['cPayment'][1]->acceptRemind()
			], $case.' : aucun débit prévu, la carte ne tient plus l\'échéance, et le producteur peut la relancer');

		}

	}

	// Sans adresse, le client n'est ni débité ni prévenu : l'échéance reste à régler chez le producteur, qui la voit seul
	public function testNoAddress(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		// Écrit sans build() : seule compte l'adresse que le client n'a pas
		\selling\Customer::model()->update($ePass['customer'], ['email' => NULL, 'invoiceEmail' => NULL]);

		$this->assertEquals([0, []], $this->runMorning($ePass, self::addDays($dueAt, 2)), 'ni débit ni e-mail');
		$this->assertEquals([], CardProviderFixture::$amounts, 'rien n\'est présenté au prestataire');

		$this->assertOwed([10.0, 10.0, $dueAt], $ePass, 'après la passe du matin');
		$this->assertEquals([s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueAt), TRUE], $this->renderRecordHead($ePass)[0], 'la fiche la réclame');

		$ePayment = $this->getPayment($ePass, 1);
		$this->assertEquals([NULL, NULL], [$ePayment['card'], $ePayment['emailedAt']], 'l\'e-mail n\'est pas noté parti');

		// Témoin : l'adresse saisie, l'e-mail part au matin suivant
		\selling\Customer::model()->update($ePass['customer'], ['email' => $ePass['customer']['email']]);

		[$debited, $texts] = $this->runMorning($ePass, self::addDays($dueAt, 3));

		$this->assertEquals([0, [TRUE]], [$debited, $this->findDue($texts, $dueAt)], 'l\'adresse saisie, l\'échéance est réclamée');

	}

	// La 1re échéance reste à confirmer, et n'est pas réclamée. La 2e n'attend sa réponse que jusqu'à son lendemain
	public function testShownOwedBehindUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();
		$dueAtSecond = $this->getPayment($ePass, 2)['dueAt'];

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);

		$this->setClock($dueAtSecond.' 12:00:00');

		$this->assertOwed([0.0, 0.0, NULL], $ePass, 'témoin : le jour de la 2e');
		$this->assertTrue($this->getRecordData($ePass)['cPayment'][2]['cardRetained'], 'témoin : la carte la prendrait une fois la réponse connue');

		$this->setClock(self::addDays($dueAtSecond, 2).' 12:00:00');

		$this->assertOwed([10.0, 10.0, $dueAtSecond], $ePass, 'le surlendemain de la 2e');
		$this->assertFalse($this->getRecordData($ePass)['cPayment'][2]['cardRetained'], 'la carte ne la prendra plus');

	}

	/**
	 * Le débit du matin de la 1re échéance, laissé à l'état `$card`, que la reprise conclut trois jours plus tard. Le
	 * prestataire l'avait encaissé : la reprise l'écrit, et rien ne se débite une seconde fois.
	 */
	private function assertResumedLate(string $outcome, string $card): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, $outcome, $card);

		CardProviderFixture::$outcome = PassCardLib::PAID;

		$this->setClock(self::addDays($dueAt, 3).' 04:25:00');
		$this->resume($card);

		$this->assertEquals(Payment::PAID, $this->getPayment($ePass, 1)['card'], 'trois jours après, le débit se conclut');

		[$debited] = $this->runMorning($ePass, self::addDays($dueAt, 3));

		$this->assertEquals([0, [10.0]], [$debited, CardProviderFixture::$amounts], 'un seul débit est présenté au prestataire');
		$this->assertEquals([10.0], \payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->getColumn('amountIncludingVat'), 'et un seul règlement s\'écrit');

	}

	// Le reste dû de la console, sa part en retard et la date de la première échéance en retard
	private function assertOwed(array $expected, Pass $ePass, string $case): void {

		$ePassConsole = $this->getConsoleData()->cPass[$ePass['id']];

		$this->assertEquals($expected, [$ePassConsole['owed'], $ePassConsole['owedLate'], $ePassConsole['paymentLate']], $case.' : le reste dû de la console, sa part en retard et depuis quand');

	}

	private function subscribeInstalments(): Pass {

		$this->setClock('2026-12-05 12:00:00');

		return $this->subscribe($this->createOffer(), ['payments' => 3]);

	}

	// La souscription en trois échéances, sa carte enregistrée la veille de la première, et la date de cette échéance
	private function subscribeWithCard(): array {

		$ePass = $this->subscribeInstalments();
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock(self::addDays($dueAt, -1).' 18:00:00');
		$this->saveCard($ePass);

		return [$ePass, $dueAt];

	}

	private function saveCard(Pass $ePass): void {

		$fw = new \FailWatch();

		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	/**
	 * La passe du matin, à l'heure du débit : le nombre d'échéances débitées, et le texte des e-mails que le client reçoit.
	 *
	 * @return array{0: int, 1: array}
	 */
	private function runMorning(Pass $ePass, string $date): array {

		$this->setClock($date.' 07:00:00');

		$debited = NULL;

		$texts = $this->getEmailTexts($ePass, function() use(&$debited): void {
			$debited = $this->debit();
		});

		return [$debited, $texts];

	}

	private function debit(): int {
		return self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::debitCards()));
	}

	// Le débit du matin de la première échéance, à l'issue donnée par le prestataire
	private function debitWith(Pass $ePass, string $dueAt, string $outcome, string $card): void {

		CardProviderFixture::$outcome = $outcome;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->assertEquals($card, $this->getPayment($ePass, 1)['card'], 'décor : l\'issue du débit');

	}

	// La reprise libère le débit en cours de la 1re échéance, sans e-mail, et le prestataire accepte les suivants
	private function releaseAt(Pass $ePass, string $datetime): void {

		CardProviderFixture::$outcome = PassCardLib::RELEASED;

		$this->setClock($datetime);

		$this->assertEquals([], $this->getEmailTexts($ePass, fn() => $this->resume(Payment::PROCESSING)), 'un débit libéré n\'envoie rien, la passe du matin s\'en charge');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['card'], 'décor : le débit est libéré');

		CardProviderFixture::$outcome = PassCardLib::PAID;

	}

	private function resume(string $card): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::resumeCards($card)));
	}

	// L'e-mail du jour de l'échéance, à l'heure de l'horloge : le nombre d'échéances dont il est parti
	private function emailDue(Pass $ePass): int {

		$sent = NULL;

		$this->runListened($ePass['customer']['email'], function() use(&$sent): void {
			$sent = $this->runOpen(fn() => PaymentLib::emailDue());
		});

		return $sent;

	}

	// Le texte des e-mails que le client reçoit du geste
	private function getEmailTexts(Pass $ePass, \Closure $run): array {

		$email = $ePass['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, $run);

		return \mail\Email::model()
			->select(['id', 'text'])
			->whereId('>', $eEmailLast->empty() ? 0 : $eEmailLast['id'])
			->whereTo($email)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\mail\Email $eEmail) => html_entity_decode($eEmail['text'], ENT_QUOTES));

	}

	// Pour chaque texte d'e-mail, s'il dit passée l'échéance de la date donnée
	private function findDue(array $texts, string $dueAt): array {
		return array_map(fn(string $text) => str_contains($text, 'tombait le '.PassUi::getDate($dueAt)), $texts);
	}

	// Un règlement noté à la main sur la vente de souscription, comme `CardDebitTest::payByHand()`
	private function payByHand(Pass $ePass, float $amount): void {

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([$ePayment])));

	}

	private function getPayment(Pass $ePass, int $position): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->wherePosition($position)
			->get();

	}

	private static function addDays(string $date, int $days): string {
		return date('Y-m-d', strtotime($date.' '.sprintf('%+d', $days).' days'));
	}

}
?>
