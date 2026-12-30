<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/CronDatabaseFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * La passe des débits par carte quand une étape échoue sur un verrou : l'échéance suivante, que la carte paie, garde son
 * règlement. `PaymentLib::debitCards()` et `resumeCards()` attrapent l'échec d'une échéance et passent à la suivante, et
 * l'échec du lien de repli s'attrape avant elles. Une étape qui laisse sa transaction ouverte y engloberait les débits
 * suivants : la carte est prise, le règlement se perd à la fin du processus, et la passe du lendemain débite la même
 * échéance une seconde fois. Chaque étape défait donc la sienne, et la passe défait et signale celle qu'une étape
 * oublierait (`PassLib::runIsolated()`).
 *
 * Lancement : dev/test package=pass file=CardFailedStep
 */
class CardFailedStepTest extends PassFixtureTest {

	private CronDatabaseFixture $database;

	private Pass $ePassFirst;
	private Pass $ePassSecond;
	private string $dueAt;

	/** Les abonnements dont la carte a été prise, dans l'ordre des débits. */
	private array $debits = [];

	/** Les avertissements de la dernière passe. */
	private array $warnings = [];

	public function setUp(): void {

		$this->database = CronDatabaseFixture::install();

		parent::setUp();

		CardProviderFixture::install();
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();
		CardProviderFixture::uninstall();

		try {
			parent::tearDown();
		} finally {
			CronDatabaseFixture::uninstall();
		}

	}

	// Le verrou de la première échéance refusée, attendu trop longtemps : ce que le client et le producteur lisent de la
	// seconde, débitée après elle, et le lendemain, où elle ne se débite pas une seconde fois
	public function testFallbackLocked(): void {

		$this->subscribeTwo();
		$this->setFirst(PassCardLib::FAILED, \payment\Link::STRIPE);

		// La table des e-mails se lit à partir du dernier : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertFailed('getCardFallbackAmount');

		// L'e-mail du jour part à 08:00
		$this->setClock($this->dueAt.' 08:00:00');
		$this->run(fn() => PaymentLib::emailDue());

		$cEmail = \mail\Email::model()
			->select(['id', 'text'])
			->whereId('>', $eEmailLast['id'])
			->whereTo($this->ePassSecond['customer']['email'])
			->getCollection();

		$this->assertSettled('le débit du matin');
		$this->assertEquals([TRUE, TRUE], $this->readShown($this->ePassSecond), 'la commande du client et la fiche du producteur la disent réglée');
		$this->assertEquals(1, $cEmail->find(fn(\mail\Email $eEmail) => str_contains($eEmail['text'], 'Second panier'))->count(), 'le client reçoit l\'e-mail de son débit');

		$this->assertEquals(Payment::FAILED, $this->getFirstPayment($this->ePassFirst)['card'], 'la première garde son refus');
		$this->assertEquals([FALSE, FALSE], $this->readShown($this->ePassFirst), 'et reste à régler');

		$this->debit(date('Y-m-d', strtotime($this->dueAt.' + 1 day')).' 07:00:00');

		$this->assertEquals(['first', 'second'], $this->debits, 'le lendemain, aucune carte n\'est reprise');

	}

	// Un interblocage : MySQL a déjà défait la transaction, et le débit suivant ne peut rien lire tant qu'elle n'est pas rendue
	public function testFallbackDeadlock(): void {

		$this->subscribeTwo();
		$this->setFirst(PassCardLib::FAILED, \payment\Link::STRIPE);

		$this->assertFailed('getCardFallbackAmount', CronDatabaseFixture::DEADLOCK);

		$this->assertSettled('le débit du matin');

	}

	// Dans deux passes de `debitCards()`, la première requête du premier appel de chaque méthode qui ouvre une transaction
	// échoue à son tour. Les appels suivants, `stopCard()`, `forgetCard()`, `emailPayment()` et `resumeCards()` n'y sont pas
	public function testEachStepFailed(): void {

		$this->subscribeTwo();

		foreach([
			'la première refusée, son lien chez Stripe' => [PassCardLib::FAILED, \payment\Link::STRIPE, ['getCardFallbackAmount', 'createStripe', 'emailCardFailed']],
			'la première refusée, son lien chez SumUp' => [PassCardLib::FAILED, \payment\Link::SUMUP, ['createSumup']],
		] as $case => [$outcome, $partner, $expected]) {

			$this->setFirst($outcome, $partner);

			$steps = $this->database->isolate(function() use($case): array {

				$this->assertTrue($this->debit($this->dueAt.' 07:00:00'), $case.', sans échec, la passe rend toutes ses transactions');
				$this->assertEquals([], $this->warnings, $case.', sans échec, la passe ne signale rien');
				$this->assertSettled($case.', sans échec');

				return $this->database->openers;

			});

			$this->assertDecorPresent(array_diff($expected, $steps) === [], $case.' : '.implode(', ', $expected));

			foreach($steps as $step) {

				$this->database->isolate(function() use($case, $step): void {
					$this->assertFailed($step);
					$this->assertSettled($case.', '.$step.'() en échec');
				});

			}

		}

	}

	// Un lien demandé pendant le débit est refusé, le client paierait deux fois. Le débit refusé à son tour, le repli crée le
	// sien, que le client garde
	public function testLinkDuringDebit(): void {

		$this->subscribeTwo();
		$this->setFirst(PassCardLib::FAILED, \payment\Link::SUMUP);

		$setOutcome = CardProviderFixture::$between;
		$refusals = [];

		CardProviderFixture::$between = function(Payment $ePayment) use($setOutcome, &$refusals): void {

			$setOutcome($ePayment);

			if($ePayment['pass']->is($this->ePassFirst) === FALSE) {
				return;
			}

			try {

				\payment\LinkLib::create(new \payment\Link([
					'source' => \payment\Link::SALE,
					'partner' => \payment\Link::SUMUP,
					'sale' => \selling\SaleLib::getById($this->ePassFirst['sale']['id']),
					'amountIncludingVat' => 10.0,
					'validUntil' => date('Y-m-d', strtotime($this->dueAt.' + 15 days')),
				]));

			} catch(\FailAction $action) {
				$refusals[] = $this->describeAction($action);
			}

		};

		$this->assertTrue($this->debit($this->dueAt.' 07:00:00'), 'la passe rend toutes ses transactions');
		$this->assertEquals([], $this->warnings, 'la passe ne signale rien');

		$cLink = \payment\Link::model()
			->select(['status'])
			->whereSale($this->ePassFirst['sale'])
			->getCollection();

		$this->assertEquals([[\FailAction::class, ['Link::cardAwaited']]], $refusals, 'le lien demandé pendant le débit est refusé');
		$this->assertEquals([\payment\Link::ACTIVE], $cLink->makeArray(fn(\payment\Link $eLink) => $eLink['status']), 'le client garde le lien du repli');
		$this->assertSettled('le lien refusé');

	}

	// L'échéance réglée à la main juste après la création du lien de repli, qui se retire. Le prestataire que la structure
	// vient de quitter arrête ce retrait, ou le laisse passer et échoue à couper la carte des boutiques, un échec que
	// `\sumup\PartnerLib::deactivateLink()` attrape. Le client ne reçoit rien pour une échéance qu'il a réglée
	public function testPaidAfterFallback(): void {

		$this->subscribeTwo();

		foreach([
			'le lien retiré' => [NULL, NULL, \payment\Link::INACTIVE, []],
			'le retrait refusé' => [
				fn() => throw new \Exception('prestataire parti'),
				NULL,
				\payment\Link::ACTIVE,
				['Payment link still active']
			],
			'la coupure de la carte en échec' => [
				function(\payment\Link $eLink): void {

					try {
						\payment\ConfigurationLib::disableCardOnLeave($eLink['structure'], \payment\Configuration::SUMUP, FALSE);
					} catch(\Throwable) {
						trigger_error('Payment link still open on its provider', E_USER_WARNING);
					}

				},
				'disableCardOnLeave',
				\payment\Link::INACTIVE,
				['Payment link still open']
			],
		] as $case => [$deactivated, $step, $status, $expected]) {

			$this->database->isolate(function() use($case, $deactivated, $step, $status, $expected): void {

				$this->setFirst(PassCardLib::FAILED, \payment\Link::SUMUP);

				// Une fois le lien validé : pendant sa création, le règlement attendrait l'abonnement
				\payment\PartnerProviderFixture::$created = fn() => \payment\Link::model()->afterCommit('règlement du décor', fn() => $this->payFirst());
				\payment\PartnerProviderFixture::$deactivated = $deactivated;

				if($step !== NULL) {
					$this->database->failIn($step);
				}

				$eEmailLast = \mail\Email::model()
					->select('id')
					->sort(['id' => SORT_DESC])
					->get();

				$this->assertTrue($this->debit($this->dueAt.' 07:00:00'), $case.' : la passe rend toutes ses transactions');
				$this->assertDecorPresent($this->database->failed === $step, $case.' : l\'étape qui échoue pendant la passe');
				$this->assertEquals($expected, array_map(
					fn(string $warning) => implode(' ', array_slice(explode(' ', preg_replace('/ #\d+/', '', $warning)), 0, 4)),
					$this->warnings
				), $case.' : ce que la passe signale');

				$cLink = \payment\Link::model()
					->select(['status'])
					->whereSale($this->ePassFirst['sale'])
					->getCollection();

				$this->assertEquals([Payment::FAILED, TRUE], [$this->getFirstPayment($this->ePassFirst)['card'], $this->readShown($this->ePassFirst)[1]], $case.' : témoin, l\'échéance refusée est réglée');
				$this->assertEquals([$status], $cLink->makeArray(fn(\payment\Link $eLink) => $eLink['status']), $case.' : le lien de repli');
				$this->assertSettled($case);

				$this->setClock($this->dueAt.' 08:00:00');
				$this->run(fn() => PaymentLib::emailDue());

				$cEmail = \mail\Email::model()
					->select(['id', 'text'])
					->whereId('>', $eEmailLast['id'])
					->whereTo($this->ePassFirst['customer']['email'])
					->getCollection();

				$this->assertEquals([0, 1], array_map(
					fn(string $name) => $cEmail->find(fn(\mail\Email $eEmail) => str_contains($eEmail['text'], $name))->count(),
					['Premier panier', 'Second panier']
				), $case.' : aucun e-mail pour l\'échéance réglée, celui du second débit part');

			});

		}

	}

	// Une étape qui échoue et oublie sa transaction ouverte : la passe la défait avant l'échéance suivante, et le dit.
	// L'échec du premier cas remonte à la passe, celui du second s'attrape avant elle, qui ne voit qu'un tour fini
	public function testTransactionLeftOpen(): void {

		$this->subscribeTwo();

		foreach([
			'getCardFallbackAmount' => [PassCardLib::FAILED, \payment\Link::STRIPE],
			'createSumup' => [PassCardLib::FAILED, \payment\Link::SUMUP],
		] as $step => [$outcome, $partner]) {

			$this->setFirst($outcome, $partner);

			$this->database->isolate(function() use($step): void {

				$this->setClock($this->dueAt.' 07:00:00');

				$this->assertLeft($step, fn() => PaymentLib::debitCards());
				$this->assertSettled($step.'() laisse sa transaction ouverte');

			});

		}

	}

	// La même étape dans la reprise des débits illisibles, la nuit suivante : la seconde échéance, que la carte a payée, garde
	// son règlement
	public function testResumeLeftOpen(): void {

		$this->subscribeTwo();

		CardProviderFixture::$outcome = PassCardLib::UNKNOWN;

		$this->debit($this->dueAt.' 07:00:00');

		$this->assertDecorPresent([
			$this->getFirstPayment($this->ePassFirst)['card'],
			$this->getFirstPayment($this->ePassSecond)['card']
		] === [Payment::UNKNOWN, Payment::UNKNOWN], 'les deux débits restent illisibles');

		$this->setFirst(PassCardLib::FAILED, \payment\Link::STRIPE);
		$this->setClock(date('Y-m-d', strtotime($this->dueAt.' + 1 day')).' 04:25:00');

		$this->assertLeft('getCardFallbackAmount', fn() => PaymentLib::resumeCards(Payment::UNKNOWN));
		$this->assertSettled('la reprise de la nuit');

	}

	// Deux abonnements en trois échéances de 10 €, la première de chacun le même jour, et leurs cartes enregistrées
	private function subscribeTwo(): void {

		// Un mardi, la première échéance tombe le jour même : une carte enregistrée après le débit du matin attendrait le lendemain
		$this->setClock(\Clock::date().' 06:00:00');

		$passes = [];

		foreach(['Premier panier', 'Second panier'] as $name) {

			$ePass = $this->subscribe($this->createOffer(['name' => $name]), ['payments' => 3]);

			$fw = new \FailWatch();
			$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));
			$this->assertTrue($fw->ok(), 'décor : la carte du '.$name.' : '.json_encode($fw->get()));

			$passes[] = PassLib::getById($ePass['id'], Pass::getSelection());

		}

		[$this->ePassFirst, $this->ePassSecond] = $passes;

		$this->dueAt = $this->getFirstPayment($this->ePassFirst)['dueAt'];

		$this->assertEquals($this->dueAt, $this->getFirstPayment($this->ePassSecond)['dueAt'], 'décor : les deux échéances tombent le même jour');

	}

	// L'issue du débit de la première, celle de la seconde étant payée, et le prestataire du lien de repli
	private function setFirst(string $outcome, string $partner): void {

		CardProviderFixture::$failure = Payment::INSUFFICIENT;
		CardProviderFixture::$between = function(Payment $ePayment) use($outcome): void {

			$isFirst = $ePayment['pass']->is($this->ePassFirst);

			$this->debits[] = $isFirst ? 'first' : 'second';
			CardProviderFixture::$outcome = $isFirst ? $outcome : PassCardLib::PAID;

		};

		\payment\PartnerProviderFixture::install($partner);
		\payment\PartnerProviderFixture::link($this->eStructure);
		\payment\PartnerLib::clearCache();

	}

	// La passe de `$datetime`, TRUE quand elle finit sans transaction ouverte
	private function debit(string $datetime): bool {

		$this->setClock($datetime);

		return $this->run(fn() => PaymentLib::debitCards());

	}

	// Le relevé des avertissements se pose sous `runListened()`, qui enregistre les e-mails sans les laisser sortir
	private function run(\Closure $cron): bool {

		$this->warnings = [];
		$closed = FALSE;

		$this->runListened($this->ePassFirst['customer']['email'], function() use($cron, &$closed): void {

			set_error_handler(function(int $level, string $message): bool {

				if(str_contains($message, 'HTTP requests are locked') === FALSE) {
					$this->warnings[] = $message;
				}

				return TRUE;

			});

			try {
				$closed = $this->runOpen(fn() => $this->database->run($cron));
			} finally {
				restore_error_handler();
			}

		});

		return $closed;

	}

	// La passe du matin avec `$step()` en échec : elle le signale, et finit sans transaction ouverte
	private function assertFailed(string $step, int $code = CronDatabaseFixture::LOCK_WAIT): void {

		$this->database->failIn($step, $code);

		$this->assertSignaled($step, $this->debit($this->dueAt.' 07:00:00'), []);

	}

	// La passe `$cron` avec `$step()` en échec, qui laisse sa transaction ouverte : la passe nomme l'échéance, et finit sans
	// transaction ouverte
	private function assertLeft(string $step, \Closure $cron): void {

		$this->database->failIn($step, left: TRUE);

		$this->assertSignaled($step, $this->run($cron), [
			'Card debit of pass payment #'.$this->getFirstPayment($this->ePassFirst)['id'].' left a transaction open'
		]);

	}

	// Ce que la passe a dit de l'échec, et des transactions qu'elle a dû défaire à la place d'une étape
	private function assertSignaled(string $step, bool $closed, array $left): void {

		$this->assertDecorPresent($this->database->failed === $step, $step.'() échoue pendant la passe');
		$this->assertTrue(array_any($this->warnings, fn(string $warning) => str_contains($warning, 'erreur du test')), $step.'() en échec, la passe le signale : '.json_encode($this->warnings));
		$this->assertEquals($left, array_values(array_filter($this->warnings, fn(string $warning) => str_contains($warning, 'left a transaction open'))), $step.'() en échec, les transactions laissées ouvertes');
		$this->assertTrue($closed, $step.'() en échec, la passe rend toutes ses transactions');

	}

	// La seconde échéance, que la carte a payée : son état et son seul règlement
	private function assertSettled(string $case): void {

		$ePayment = $this->getFirstPayment($this->ePassSecond);

		$cPaymentSale = \payment\Payment::model()
			->select(['status', 'amountIncludingVat'])
			->whereSale($this->ePassSecond['sale'])
			->getCollection();

		$this->assertEquals([Payment::PAID, [[\payment\Payment::PAID, 10.0]]], [
			$ePayment['card'],
			$cPaymentSale->makeArray(fn(\payment\Payment $ePaymentSale) => [$ePaymentSale['status'], $ePaymentSale['amountIncludingVat']])
		], $case.' : le règlement de la seconde échéance reste');

	}

	// Les 10 € de la première échéance, notés par la structure sur la vente
	private function payFirst(): void {

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($this->ePassFirst['sale']['id']), new \Collection([
			new \payment\Payment([
				'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
				'amountIncludingVat' => 10.0,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]));

	}

	private function getFirstPayment(Pass $ePass): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->wherePosition(1)
			->get();

	}

	/**
	 * La première échéance est-elle réglée, telle que la commande du client puis la fiche du producteur la préparent pour
	 * leur vue.
	 *
	 * @return array{0: bool, 1: bool}
	 */
	private function readShown(Pass $ePass): array {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {

			\user\ConnectionLib::setOnline($this->getUser());
			[$data] = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']]);
			$ePassOrder = $data->ePass;

			$this->setAdminOnline();
			[$data] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
			$ePassRecord = $data->e;

		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

		return [$ePassOrder['cPayment']->first()['paid'], $ePassRecord['cPayment']->first()['paid']];

	}

}
?>
