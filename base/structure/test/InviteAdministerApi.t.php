<?php
namespace structure;

/**
 * Inviter dans l'équipe ou révoquer une invitation par l'API demande d'administrer la structure
 * (`Invite::canAdminister()`, ajouté au geste par `Invite_0_1beta.a.php`). Le jeton d'une application tierce au nom de
 * l'administratrice de F1 garde la gestion (`Invite::canWrite()`) mais pas l'administration : seul ce droit-là refuse
 * la création et la suppression, que la clé de la même administratrice obtient.
 *
 * Lancement : dev/test package=structure file=InviteAdministerApi
 */
class InviteAdministerApiTest extends \dev\ApiTest {

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	private ?array $devScopes = NULL;

	private ?string $decorFailure = NULL;

	private \user\User $eUserAdmin;

	protected function getTransactionModel(): \ModuleModel {
		return new InviteModel();
	}

	public function init(): void {

		parent::init();

		$this->eUserAdmin = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_ADMIN)
			->get();

		if($this->eUserAdmin->empty()) {
			$this->decorFailure = 'le compte '.self::EMAIL_ADMIN.' est absent';
		}

	}

	public function setUp(): void {

		parent::setUp();

		$this->devScopes = \api\ApiSetting::$devScopes;
		\api\ApiSetting::$devScopes = \api\ApiSetting::PERSONAL_SCOPE_NAMES;

		MemberLib::clearCache();

	}

	public function tearDown(): void {

		\api\ApiSetting::$devScopes = $this->devScopes;
		\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($this->eStructure['id']);

		\user\ConnectionLib::unrestrict();
		\user\ConnectionLib::setOnline($this->getAdmin(), byToken: FALSE);
		MemberLib::clearCache();

		parent::tearDown();

	}

	public function testThirdPartyTokenOfAnAdministratorDoesNotInvite(): void {

		if($this->assertDecorPresent($this->decorFailure === NULL, 'décor de F1 : '.$this->decorFailure) === FALSE) {
			return;
		}

		$eRole = RoleLib::getByStructure($this->eStructure, withAdmin: FALSE)->first();

		$this->assertTrue($eRole !== NULL, 'précondition : F1 a un rôle public non admin');

		$body = [
			'memberRole' => $eRole['id'],
			'email' => 'invite-administer-'.uniqid().'@example.invalid',
			'limit' => NULL,
			'expiresAt' => NULL
		];

		// La clé de l'administratrice crée l'invitation : le corps est recevable
		$created = $this->callApi('POST', 'invite', $body);

		$this->assertEquals(201, $created['status'], 'clé de l\'administratrice, création : '.json_encode($created['body']));

		$inviteId = $created['body']['id'] ?? NULL;

		// Le jeton d'une application tierce au nom de la même administratrice ne crée ni ne supprime
		$eAccessToken = new \api\AccessToken([
			'client' => new \api\Client(['isOfficial' => FALSE, 'isPersonal' => FALSE]),
			'reference' => $this->eStructure['id'],
			'user' => $this->eUserAdmin,
		]);

		\api\ApiSetting::$devAccessToken = fn() => $eAccessToken;

		$create = $this->callApi('POST', 'invite', ['email' => 'invite-administer-'.uniqid().'@example.invalid'] + $body);

		$this->assertEquals([403, 'user_not_allowed'], [$create['status'], $create['body'][0]['code'] ?? NULL], 'jeton tiers de l\'administratrice, création : '.json_encode($create['body']));

		$delete = $this->callApi('DELETE', 'invite/{id}', get: ['id' => $inviteId]);

		$this->assertEquals([403, 'user_not_allowed'], [$delete['status'], $delete['body'][0]['code'] ?? NULL], 'jeton tiers de l\'administratrice, suppression : '.json_encode($delete['body']));

		// Le même jeton lit l'invitation : le refus vient de l'administration, pas du jeton
		$read = $this->callApi('GET', 'invite/{id}', get: ['id' => $inviteId]);

		$this->assertEquals(200, $read['status'], 'jeton tiers de l\'administratrice, lecture : '.json_encode($read['body']));

	}

}
?>
