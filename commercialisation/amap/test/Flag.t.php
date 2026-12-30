<?php
namespace amap;

/**
 * Le drapeau de l'AMAP (`AmapSetting::isEnabled()`) : la création d'une AMAP et les liens vers son aide,
 * ouvertes à tous depuis le 2026-12-27, sauf dans le bac à sable.
 *
 * Ce qui s'y prouve, la closure reposée à la valeur du bac à sable ou de la production
 * (`AmapSetting::getStructures()`) :
 * 1. la valeur de chaque environnement, lue par un compte comme par un visiteur ;
 * 2. côté éteint, pour un compte producteur : le bouton
 *    « Créer une AMAP » absent de Mon compte, le deck « Une AMAP » absent de l'accueil sans structure, `/demarrer/amap` et la création refusés par le serveur,
 *    aucun lien vers l'aide de l'AMAP depuis la mise en route d'une AMAP et l'import de ses adhérents ;
 * 3. côté allumé, pour le même compte, qui n'est membre d'aucune structure : les mêmes, présents.
 *
 * Une AMAP déjà créée garde ses écrans : le drapeau ne ferme que la naissance et les liens vers l'aide.
 *
 * Aucune écriture, donc aucune transaction : la création du côté allumé s'arrête au formulaire, avant
 * `StructureLib::create()`.
 *
 * ⚠️ L'accueil ouvre la base des fermes qu'il présente en grand (`HomeLib::loadStructure()`), et un poste
 * n'importe pas toutes celles d'un compte réel : il ne se joue que sous le compte fictif, sans structure.
 *
 * Lancement : dev/test package=amap file=Flag
 */
class FlagTest extends AmapFixtureTest {

	private \Closure $enabledInitial;

	public function setUp(): void {

		$this->enabledInitial = AmapSetting::getEnabled();
		AmapSetting::setEnabled(fn(\user\User $eUser): bool => AmapSetting::getStructures(ENV_SANDBOX));

	}

	public function tearDown(): void {

		AmapSetting::setEnabled($this->enabledInitial);

		$this->forgetSeed();

	}

	public function testEnabled(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$eUser = $this->getUser($this->userEmployee);

		foreach([ENV_DEV, ENV_PROD, ENV_DEMO, ENV_YESTERDAY] as $environment) {
			$this->assertTrue(AmapSetting::getStructures($environment), $environment.' n\'ouvre pas la création d\'une AMAP à tous');
		}

		$this->assertFalse(AmapSetting::getStructures(ENV_SANDBOX), 'le bac à sable ouvre la création d\'une AMAP');

		foreach([new \user\User(), $eUser] as $e) {

			AmapSetting::setEnabled(fn(\user\User $eUser): bool => AmapSetting::getStructures(ENV_SANDBOX));
			$this->assertFalse(AmapSetting::isEnabled($e), 'le bac à sable ouvre l\'AMAP à un compte ou à un visiteur');

			AmapSetting::setEnabled(fn(\user\User $eUser): bool => AmapSetting::getStructures(ENV_PROD));
			$this->assertTrue(AmapSetting::isEnabled($e), 'la production n\'ouvre pas l\'AMAP à un compte ou à un visiteur');

		}

	}

	public function testCreateOff(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$eUser = $this->connect($this->userEmployee);

		$this->assertTrue($eUser->isProducer(), 'le compte est producteur : seul le drapeau le sépare du geste');
		$this->assertFalse($eUser->acceptCreateAmap(), 'hors du drapeau, la création n\'est pas offerte');
		$this->assertFalse(str_contains($this->renderAccount(), '/demarrer/amap'), 'aucun bouton « Créer une AMAP » dans Mon compte');
		$this->assertFalse($this->readCreate('main/index', 'eStructureCreate')['canCreateAmap'], 'ni sur l\'accueil');
		$this->assertFalse(str_contains($this->renderCreate(TRUE), '/demarrer/amap'), 'aucun lien « Je crée une AMAP » sous les profils d\'un compte sans structure');

		$this->assertEquals(\NotExpectedAction::class, get_class($this->runPage('demarrer/amap', [], 'GET')), '/demarrer/amap refusé par le serveur');

		$action = $this->runPage('structure/structure:doCreate', ['type' => \structure\Structure::AMAP, 'name' => 'zzTest AMAP refusée'], 'POST');

		$this->assertEquals(\NotExpectedAction::class, get_class($action), 'la création refusée par le serveur');
		$this->assertTrue(str_contains(new \ReflectionProperty(\NotAction::class, 'wrong')->getValue($action) ?? '', 'acceptCreateType'), 'par la règle du type de structure');

	}

	public function testCreateOn(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$eUser = $this->connectEnabled();

		$this->assertTrue($eUser->acceptCreateAmap(), 'un compte producteur, la création est offerte');
		$this->assertTrue(str_contains($this->renderAccount(), 'href="/demarrer/amap"'), 'le bouton « Créer une AMAP » dans Mon compte');
		$this->assertTrue($this->readCreate('main/index', 'eStructureCreate')['canCreateAmap'], 'l\'accueil prépare le deck comme Mon compte prépare le bouton');

		$this->assertTrue(str_contains(html_entity_decode($this->renderCreate(TRUE), ENT_QUOTES), 'href="/demarrer/amap"'), 'le lien « Je crée une AMAP » mène au formulaire de Mon compte');
		$this->assertFalse(str_contains($this->renderCreate(FALSE), '/demarrer/amap'), 'un compte qui a déjà une structure garde le lien de Mon compte, sans lien de plus');

		$this->assertEquals(\ViewAction::class, get_class($this->runPage('demarrer/amap', [], 'GET')), '/demarrer/amap ouvert');

		// Sans nom, build() refuse : la création passe la règle du type sans aller jusqu'au
		// CREATE DATABASE de StructureLib::create(), qui validerait la transaction de la méthode.
		$this->assertEquals(\FailAction::class, get_class($this->runPage('structure/structure:doCreate', ['type' => \structure\Structure::AMAP], 'POST')), 'la création franchit la règle et s\'arrête au formulaire');

	}

	/**
	 * L'invitation à livrer une AMAP mène à `/demarrer/ferme` pour créer la structure qui livrera :
	 * le deck « Une AMAP » n'y est pas offert, même à un compte qui peut en créer une.
	 */
	public function testCreateOnNotOfferedToAnInvitedProducer(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->connectEnabled();

		$this->assertTrue($this->readCreate('demarrer/ferme', 'e')['canCreateAmap'], 'témoin : sans invitation, la création n\'est pas offerte, ce cas ne prouve donc rien');
		$this->assertFalse($this->readCreate('demarrer/ferme', 'e', ['inviteKey' => 'zzTestInviteKey'])['canCreateAmap'], 'le deck « Une AMAP » est offert à qui vient d\'une invitation à livrer');

		// Le lien de l'e-mail d'invitation ouvre la création hors ajax : elle renvoie à l'accueil, qui la
		// rouvre par-dessus et garde la règle.
		$this->assertEquals('/?structureCreate=1&inviteKey=zzTestInviteKey', \structure\StructureProducerUi::urlCreateOpened(new \structure\Structure(['producerType' => NULL, 'inviteKey' => 'zzTestInviteKey', 'aidQuery' => NULL, 'eStructureNetwork' => new \structure\Structure()])), 'l\'accueil qui la rouvre garde la clé');
		$this->assertFalse($this->readCreate('main/index', 'eStructureCreate', ['structureCreate' => '1', 'inviteKey' => 'zzTestInviteKey'])['canCreateAmap'], 'l\'accueil qui la rouvre n\'offre pas non plus le deck');

	}

	public function testDocOff(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->connect($this->userEmployee);

		$this->assertDiffer(HelpUi::urlSection(), $this->getStartUrl(), 'aucun lien depuis la mise en route d\'une AMAP');
		$this->assertFalse(str_contains(\main\CsvUi::getGlobalErrors(1, \learning\HelpUi::url('ie-adherents-importer'), FALSE), 'href='), 'aucun lien depuis les erreurs d\'un import d\'adhérents');

	}

	public function testDocOn(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->connectEnabled();

		$url = \learning\HelpUi::url('ie-adherents-importer');

		$this->assertEquals(HelpUi::urlSection(), $this->getStartUrl(), 'le lien depuis la mise en route d\'une AMAP');
		$this->assertTrue(str_contains(\main\CsvUi::getGlobalErrors(1, $url, TRUE), 'href="'.$url.'"'), 'le lien depuis les erreurs d\'un import d\'adhérents');

	}

	/** Le compte fictif, producteur, pour que seul le drapeau le sépare du geste. */
	private function assertDecor(): bool {

		if($this->assertFixtures() === FALSE) {
			return FALSE;
		}

		return $this->assertDecorPresent($this->getUser($this->userEmployee)->isProducer(), 'le compte fictif du décor, producteur');

	}

	/** Le compte fictif du côté allumé, à la valeur de production. */
	private function connectEnabled(): \user\User {

		AmapSetting::setEnabled(fn(\user\User $eUser): bool => AmapSetting::getStructures(ENV_PROD));

		return $this->connect($this->userEmployee);

	}

	/** Les adhésions du connecté sont mémoïsées par processus : elles se relisent à chaque changement. */
	private function connect(int $user): \user\User {

		$this->forgetSeed();

		$eUser = $this->getUser($user);
		\user\ConnectionLib::setOnline($eUser);

		return $eUser;

	}

	/**
	 * La page jouée comme `executePageAction()`. `main\PageLib::common()` s'arrête à la ligne de commande
	 * avant d'avoir posé le compte connecté sur `$data` : ce que les pages jouées en lisent se pose ici
	 * par ses propres expressions.
	 */
	private function runPage(string $path, array $input, string $method): ?\Action {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		$_REQUEST = $input;

		if($method === 'GET') {
			$_GET = $input;
		} else {
			$_POST = $input;
		}

		$data = new \stdClass();
		$data->eUserOnline = \user\ConnectionLib::getOnline();
		$data->ccStructureUser = \structure\StructureLib::getOnline();
		$data->nStructureUser = $data->ccStructureUser->countByDepth();
		$data->hasCommunityHome = FALSE;
		$data->hasAvatar = \map\SceneLib::isOpenByStructures($data->ccStructureUser);
		$data->eUserOnline['eUserAvatar'] = \user\UserAvatarLib::getByUser($data->eUserOnline);

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path), $data);
			return NULL;
		} catch(\Action $action) {
			return $action;
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

	}

	/** L'élément de création qu'une page prépare pour ses decks. */
	private function readCreate(string $path, string $property, array $get = []): \structure\Structure {

		$action = $this->runPage($path, $get, 'GET');

		if(($action instanceof \ViewAction) === FALSE) {
			$this->assertFail($path.' : '.($action === NULL ? 'aucune action' : get_class($action)));
			return new \structure\Structure(['canCreateAmap' => NULL]);
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return match($property) {
			'eStructureCreate' => $data->eStructureCreate,
			'e' => $data->e,
		};

	}

	/**
	 * Le choix du profil que l'accueil rend à un compte, selon qu'il a déjà une structure ou non. Le compte
	 * fictif n'en a aucune : `isFirst` est posé à la main, le reste de l'élément se lit sur la page.
	 */
	private function renderCreate(bool $isFirst): string {

		$eStructure = $this->readCreate('main/index', 'eStructureCreate');
		$eStructure['isFirst'] = $isFirst;

		return new \structure\StructureUi()->getCreate($eStructure);

	}

	/** Le corps de Mon compte, rendu sur ce que sa page a préparé. */
	private function renderAccount(): string {

		$action = $this->runPage('main/account', [], 'GET');

		if(($action instanceof \ViewAction) === FALSE) {
			$this->assertFail('main/account : '.($action === NULL ? 'aucune action' : get_class($action)));
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		// La vue le lit, aucune page jouée ici ; `main\PageLib::common()` le tire de la session HTTP.
		$data->userDeletedAt = NULL;

		// Le compte fictif n'a aucun moyen de connexion, ce que le produit ne fabrique jamais : la carte
		// du mot de passe lirait le premier d'entre eux.
		$data->canUpdate['password'] = FALSE;

		$view = $this->getView('main/account', 'index');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		ob_start();
		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		return ob_get_clean();

	}

	/** Le pied du bloc de mise en route, pour le compte connecté. */
	private function getStartUrl(): string {
		return DashboardLib::getUrl('amap-start', $this->getStructure($this->amap), NULL);
	}

}
?>
