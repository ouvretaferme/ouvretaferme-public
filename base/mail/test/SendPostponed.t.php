<?php
namespace mail;

/**
 * Un e-mail que le fournisseur n'a pas pris parce qu'il est en panne : `SendLib::sendWaiting()` le garde en attente et le
 * reprend après `MailSetting::POSTPONE_DELAY`, jusqu'à `MailSetting::POSTPONE_DURATION`. Une panne qui ne dit pas si
 * l'e-mail est parti, ou une adresse refusée, reste un échec : un nouvel essai le ferait arriver deux fois, ou échouerait
 * à l'identique.
 *
 * Le fournisseur est joué par le test, aucun e-mail ne sort.
 *
 * Lancement : dev/test package=mail file=SendPostponed
 */
class SendPostponedTest extends \dev\TransactionTest {

	private \ReflectionProperty $cutOff;
	private bool $cutOffInitial;

	private \ReflectionProperty $providers;
	private ?array $providersInitial;

	/**
	 * Ce que rend le fournisseur, NULL quand il prend l'e-mail
	 */
	private ?\Throwable $failure = NULL;

	/**
	 * Les identifiants des e-mails remis au fournisseur, dans l'ordre
	 */
	private array $sent = [];

	private array $keys = [];

	protected function getTransactionModel(): \ModuleModel {
		return new EmailModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->cutOff = new \ReflectionProperty(\main\MainSetting::class, 'cutOff');
		$this->cutOffInitial = $this->cutOff->getValue();
		$this->cutOff->setValue(NULL, FALSE);

		$this->providersInitial = ProviderLib::getProviders();
		$this->providers = new \ReflectionProperty(ProviderLib::class, 'providers');
		$this->providers->setValue(NULL, [Email::MAILJET => function(Email $eEmail): void {

			$this->sent[] = $eEmail['id'];

			if($this->failure !== NULL) {
				throw $this->failure;
			}

		}]);

		// `\util\CurlException` est déclarée dans le fichier de `CurlLib`, que l'autochargement seul ne trouve pas
		class_exists(\util\CurlLib::class);

		$this->sent = [];
		$this->keys = ['mail-outage-'.Email::MAILJET];
		$this->forget();

	}

	public function tearDown(): void {

		$this->forget();

		$this->providers->setValue(NULL, $this->providersInitial);
		$this->cutOff->setValue(NULL, $this->cutOffInitial);

		parent::tearDown();

	}

	public function testAnOutageKeepsTheEmailUntilTheProviderIsBack(): void {

		if($this->hasNoWaiting() === FALSE) {
			return;
		}

		$failures = [
			'fournisseur indisponible' => new \Exception('zzPanne', 503),
			'fournisseur débordé' => new \Exception('zzPanne', 429),
			'fournisseur éteint' => new \Exception('zzPanne', 521),
			'fournisseur qui ne répond pas à la connexion' => new \Exception('zzPanne', 522),
			'fournisseur hors d\'atteinte' => new \Exception('zzPanne', 523),
			'fournisseur injoignable' => new \util\CurlException('zzPanne', CURLE_COULDNT_CONNECT),
		];

		foreach($failures as $label => $failure) {

			$this->forget();
			$this->sent = [];
			$this->failure = $failure;

			$eEmail = $this->insertEmail();

			$warnings = $this->send();

			$this->assertEquals([$eEmail['id']], $this->sent, $label.' : l\'e-mail lui est remis une fois');
			$this->assertEquals(Email::WAITING, $this->getStatus($eEmail), $label.' : l\'e-mail reste en attente');
			$this->assertEquals(1, count($warnings), $label.' : la panne est signalée');

			$this->failure = NULL;
			$this->send();

			$this->assertEquals([$eEmail['id']], $this->sent, $label.' : rien ne repart avant le délai');

			\Cache::redis()->delete('mail-postponed-'.$eEmail['id']);
			$this->send();

			$this->assertEquals([$eEmail['id'], $eEmail['id']], $this->sent, $label.' : l\'e-mail repart après le délai');
			$this->assertEquals(Email::SENT, $this->getStatus($eEmail), $label.' : il est envoyé');

		}

	}

	public function testTheDelayEnds(): void {

		if($this->hasNoWaiting() === FALSE) {
			return;
		}

		$this->failure = new \Exception('zzPanne', 503);

		$eEmail = $this->insertEmail();
		$this->send();

		$ttl = \Cache::redis()->getClient()->ttl('mail-postponed-'.$eEmail['id']);

		$this->assertTrue($ttl > 0 and $ttl <= MailSetting::POSTPONE_DELAY, 'l\'attente finit seule');

	}

	public function testAnOutageIsReportedOnce(): void {

		if($this->hasNoWaiting() === FALSE) {
			return;
		}

		$this->failure = new \Exception('zzPanne', 503);

		$eEmailFirst = $this->insertEmail();
		$eEmailSecond = $this->insertEmail();

		$warnings = $this->send();

		$this->assertEquals([$eEmailFirst['id'], $eEmailSecond['id']], $this->sent, 'un e-mail retenu n\'arrête pas le suivant');
		$this->assertEquals([Email::WAITING, Email::WAITING], [$this->getStatus($eEmailFirst), $this->getStatus($eEmailSecond)]);
		$this->assertEquals(1, count($warnings), 'une panne se signale une fois, pas à chaque e-mail');

	}

	public function testAnOldEmailIsGivenUp(): void {

		if($this->hasNoWaiting() === FALSE) {
			return;
		}

		$this->failure = new \Exception('zzPanne', 503);

		$eEmail = $this->insertEmail('NOW - '.MailSetting::POSTPONE_DURATION);
		$warnings = $this->send();

		$this->assertEquals(Email::ERROR_PROVIDER, $this->getStatus($eEmail), 'passé la durée, l\'e-mail est en échec');
		$this->assertEquals(1, count($warnings), 'l\'abandon est signalé');

	}

	public function testAnotherFailureIsFinal(): void {

		if($this->hasNoWaiting() === FALSE) {
			return;
		}

		$failures = [
			'adresse refusée' => [new \Exception('zzRefus', 400), 0],
			'clé refusée' => [new \Exception('zzRefus', 401), 1],
			'erreur du fournisseur' => [new \Exception('zzRefus', 500), 1],
			'réponse perdue derrière Cloudflare' => [new \Exception('zzRefus', 520), 1],
			'réponse trop lente derrière Cloudflare' => [new \Exception('zzRefus', 524), 1],
			'réponse perdue' => [new \util\CurlException('zzRefus', CURLE_OPERATION_TIMEOUTED), 1],
		];

		foreach($failures as $label => [$failure, $expectedWarnings]) {

			$this->sent = [];
			$this->failure = $failure;

			$eEmail = $this->insertEmail();
			$warnings = $this->send();

			$this->assertEquals([$eEmail['id']], $this->sent, $label.' : l\'e-mail est remis une fois');
			$this->assertEquals(Email::ERROR_PROVIDER, $this->getStatus($eEmail), $label.' : l\'e-mail est en échec');
			$this->assertEquals($expectedWarnings, count($warnings), $label);

		}

	}

	private function hasNoWaiting(): bool {
		return $this->assertDecorPresent(Email::model()->whereStatus(Email::WAITING)->count() === 0, 'aucun e-mail de la base n\'est en attente') !== FALSE;
	}

	private function send(): array {

		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			SendLib::sendWaiting();
		} finally {
			restore_error_handler();
		}

		return $warnings;

	}

	private function forget(): void {

		foreach($this->keys as $key) {
			\Cache::redis()->delete($key);
		}

	}

	private function getStatus(Email $eEmail): string {

		return Email::model()
			->whereId($eEmail)
			->getValue('status');

	}

	private function insertEmail(string $createdAt = 'NOW'): Email {

		$eEmail = new Email([
			'structure' => new \structure\Structure(),
			'customer' => new \selling\Customer(),
			'campaign' => new \selling\Campaign(),
			'contact' => new Contact(),
			'html' => 'zzTest',
			'text' => 'zzTest',
			'subject' => 'zzTest',
			'fromEmail' => MailSetting::EMAIL_FROM,
			'fromName' => 'zzTest',
			'to' => 'zzsendpostponed@example.org',
			'bcc' => NULL,
			'replyTo' => NULL,
			'autoReplied' => FALSE,
			'attachments' => NULL,
			'hasAttachment' => FALSE,
			'provider' => Email::MAILJET,
			'status' => Email::WAITING,
			'createdAt' => date('Y-m-d H:i:s', \Clock::shift($createdAt)),
		]);

		Email::model()->insert($eEmail);

		$this->keys[] = 'mail-postponed-'.$eEmail['id'];

		return $eEmail;

	}

}
?>
