<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * La base d'une structure ne s'ouvre pas un matin, sa migration ayant échoué : le débit de ce matin-là n'a pas lieu
 * (`PaymentLib::debitCards()`), et le client n'est ni débité ni réclamé.
 * - la base ouverte le lendemain, l'échéance se débite, dernier jour où la carte la prend (`getCardDebitLimit()`), et le
 *   client reçoit un seul e-mail en tout, celui du montant débité ;
 * - la base encore fermée le lendemain, la carte ne prend plus l'échéance, et le client reçoit l'e-mail ordinaire, « à
 *   régler », le matin où elle s'ouvre.
 *
 * Sans transaction : une ouverture sous la transaction du test ne migre pas (`\data\MigrateLib::live()`). La migration échoue
 * par une version sous le plancher, que `live()` refuse avant de toucher la base. Les e-mails s'enregistrent sans partir,
 * l'instance étant coupée le temps de la classe.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=CardMigrationFailed
 */
class CardMigrationFailedTest extends SimultaneousFixtureTest {

	const DECOR = 'Décor CardMigrationFailed';

	// Une échéance, la moitié du prix
	const PART = 20.0;

	const DUE_AT = self::DATES[0];

	const VERSION_HEAD = \data\MigrateLib::VERSION * 10;
	const VERSION_FAILED = (\data\MigrateLib::FLOOR - 1) * 10;

	private array $packages = [];

	private \ReflectionProperty $cutOff;
	private bool $cutOffBefore;
	private array $devSendOnlyBefore;
	private \Closure $notificationBefore;

	public function init(): void {

		parent::init();

		$this->packages = \Database::getPackages();

	}

	public function setUp(): void {

		$this->cutOff = new \ReflectionProperty(\main\MainSetting::class, 'cutOff');
		$this->cutOffBefore = $this->cutOff->getValue();
		$this->devSendOnlyBefore = \mail\MailSetting::$devSendOnly;
		$this->notificationBefore = \notification\NotificationSetting::$enabled;

		$this->cutOff->setValue(NULL, TRUE);
		\mail\MailSetting::$devSendOnly = [];
		\notification\NotificationSetting::$enabled = fn(\structure\Structure $eStructure): bool => FALSE;

		CardProviderFixture::install();

		parent::setUp();

		// Ce qu'une passe interrompue a laissé : elle part toujours de la version du code
		if($this->readVersion() === self::VERSION_FAILED) {
			$this->setVersion(self::VERSION_HEAD);
		}

		// Le décor ouvre la base sans la migrer : une version arrivée depuis sa dernière ouverture y manquerait
		\data\MigrateLib::live(\structure\StructureLib::getById($this->eStructure['id']), wait: 30);

	}

	public function tearDown(): void {

		try {

			if($this->readVersion() === self::VERSION_FAILED) {
				$this->setVersion(self::VERSION_HEAD);
			}

			parent::tearDown();

		} finally {

			CardProviderFixture::uninstall();

			$this->cutOff->setValue(NULL, $this->cutOffBefore);
			\mail\MailSetting::$devSendOnly = $this->devSendOnlyBefore;
			\notification\NotificationSetting::$enabled = $this->notificationBefore;

		}

	}

	public function testDebitedNextDay(): void {

		if($this->hasHead() === FALSE) {
			return;
		}

		$this->expectWarning('PaymentLib::debitCards: structure '.$this->eStructure['id']);

		$ePass = $this->createPassCard();

		$this->setVersion(self::VERSION_FAILED);

		$this->assertEquals([[], []], $this->runMorning($ePass, 0), 'la base en échec : ni e-mail à 7 h, ni e-mail à 8 h');
		$this->assertEquals([NULL, NULL, []], $this->readPayment($ePass), 'l\'échéance n\'est ni débitée ni réclamée');

		$this->setVersion(self::VERSION_HEAD);

		$this->assertEquals([[TRUE], []], $this->runMorning($ePass, 1), 'le lendemain, un seul e-mail en tout, celui du montant débité');
		$this->assertEquals([Payment::PAID, date('Y-m-d', strtotime(self::DUE_AT.' + 1 day')).' 07:00:00', [self::PART]], $this->readPayment($ePass), 'l\'échéance est débitée une fois');

		$this->assertEquals([[], []], $this->runMorning($ePass, 2), 'le surlendemain, plus rien');

	}

	public function testFailedTwice(): void {

		if($this->hasHead() === FALSE) {
			return;
		}

		$this->expectWarning('PaymentLib::debitCards: structure '.$this->eStructure['id']);

		$ePass = $this->createPassCard();

		$this->setVersion(self::VERSION_FAILED);

		$this->assertEquals([[], []], $this->runMorning($ePass, 0), 'le jour de l\'échéance, aucun e-mail');
		$this->assertEquals([[], []], $this->runMorning($ePass, 1), 'le lendemain, la base encore en échec, aucun e-mail');
		$this->assertEquals([NULL, NULL, []], $this->readPayment($ePass), 'l\'échéance n\'est ni débitée ni réclamée');

		$this->setVersion(self::VERSION_HEAD);

		$this->assertEquals([[FALSE], []], $this->runMorning($ePass, 2), 'la base ouverte, l\'e-mail ordinaire part, une fois');
		$this->assertEquals([NULL, date('Y-m-d', strtotime(self::DUE_AT.' + 2 days')).' 07:00:00', []], $this->readPayment($ePass), 'la carte n\'est pas débitée');

		$this->assertEquals([[], []], $this->runMorning($ePass, 3), 'le jour d\'après, plus rien');

	}

	/**
	 * Les deux passes d'un matin, `$days` jours après l'échéance : le débit, puis l'e-mail du jour. Chacune part sans base
	 * ouverte, comme dans son cron : celle de la structure, déjà ouverte par `setUp()`, ne se rouvrirait pas.
	 *
	 * @return array{0: bool[], 1: bool[]} Par e-mail reçu du débit, puis de l'e-mail du jour, s'il dit un montant débité
	 */
	private function runMorning(Pass $ePass, int $days): array {

		$date = date('Y-m-d', strtotime(self::DUE_AT.' + '.$days.' days'));

		$this->setClock($date.' 07:00:00');
		\structure\StructureLib::disconnectDatabase($this->packages);
		$debited = $this->getEmails($ePass, fn() => PaymentLib::debitCards());

		$this->setClock($date.' 08:00:00');
		\structure\StructureLib::disconnectDatabase($this->packages);
		$due = $this->getEmails($ePass, fn() => PaymentLib::emailDue());

		$this->openStructure($this->eStructure);

		return [$debited, $due];

	}

	private function getEmails(Pass $ePass, \Closure $run): array {

		$email = $ePass['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$emailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get()['id'] ?? 0;

		\mail\MailSetting::$devSendOnly = [$email];

		try {
			$run();
		} finally {
			\mail\MailSetting::$devSendOnly = [];
		}

		$cEmail = \mail\Email::model()
			->select(['id', 'text', 'contact'])
			->whereId('>', $emailLast)
			->whereTo($email)
			->sort(['id' => SORT_ASC])
			->getCollection();

		if($cEmail->notEmpty()) {
			\mail\Email::model()->whereId('IN', $cEmail)->delete();
			\mail\Contact::model()->whereId('IN', $cEmail->getColumnCollection('contact'))->delete();
		}

		$debit = 'Le débit de '.\util\TextUi::money(self::PART).' sur la carte';

		return array_values($cEmail->makeArray(fn(\mail\Email $eEmail) => str_contains(html_entity_decode($eEmail['text'], ENT_QUOTES), $debit)));

	}

	/** @return array{0: ?string, 1: ?string, 2: float[]} L'état du débit de l'échéance, la date de son e-mail, et les montants débités */
	private function readPayment(Pass $ePass): array {

		$ePayment = Payment::model()
			->select(['card', 'emailedAt'])
			->wherePass($ePass)
			->wherePosition(1)
			->get();

		return [$ePayment['card'], $ePayment['emailedAt'], CardProviderFixture::$amounts];

	}

	// Un abonnement en deux échéances, sa carte enregistrée la veille de la première
	private function createPassCard(): Pass {

		$ePass = $this->createPassAlone($this->createOffer(['payments' => 2]));
		$this->createDeliveries($ePass);

		foreach([1, 2] as $position) {

			$ePayment = new Payment([
				'pass' => $ePass,
				'structure' => $this->eStructure,
				'position' => $position,
				'dueAt' => self::DATES[$position - 1],
				'amount' => self::PART,
			]);

			Payment::model()->insert($ePayment);

		}

		// Sans `PassLib::saveCard()`, que juge `CardConsent` : seul compte l'accord d'avant l'échéance
		Pass::model()->update($ePass, [
			'payments' => 2,
			'cardExternalId' => 'seti_carte'.$ePass['id'],
			'cardConsentAt' => date('Y-m-d', strtotime(self::DUE_AT.' - 1 day')).' 18:00:00',
		]);

		return PassLib::getById($ePass['id'], Pass::getSelection());

	}

	private function hasHead(): bool {
		return $this->assertDecorPresent($this->readVersion() === self::VERSION_HEAD, 'la base de '.$this->eStructure['name'].' à jour');
	}

	// Écrite sans `MigrateLib`, qui jouerait la migration : la version ne descend que le temps d'un matin
	private function setVersion(int $version): void {
		\structure\Structure::model()->update($this->eStructure, ['version' => $version]);
	}

	private function readVersion(): int {

		return (int)\structure\Structure::model()
			->select('version')
			->whereId($this->eStructure['id'])
			->get()['version'];

	}

}
?>
