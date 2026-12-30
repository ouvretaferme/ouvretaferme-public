<?php
namespace mail;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'ajout de contacts par leur adresse (`mail/contact:doCreateCollection`), par sa page : une adresse que la structure a
 * déjà est ignorée, les autres s'ajoutent, et la page n'annonce que ce qui est écrit.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=mail file=ContactCreateCollection
 */
class ContactCreateCollectionTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	const PRESENT = 'zztest-present@example.org';
	const OTHER = 'zztest-autre@example.org';
	const NEW = 'zztest-nouveau@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return Contact::model();
	}

	public function setUp(): void {

		parent::setUp();

		foreach([self::PRESENT, self::OTHER] as $email) {

			// Sans build() : le contact est déjà là, avec l'infolettre refusée que le formulaire ne doit pas changer
			$eContact = new Contact([
				'structure' => $this->eStructure,
				'email' => $email,
				'newsletter' => FALSE,
			]);

			Contact::model()->insert($eContact);

		}

	}

	public function testNewAddress(): void {

		$this->assertRedirected('Contact::created', $this->submit(self::NEW));
		$this->assertEquals([self::PRESENT => FALSE, self::OTHER => FALSE, self::NEW => TRUE], $this->getContacts());

	}

	public function testPresentAddressIsNotAnnounced(): void {

		$this->assertRefused('mail\Contact::email.duplicate', $this->submit(self::PRESENT));
		$this->assertRefused('mail\Contact::email.duplicate', $this->submit(mb_strtoupper(self::PRESENT)), 'l\'adresse se compare sans ses majuscules');
		$this->assertRefused('mail\Contact::email.duplicateCollection', $this->submit(self::PRESENT."\r\n".self::OTHER));

		$this->assertEquals([self::PRESENT => FALSE, self::OTHER => FALSE], $this->getContacts(), 'rien ne s\'ajoute, et l\'infolettre refusée le reste');

	}

	public function testPresentAddressDoesNotStopTheOthers(): void {

		$this->assertRedirected('Contact::created', $this->submit(self::PRESENT."\r\n".self::NEW), 'un seul contact ajouté sur deux adresses');
		$this->assertEquals([self::PRESENT => FALSE, self::OTHER => FALSE, self::NEW => TRUE], $this->getContacts());

	}

	public function testAddressTypedTwice(): void {

		$this->assertRedirected('Contact::created', $this->submit(self::NEW."\r\n".self::NEW));
		$this->assertEquals([self::PRESENT => FALSE, self::OTHER => FALSE, self::NEW => TRUE], $this->getContacts());

	}

	public function testBlankLines(): void {

		$second = 'zztest-second@example.org';

		// L'écran envoie des `\n`, qu'un formulaire posté sans JavaScript remplace par des `\r\n`
		$this->assertRedirected('Contact::createdCollection', $this->submit(self::NEW."\n \n".$second."\n"));
		$this->assertEquals([self::PRESENT => FALSE, self::OTHER => FALSE, self::NEW => TRUE, $second => TRUE], $this->getContacts());

		$this->assertRefused('mail\Contact::email.duplicateCollection', $this->submit(self::NEW."\r\n\r\n  \r\n".$second."\r\n"));
		$this->assertRefused('mail\Contact::email.empty', $this->submit("\r\n \r\n"));

	}

	public function testInvalidAddressWritesNothing(): void {

		$thrown = $this->submit(self::NEW."\r\npas une adresse");

		$this->assertTrue($thrown instanceof \FailAction, 'la liste est refusée');
		$this->assertEquals([self::PRESENT => FALSE, self::OTHER => FALSE], $this->getContacts(), 'aucune adresse ne s\'ajoute');

	}

	private function submit(string $emails): \Throwable {
		return $this->replayPage('mail/contact', 'doCreateCollection', 'POST', $this->getAdmin(), [
			'structure' => (string)$this->eStructure['id'],
			'emails' => $emails,
			'newsletter' => '1',
		]);
	}

	/**
	 * L'infolettre de chaque contact du test, par son adresse.
	 */
	private function getContacts(): array {

		$contacts = [];

		$cContact = Contact::model()
			->select(['email', 'newsletter'])
			->whereStructure($this->eStructure)
			->whereEmail('LIKE', 'zztest-%')
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cContact as $eContact) {
			$contacts[$eContact['email']] = $eContact['newsletter'];
		}

		return $contacts;

	}

	private function assertRedirected(string $success, \Throwable $thrown, string $message = 'l\'ajout est annoncé'): void {

		if($thrown instanceof \RedirectAction === FALSE) {
			$this->assertFail($message.' ('.$this->describeThrown($thrown).')');
			return;
		}

		$url = new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown);

		$this->assertEquals(\structure\StructureUi::urlCommunicationsContact($this->eStructure).'?success=mail\\'.$success, $url, $message);

	}

	private function assertRefused(string $fqn, \Throwable $thrown, string $message = 'l\'envoi est refusé'): void {
		$this->assertEquals([\FailAction::class, $fqn], [$thrown::class, $thrown->getMessage()], $message);
	}

}
?>
