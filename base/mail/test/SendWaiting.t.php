<?php
namespace mail;

/**
 * La tâche d'envoi (`SendLib::sendWaiting()`) : chaque e-mail en attente part une fois, avec le contenu qu'il a au moment
 * où il part.
 *
 * L'instance est coupée le temps du cas : un e-mail y suit le chemin d'un envoi réussi sans qu'aucun fournisseur soit
 * appelé.
 *
 * Lancement : dev/test package=mail file=SendWaiting
 */
class SendWaitingTest extends \dev\TransactionTest {

	private \ReflectionProperty $cutOff;
	private bool $cutOffInitial;

	protected function getTransactionModel(): \ModuleModel {
		return new EmailModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->cutOff = new \ReflectionProperty(\main\MainSetting::class, 'cutOff');
		$this->cutOffInitial = $this->cutOff->getValue();
		$this->cutOff->setValue(NULL, TRUE);

	}

	public function tearDown(): void {

		$this->cutOff->setValue(NULL, $this->cutOffInitial);

		parent::tearDown();

	}

	public function testEachWaitingEmailLeavesOnce(): void {

		$waiting = Email::model()->whereStatus(Email::WAITING)->count();

		if($this->assertDecorPresent($waiting === 0, 'aucun e-mail de la base n\'est en attente') === FALSE) {
			return;
		}

		$eEmailFirst = $this->insertEmail('zzPremier', Email::WAITING);
		$eEmailSecond = $this->insertEmail('zzSecond', Email::WAITING);
		$eEmailSending = $this->insertEmail('zzEnCours', Email::SENDING);

		SendLib::sendWaiting();

		$this->assertEquals([Email::SENT, 'zzPremier'], $this->read($eEmailFirst), 'le premier part avec son contenu');
		$this->assertEquals([Email::SENT, 'zzSecond'], $this->read($eEmailSecond), 'le second part avec le sien');
		$this->assertEquals([Email::SENDING, 'zzEnCours'], $this->read($eEmailSending), 'celui qu\'une autre passe envoie n\'est pas repris');

	}

	private function insertEmail(string $content, string $status): Email {

		$eEmail = new Email([
			'structure' => new \structure\Structure(),
			'customer' => new \selling\Customer(),
			'campaign' => new \selling\Campaign(),
			'contact' => new Contact(),
			'html' => $content,
			'text' => $content,
			'subject' => $content,
			'fromEmail' => MailSetting::EMAIL_FROM,
			'fromName' => 'zzTest',
			'to' => 'zzsendwaiting@example.org',
			'bcc' => NULL,
			'replyTo' => NULL,
			'autoReplied' => FALSE,
			'attachments' => NULL,
			'hasAttachment' => FALSE,
			'provider' => ProviderLib::choose(MailSetting::$activeProviders, ProviderLib::getProviders()),
			'status' => $status,
		]);

		Email::model()->insert($eEmail);

		return $eEmail;

	}

	private function read(Email $eEmail): array {

		return array_values(
			Email::model()
				->select(['status', 'html'])
				->whereId($eEmail)
				->get()
				->getArrayCopy()
		);

	}

}
?>
