<?php
namespace mail;

/**
 * La page publique `/optIn/{structure}/{checksum}` poste sur `mail/contact:doUpdateOptInByEmail`
 * l'adresse que la personne tape. Accepter les communications crée le contact s'il manque : l'adresse
 * passe donc par `build()`, comme l'inscription à l'infolettre. Sans cela, n'importe quelle chaîne,
 * vide comprise, entrait en contact de la structure.
 *
 * Le lien sans adresse est le même pour tous les clients : un accord tapé là ne relève pas un refus, sinon
 * n'importe qui réabonnerait quelqu'un. Le lien d'un e-mail le relève, parce qu'il prouve par `key` qu'il a été
 * envoyé à cette adresse. Un lien réécrit pour l'adresse d'un autre, ou parti sans cette preuve, vaut une
 * adresse tapée.
 *
 * Le lien de désinscription d'un e-mail parti avant le 2026-10-21 porte une empreinte qui n'est plus
 * reconnue : il ne vaut que si cet e-mail a bien été envoyé, et ne permet que de se désinscrire.
 *
 * Une erreur levée sur ces liens n'en laisse rien au journal des erreurs qui permette de les rouvrir.
 *
 * Tout se joue en transaction annulée par tearDown(), la base de dev étant partagée.
 *
 * Lancement : dev/test package=mail file=OptInByEmail
 */
class OptInByEmailTest extends \dev\TransactionTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	/** Une empreinte de l'ancienne forme, telle qu'un e-mail la porte : sa valeur ne compte pas */
	const LEGACY = '1234567890';

	protected \structure\Structure $eStructure;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(self::STRUCTURE);

	}

	protected function getTransactionModel(): \ModuleModel {
		return Contact::model();
	}

	public function setUp(): void {

		parent::setUp();

		\user\ThrottleLib::clear('contact-ip', getIp());

	}

	public function tearDown(): void {

		\user\ThrottleLib::clear('contact-ip', getIp());

		parent::tearDown();

	}

	/** Une adresse que rien ne prouve peut être celle d'un autre : un poste n'en inscrit que cinq par heure. */
	public function testUnprovenConsentIsLimited(): void {

		for($i = 1; $i <= \user\ThrottleLib::LIMIT_CONTACT_IP; $i++) {
			$this->assertEquals(\ViewAction::class, $this->post('optin-'.uniqid().'@example.org'), 'inscription '.$i);
		}

		$email = 'optin-'.uniqid().'@example.org';

		$this->assertEquals(\FailAction::class, $this->post($email), 'l\'inscription de trop est refusée');
		$this->assertEquals(0, Contact::model()->whereStructure($this->eStructure)->whereEmail($email)->count(), 'et n\'inscrit personne');

		$rewritten = $this->getLink($email);
		unset($rewritten['key']);

		$this->assertEquals(\FailAction::class, $this->post(NULL, $rewritten + ['key' => '']), 'une adresse chiffrée sans preuve compte comme une adresse tapée');

		$emailRefusing = 'optin-'.uniqid().'@example.org';
		ContactLib::updateOptInByEmail($this->eStructure, $emailRefusing, TRUE);

		$this->assertEquals(\ViewAction::class, $this->post($emailRefusing, ['consent' => '0']), 'un désabonnement passe toujours');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($emailRefusing), 'et s\'enregistre');

		$emailProven = $this->createRefusal();

		$this->assertEquals(\ViewAction::class, $this->post(NULL, $this->getLink($emailProven)), 'le lien d\'un e-mail passe toujours');
		$this->assertEquals([TRUE, TRUE], $this->getOptIn($emailProven), 'et s\'enregistre');

	}

	public function testInvalidAddressRefused(): void {

		foreach(['pas une adresse', 'jean@exemple', ''] as $email) {

			$this->assertEquals(\FailAction::class, $this->post($email), 'l\'adresse « '.$email.' » est refusée');

			$this->assertEquals(0, Contact::model()
				->whereStructure($this->eStructure)
				->whereEmail($email)
				->count(), 'aucun contact n\'est créé pour l\'adresse « '.$email.' »');

		}

	}

	public function testValidAddressRegistered(): void {

		$email = 'optin-'.uniqid().'@example.org';

		$this->assertEquals(\ViewAction::class, $this->post(strtoupper($email)), 'une adresse valide est acceptée');

		$eContact = Contact::model()
			->select(['email', 'optIn', 'newsletter'])
			->whereStructure($this->eStructure)
			->whereEmail($email)
			->get();

		$this->assertTrue($eContact->notEmpty(), 'le contact est créé, l\'adresse ramenée en minuscules');
		$this->assertEquals($email, $eContact['email'], 'l\'adresse enregistrée est en minuscules');
		$this->assertTrue($eContact['optIn'], 'le contact accepte les communications');

	}

	public function testTypedConsentKeepsRefusal(): void {

		$email = $this->createRefusal();

		$this->assertEquals(\ViewAction::class, $this->post($email), 'la page répond comme à une adresse nouvelle');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($email), 'un accord tapé ne réabonne pas l\'adresse désabonnée');

	}

	public function testTypedRefusalIsRegistered(): void {

		$email = 'optin-'.uniqid().'@example.org';

		ContactLib::updateOptInByEmail($this->eStructure, $email, TRUE);

		$this->assertEquals([TRUE, TRUE], $this->getOptIn($email), 'témoin : l\'adresse est abonnée');

		$this->assertEquals(\ViewAction::class, $this->post($email, ['consent' => '0']), 'le refus tapé est accepté');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($email), 'il désabonne aussitôt');

	}

	public function testMailLinkLiftsRefusal(): void {

		$email = $this->createRefusal();

		$this->assertEquals(\ViewAction::class, $this->post(NULL, $this->getLink($email)), 'le lien de l\'e-mail est accepté');
		$this->assertEquals([TRUE, TRUE], $this->getOptIn($email), 'la personne qui a reçu l\'e-mail se réabonne');

	}

	public function testMailLinkOfAnotherStructureKeepsRefusal(): void {

		$email = $this->createRefusal();

		$link = $this->getLink($email, \structure\StructureLib::getById(\structure\FixtureLib::F2));

		$this->assertEquals(\ViewAction::class, $this->post(NULL, $link), 'le lien est accepté comme une adresse tapée');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($email), 'l\'e-mail d\'une autre structure ne réabonne pas à celle-ci');

	}

	/** Les liens des e-mails déjà partis n'ont pas de preuve : ils désabonnent encore en un clic. */
	public function testLinkWithoutKeyStillUnsubscribes(): void {

		$email = 'optin-'.uniqid().'@example.org';

		ContactLib::updateOptInByEmail($this->eStructure, $email, TRUE);

		$input = ['input' => $this->getLink($email)['input']];

		$this->assertEquals(\ViewAction::class, $this->post(NULL, $input + ['consent' => '0']), 'le lien sans preuve est accepté');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($email), 'il désabonne');

		$this->assertEquals(\ViewAction::class, $this->post(NULL, $input), 'l\'accord reçoit la même réponse');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($email), 'mais ne réabonne pas');

	}

	/** Le chiffré d'une adresse se réécrit en celui d'une autre de même longueur, sans le secret (`main\CryptSignatureTest`). */
	public function testRewrittenLinkKeepsRefusal(): void {

		$suffix = substr(uniqid(), -6);

		$victim = 'v'.$suffix.'@example.org';
		$attacker = 'a'.$suffix.'@example.org';

		$this->createRefusal($victim);

		$link = $this->getLink($attacker);
		$raw = base64_decode($link['input']);

		$link['input'] = base64_encode((substr($raw, 0, 16) ^ substr($attacker, 0, 16) ^ substr($victim, 0, 16)).substr($raw, 16));

		$this->assertEquals($victim, \main\CryptLib::decrypt($link['input'], 'mail'), 'témoin : le lien réécrit désigne l\'autre adresse');

		$this->assertEquals(\ViewAction::class, $this->post(NULL, $link), 'le lien réécrit reçoit la même réponse');
		$this->assertEquals([FALSE, FALSE], $this->getOptIn($victim), 'mais ne réabonne pas l\'autre adresse');

	}

	/** Le contact d'une personne qui s'est désabonnée. */
	private function createRefusal(?string $email = NULL): string {

		$email ??= 'optin-'.uniqid().'@example.org';

		ContactLib::updateOptInByEmail($this->eStructure, $email, TRUE);
		ContactLib::updateOptInByEmail($this->eStructure, $email, FALSE);

		$this->assertEquals([FALSE, FALSE], $this->getOptIn($email), 'témoin : l\'adresse s\'est désabonnée');

		return $email;

	}

	/** Les arguments du lien que porte un e-mail envoyé à cette adresse, lus dans le lien lui-même. */
	private function getLink(string $email, \structure\Structure $eStructure = new \structure\Structure()): array {

		preg_match('/href="([^"]+)"/', ContactUi::unsubscribe($eStructure->notEmpty() ? $eStructure : $this->eStructure, $email), $matches);

		parse_str(parse_url(html_entity_decode($matches[1]), PHP_URL_QUERY), $query);

		return $query;

	}

	private function getOptIn(string $email): array {

		$eContact = Contact::model()
			->select(['optIn', 'newsletter'])
			->whereStructure($this->eStructure)
			->whereEmail($email)
			->get();

		return $eContact->empty() ? [] : [$eContact['optIn'], $eContact['newsletter']];

	}

	public function testSentLegacyLinkUnsubscribes(): void {

		// Les formes parties dans les e-mails : l'adresse chiffrée encodée pour l'URL, et telle quelle avant le 2026-10-14,
		// avec un « + » en son sein puis en tête, d'où une lecture qui retire les espaces le perdrait
		foreach([
			'encodée' => [TRUE, '/.\+/'],
			'telle quelle' => [FALSE, '/^[^+].*\+/'],
			'telle quelle, « + » en tête' => [FALSE, '/^\+/']
		] as $form => [$isEncoded, $pattern]) {

			[$eContact, $input] = $this->createSent($this->eStructure, $isEncoded, $pattern);
			[$eContactOther] = $this->createSent($this->eStructure, $isEncoded);

			// Ce que le navigateur envoie du lien reçu : un « + » non encodé arrive en espace
			parse_str('input='.($isEncoded ? urlencode($input) : $input), $query);

			$this->assertEquals($isEncoded, $query['input'] === $input, 'témoin : seule la forme encodée arrive intacte');

			$this->assertEquals(\ViewAction::class, $this->open($query['input'])[0], 'le lien s\'ouvre, adresse '.$form);
			$this->assertTrue($this->getContact($eContact)['newsletter'], 'ouvrir le lien n\'écrit rien, adresse '.$form);

			$this->assertEquals(\ViewAction::class, $this->postLegacy($query['input'], '0', $this->eStructure), 'la désinscription est acceptée, adresse '.$form);

			$this->assertFalse($this->getContact($eContact)['optIn'], 'le consentement est retiré, adresse '.$form);
			$this->assertFalse($this->getContact($eContact)['newsletter'], 'les communications sont coupées, adresse '.$form);
			$this->assertTrue($this->getContact($eContactOther)['newsletter'], 'l\'autre destinataire reste abonné, adresse '.$form);

		}

	}

	public function testSentLegacyLinkHidesTheAddress(): void {

		[$eContact, $input] = $this->createSent($this->eStructure);

		[, $data] = $this->open($input);
		$this->assertFalse(property_exists($data, 'email'), 'l\'ancien lien ne donne pas l\'adresse à l\'écran');

		[, $data] = $this->open($input, $this->eStructure->getChecksum());
		$this->assertEquals($eContact['email'], $data->email, 'témoin : le lien d\'aujourd\'hui la donne');

	}

	public function testALinkStaysOutOfTheErrorLog(): void {

		[, $input] = $this->createSent($this->eStructure);

		$path = 'www.ouvretaferme.org/optIn/'.$this->eStructure['id'].'/';

		\dev\ErrorPhpLib::resetHiddenParameters();
		$this->open($input);

		try {

			$this->assertEquals(\dev\ErrorPhpLib::HIDDEN_VALUE, \dev\ErrorPhpLib::hideSecret('get', 'input', $input), 'la page cache l\'adresse chiffrée');

			$this->assertEquals(
				$path.self::LEGACY.'?input='.\dev\ErrorPhpLib::HIDDEN_VALUE,
				\dev\ErrorPhpLib::hideSecretInUrls($path.self::LEGACY.'?input='.urlencode($input)),
				'un ancien lien perd son adresse chiffrée, sans laquelle son empreinte n\'ouvre rien'
			);

			$this->assertEquals(
				$path.\dev\ErrorPhpLib::HIDDEN_VALUE,
				\dev\ErrorPhpLib::hideSecretInUrls($path.$this->eStructure->getChecksum()),
				'un lien d\'aujourd\'hui perd son empreinte'
			);

		} finally {
			\dev\ErrorPhpLib::resetHiddenParameters();
		}

	}

	public function testLegacyLinkOnlyUnsubscribes(): void {

		[$eContact, $input] = $this->createSent($this->eStructure);

		$this->assertEquals(\ViewAction::class, $this->postLegacy($input, '0', $this->eStructure), 'témoin : la désinscription est acceptée');
		$this->assertEquals(\NotExpectedAction::class, $this->postLegacy($input, '1', $this->eStructure), 'l\'abonnement est refusé');
		$this->assertFalse($this->getContact($eContact)['newsletter'], 'la personne reste désinscrite');

	}

	public function testLegacyLinkNeverSentIsRefused(): void {

		[$eContact, $input] = $this->createSent($this->eStructure);

		$this->assertEquals(\ViewAction::class, $this->open($input)[0], 'témoin : le lien envoyé s\'ouvre');
		$this->assertEquals(\NotExpectedAction::class, $this->open($input, '1234567891')[0], 'la même adresse sous une autre empreinte est refusée');

		// La même adresse chiffrée une seconde fois : le lien est bien formé, mais aucun e-mail ne le porte
		$forged = \main\CryptLib::encrypt($eContact['email'], 'mail');

		$this->assertEquals(\NotExpectedAction::class, $this->open($forged)[0], 'le lien ne s\'ouvre pas');
		$this->assertEquals(\NotExpectedAction::class, $this->postLegacy($forged, '0', $this->eStructure), 'la désinscription est refusée');
		$this->assertTrue($this->getContact($eContact)['newsletter'], 'la personne reste abonnée');

		$this->assertEquals(\NotExpectedAction::class, $this->open(NULL)[0], 'l\'ancien lien sans adresse ne s\'ouvre pas');
		$this->assertEquals(\NotExpectedAction::class, $this->open('illisible')[0], 'une adresse qui ne se déchiffre pas est refusée');
		$this->assertEquals(\NotExpectedAction::class, $this->execute('GET', '/optIn/{structure}/{checksum}', [
			'structure' => $this->eStructure['id'],
			'checksum' => self::LEGACY,
			'input' => [$input]
		]), 'une liste au lieu de l\'adresse est refusée');

		// Le vecteur du chiffrement réécrit : l'adresse se déchiffre en octets quelconques, que la base refuserait en levant
		$rewritten = base64_encode(str_repeat(chr(255), 16).substr(base64_decode($input), 16));

		$this->assertTrue(\main\CryptLib::decrypt($rewritten, 'mail') !== NULL, 'témoin : l\'adresse réécrite se déchiffre');
		$this->assertEquals(\NotExpectedAction::class, $this->open($rewritten)[0], 'une adresse réécrite est refusée');

	}

	public function testLegacyLinkSentToSomeoneElseIsRefused(): void {

		[$eContact] = $this->createSent($this->eStructure);
		$eContactOther = $this->createContact($this->eStructure, 'other-'.uniqid().'@example.org');

		// Un lien au nom d'une personne, recopié dans un e-mail reçu par une autre
		$input = \main\CryptLib::encrypt($eContactOther['email'], 'mail');
		$this->createEmail($eContact, urlencode($input));

		$this->assertEquals(\NotExpectedAction::class, $this->postLegacy($input, '0', $this->eStructure), 'le lien est refusé');
		$this->assertTrue($this->getContact($eContactOther)['newsletter'], 'la personne nommée par le lien reste abonnée');

		$this->createEmail($eContactOther, urlencode($input));

		$this->assertEquals(\ViewAction::class, $this->postLegacy($input, '0', $this->eStructure), 'témoin : il est accepté une fois l\'e-mail reçu par elle');

	}

	public function testCurrentLinkSetsBothChoices(): void {

		[$eContact] = $this->createSent($this->eStructure);

		foreach(['0' => FALSE, '1' => TRUE] as $consent => $expected) {

			$action = $this->execute('POST', 'doUpdateOptInByEmail', [
				'id' => $this->eStructure['id'],
				'checksum' => $this->eStructure->getChecksum(),
				'consent' => (string)$consent
			] + ContactLib::getOptInArguments($this->eStructure, $eContact['email']));

			$this->assertEquals(\ViewAction::class, $action, 'le lien d\'aujourd\'hui est accepté, choix '.$consent);
			$this->assertEquals($expected, $this->getContact($eContact)['newsletter'], 'le choix '.$consent.' est enregistré');

		}

	}

	public function testLegacyLinkOfAnotherStructureIsRefused(): void {

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		[$eContact, $input] = $this->createSent($this->eStructure);

		// La même personne est aussi abonnée à l'autre structure
		$eContactOther = $this->createContact($eStructureOther, $eContact['email']);

		$this->assertEquals(\NotExpectedAction::class, $this->postLegacy($input, '0', $eStructureOther), 'le lien d\'une structure est refusé chez une autre');
		$this->assertTrue($this->getContact($eContactOther)['newsletter'], 'l\'abonnement à l\'autre structure ne bouge pas');

		$this->assertEquals(\ViewAction::class, $this->postLegacy($input, '0', $this->eStructure), 'témoin : il est accepté chez la sienne');

	}

	private function createContact(\structure\Structure $eStructure, string $email): Contact {

		$eContact = new Contact([
			'structure' => $eStructure,
			'email' => $email,
			'optIn' => TRUE,
			'newsletter' => TRUE,
		]);

		Contact::model()->insert($eContact);

		return $eContact;

	}

	/**
	 * Un contact abonné et l'e-mail qu'il a reçu avant le 2026-10-21, son lien de désinscription au pied.
	 *
	 * @return array{0: Contact, 1: string} Le contact et l'adresse chiffrée du lien
	 */
	private function createSent(\structure\Structure $eStructure, bool $isEncoded = TRUE, string $pattern = '//'): array {

		$eContact = $this->createContact($eStructure, 'sent-'.uniqid().'@example.org');

		// Le vecteur du chiffrement est tiré au hasard : on recommence jusqu'à la forme demandée, une fois sur 64 au moins
		do {
			$input = \main\CryptLib::encrypt($eContact['email'], 'mail');
		} while(preg_match($pattern, $input) !== 1);

		$this->createEmail($eContact, $isEncoded ? urlencode($input) : $input);

		return [$eContact, $input];

	}

	/** Un e-mail reçu par ce contact, dont le pied porte un ancien lien : `$input` tel qu'il y est écrit */
	private function createEmail(Contact $eContact, string $input): void {

		$link = \Lime::getUrl().'/optIn/'.$eContact['structure']['id'].'/'.self::LEGACY.'?input='.$input;

		$eEmail = new Email([
			'structure' => $eContact['structure'],
			'contact' => $eContact,
			'subject' => 'Les légumes de la semaine',
			'html' => '<p>Bonjour</p><p><a href="'.encode($link).'">'.encode($link).'</a></p>',
			'text' => 'Bonjour',
			'fromEmail' => 'structure@example.org',
			'fromName' => 'La structure',
			'to' => $eContact['email'],
			'hasAttachment' => FALSE,
			'status' => Email::DELIVERED,
		]);

		Email::model()->insert($eEmail);

	}

	private function getContact(Contact $eContact): Contact {

		return Contact::model()
			->select(['optIn', 'newsletter'])
			->whereId($eContact['id'])
			->get();

	}

	/**
	 * La page publique ouverte par le lien.
	 *
	 * @return array{0: string, 1: \stdClass} La classe de l'action levée et les données de la page
	 */
	private function open(?string $input, string $checksum = self::LEGACY): array {

		$data = new \stdClass();

		$get = [
			'structure' => $this->eStructure['id'],
			'checksum' => $checksum,
		];

		if($input !== NULL) {
			$get['input'] = $input;
		}

		return [$this->execute('GET', '/optIn/{structure}/{checksum}', $get, $data), $data];

	}

	private function postLegacy(string $input, string $consent, \structure\Structure $eStructure): string {

		return $this->execute('POST', 'doUpdateOptInByEmail', [
			'id' => $eStructure['id'],
			'checksum' => self::LEGACY,
			'input' => $input,
			'consent' => $consent
		]);

	}

	/**
	 * Le formulaire de la page publique, posté par une personne sans compte, rendu en classe de l'action levée.
	 */
	private function post(?string $email, array $input = []): string {

		if($email !== NULL) {
			$input['email'] = $email;
		}

		return $this->execute('POST', 'doUpdateOptInByEmail', $input + [
			'id' => $this->eStructure['id'],
			'checksum' => $this->eStructure->getChecksum(),
			'consent' => '1'
		]);

	}

	private function execute(string $method, string $name, array $input, \stdClass $data = new \stdClass()): string {

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = ($method === 'GET') ? [$input, [], $input] : [[], $input, $input];

		try {

			return \structure\StructureLib::keepConnection(function() use ($name, $data) {
				\Page::execute([['mail/contact', $name, [], NULL]], $data);
				return 'aucune action';
			});

		} catch(\Action $action) {
			return get_class($action);
		} finally {
			$requestMethod->setValue(NULL, $requestMethodInitial);
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
		}

	}

}
?>
