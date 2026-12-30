<?php
namespace main;

/**
 * « Administrer », au menu du compte, n'est montré au compte d'administration du site que si l'installation porte la
 * page qu'il ouvre.
 *
 * La présence de la page se pose dans le mémo des fichiers du cadriciel (`Package::$files`), sans toucher au disque.
 * Aucune écriture en base.
 *
 * Lancement : dev/test package=main file=AdminLink
 */
class AdminLinkTest extends \Test {

	const EMAIL = 'decor.sans.structure@example.org';

	private \user\User $eUserInitial;
	private array $adminInitial;
	private array $filesInitial;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->adminInitial = \user\UserSetting::$admin;
		$this->filesInitial = self::getFiles()->getValue();

	}

	public function finalize(): void {

		\user\UserSetting::$admin = $this->adminInitial;
		self::getFiles()->setValue(NULL, $this->filesInitial);
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	public function testTheLinkFollowsThePage(): void {

		$eUser = \user\UserLib::getByEmail(self::EMAIL);

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte du décor '.self::EMAIL) === FALSE) {
			return;
		}

		\user\ConnectionLib::setOnline($eUser);
		\user\UserSetting::$admin = [$eUser['id']];

		$this->setAdminPage(TRUE);
		$this->assertTrue(str_contains($this->getMenu(), 'href="'.\Lime::getUrl().'/user/admin/"'), 'la page présente, le menu y mène');

		$this->setAdminPage(FALSE);
		$this->assertFalse(str_contains($this->getMenu(), '/user/admin/'), 'sans la page, aucun lien vers elle');

		\user\UserSetting::$admin = [];

		$this->setAdminPage(TRUE);
		$this->assertFalse(str_contains($this->getMenu(), '/user/admin/'), 'un autre compte n\'a pas le lien');

	}

	private function setAdminPage(bool $present): void {

		$path = \Lime::getPath(\Package::getApp('user')).'/user/page/admin/index.p.php';

		self::getFiles()->setValue(NULL, [$path => $present] + self::getFiles()->getValue());

	}

	private function getMenu(): string {

		$data = new \stdClass();
		$data->eUserOnline = \user\ConnectionLib::getOnline();
		$data->eUserOnline['eUserAvatar'] = \user\UserAvatarLib::getByUser($data->eUserOnline);
		$data->ccStructureUser = new \Collection();
		$data->hasLearning = FALSE;
		$data->hasCommunityHome = FALSE;

		$template = new \StructureTemplate();
		$template->setData($data);

		return new \ReflectionMethod(\RootTemplate::class, 'getUserMenu')->invoke($template, $data);

	}

	private static function getFiles(): \ReflectionProperty {
		return new \ReflectionProperty(\Package::class, 'files');
	}

}
?>
