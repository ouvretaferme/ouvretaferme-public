<?php
namespace structure;

/**
 * Exécuter une route de groupe dans un test : ce que `CommunityVegetable` et `CommunityMap`
 * partagent, sur le décor de `CommunityFixtureTest`.
 * Chaque méthode tourne dans une transaction annulée en `tearDown()`.
 */
abstract class CommunityRouteTest extends CommunityFixtureTest {

	public function setUp(): void {
		Feature::model()->beginTransaction();
		$this->forgetStatics();
	}

	public function tearDown(): void {
		Feature::model()->rollBack();
		$this->forgetStatics();
	}

	/**
	 * La fonctionnalité et le membre en ligne sont mémoïsés par processus : sans cette purge, une
	 * écriture de la transaction resterait invisible, ou survivrait à son annulation.
	 */
	protected function forgetStatics(): void {

		foreach([Structure::class, ConfigurationLib::class, FeatureLib::class, MemberLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

	}

	/**
	 * G3 en mise en route, administré par le lecteur principal.
	 *
	 * ⚠️ G3 est le seul réseau du décor et n'a pas d'administrateur : son parcours ne s'ouvre pour
	 * personne. Le lecteur principal y devient administrateur dans la transaction, que
	 * `tearDown()` annule ; aucune ligne semée ne servirait mieux, puisque c'est le type de G3 que
	 * le cas éprouve. L'appelant remet `communitySharing` en partant.
	 */
	protected function startNetwork(): bool {

		$this->communitySharing = FixtureLib::G3;

		$eStructure = $this->getStructure($this->communitySharing);
		$eRole = RoleLib::getOne($eStructure, 'admin');

		if($this->assertDecorPresent($eStructure->isNetwork() and $eRole->notEmpty(), 'le réseau G3 du décor et son rôle d\'administrateur') === FALSE) {
			return FALSE;
		}

		// Hors build(), dispense des .t.php : son étape known refuserait un rôle d'une autre structure, et $eRole est lu sur G3 juste au-dessus
		MemberLib::create(new Member([
			'user' => new \user\User(['id' => $this->user]),
			'structure' => $eStructure,
			'role' => $eRole,
			'status' => Member::IN
		]));

		FeatureLib::updateFeature($eStructure, 'hasStart', TRUE);
		$this->forgetStatics();

		return TRUE;

	}

	/**
	 * Ce que la route rend pour ce lecteur : les données passées à la vue, ou la classe de l'action
	 * qui a interrompu la page. Un chemin vide est l'accueil du groupe.
	 */
	protected function run(string $path, int $user, array $get = []): \stdClass|string {

		\user\ConnectionLib::setOnline(\user\UserLib::getById($user));

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'GET');

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$getBefore = $_GET;
		$_GET = ['id' => (string)$this->communitySharing] + $get;

		// Ce que le démarrage de l'application pose avant toute page (`main/Lime.s.php`),
		// et que `Page::execute()` ne rejoue pas.
		$data = new \stdClass();
		$data->eUserOnline = \user\ConnectionLib::getOnline();

		$view = new class(NULL, fn() => NULL) extends \View {

			public ?\stdClass $data = NULL;

			public function getContentType(): string {
				return 'text/html';
			}

			public function render(\stdClass $data, ?\Template $template = NULL): void {
				$this->data = $data;
			}

		};

		try {
			\Page::execute(\Route::getCompatiblePages(rtrim('groupe/'.$this->communitySharing.'/'.$path, '/')), $data);
			$result = 'aucune action';
		} catch(\CommunityAction $action) {
			$action->render($view);
			$result = $view->data ?? new \stdClass();
		} catch(\Action $action) {
			$result = get_class($action);
		} finally {
			$_GET = $getBefore;
			$method->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline(new \user\User());
		}

		return $result;

	}

	/**
	 * L'action jouée comme un formulaire, sous le compte `$user` : la classe de l'action levée, l'adresse
	 * d'une redirection, et pour un refus chaque échec avec son message et le champ qui le porte.
	 */
	protected function postAs(string $path, int $user, array $input): array {

		$eUser = \user\UserLib::getById($user, \user\User::getSelection());
		\user\ConnectionLib::setOnline($eUser);

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		[$getBefore, $postBefore, $requestBefore] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input];

		// Ce que le démarrage de l'application pose avant toute page (`main/Lime.s.php`), et que
		// `Page::execute()` ne rejoue pas : `doJoin` lit le compte en ligne sur `$data`.
		$data = new \stdClass();
		$data->eUserOnline = $eUser;

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path), $data);
			return ['aucune action', NULL];
		} catch(\RedirectAction $action) {
			return [\RedirectAction::class, new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action)];
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return [\FailAction::class, is_string($fail) ? [[$fail, NULL, NULL]] : $fail->format()];
		} catch(\Action $action) {
			return [get_class($action), NULL];
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getBefore, $postBefore, $requestBefore];
			$method->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline(new \user\User());
			$this->forgetStatics();
		}

	}

}
?>
