<?php
namespace user;

/**
 * Les `canRead()` des modules du compte, jugés sur la personne en ligne : un compte, son avatar, sa demande d'avatar
 * et ses codes reçus par courriel ne se lisent que par la personne elle-même, et le compte aussi par l'équipe du site.
 * Une garde ramenée à `return TRUE;` rougit sur le cas d'un autre compte.
 *
 * Les éléments se construisent en mémoire sur deux comptes du décor, sortis de l'équipe du site
 * (`UserSetting::$admin`) le temps du test, et la personne en ligne change d'un cas à l'autre.
 *
 * Lancement : dev/test package=user file=ReadGuards
 */
class ReadGuardsTest extends \Test {

	const EMAIL_OWNER = 'decor.f1.admin@example.org';
	const EMAIL_OTHER = 'decor.sans.structure@example.org';

	/** @var User[] */
	private array $users = [];

	private User $eUserInitial;
	private array $adminInitial;

	private ?string $decorFailure = NULL;

	public function init(): void {

		$this->eUserInitial = ConnectionLib::getOnline();
		$this->adminInitial = UserSetting::$admin;

		$emails = [self::EMAIL_OWNER, self::EMAIL_OTHER];

		$cUser = User::model()
			->select(User::getSelection())
			->whereEmail('IN', $emails)
			->getCollection(index: 'email');

		foreach($emails as $email) {

			if($cUser->offsetExists($email) === FALSE) {
				$this->decorFailure = 'le compte '.$email.' est absent';
				return;
			}

			$this->users[$email] = $cUser[$email];

		}

	}

	public function setUp(): void {
		UserSetting::$admin = array_values(array_diff($this->adminInitial, array_map(fn(User $eUser) => $eUser['id'], $this->users)));
	}

	public function tearDown(): void {
		$this->restore();
	}

	public function finalize(): void {
		$this->restore();
	}

	public function testOwnerOnly(): void {

		if($this->assertDecorPresent($this->decorFailure === NULL, 'comptes du décor : '.$this->decorFailure) === FALSE) {
			return;
		}

		$eUserOwner = $this->users[self::EMAIL_OWNER];

		$elements = [
			'User' => $eUserOwner,
			'UserAvatar' => new UserAvatar(['user' => $eUserOwner]),
			'UserAvatarRequest' => new UserAvatarRequest(['user' => $eUserOwner]),
			'MailCode' => new MailCode(['user' => $eUserOwner]),
		];

		$this->assertReads($elements, $eUserOwner, TRUE, 'la personne elle-même');
		$this->assertReads($elements, $this->users[self::EMAIL_OTHER], FALSE, 'un autre compte');
		$this->assertReads($elements, new User(), FALSE, 'personne en ligne');

	}

	/** L'équipe du site lit tout compte, et seulement le compte. */
	public function testSuper(): void {

		if($this->assertDecorPresent($this->decorFailure === NULL, 'comptes du décor : '.$this->decorFailure) === FALSE) {
			return;
		}

		$eUserOwner = $this->users[self::EMAIL_OWNER];
		$eUserOther = $this->users[self::EMAIL_OTHER];

		UserSetting::$admin = [...UserSetting::$admin, $eUserOther['id']];

		$this->assertReads([
			'User' => $eUserOwner,
			'UserAvatar' => new UserAvatar(['user' => $eUserOwner]),
			'UserAvatarRequest' => new UserAvatarRequest(['user' => $eUserOwner]),
			'MailCode' => new MailCode(['user' => $eUserOwner]),
		], $eUserOther, NULL, 'l\'équipe du site');

	}

	/**
	 * `$expected` à NULL : le compte s'ouvre à l'équipe du site, ce qui en dépend non.
	 */
	private function assertReads(array $elements, User $eUserOnline, ?bool $expected, string $profile): void {

		ConnectionLib::setOnline($eUserOnline);

		foreach($elements as $module => $e) {
			$this->assertEquals($expected ?? ($module === 'User'), $e->canRead(), $module.'::canRead(), '.$profile);
		}

	}

	private function restore(): void {

		ConnectionLib::setOnline($this->eUserInitial);
		UserSetting::$admin = $this->adminInitial;

	}

}
?>
