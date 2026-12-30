<?php
namespace structure;

/**
 * Sur le bac à sable, une structure ne nait que par le canal de la production : un compte connecté n'en crée pas
 * sur place (`StructureSetting::$createOpen`, décidé le 2026-11-17).
 *
 * `Structure::acceptCreate()` porte la règle, et `ModulePage` l'interroge pour chaque formulaire et chaque envoi de
 * création (`create()` et `doCreate()`, framework/core/Module.php). Le réglage est posé par main/Lime.s.php au
 * démarrage du bac à sable : le test le ferme lui-même, puis joue l'envoi d'une création par un compte connecté.
 *
 * Les deux autres créations par Lib se ferment dans leur package, et y sont éprouvées (`training/CreateClosed`,
 * `quotation/CreateClosed`).
 *
 * Non joué ici : l'envoi ouvert, qui créerait une structure et sa base, et le démarrage sous l'environnement du
 * bac à sable. `StructureLib::create()` reste ouverte : c'est elle que le canal de la production appellera.
 *
 * Lancement : dev/test package=structure file=CreateClosed
 */
class CreateClosedTest extends \dev\ApiTest {

	private bool $createOpenInitial;

	protected function getTransactionModel(): \ModuleModel {
		return Structure::model();
	}

	public function setUp(): void {

		$this->createOpenInitial = StructureSetting::$createOpen;

		parent::setUp();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

		StructureSetting::$createOpen = $this->createOpenInitial;

	}

	public function testDevKeepsCreationOpen(): void {

		$this->assertEquals(ENV_DEV, LIME_ENV, 'le test tourne en dev');
		$this->assertEquals(TRUE, StructureSetting::$createOpen, 'hors du bac à sable, un compte crée sa structure');

	}

	public function testAcceptCreateFollowsTheSetting(): void {

		$eStructure = new Structure(['type' => Structure::PRODUCER, 'owner' => $this->getAdmin()]);

		$this->assertEquals(TRUE, $eStructure->acceptCreate(), 'témoin : ouvert, la création est acceptée');

		StructureSetting::$createOpen = FALSE;

		$this->assertEquals(FALSE, $eStructure->acceptCreate(), 'fermé, elle est refusée');
		$this->assertEquals(FALSE, $eStructure->assertCreate(), 'et l\'accueil, qui lit assertCreate(), ne la propose plus');

	}

	public function testClosedRouteCreatesNothing(): void {

		$eUser = $this->getAdmin();
		\user\ConnectionLib::setOnline($eUser);

		$count = Structure::model()->count();

		StructureSetting::$createOpen = FALSE;

		$action = $this->callCreate(['type' => Structure::PRODUCER, 'name' => 'zzTest structure sur place']);

		$this->assertEquals(\NotExpectedAction::class, $action, 'l\'envoi de la création est refusé avant de construire la structure');
		$this->assertEquals($count, Structure::model()->count(), 'aucune structure n\'est écrite');

	}

	/** L'envoi de `structure/structure:doCreate`, joué comme `HttpRoute` le résout. Rend la classe de l'action levée. */
	private function callCreate(array $post): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $post, $post];

		try {
			// Le compte connecté, que `PageLib::common()` pose pour toute page
			$data = new \stdClass();
			$data->eUserOnline = \user\ConnectionLib::getOnline();

			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'structure/structure:doCreate'), $data);
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} finally {
			$requestMethod->setValue(NULL, $requestMethodInitial);
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
		}

	}

}
?>
