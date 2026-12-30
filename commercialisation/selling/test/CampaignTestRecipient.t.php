<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * L'e-mail de test d'une campagne part à l'adresse du compte qui le demande, jamais à celle de la structure
 * (`CampaignLib::sendTest()`, appelé par `campaign:doTest`).
 *
 * Tout se joue en transaction annulée par tearDown(), la base de dev étant partagée.
 *
 * Lancement : dev/test package=selling file=CampaignTestRecipient
 */
class CampaignTestRecipientTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;
	use \structure\StructureConnectionFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	const EMAIL = 'campagne.test@example.org';

	private array $devSendOnlyInitial;
	private array $devSendOnlyMainInitial;
	private bool $cutOffInitial;

	protected \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		if($this->eStructure->empty()) {
			throw new \Exception('Structure du décor #'.self::STRUCTURE.' introuvable : jouer structure/fixture');
		}

	}

	public function setUp(): void {

		parent::setUp();

		$this->openStructure($this->eStructure);

		// En dev, un e-mail ne s'écrit qu'aux adresses de la liste du poste
		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;
		$this->devSendOnlyMainInitial = \main\MainSetting::$emailDevSendOnly;

		\mail\MailSetting::$devSendOnly[] = self::EMAIL;
		\main\MainSetting::$emailDevSendOnly[] = self::EMAIL;

		// L'e-mail s'enregistre sans partir chez le fournisseur : l'instance passe pour coupée le temps du test,
		// par la propriété seule, `MainSetting::cutOff()` scellant aussi les appels sortants pour tout le processus
		$cutOff = new \ReflectionProperty(\main\MainSetting::class, 'cutOff');
		$this->cutOffInitial = $cutOff->getValue();
		$cutOff->setValue(NULL, TRUE);

	}

	public function tearDown(): void {

		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;
		\main\MainSetting::$emailDevSendOnly = $this->devSendOnlyMainInitial;

		new \ReflectionProperty(\main\MainSetting::class, 'cutOff')->setValue(NULL, $this->cutOffInitial);

		parent::tearDown();

	}

	protected function getTransactionModel(): \ModuleModel {
		return Campaign::model();
	}

	public function testTheTestGoesToTheAccount(): void {

		// Monté sans build() : le test ne lit que le destinataire de l'envoi, pas la saisie de la campagne
		$eCampaign = new Campaign([
			'structure' => $this->eStructure,
			'subject' => 'Campagne de test',
			'content' => '<p>Test</p>',
			'attachment' => new \mail\Attachment()
		]);

		$eUser = new \user\User(['email' => self::EMAIL]);

		$emailBefore = $this->emailLast();

		CampaignLib::sendTest($eCampaign, $eUser);

		$cEmail = \mail\Email::model()
			->select(['to', 'subject', 'campaign'])
			->whereId('>', $emailBefore)
			->getCollection();

		$this->assertEquals([$eUser['email']], $cEmail->getColumn('to'), 'un seul e-mail, à l\'adresse du compte');
		$this->assertTrue($this->eStructure['legalEmail'] !== $cEmail->first()['to'], 'et non à celle de la structure');
		$this->assertTrue($cEmail->first()['campaign']->empty(), 'un test ne compte pas dans les envois de la campagne');

	}

	/**
	 * Le menu d'une campagne partie ne propose plus l'essai : une page restée ouverte le demande encore, et l'envoi le
	 * refuse par la même règle.
	 */
	public function testACampaignAlreadySentSendsNoTest(): void {

		$eUser = \user\UserLib::getByEmail('decor.f1.admin@example.org');

		foreach([Campaign::CONFIRMED => TRUE, Campaign::SENT => FALSE] as $status => $isSent) {

			// Hors build() : le statut est posé par la tâche d'envoi, jamais par un formulaire
			$eCampaign = new Campaign([
				'structure' => $this->eStructure,
				'source' => Campaign::ALL,
				'status' => $status,
				'scheduledAt' => \Clock::datetime(),
				'subject' => 'Campagne de test',
				'content' => '<p>Test</p>',
				'to' => [self::EMAIL],
				'attachment' => new \mail\Attachment()
			]);

			Campaign::model()->insert($eCampaign);

			$thrown = $this->replayPage('selling/campaign', 'doTest', 'POST', $eUser, ['id' => (string)$eCampaign['id']]);

			$this->assertEquals($isSent ? \ReloadAction::class : \NotExpectedAction::class, get_class($thrown), $status.' : '.$this->describeThrown($thrown));

		}

	}

	private function emailLast(): int {
		return (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];
	}

}
?>
