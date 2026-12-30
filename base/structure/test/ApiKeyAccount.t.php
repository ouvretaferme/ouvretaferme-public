<?php
namespace structure;

require_once __DIR__.'/ApiKeyAccountFixture.php';
require_once __DIR__.'/../../mail/test/RefusedMailFixture.php';

/**
 * Un compte banni ou fermé perd ses clés d'API et les applications qu'il a reliées, dans chaque structure,
 * comme un membre qui part (`ApiKeyRight.t.php`). Sans cela, la clé d'un compte que l'API refuse compterait sur
 * le quota de la structure, y passerait pour utilisable, et repartirait à la fin du bannissement.
 *
 * Un bannissement de la personne désactive aussi les applications dont elle est l'auteur. Un bannissement de la seule
 * adresse ne touche ni clé ni application.
 *
 * Une demande de suppression coupe les clés sans attendre la fermeture, et l'annonce à qui en a. La connexion à
 * l'application officielle, qui suit celle du site, ne tombe qu'à la fermeture, sur un compte privé aussi, et avec elle
 * les applications dont la personne est l'auteur.
 *
 * Ce que l'équipe lit et peut faire de ces applications depuis l'administration se juge dans `ApiKeyAccountAdmin.t.php`.
 *
 * Lancement : dev/test package=structure file=ApiKeyAccount
 */
class ApiKeyAccountTest extends \dev\ApiTest {

	use ApiKeyAccountFixture;
	use \mail\RefusedMailFixture;

	/** La personne du code témoin de testDepartureDoesNotLockTheCodeOfAnotherPerson(), qu'aucun compte ne porte. */
	const WITNESS_USER = 2000000000;

	/** Le code MySQL de « Lock wait timeout exceeded » */
	const LOCK_WAIT_TIMEOUT = 1205;

	public function testBanRevokesTheKeysOfEveryStructure(): void {

		$tokens = $this->createTokens($this->eUser);
		$eAccessTokenOther = $this->createToken($this->getAdmin(), $this->eStructure, \api\ClientLib::getPersonalClient());

		$this->ban(['user']);

		$this->assertRevoked($tokens, 'compte banni');
		$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessTokenOther), 'la clé d\'un autre administrateur de la structure reste');

	}

	public function testBanOfThePersonAndTheAddress(): void {

		$tokens = $this->createTokens($this->eUser);

		$this->ban(['user', 'ip']);

		$this->assertRevoked($tokens, 'personne et adresse');

	}

	/** Une clé restée dans une structure que la personne a quittée tombe aussi. */
	public function testBanRevokesTheKeyOfALeftStructure(): void {

		$tokens = $this->createTokens($this->eUser);

		// Hors MemberLib, qui révoque au départ : la clé est celle d'un départ antérieur à cette révocation
		Member::model()
			->whereUser($this->eUser)
			->whereStructure($this->eStructureOther)
			->delete();

		$this->assertFalse(Member::model()->whereUser($this->eUser)->whereStructure($this->eStructureOther)->exists(), 'contrôle : la personne a quitté l\'autre structure');

		$this->ban(['user']);

		$this->assertRevoked($tokens, 'structure quittée');

	}

	public function testEndOfTheBanRevivesNoKey(): void {

		$tokens = $this->createTokens($this->eUser);

		$this->ban(['user']);

		$eBan = \user\Ban::model()
			->select(\user\Ban::getSelection())
			->whereUser($this->eUser)
			->get();

		$this->assertTrue(\user\BanLib::isBanned($this->eUser, self::IP), 'contrôle : le compte est banni');

		\user\BanLib::changeBanDuration($eBan, 0);

		$this->assertFalse(\user\BanLib::isBanned($this->eUser, self::IP), 'contrôle : le bannissement est fini');
		$this->assertTrue(MemberLib::isAdmin($this->eUser, $this->eStructure), 'contrôle : la personne administre encore la structure');
		$this->assertRevoked($tokens, 'bannissement fini');

	}

	/** L'application cesse d'appeler partout où une autre personne l'a autorisée, sans un geste des structures. */
	public function testBanDisablesTheApplicationsOfTheAuthor(): void {

		$eClient = $this->createClient($this->eUser);
		$eClientSecond = $this->createClient($this->eUser);

		$tokens = [
			'première application' => $this->createToken($this->getAdmin(), $this->eStructure, $eClient),
			'première application, autre structure' => $this->createToken($this->getAdmin(), $this->eStructureOther, $eClient),
			'seconde application' => $this->createToken($this->getAdmin(), $this->eStructure, $eClientSecond),
		];

		$others = [
			'application d\'une autre personne' => $this->createClient($this->getAdmin()),
			'application créée par l\'équipe' => $this->createClient(),
		];

		$tokensOther = array_map(fn(\api\Client $eClientOther) => $this->createToken($this->getAdmin(), $this->eStructure, $eClientOther), $others);

		$this->ban(['user']);

		$this->assertEquals([\api\Client::DISABLED, \api\Client::DISABLED], [$this->getStatus($eClient), $this->getStatus($eClientSecond)], 'les deux applications de la personne sont désactivées');

		foreach($tokens as $token => $eAccessToken) {
			$this->assertEquals([TRUE, self::NOW], $this->getRevocation($eAccessToken), $token.' : l\'accès donné par un autre administrateur est révoqué');
		}

		foreach($others as $other => $eClientOther) {
			$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClientOther), $other.' : reste active');
			$this->assertEquals([FALSE, NULL], $this->getRevocation($tokensOther[$other]), $other.' : garde son accès');
		}

	}

	/** L'équipe réactive l'application, et chaque structure l'autorise de nouveau. */
	public function testEndOfTheBanRevivesNoApplication(): void {

		$eClient = $this->createClient($this->eUser);
		$eAccessToken = $this->createToken($this->getAdmin(), $this->eStructure, $eClient);

		$this->ban(['user']);

		$eBan = \user\Ban::model()
			->select(\user\Ban::getSelection())
			->whereUser($this->eUser)
			->get();

		\user\BanLib::changeBanDuration($eBan, 0);

		$this->assertFalse(\user\BanLib::isBanned($this->eUser, self::IP), 'contrôle : le bannissement est fini');
		$this->assertEquals(\api\Client::DISABLED, $this->getStatus($eClient), 'l\'application reste désactivée');

		\api\ClientLib::enable(\api\ClientLib::getById($eClient['id'])->validate('acceptEnable'));

		$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClient), 'l\'équipe la réactive');
		$this->assertEquals([TRUE, self::NOW], $this->getRevocation($eAccessToken), 'l\'accès de la structure reste révoqué');

	}

	/** Deux membres de l'équipe ont la page ouverte : le second geste ne coupe pas les autorisations données depuis le premier. */
	public function testSecondRevivalKeepsTheAccessGivenSinceTheFirst(): void {

		$eClient = $this->createClient($this->eUser);
		\api\ClientLib::disable(\api\ClientLib::getById($eClient['id']));

		$eClientFirst = \api\ClientLib::getById($eClient['id']);
		$eClientSecond = clone $eClientFirst;

		\api\ClientLib::enable($eClientFirst);

		$eAccessToken = $this->createToken($this->getAdmin(), $this->eStructure, $eClient);
		$states = \ModuleModel::getTransactionStates();

		$fw = new \FailWatch();
		\api\ClientLib::enable($eClientSecond);

		$this->assertEquals(['Client::enabledElsewhere'], array_column($fw->get(), 1), 'le second geste est refusé');
		$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessToken), 'l\'accès donné depuis le premier reste');
		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'le refus rend la transaction de l\'appelant telle quelle');

	}

	public function testGoneAuthorIsRefusedAndRevivalGivesNoAccessBack(): void {

		$cases = [
			'auteur banni' => fn() => $this->ban(['user']),
			'compte fermé' => fn() => \user\DropLib::closeNow($this->eUser),
		];

		foreach($cases as $case => $leave) {

			$this->eUser = $this->createUser(\user\User::PUBLIC);
			$eClient = $this->createClient($this->eUser);

			$leave();

			$eAccessToken = $this->createToken($this->getAdmin(), $this->eStructure, $eClient);
			$states = \ModuleModel::getTransactionStates();

			$fw = new \FailWatch();
			\api\ClientLib::enable(\api\ClientLib::getById($eClient['id']));

			$this->assertEquals(['Client::requesterGone'], array_column($fw->get(), 1), $case.' : la réactivation est refusée');
			$this->assertEquals(\api\Client::DISABLED, $this->getStatus($eClient), $case.' : l\'application reste désactivée');
			$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessToken), $case.' : le refus n\'écrit rien');
			$this->assertEquals($states, \ModuleModel::getTransactionStates(), $case.' : le refus rend la transaction de l\'appelant telle quelle');

		}

		$this->eUser = $this->createUser(\user\User::PUBLIC);
		$eClient = $this->createClient($this->eUser);
		\api\ClientLib::disable(\api\ClientLib::getById($eClient['id']));

		// L'accès et son renouvellement qu'un échange commencé avant la désactivation laisse en base
		$eAccessToken = $this->createToken($this->getAdmin(), $this->eStructure, $eClient);
		$this->createRefreshToken($eAccessToken);

		$fw = new \FailWatch();
		\api\ClientLib::enable(\api\ClientLib::getById($eClient['id']));

		$this->assertTrue($fw->ok(), 'auteur présent : la réactivation passe : '.$fw);
		$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClient), 'auteur présent : l\'application est active');
		$this->assertEquals([TRUE, self::NOW], $this->getRevocation($eAccessToken), 'l\'accès resté en base est révoqué');
		$this->assertTrue(\api\RefreshToken::model()->select('revoked')->whereAccessToken($eAccessToken)->get()['revoked'], 'son renouvellement aussi');

	}

	public function testVanishedApplicationIsNotRevived(): void {

		$eClient = $this->createClient();
		\api\ClientLib::disable(\api\ClientLib::getById($eClient['id']));

		$eClientStale = \api\ClientLib::getById($eClient['id']);

		// Aucun geste n'efface une application : seul `ClientLib::cleanDynamic()` le fait, pour celles qui se sont enregistrées seules
		\api\Client::model()->whereId($eClient)->delete();

		$fw = new \FailWatch();
		\api\ClientLib::enable($eClientStale);

		$this->assertEquals(['Client::enabledElsewhere'], array_column($fw->get(), 1));

	}

	/**
	 * Le demandeur lit « Accordée » sur sa demande : seule cette pastille lui dit que son application n'appelle plus, que
	 * l'équipe l'ait désactivée ou qu'un bannissement l'ait fait.
	 */
	public function testRequesterReadsThatTheApplicationIsDisabled(): void {

		$cases = [
			'active' => [FALSE, fn(\api\Client $eClient) => NULL],
			'désactivée par l\'équipe, ou remplacée' => [TRUE, fn(\api\Client $eClient) => \api\ClientLib::disable($eClient)],
			'bannissement fini' => [TRUE, function(\api\Client $eClient): void {

				$this->ban(['user']);

				\user\BanLib::changeBanDuration(\user\Ban::model()
					->select(\user\Ban::getSelection())
					->whereUser($this->eUser)
					->get(), 0);

			}],
		];

		foreach($cases as $case => [$expected, $prepare]) {

			$this->eUser = $this->createUser(\user\User::PUBLIC);

			$prepare($this->createClient($this->eUser));

			$thrown = $this->replayPage('/api/demandes', NULL, 'GET', \user\UserLib::getById($this->eUser), []);

			$this->assertTrue($thrown instanceof \ViewAction, $case.' : la page s\'ouvre, lu : '.$this->describeThrown($thrown));

			$html = $this->renderReplayed($thrown, 'api/request', '/api/demandes');

			$this->assertTrue(str_contains($html, s("Accordée")), $case.' : contrôle, la demande est accordée');
			$this->assertEquals($expected, str_contains($html, \api\ClientUi::getDisabledBadge()), $case.' : la pastille « Désactivée »');

		}

		// Une demande sans application n'a rien à en dire
		$this->eUser = $this->createUser(\user\User::PUBLIC);
		$this->createRequest($this->eUser);

		$html = $this->renderReplayed($this->replayPage('/api/demandes', NULL, 'GET', \user\UserLib::getById($this->eUser), [], rethrow: TRUE), 'api/request', '/api/demandes');

		$this->assertFalse(str_contains($html, \api\ClientUi::getDisabledBadge()), 'en attente : aucune pastille');

	}

	/** La connexion à l'application officielle, qui suit celle du site, vit jusqu'à la fermeture. */
	public function testCloseRequestRevokesTheKeysAndCancelRevivesNone(): void {

		$tokens = $this->createTokens($this->eUser);
		$eAccessTokenOther = $this->createToken($this->getAdmin(), $this->eStructure, \api\ClientLib::getPersonalClient());
		$eAccessTokenOfficial = $this->createToken($this->eUser, new Structure(), $this->createClient(isOfficial: TRUE));

		$fw = new \FailWatch();

		$this->assertTrue($this->requestClose(), 'la demande passe : '.$fw);

		$this->assertTrue($this->getDeletedAt() !== NULL, 'contrôle : la suppression est demandée');
		$this->assertRevoked($tokens, 'suppression demandée');
		$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessTokenOther), 'la clé d\'un autre administrateur de la structure reste');
		$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessTokenOfficial), 'la connexion à l\'application officielle reste');

		$this->assertTrue(\user\DropLib::cancelClose($this->eUser), 'l\'annulation passe : '.$fw);

		$this->assertEquals(NULL, $this->getDeletedAt(), 'contrôle : la suppression est annulée');
		$this->assertRevoked($tokens, 'suppression annulée');

	}

	/** Une application autorisée à l'instant n'a que son code, que l'échange changerait en jeton après la coupure. */
	public function testCloseRequestRevokesTheCodeNotYetExchanged(): void {

		$eAuthCode = $this->createAuthCode($this->eUser, $this->eStructure, $this->createClient());
		$eAuthCodeOfficial = $this->createAuthCode($this->eUser, new Structure(), $this->createClient(isOfficial: TRUE));

		$this->assertTrue($this->requestClose(), 'la demande passe');

		$this->assertTrue($this->isRevoked($eAuthCode), 'le code de l\'application est révoqué');
		$this->assertFalse($this->isRevoked($eAuthCodeOfficial), 'celui de l\'application officielle reste');

	}

	/**
	 * Un membre part sans verrouiller le code en attente d'une autre personne : `apiAuthCode` n'a pas d'index sur la
	 * personne, et une écriture filtrée sur elle garderait chaque ligne jusqu'à la fin de la transaction, qui est ici
	 * celle du test.
	 *
	 * Une seconde connexion valide un code témoin, puis l'écrit après le départ, la transaction encore ouverte.
	 */
	public function testDepartureDoesNotLockTheCodeOfAnotherPerson(): void {

		$mAuthCode = \api\AuthCode::model();
		$table = '`'.$mAuthCode->getDatabase().'`.`'.$mAuthCode->getTable().'`';

		$database = new \Database('api');

		// Un processus tué avant tearDown() laisse son témoin, que sa personne inexistante désigne. Il s'efface par son
		// id : un effacement filtré sur la personne verrouillerait lui aussi les codes de tout le monde.
		foreach($database->query('SELECT id FROM '.$table.' WHERE user = '.self::WITNESS_USER)->fetchAll(\PDO::FETCH_COLUMN) as $id) {
			$database->exec('DELETE FROM '.$table.' WHERE id = '.(int)$id);
		}

		// Hors du Lib, qui écrirait dans la transaction du test. L'échéance passée rend le témoin inutilisable.
		$database->exec('INSERT INTO '.$table.' (`code`, `client`, `user`, `reference`, `scopes`, `redirectUri`, `expiryDateTime`, `revoked`, `createdAt`) VALUES ('.$database->quote(bin2hex(random_bytes(64))).', 0, '.self::WITNESS_USER.', '.$this->eStructure['id'].', \'[]\', \'\', \'2020-01-01 00:00:00\', 0, \'2020-01-01 00:00:00\')');
		$this->witness = (int)$database->lastInsertId();

		$eAuthCode = $this->createAuthCode($this->eUser, $this->eStructure, $this->createClient());

		$eMember = Member::model()
			->select(Member::getSelection())
			->whereUser($this->eUser)
			->whereStructure($this->eStructure)
			->get();

		MemberLib::deleteInternal($eMember);

		$this->assertTrue($this->isRevoked($eAuthCode), 'le départ révoque le code du membre');
		$this->assertEquals(NULL, $this->lockConcurrently($database, $table), 'le code d\'une autre personne s\'écrit d\'une autre connexion');

		$mAuthCode->whereId($this->witness)->update(['revoked' => FALSE]);

		$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $this->lockConcurrently($database, $table), 'contrôle : la sonde voit un code que la transaction tient');

	}

	/**
	 * Le code d'erreur MySQL que la seconde connexion rencontre en écrivant le témoin, ou NULL si elle y parvient.
	 * L'écriture ne change rien à la ligne, elle n'en demande que le verrou.
	 */
	private function lockConcurrently(\Database $database, string $table): ?int {

		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		try {

			$database->exec('UPDATE '.$table.' SET revoked = revoked WHERE id = '.$this->witness);

			return NULL;

		} catch(\QueryDatabaseException $e) {

			if($e->getCode() !== self::LOCK_WAIT_TIMEOUT) {
				throw $e;
			}

			return self::LOCK_WAIT_TIMEOUT;

		}

	}

	public function testRefusedCloseRequestKeepsTheKeys(): void {

		$tokens = $this->createTokens($this->eUser);

		$fw = new \FailWatch();

		$this->assertFalse($this->requestClose(wrong: TRUE), 'un code faux est refusé');
		$this->assertEquals(['MailCode::code.invalid'], array_column($fw->get(), 1));
		$this->assertKept($tokens, 'code faux');

		// Hors Lib : une demande déjà faite dans un autre onglet, puis des clés créées pendant le délai
		\user\User::model()->update($this->eUser, ['deletedAt' => '2030-01-01 00:00:00']);

		$fw = new \FailWatch();

		$this->assertFalse($this->requestClose(), 'une seconde demande est refusée');
		$this->assertEquals(['User::closeRequested'], array_column($fw->get(), 1));
		$this->assertKept($tokens, 'seconde demande');

	}

	/** Une coupure en panne ne laisse pas un compte en cours de suppression avec ses clés. */
	public function testFailedRevocationWritesNoCloseRequest(): void {

		$tokens = $this->createTokens($this->eUser);

		$model = new \ReflectionProperty(\api\AccessTokenElement::class, 'model');
		$modelInitial = \api\AccessToken::model();

		$model->setValue(NULL, new class() extends \api\AccessTokenModel {

			public function update(...$arguments): int {
				throw new \Exception('Révocation interrompue');
			}

		});

		$message = NULL;

		try {
			$this->requestClose();
		} catch(\Exception $e) {
			$message = $e->getMessage();
		} finally {
			$model->setValue(NULL, $modelInitial);
		}

		// Ce que joue la page quand une exception remonte (`Route.php`)
		\ModuleModel::rollBackEverything();

		$this->assertEquals('Révocation interrompue', $message, 'contrôle : la révocation est interrompue');
		$this->assertEquals(NULL, $this->getDeletedAt(), 'aucune suppression n\'est demandée');
		$this->assertKept($tokens, 'révocation interrompue');

	}

	/** La fenêtre l'annonce à qui a une clé ou une application qui sert encore, sur ses deux adresses. */
	public function testCloseScreenTellsWhoHasAccess(): void {

		$eClient = $this->createClient();
		$eClientOfficial = $this->createClient(isOfficial: TRUE);

		$cases = [
			'sans clé' => [FALSE, fn(\user\User $eUser) => NULL],
			'une clé' => [TRUE, fn(\user\User $eUser) => $this->createToken($eUser, $this->eStructure, \api\ClientLib::getPersonalClient())],
			'une clé expirée' => [FALSE, fn(\user\User $eUser) => $this->createToken($eUser, $this->eStructure, \api\ClientLib::getPersonalClient(), expiry: '2020-01-01 00:00:00')],
			'une clé révoquée' => [FALSE, fn(\user\User $eUser) => \api\AccessTokenLib::revokeChain($this->createToken($eUser, $this->eStructure, \api\ClientLib::getPersonalClient()))],
			'une application qui renouvelle encore son accès' => [TRUE, fn(\user\User $eUser) => $this->createRefreshToken($this->createToken($eUser, $this->eStructure, $eClient, expiry: '2020-01-01 00:00:00'))],
			'l\'application officielle seule' => [FALSE, fn(\user\User $eUser) => $this->createToken($eUser, new Structure(), $eClientOfficial)],
		];

		foreach($cases as $case => [$expected, $create]) {

			$eUser = $this->createUser(\user\User::PUBLIC);
			$create($eUser);

			foreach([['user/close', 'index'], ['user/settings', 'dropAccount']] as [$request, $name]) {

				$data = new \stdClass();
				$thrown = $this->replayPage($request, $name, 'GET', \user\UserLib::getById($eUser), [], data: $data);

				$this->assertTrue($thrown instanceof \ViewAction, $case.', '.$request.' : la page s\'ouvre, lu : '.$this->describeThrown($thrown));
				$this->assertEquals($expected, str_contains(new \user\DropUi()->close($data->eUserOnline, $data->eMailCode), s("vos clés d'API")), $case.', '.$request.' : la révocation est annoncée ou tue');

			}

		}

	}

	/** La fenêtre nomme les applications qui s'arrêteront pour toutes les structures, et tait celles qui le sont déjà. */
	public function testCloseScreenNamesTheApplicationsOfTheAuthor(): void {

		$cases = [
			'sans application' => [0, fn(\user\User $eUser) => NULL],
			'une application active' => [1, fn(\user\User $eUser) => $this->createClient($eUser)],
			'deux applications actives' => [2, function(\user\User $eUser): void {
				$this->createClient($eUser);
				$this->createClient($eUser);
			}],
			'une application désactivée' => [0, fn(\user\User $eUser) => \api\ClientLib::disable(\api\ClientLib::getById($this->createClient($eUser)['id']))],
			'une demande en attente' => [0, fn(\user\User $eUser) => $this->createRequest($eUser)],
		];

		foreach($cases as $case => [$expected, $create]) {

			$eUser = $this->createUser(\user\User::PUBLIC);
			$create($eUser);

			foreach([['user/close', 'index'], ['user/settings', 'dropAccount']] as [$request, $name]) {

				$data = new \stdClass();
				$thrown = $this->replayPage($request, $name, 'GET', \user\UserLib::getById($eUser), [], data: $data);

				$this->assertTrue($thrown instanceof \ViewAction, $case.', '.$request.' : la page s\'ouvre, lu : '.$this->describeThrown($thrown));
				$this->assertEquals($expected, substr_count(new \user\DropUi()->close($data->eUserOnline, $data->eMailCode), '<b>zzTest application tierce</b>'), $case.', '.$request.' : le nombre d\'applications nommées');

			}

		}

	}

	/** Le nom d'une application vient de la personne qui a déposé sa demande : la fenêtre l'affiche tel quel. */
	public function testCloseScreenEscapesTheNameOfTheApplication(): void {

		$eUser = $this->createUser(\user\User::PUBLIC);
		$eClient = $this->createClient($eUser);
		\api\Client::model()->whereId($eClient)->update(['name' => 'zzTest <i>serre</i>']);

		$data = new \stdClass();
		$this->replayPage('user/close', 'index', 'GET', \user\UserLib::getById($eUser), [], data: $data);

		$this->assertTrue(str_contains(new \user\DropUi()->close($data->eUserOnline, $data->eMailCode), '<b>zzTest &lt;i&gt;serre&lt;/i&gt;</b>'));

	}

	/** L'e-mail de la demande part après la coupure, et dit ce que la personne avait avant elle. */
	public function testCloseMailTellsWhoHadAccess(): void {

		$this->expectRefusedMail();

		$devSendOnlyInitial = \mail\MailSetting::$devSendOnly;
		\util\CurlLib::setLocked(TRUE);

		try {

			foreach(['avec une clé' => TRUE, 'sans clé' => FALSE] as $case => $expected) {

				$this->eUser = $this->createUser(\user\User::PUBLIC);

				if($expected) {
					$this->createToken($this->eUser, $this->eStructure, \api\ClientLib::getPersonalClient());
				}

				\mail\MailSetting::$devSendOnly = [$this->eUser['email']];

				// `to` n'a pas d'index : la lecture part du dernier e-mail d'avant le geste
				$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

				$this->assertTrue($this->requestClose(), $case.' : la demande passe');

				$cEmail = \mail\Email::model()
					->select(['id', 'html'])
					->where('id', '>', $last)
					->whereTo($this->eUser['email'])
					->sort(['id' => SORT_ASC])
					->getCollection();

				$this->assertEquals(2, $cEmail->count(), $case.' : le code, puis la demande');
				$this->assertEquals($expected, str_contains($cEmail->last()['html'], s("Vos clés d'API")), $case.' : la révocation est annoncée ou tue');

			}

		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $devSendOnlyInitial;
		}

	}

	public function testClosedAccountLosesItsKeys(): void {

		foreach([\user\User::PUBLIC, \user\User::PRIVATE] as $visibility) {

			$eUser = $this->createUser($visibility);
			$tokens = $this->createTokens($eUser);

			$eClientOfficial = $this->createClient(isOfficial: TRUE);
			$eAccessTokenOfficial = $this->createToken($eUser, new Structure(), $eClientOfficial);
			$eAuthCodeOfficial = $this->createAuthCode($eUser, new Structure(), $eClientOfficial);
			$eAuthCode = $this->createAuthCode($eUser, $this->eStructure, $this->createClient());

			\user\DropLib::closeNow($eUser);

			$this->assertFalse(\user\UserLib::getById($eUser['id'])->active(), $visibility.' : contrôle, le compte est fermé');
			$this->assertRevoked($tokens, $visibility.' : compte fermé');
			$this->assertEquals([TRUE, self::NOW], $this->getRevocation($eAccessTokenOfficial), $visibility.' : la connexion à l\'application officielle est révoquée');
			$this->assertTrue($this->isRevoked($eAuthCodeOfficial), $visibility.' : le code de l\'application officielle est révoqué');
			$this->assertTrue($this->isRevoked($eAuthCode), $visibility.' : le code d\'une application tierce est révoqué');

		}

	}

	/** L'application sert d'autres structures : elle s'arrête quand le compte ferme, pas à une demande qui s'annule. */
	public function testClosedAccountDisablesTheApplicationsOfTheAuthor(): void {

		foreach([\user\User::PUBLIC, \user\User::PRIVATE] as $visibility) {

			$this->eUser = $this->createUser($visibility);

			$eClient = $this->createClient($this->eUser);
			$eClientOther = $this->createClient($this->getAdmin());

			$eAccessToken = $this->createToken($this->getAdmin(), $this->eStructureOther, $eClient);
			$eAccessTokenOther = $this->createToken($this->getAdmin(), $this->eStructureOther, $eClientOther);

			$this->assertTrue($this->requestClose(), $visibility.' : la demande passe');

			$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClient), $visibility.' : l\'application reste active pendant le délai');
			$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessToken), $visibility.' : l\'accès d\'une autre structure reste pendant le délai');

			\user\DropLib::closeNow($this->eUser);

			$this->assertEquals(\api\Client::DISABLED, $this->getStatus($eClient), $visibility.' : l\'application du compte fermé est désactivée');
			$this->assertEquals([TRUE, self::NOW], $this->getRevocation($eAccessToken), $visibility.' : l\'accès d\'une autre structure est révoqué');

			$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClientOther), $visibility.' : l\'application d\'une autre personne reste active');
			$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessTokenOther), $visibility.' : elle garde son accès');

		}

	}

	public function testBanOfTheAddressKeepsTheKeysAndTheApplications(): void {

		$tokens = $this->createTokens($this->eUser);
		$eClient = $this->createClient($this->eUser);

		$this->createLog($this->eUser);

		$this->assertEquals([$this->eUser['id']], array_map(fn($user) => ($user instanceof \user\User) ? $user['id'] : (int)$user, array_values(\user\UserLib::getByIp(self::IP))), 'contrôle : l\'adresse est celle de cette personne');

		$this->ban(['ip']);

		$this->assertKept($tokens, 'adresse bannie');
		$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClient), 'l\'application de la personne reste active');

	}

	public function testRefusedBanKeepsTheKeysAndTheApplications(): void {

		$tokens = $this->createTokens($this->eUser);
		$eClient = $this->createClient($this->eUser);

		$fw = new \FailWatch();

		\user\BanLib::createBan($this->eUser, $this->getAdmin(), ['user'], '', 7, $fw);

		$this->assertEquals(['Ban::reason.empty'], array_column($fw->get(), 1), 'un bannissement sans motif est refusé');
		$this->assertKept($tokens, 'bannissement refusé');
		$this->assertEquals(\api\Client::ACTIVE, $this->getStatus($eClient), 'l\'application de la personne reste active');

	}

	private function getDeletedAt(): ?string {
		return \user\UserLib::getById($this->eUser['id'], ['deletedAt'])['deletedAt'];
	}

	/**
	 * @return array<string, \api\AccessToken> une clé dans chaque structure, et une application avec son renouvellement
	 */
	private function createTokens(\user\User $eUser): array {

		$tokens = [
			'clé' => $this->createToken($eUser, $this->eStructure, \api\ClientLib::getPersonalClient()),
			'clé de l\'autre structure' => $this->createToken($eUser, $this->eStructureOther, \api\ClientLib::getPersonalClient()),
			'application' => $this->createToken($eUser, $this->eStructure, $this->createClient()),
		];

		$this->createRefreshToken($tokens['application']);

		return $tokens;

	}

	private function createAuthCode(\user\User $eUser, Structure $eStructure, \api\Client $eClient): \api\AuthCode {

		$eAuthCode = new \api\AuthCode([
			'code' => bin2hex(random_bytes(64)),
			'client' => $eClient,
			'user' => $eUser,
			'reference' => $eStructure['id'] ?? NULL,
			'scopes' => \api\ApiSetting::PERSONAL_SCOPE_NAMES,
			'redirectUri' => 'https://example.org/callback',
			'expiryDateTime' => '2036-01-01 00:00:00',
			'revoked' => FALSE,
		]);

		// Insertion directe : un code nait du consentement, que `AuthCodeRepositoryLib` écrit pour league
		\api\AuthCode::model()->insert($eAuthCode);

		return $eAuthCode;

	}

	private function isRevoked(\api\AuthCode $eAuthCode): bool {

		return \api\AuthCode::model()
			->select('revoked')
			->whereId($eAuthCode)
			->get()['revoked'];

	}

	/** Chaque jeton est révoqué à la date du geste, et l'application ne peut plus renouveler le sien. */
	private function assertRevoked(array $tokens, string $case): void {

		$this->assertEquals(3, count($tokens), $case.' : contrôle, trois jetons');

		foreach($tokens as $token => $eAccessToken) {
			$this->assertEquals([TRUE, self::NOW], $this->getRevocation($eAccessToken), $case.' : '.$token.', révoquée à la date du geste');
		}

		$eRefreshToken = \api\RefreshToken::model()
			->select('revoked')
			->whereAccessToken($tokens['application'])
			->get();

		$this->assertTrue($eRefreshToken['revoked'], $case.' : le renouvellement de l\'application est révoqué');

	}

	private function assertKept(array $tokens, string $case): void {

		$this->assertEquals(3, count($tokens), $case.' : contrôle, trois jetons');

		foreach($tokens as $token => $eAccessToken) {
			$this->assertEquals([FALSE, NULL], $this->getRevocation($eAccessToken), $case.' : '.$token.' reste');
		}

	}

}
?>
