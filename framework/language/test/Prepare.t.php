<?php
namespace language;

/**
 * Des messages déplacés d'un fichier à un autre gardent chacun leur traduction, que la préparation range avec eux. Un
 * message neuf reçoit une seule fois son numéro et entre dans le fichier de sa langue.
 * Le package éprouvé est un répertoire temporaire : aucun package du dépôt ne porte de traduction.
 *
 * Lancement : dev/test package=language file=Prepare
 */
class PrepareTest extends \Test {

	private string $path;

	public function setUp(): void {

		parent::setUp();

		$this->path = realpath(sys_get_temp_dir()).'/language-prepare-'.getmypid();

		foreach(['ui', 'lang/fr_FR/ui', 'lang/en_US/ui'] as $directory) {
			mkdir($this->path.'/'.$directory, 0755, TRUE);
		}

	}

	public function tearDown(): void {

		remove_tree($this->path);

		parent::tearDown();

	}

	public function testEachTranslationFollowsItsMessage(): void {

		file_put_contents($this->path.'/ui/New.u.php', '<?php L::s(12, "Bonjour").L::s(14, "Merci").L::s(15, "Pardon"); ?>');
		file_put_contents($this->path.'/ui/Old.u.php', '<?php L::s(13, "Au revoir"); ?>');
		MessageLib::createLang($this->path.'/lang/fr_FR/ui/Old.m.php', [12 => 'Bonjour', 13 => 'Au revoir', 14 => 'Merci', 15 => 'Pardon']);
		MessageLib::createLang($this->path.'/lang/en_US/ui/Old.m.php', [12 => 'Hello', 13 => 'Goodbye', 14 => 'Thanks', 15 => 'Sorry']);

		$this->assertTrue(new PrepareLib($this->package())->prePrepare(), 'la préparation est refusée');

		$this->assertEquals([12 => 'Hello', 14 => 'Thanks', 15 => 'Sorry'], ParserLib::extractFromLang($this->path.'/lang/en_US/ui/New.m.php'), 'une traduction n\'a pas suivi son message');
		$this->assertEquals([13 => 'Goodbye'], ParserLib::extractFromLang($this->path.'/lang/en_US/ui/Old.m.php'), 'l\'ancien fichier ne garde pas la seule traduction restée en place');

	}

	public function testANewMessageIsNumberedAndStored(): void {

		file_put_contents($this->path.'/ui/New.u.php', '<?php echo s("Bonjour"); ?>');

		$libPrepare = new PrepareLib($this->package());

		$this->assertTrue($libPrepare->prepare(), 'la préparation est refusée : '.json_encode($libPrepare->getErrors()));
		$this->assertEquals([1000 => 'Bonjour'], ParserLib::extractFromView($this->path.'/ui/New.u.php'), 'le message neuf n\'a pas reçu son numéro dans sa vue');
		$this->assertEquals([1000 => 'Bonjour'], ParserLib::extractFromLang($this->path.'/lang/fr_FR/ui/New.m.php'), 'le message neuf n\'est pas dans le fichier de sa langue');

		$this->assertTrue(new PrepareLib($this->package())->prepare(), 'la seconde préparation est refusée');
		$this->assertEquals([1000 => 'Bonjour'], ParserLib::extractFromView($this->path.'/ui/New.u.php'), 'une seconde préparation renumérote le message');

	}

	private function package(): \ReflectionPackage {

		return new class($this->path) extends \ReflectionPackage {

			public function __construct(string $path) {
				parent::__construct('user', \Package::getApp('user'));
				$this->path = $path;
			}

		};

	}

}
?>
