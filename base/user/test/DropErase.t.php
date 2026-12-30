<?php
namespace user;

/**
 * Ce qui s'efface d'un compte à sa fermeture (`DropLib::closeNow()`), et par le script qui reprend les comptes fermés
 * avant lui : le nom, le prénom, le SIRET, les coordonnées, la photo, l'avatar, le nom d'entreprise, le mot de passe et
 * l'adresse e-mail, ancien identifiant de connexion compris. La fiche client d'une structure garde son nom et ses
 * coordonnées.
 *
 * Tout se joue dans la transaction de `TransactionTest`. Les médias sont des lignes sans fichier : ce qui se lit est leur
 * passage en DELETED, que `MediaLib::deleteFiles()` et le nettoyage de nuit attendent pour retirer le fichier.
 *
 * Lancement : dev/test package=user file=DropErase
 */
class DropEraseTest extends \dev\TransactionTest {

	const string PHOTO = 'zztestdroperasephotj';
	const string IMAGE = 'zztestdroperaseimagj';
	const string MODEL = 'zztestdroperasemodeb';

	const array VALUES = [
		'phone' => '0601020304',
		'legalName' => 'zzTest entreprise',
		'invoiceCountry' => UserSetting::FR, 'invoiceStreet1' => '1 rue du Test', 'invoiceStreet2' => 'Bâtiment A', 'invoicePostcode' => '63000', 'invoiceCity' => 'Clermont-Ferrand',
		'deliveryCountry' => UserSetting::FR, 'deliveryStreet1' => '2 rue du Test', 'deliveryStreet2' => 'Bâtiment B', 'deliveryPostcode' => '69000', 'deliveryCity' => 'Lyon',
		'vignette' => self::PHOTO.'#000000001'
	];

	/**
	 * Ce qu'un compte fermé garde, `lastName` par son libellé (`DropLib::closeNow()`). Une colonne neuve de `user\User` se range ici ou dans `DropLib::PROPERTIES_ERASED`.
	 */
	const array KEPT = [
		'id', 'type', 'firstName', 'lastName', 'verified', 'visibility', 'status', 'referer', 'source', 'seen', 'seniority',
		'roleCustomer', 'roleProducer', 'roleConsultant', 'roleTeacher', 'nav', 'viewCommunitySeedling', 'onlineToday',
		'loggedAt', 'createdAt', 'ping', 'deletedAt', 'bounce'
	];

	const array NAME = ['zzTest', 'Fermeture'];
	const array FORGOTTEN = [NULL, 'Compte supprimé'];

	private \structure\Structure $eStructure;

	protected function getTransactionModel(): \ModuleModel {
		return User::model();
	}

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		// Migrée ici une fois, hors de toute transaction : la recopie qui y pose ses tables est du DDL
		\structure\FixtureLib::connect($this->eStructure, migrate: TRUE);

	}

	public function testEveryColumnIsDecided(): void {

		$properties = array_merge(DropLib::PROPERTIES_ERASED, self::KEPT);
		$propertiesUser = User::model()->getProperties();

		sort($properties);
		sort($propertiesUser);

		$this->assertEquals($propertiesUser, $properties, 'chaque colonne d\'un compte est soit effacée, soit gardée à sa fermeture');

	}

	public function testCloseErases(): void {

		$eUser = $this->createUser();
		$eCustomer = $this->createCustomer($eUser);

		DropLib::closeNow($eUser);

		$this->assertErased($eUser, self::FORGOTTEN);

		$this->assertEquals(\media\Media::DELETED, $this->getMediaStatus(self::PHOTO), 'la photo part du stockage');
		$this->assertEquals(['zzTest', 'Fermeture'], $this->getCustomerName($eCustomer), 'la fiche client garde son nom');

		$eCustomer = \selling\Customer::model()
			->select(['phone', 'deliveryCity'])
			->whereId($eCustomer)
			->get();

		$this->assertEquals(['0601020304', 'Lyon'], [$eCustomer['phone'], $eCustomer['deliveryCity']], 'la fiche client garde ses coordonnées');

	}

	public function testCloseErasesAvatar(): void {

		$eUser = $this->createUser();
		$this->createAvatar($eUser);

		DropLib::closeNow($eUser);

		$this->assertErased($eUser, self::FORGOTTEN);
		$this->assertFalse(UserAvatar::model()->whereUser($eUser)->exists(), 'l\'avatar disparait');
		$this->assertEquals(0, UserAvatarUpload::model()->whereUser($eUser)->whereHash('!=', NULL)->count(), 'aucun modèle téléversé ne reste');

		foreach([self::PHOTO => 'la photo mise de côté', self::IMAGE => 'l\'image de l\'avatar', self::MODEL => 'le modèle téléversé'] as $hash => $name) {
			$this->assertEquals(\media\Media::DELETED, $this->getMediaStatus($hash), $name.' part du stockage');
		}

	}

	public function testScriptErasesClosedOnly(): void {

		$eUserClosed = $this->createUser();
		$this->createAvatar($eUserClosed);
		// Tel que la fermeture laissait un compte avant ce script
		User::model()->update($eUserClosed, ['status' => User::CLOSED, 'email' => NULL, 'birthDate' => NULL, 'sex' => NULL]);

		// La suppression demandée court encore : le compte s'annule, il garde tout
		$eUserRequested = $this->createUser(media: FALSE);
		User::model()->update($eUserRequested, ['deletedAt' => '2030-01-01 00:00:00']);

		$script = require LIME_DIRECTORY.'/migration/2026-12-28-comptes-fermes-coordonnees.php';

		$this->assertFalse($script->check(), 'un compte fermé qui garde ses coordonnées rend le script à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'le script joué ne trouve plus rien');
		$this->assertErased($eUserClosed, self::NAME, siret: '12345678900012');
		$this->assertFalse(UserAvatar::model()->whereUser($eUserClosed)->exists(), 'l\'avatar disparait');
		$this->assertEquals(0, UserAvatarUpload::model()->whereUser($eUserClosed)->whereHash('!=', NULL)->count(), 'aucun modèle téléversé ne reste');

		$eUserRequested = $this->reload($eUserRequested);

		$this->assertEquals(['0601020304', 'Lyon', self::VALUES['vignette']], [$eUserRequested['phone'], $eUserRequested['deliveryCity'], $eUserRequested['vignette']], 'un compte dont la suppression court garde ses coordonnées et sa photo');

	}

	public function testCloseKeepsNoLogin(): void {

		$eUser = $this->createUser();
		$eUserAuth = $this->createAuth($eUser);

		DropLib::closeNow($eUser);

		$this->assertEquals([NULL, NULL, $eUser['id']], $this->getLogin($eUserAuth), 'l\'adresse ne reste ni en identifiant ni en archive, et la ligne garde son compte');

	}

	public function testScriptErasesLoginArchive(): void {

		$eUserClosed = $this->createUser();
		$eUserAuthClosed = $this->createAuth($eUserClosed);
		// Telle que la fermeture laissait la ligne avant ce script
		UserAuth::model()->update($eUserAuthClosed, ['user' => NULL, 'userArchive' => $eUserClosed, 'login' => NULL, 'loginArchive' => 'zztest.archive@example.org']);

		$eUserOpen = $this->createUser(media: FALSE);
		$eUserAuthOpen = $this->createAuth($eUserOpen);
		$login = $this->getLogin($eUserAuthOpen);

		$script = require LIME_DIRECTORY.'/migration/2026-12-28-comptes-fermes-ancien-identifiant.php';

		$this->assertFalse($script->check(), 'une adresse archivée rend le script à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'le script joué ne trouve plus rien');
		$this->assertEquals([NULL, NULL, $eUserClosed['id']], $this->getLogin($eUserAuthClosed), 'l\'adresse archivée est effacée');
		$this->assertEquals('zztest.connexion.'.$eUserOpen['id'].'@example.org', $login[0], 'le compte ouvert a un identifiant');
		$this->assertEquals($login, $this->getLogin($eUserAuthOpen), 'le compte ouvert garde son identifiant');

	}

	/**
	 * Le nom d'une personne sans compte, qui l'a gardé à son retrait, part cinq ans plus tard, au jour près. Un compte
	 * ouvert n'est jamais touché, même avec une vieille date.
	 */
	public function testForgetsAfterFiveYears(): void {

		$cases = [
			'fermé depuis cinq ans et un jour' => [User::CLOSED, 'NOW() - INTERVAL 5 YEAR - INTERVAL 1 DAY', self::FORGOTTEN],
			'fermé depuis cinq ans moins un jour' => [User::CLOSED, 'NOW() - INTERVAL 5 YEAR + INTERVAL 1 DAY', self::NAME],
			'ouvert' => [User::ACTIVE, 'NOW() - INTERVAL 6 YEAR', self::NAME]
		];

		$users = [];

		foreach($cases as $name => [$status, $deletedAt]) {
			$users[$name] = $this->createUser(media: FALSE);
			User::model()->update($users[$name], ['status' => $status, 'visibility' => User::PRIVATE, 'deletedAt' => new \Sql($deletedAt)]);
		}

		$eCustomer = $this->createCustomer($users['fermé depuis cinq ans et un jour']);
		$customer = $this->getCustomerName($eCustomer);

		UserLib::forgetClosed();

		foreach($cases as $name => [, , $expected]) {
			$eUser = $this->reload($users[$name]);
			$this->assertEquals($expected, [$eUser['firstName'], $eUser['lastName']], 'un compte '.$name);
		}

		$this->assertEquals(['zzTest', 'Fermeture'], $customer, 'la fiche client porte le nom');
		$this->assertEquals($customer, $this->getCustomerName($eCustomer), 'la fiche client garde son nom');

	}

	/**
	 * Une personne sans compte, qu'une structure a inscrite dans son équipe : son nom est la saisie de la structure.
	 */
	public function testCloseKeepsNameWithoutAccount(): void {

		$eUser = $this->createUser(media: FALSE);
		User::model()->update($eUser, ['visibility' => User::PRIVATE]);
		$eUser['visibility'] = User::PRIVATE;

		DropLib::closeNow($eUser);

		$this->assertErased($eUser, self::NAME);

	}

	public function testCloseErasesPassword(): void {

		$eUser = $this->createUser(media: FALSE);
		$eUserAuth = $this->createAuth($eUser);
		$this->setPassword($eUserAuth);

		DropLib::closeNow($eUser);

		$this->assertEquals([NULL, NULL, NULL], $this->getPassword($eUserAuth), 'ni mot de passe ni lien de réinitialisation ne reste');

	}

	/**
	 * Le script efface le nom et le mot de passe des comptes déjà fermés, et ni ceux d'une personne sans compte, ni ceux
	 * d'un compte ouvert ou dont la suppression court.
	 */
	public function testScriptErasesNameAndPassword(): void {

		$cases = [
			'fermé' => [['status' => User::CLOSED], self::FORGOTTEN, FALSE],
			'sans compte' => [['status' => User::CLOSED, 'visibility' => User::PRIVATE], self::NAME, TRUE],
			'en suppression' => [['deletedAt' => '2030-01-01 00:00:00'], self::NAME, TRUE],
			'ouvert' => [['status' => User::ACTIVE], self::NAME, TRUE]
		];

		$users = [];
		$auths = [];

		foreach($cases as $name => [$properties]) {

			$users[$name] = $this->createUser(media: FALSE);
			$auths[$name] = $this->createAuth($users[$name]);
			$this->setPassword($auths[$name]);

			User::model()->update($users[$name], $properties);

		}

		// Telle que la fermeture laissait la ligne de connexion avant ce script
		UserAuth::model()->update($auths['fermé'], ['user' => NULL, 'userArchive' => $users['fermé'], 'login' => NULL]);

		$script = require LIME_DIRECTORY.'/migration/2026-12-28-comptes-fermes-nom-mot-de-passe.php';

		$this->assertFalse($script->check(), 'un compte fermé qui garde son nom rend le script à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'le script joué ne trouve plus rien');

		foreach($cases as $name => [, $expected, $password]) {

			$eUser = $this->reload($users[$name]);

			$this->assertEquals([...$expected, '12345678900012'], [$eUser['firstName'], $eUser['lastName'], $eUser['siret']], 'un compte '.$name);
			$this->assertEquals($password ? ['zzTest', 'zzTest', '2030-01-01 00:00:00'] : [NULL, NULL, NULL], $this->getPassword($auths[$name]), 'le mot de passe d\'un compte '.$name);

		}

	}

	/**
	 * Le script efface le SIRET des comptes déjà fermés, et ni celui d'un compte ouvert, ni celui d'un compte dont la
	 * suppression court. La fiche client garde le sien.
	 */
	public function testScriptErasesSiret(): void {

		$cases = [
			'fermé' => [['status' => User::CLOSED], NULL],
			'en suppression' => [['deletedAt' => '2030-01-01 00:00:00'], '12345678900012'],
			'ouvert' => [['status' => User::ACTIVE], '12345678900012']
		];

		$users = [];

		foreach($cases as $name => [$properties]) {
			$users[$name] = $this->createUser(media: FALSE);
			User::model()->update($users[$name], $properties);
		}

		$eCustomer = $this->createCustomer($users['fermé']);
		\selling\Customer::model()->update($eCustomer, ['siret' => '12345678900012']);

		$script = require LIME_DIRECTORY.'/migration/2026-12-29-comptes-fermes-siret.php';

		$this->assertFalse($script->check(), 'un compte fermé qui garde son SIRET rend le script à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'le script joué ne trouve plus rien');

		foreach($cases as $name => [, $expected]) {
			$this->assertEquals($expected, $this->reload($users[$name])['siret'], 'le SIRET d\'un compte '.$name);
		}

		$this->assertEquals('12345678900012', \selling\Customer::model()->select('siret')->whereId($eCustomer)->getValue('siret'), 'la fiche client garde son SIRET');

	}

	private function setPassword(UserAuth $eUserAuth): void {

		// Écriture directe : build() refuserait ces valeurs, que rien ne vérifie ici
		UserAuth::model()->update($eUserAuth, ['password' => 'zzTest', 'passwordHash' => 'zzTest', 'hashExpirationDate' => '2030-01-01 00:00:00']);

	}

	private function getPassword(UserAuth $eUserAuth): array {

		$eUserAuth = UserAuth::model()
			->select(['password', 'passwordHash', 'hashExpirationDate'])
			->whereId($eUserAuth)
			->get();

		return [$eUserAuth['password'], $eUserAuth['passwordHash'], $eUserAuth['hashExpirationDate']];

	}

	private function getCustomerName(\selling\Customer $eCustomer): array {

		$eCustomer = \selling\Customer::model()
			->select(['firstName', 'lastName'])
			->whereId($eCustomer)
			->get();

		return [$eCustomer['firstName'], $eCustomer['lastName']];

	}

	private function createAuth(User $eUser): UserAuth {

		// Écriture directe : le décor veut une ligne de connexion sans mot de passe utilisable, que build() refuserait
		$eUserAuth = new UserAuth(['user' => $eUser, 'type' => UserAuth::BASIC, 'login' => 'zztest.connexion.'.$eUser['id'].'@example.org']);
		UserAuth::model()->insert($eUserAuth);

		return $eUserAuth;

	}

	/** L'identifiant, l'identifiant archivé et le compte de la ligne, ouvert ou fermé. */
	private function getLogin(UserAuth $eUserAuth): array {

		$eUserAuth = UserAuth::model()
			->select(['user', 'userArchive', 'login', 'loginArchive'])
			->whereId($eUserAuth)
			->get();

		return [$eUserAuth['login'], $eUserAuth['loginArchive'], $eUserAuth['user']['id'] ?? $eUserAuth['userArchive']['id']];

	}

	/** `$siret` est celui que garde un compte fermé avant que la fermeture ne l'efface. */
	private function assertErased(User $eUser, array $name, ?string $siret = NULL): void {

		$eUser = $this->reload($eUser);

		foreach(array_diff(DropLib::PROPERTIES_ERASED, ['siret']) as $property) {

			$value = $eUser[$property];

			$this->assertTrue($value instanceof \Element ? $value->empty() : $value === NULL, $property.' est effacé');

		}

		$this->assertEquals([...$name, $siret, User::CLOSED], [$eUser['firstName'], $eUser['lastName'], $eUser['siret'], $eUser['status']], 'le nom et le SIRET');

	}

	private function reload(User $eUser): User {

		return User::model()
			->select(array_unique(array_merge(DropLib::PROPERTIES_ERASED, ['id', 'firstName', 'lastName', 'siret', 'status'])))
			->whereId($eUser)
			->get();

	}

	private function createUser(bool $media = TRUE): User {

		$eUser = new User([
			'firstName' => 'zzTest',
			'lastName' => 'Fermeture',
			'email' => 'zztest.droperase.'.uniqid().'@example.org',
			'visibility' => User::PUBLIC,
			'roleCustomer' => TRUE,
			'roleProducer' => FALSE,
			'roleConsultant' => FALSE,
			'roleTeacher' => FALSE
		]);

		// Hors build() : le domaine réservé et uniqid() assurent ce que build() vérifierait de l'adresse.
		UserLib::create($eUser);

		// Écriture directe : `UserLib::update()` prévient les fiches client, et build() refuserait ce SIRET fictif.
		User::model()->update($eUser, self::VALUES + ['siret' => '12345678900012', 'birthDate' => '1980-01-01', 'sex' => User::FEMALE]);

		if($media) {
			$this->createMedia($eUser, 'user-vignette', self::PHOTO);
		}

		return $this->reload($eUser)->merge(['visibility' => User::PUBLIC]);

	}

	/**
	 * Un avatar qui remplace la photo, mise de côté, et qui montre un modèle téléversé.
	 */
	private function createAvatar(User $eUser): void {

		// Écritures directes : le décor veut ces hash exacts, sans fichier ni conversion
		$eUserAvatarUpload = new UserAvatarUpload(['user' => $eUser, 'hash' => self::MODEL, 'bakedIndex' => ['test' => 1], 'rules' => 1]);
		UserAvatarUpload::model()->insert($eUserAvatarUpload);

		$eUserAvatar = new UserAvatar([
			'user' => $eUser,
			'composition' => UserAvatarLib::getDefault(),
			'replacesPhoto' => TRUE,
			'photo' => self::VALUES['vignette'],
			'upload' => $eUserAvatarUpload
		]);
		UserAvatar::model()->insert($eUserAvatar);

		User::model()->update($eUser, ['vignette' => self::IMAGE.'#000000001']);

		$this->createMedia($eUser, 'user-vignette', self::IMAGE);
		$this->createMedia($eUser, 'user-avatar-upload', self::MODEL);

	}

	private function createMedia(User $eUser, string $type, string $hash): void {

		// Un média fictif, sans fichier : build() n'a rien à vérifier sur une ligne que seul le test lit
		$eMedia = new \media\Media([
			'user' => $eUser,
			'type' => $type,
			'hash' => $hash,
			'status' => \media\Media::ACTIVE
		]);

		\media\Media::model()->insert($eMedia);

	}

	private function getMediaStatus(string $hash): ?string {
		return \media\Media::model()->select('status')->whereHash($hash)->getValue('status');
	}

	private function createCustomer(User $eUser): \selling\Customer {
		return \selling\CustomerLib::createFromUser(UserLib::getById($eUser['id']), $this->eStructure);
	}

}
?>
