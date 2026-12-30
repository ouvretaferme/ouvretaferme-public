<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * Une campagne programmée part à son heure (`CampaignLib::sendConfirmed()`), sauf quand sa structure est fermée.
 *
 * Ce qui s'y prouve :
 * 1. la campagne d'une structure ouverte part à son heure, et pas avant : c'est le témoin des cas suivants ;
 * 2. celle d'une structure fermée reste programmée, et personne ne la reçoit ;
 * 3. la structure rouverte n'envoie pas la campagne dont l'heure est passée pendant la fermeture ;
 * 4. cette campagne part quand une nouvelle date lui est donnée ;
 * 5. un envoi suspendu quelques heures part quand la tâche reprend ;
 * 6. une campagne reportée ou corrigée pendant que la précédente part suit son dernier enregistrement.
 *
 * Décor : F1, à une date où la base de dev n'a aucune campagne, `sendConfirmed()` parcourant toutes les structures.
 * Aucun e-mail ne part : la seule adresse du cas s'enregistre, et les requêtes HTTP sont fermées.
 *
 * Lancement : dev/test package=selling file=CampaignClosedStructure
 */
class CampaignClosedStructureTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;
	use \mail\RefusedMailFixture;

	const STRUCTURE = \structure\FixtureLib::F1;

	const EMAIL = 'zzcampaignclosed@example.org';

	// Un mercredi où aucune autre campagne de la base n'est à envoyer
	const SCHEDULED = '2035-03-07 10:00:00';

	private array $devSendOnly = [];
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

		// En dev, un e-mail ne s'enregistre que si son adresse est dans `MailSetting::$devSendOnly`, puis il part chez le
		// fournisseur : les requêtes HTTP sont fermées, et chaque cas qui envoie déclare le refus qu'elles lèvent.
		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [self::EMAIL];

		\util\CurlLib::setLocked(TRUE);

		parent::setUp();

		if($this->eStructure->notEmpty()) {
			$this->openStructure($this->eStructure);
		}

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testACampaignLeavesAtItsHour(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eCampaign = $this->schedule();

		$this->sendAt('2035-03-07 09:59:00');
		$this->assertEquals([Campaign::CONFIRMED, 0], $this->read($eCampaign), 'la campagne part avant son heure');

		$this->sendAt('2035-03-07 10:01:00');
		$this->assertEquals([Campaign::SENT, 1], $this->read($eCampaign), 'la campagne d\'une structure ouverte ne part pas à son heure');

		$this->sendAt('2035-03-07 10:03:00');
		$this->assertEquals([Campaign::SENT, 1], $this->read($eCampaign), 'la campagne part deux fois');

	}

	public function testAClosedStructureSendsNothing(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$eCampaign = $this->schedule();

		$this->setStatus(\structure\Structure::CLOSED);
		$this->sendAt('2035-03-07 10:01:00');

		$this->assertEquals([Campaign::CONFIRMED, 0], $this->read($eCampaign), 'la campagne d\'une structure fermée part');

	}

	public function testAReopenedStructureDoesNotSendWhatIsPast(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eCampaign = $this->schedule();

		$this->setStatus(\structure\Structure::CLOSED);
		$this->sendAt('2035-03-07 10:01:00');

		$this->setStatus(\structure\Structure::ACTIVE);
		$this->sendAt('2035-03-20 08:00:00');

		$this->assertEquals([Campaign::CONFIRMED, 0], $this->read($eCampaign), 'la structure rouverte envoie la campagne de sa fermeture');

		// Une nouvelle date choisie dans le formulaire de la campagne la fait repartir
		$eCampaign = CampaignLib::getById($eCampaign['id']);
		$this->assertTrue($eCampaign->acceptUpdate(), 'la campagne restée programmée ne se modifie plus');

		$fw = new \FailWatch();
		$eCampaign->build(['scheduledAt'], ['scheduledAt' => '2035-03-21 10:00:00']);
		$this->assertTrue($fw->ok(), 'la campagne restée programmée refuse une nouvelle date');

		CampaignLib::update($eCampaign, ['scheduledAt']);

		$this->sendAt('2035-03-21 10:01:00');
		$this->assertEquals([Campaign::SENT, 1], $this->read($eCampaign), 'la campagne reprogrammée ne part pas');

	}

	public function testASuspendedSendingLeavesWhenItResumes(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eCampaign = $this->schedule();

		$this->sendAt('2035-03-08 09:00:00');

		$this->assertEquals([Campaign::SENT, 1], $this->read($eCampaign), 'un envoi suspendu une nuit ne part plus');

	}

	/**
	 * La tâche lit d'abord toutes les campagnes à envoyer : celle que son auteur reporte pendant que la précédente part ne
	 * part pas, celle qu'il corrige part avec son nouveau texte.
	 */
	public function testACampaignChangedWhileThePreviousOneLeaves(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eCampaignPostponed = $this->schedule();
		$eCampaignCorrected = $this->schedule();

		$this->setClock('2035-03-07 10:01:00');

		$cCampaign = CampaignLib::getToSend();
		$this->assertEquals(2, $cCampaign->count(), 'témoin : les deux campagnes sont à envoyer');

		CampaignLib::update($this->change($eCampaignPostponed, ['scheduledAt' => '2035-03-21 10:00:00']), ['scheduledAt']);
		CampaignLib::update($this->change($eCampaignCorrected, ['subject' => 'zzCampaignCorrected']), ['subject']);

		new \ReflectionMethod(CampaignLib::class, 'sendCampaigns')->invoke(NULL, $cCampaign);

		$this->assertEquals([Campaign::CONFIRMED, 0], $this->read($eCampaignPostponed), 'la campagne reportée part quand même');
		$this->assertEquals([Campaign::SENT, 1], $this->read($eCampaignCorrected), 'la campagne corrigée ne part pas');

		$subject = \mail\Email::model()
			->select('subject')
			->whereCampaign($eCampaignCorrected)
			->get()['subject'];

		$this->assertTrue(str_contains($subject, 'zzCampaignCorrected'), 'la campagne part avec son ancien objet : '.$subject);

	}

	private function change(Campaign $eCampaign, array $input): Campaign {

		$eCampaign = CampaignLib::getById($eCampaign['id']);

		$fw = new \FailWatch();
		$eCampaign->build(array_keys($input), $input);
		$this->assertTrue($fw->ok(), 'la modification est acceptée : '.$fw);

		return $eCampaign;

	}

	private function assertDecor(): bool {

		$count = Campaign::model()
			->whereStatus(Campaign::CONFIRMED)
			->whereScheduledAt('>', '2035-01-01 00:00:00')
			->count();

		return (
			$this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure #'.self::STRUCTURE.' existe') and
			$this->assertDecorPresent($count === 0, 'aucune campagne de la base n\'est programmée en 2035')
		);

	}

	/** Une campagne programmée pour une adresse qui accepte les e-mails de la structure. */
	private function schedule(): Campaign {

		$this->setClock('2035-03-01 10:00:00');

		\mail\ContactLib::get($this->eStructure, self::EMAIL, autoCreate: TRUE);

		$eCampaign = new Campaign([
			'structure' => $this->eStructure,
			'source' => NULL,
			'sourceGroup' => new CustomerGroup(),
			'sourceShop' => new \shop\Shop(),
			'sourcePeriod' => NULL,
			'to' => [self::EMAIL],
			'subject' => 'zzCampaignClosed',
			'content' => '<p>Bonjour</p>',
			'scheduledAt' => self::SCHEDULED
		]);

		CampaignLib::create($eCampaign);

		return $eCampaign;

	}

	/** La tâche des campagnes, à l'heure donnée. */
	private function sendAt(string $datetime): void {

		$this->setClock($datetime);

		CampaignLib::sendConfirmed();

	}

	// Hors build() : aucun écran ne rouvre une structure, et la fermer par `StructureLib::close()` relirait tout ce qui la
	// retient, que ce test ne juge pas.
	private function setStatus(string $status): void {
		\structure\Structure::model()->update($this->eStructure, ['status' => $status]);
	}

	/** @return array{string, int} l'état de la campagne et le nombre d'e-mails partis à l'adresse */
	private function read(Campaign $eCampaign): array {

		return [
			Campaign::model()
				->select('status')
				->whereId($eCampaign)
				->get()['status'],
			\mail\Email::model()
				->whereCampaign($eCampaign)
				->whereTo(self::EMAIL)
				->count()
		];

	}

}
?>
