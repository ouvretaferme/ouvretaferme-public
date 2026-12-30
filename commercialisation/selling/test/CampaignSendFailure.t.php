<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * Une campagne passe à « envoyée » avant que ses adresses soient servies, et rien ne la reprend : une adresse dont
 * l'envoi lève ne prive ni les adresses suivantes, ni les campagnes suivantes du même passage.
 *
 * Ce qui s'y prouve :
 * 1. l'échec d'une adresse laisse partir les autres, celle d'après comprise, et se compte dans `failed` ;
 * 2. une adresse en échec s'ajoute aux adresses écartées, sans entrer dans `consent` ni dans `limited` ;
 * 3. une erreur levée avant l'envoi, à la lecture du contact, ne prive que cette adresse ;
 * 4. une campagne dont chaque envoi échoue laisse partir la campagne suivante du passage (`sendConfirmed()`).
 *
 * Décor : F1, dans la transaction de la méthode, annulée en tearDown(). Un e-mail ne s'enregistre en dev que si son
 * adresse est dans `MailSetting::$devSendOnly` : celles du cas y sont mises, et les requêtes HTTP fermées, donc le
 * fournisseur n'est jamais appelé.
 *
 * Lancement : dev/test package=selling file=CampaignSendFailure
 */
class CampaignSendFailureTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;
	use \mail\RefusedMailFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	const NOW = '2027-03-03 10:00:00';

	private array $devSendOnly = [];
	private bool $saveError = TRUE;
	private \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

	}

	protected function getTransactionModel(): \ModuleModel {
		return new CampaignModel();
	}

	public function setUp(): void {

		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [];
		\util\CurlLib::setLocked(TRUE);

		// Les échecs provoqués ici n'ont pas leur place dans le journal des erreurs du poste.
		$this->saveError = \dev\ErrorPhpLib::$saveError;
		\dev\ErrorPhpLib::saveError(FALSE);

		parent::setUp();

		$this->setClock(self::NOW);

		if($this->eStructure->notEmpty()) {
			$this->openStructure($this->eStructure);
		}

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnly;
		\dev\ErrorPhpLib::saveError($this->saveError);

		parent::tearDown();

	}

	private function assertDecor(): bool {

		return (
			$this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.self::STRUCTURE.' existe') and
			$this->assertDecorPresent(CampaignLib::getToSend()->empty(), 'aucune autre campagne n\'attend son envoi à cette date')
		);

	}

	public function testOneFailingAddressLetsTheOthersReceive(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$to = $this->createContacts('un', 4, withoutConsent: 1);
		$eCampaign = $this->createCampaign($to, '<p>Bonjour</p>', Campaign::SENT);

		$this->runQuiet(fn() => CampaignLib::sendRecipients($eCampaign, function(string $address) use ($to): array {

			if($address === $to[2]) {
				throw new \Exception('zzSendFailure');
			}

			return ['zzSendFailure', 'Bonjour', '<p>Bonjour</p>'];

		}));

		$this->assertEquals([$to[1], $to[3]], $this->getReceivers($eCampaign), 'les adresses d\'avant et d\'après l\'échec reçoivent la campagne');

		$eCampaignSaved = Campaign::model()
			->select('failed', 'consent', 'limited')
			->whereId($eCampaign)
			->get();

		$this->assertEquals(2, $eCampaignSaved['failed'], 'l\'adresse en échec et l\'adresse désabonnée sont comptées');
		$this->assertEquals([$to[0]], $eCampaignSaved['consent'], 'seule l\'adresse désabonnée est écartée faute de consentement');
		$this->assertEquals([], $eCampaignSaved['limited'], 'l\'échec n\'est pas une limite atteinte');

	}

	/** Une erreur levée avant l'envoi, à la lecture du contact, ne prive que cette adresse. */
	public function testAFailureBeforeTheSendingLetsTheOthersReceive(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$to = $this->createContacts('avant', 3);
		$toNext = $this->createContacts('apres', 1);

		$eCampaign = $this->createCampaign($to, '<p>Bonjour</p>', Campaign::CONFIRMED);
		$eCampaignNext = $this->createCampaign($toNext, '<p>Bonjour</p>', Campaign::CONFIRMED);

		// Une valeur qui n'est pas une adresse fait lever `ContactLib::get()`, comme le ferait la base à cet endroit
		Campaign::model()->update($eCampaign, ['to' => [$to[0], [$to[1]], $to[2]]]);

		$this->runQuiet(fn() => CampaignLib::sendConfirmed());

		$this->assertEquals([$to[0], $to[2]], $this->getReceivers($eCampaign), 'les adresses d\'avant et d\'après l\'erreur reçoivent la campagne');
		$this->assertEquals(1, $this->getFailed($eCampaign), 'l\'adresse en erreur est comptée');
		$this->assertEquals($toNext, $this->getReceivers($eCampaignNext), 'la campagne suivante part au même passage');

	}

	public function testAFailingCampaignLetsTheNextOneLeave(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$toBroken = $this->createContacts('casse', 2);
		$toNext = $this->createContacts('suite', 2);

		// Un contenu vide fait lever la mise en forme de l'e-mail, que l'éditeur ne laisse pas enregistrer ainsi.
		$eCampaignBroken = $this->createCampaign($toBroken, '', Campaign::CONFIRMED);
		$eCampaignNext = $this->createCampaign($toNext, '<p>Bonjour</p>', Campaign::CONFIRMED);

		$this->assertEquals([$eCampaignBroken['id'], $eCampaignNext['id']], CampaignLib::getToSend()->getIds(), 'décor : les deux campagnes partent au même passage, celle qui échoue la première');

		$this->runQuiet(fn() => CampaignLib::sendConfirmed());

		$this->assertEquals([], $this->getReceivers($eCampaignBroken), 'décor : aucun envoi de la première campagne n\'aboutit');
		$this->assertEquals(2, $this->getFailed($eCampaignBroken), 'ses deux adresses sont comptées en échec');

		$this->assertEquals($toNext, $this->getReceivers($eCampaignNext), 'la campagne suivante part à toutes ses adresses');
		$this->assertEquals(0, $this->getFailed($eCampaignNext), 'sans aucun échec');

	}

	/** Les `$count` adresses d'un envoi, dont les `$withoutConsent` premières désabonnées. */
	private function createContacts(string $prefix, int $count, int $withoutConsent = 0): array {

		$to = [];

		for($i = 1; $i <= $count; $i++) {

			$email = 'zzsendfailure-'.$prefix.'-'.$i.'@example.org';

			$eContact = \mail\ContactLib::get($this->eStructure, $email, autoCreate: TRUE);

			// Hors build() : le désabonnement est un geste du destinataire, depuis le lien de l'e-mail, que ce test ne joue pas.
			if($i <= $withoutConsent) {
				\mail\Contact::model()->update($eContact, ['optIn' => FALSE]);
			}

			$to[] = $email;

		}

		\mail\MailSetting::$devSendOnly = array_merge(\mail\MailSetting::$devSendOnly, $to);

		return $to;

	}

	private function createCampaign(array $to, string $content, string $status): Campaign {

		$eCampaign = new Campaign([
			'structure' => $this->eStructure,
			'source' => NULL,
			'sourceGroup' => new CustomerGroup(),
			'sourceShop' => new \shop\Shop(),
			'sourcePeriod' => NULL,
			'to' => $to,
			'subject' => 'zzSendFailure',
			'content' => $content,
			'scheduledAt' => '2027-03-03 09:00:00'
		]);

		CampaignLib::create($eCampaign);

		// Hors build() : le statut n'est pas une propriété qu'un formulaire écrit.
		Campaign::model()->update($eCampaign, ['status' => $status]);

		return $eCampaign;

	}

	/** Les erreurs provoquées s'impriment en dev : la sortie du test ne les garde pas. */
	private function runQuiet(\Closure $callback): void {

		ob_start();

		try {
			$callback();
		} finally {
			ob_end_clean();
		}

	}

	private function getReceivers(Campaign $eCampaign): array {

		return \mail\Email::model()
			->select('to')
			->whereCampaign($eCampaign)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('to');

	}

	private function getFailed(Campaign $eCampaign): int {
		return Campaign::model()->select('failed')->whereId($eCampaign)->get()['failed'];
	}

}
?>
