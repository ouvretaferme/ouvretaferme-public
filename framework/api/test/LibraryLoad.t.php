<?php
namespace api;

require_once __DIR__.'/../vendor/autoload.php';

/**
 * Un Lib de l'API bâti sur la bibliothèque OAuth la charge lui-même : il s'ouvre en premier, dans un processus où rien ne
 * l'a encore chargée. Dans une passe, un autre Lib l'a chargée avant lui et l'oubli ne se voit pas : chaque Lib s'ouvre
 * donc dans un processus neuf.
 *
 * Lancement : dev/test package=api file=LibraryLoad
 */
class LibraryLoadTest extends \Test {

	public function testEachLibOpensFirst(): void {

		$classes = $this->getClasses();

		$this->assertTrue($classes !== [], 'des Libs de l\'API sont bâtis sur la bibliothèque');
		$this->assertEquals('absente', $this->runFresh('echo interface_exists(\League\OAuth2\Server\Repositories\ScopeRepositoryInterface::class) ? "chargée" : "absente";'), 'témoin : rien ne la charge au démarrage');

		foreach($classes as $class) {
			$this->assertEquals('ouverte', $this->runFresh('echo class_exists(\\'.$class.'::class) ? "ouverte" : "absente";'), $class);
		}

	}

	/**
	 * Les Libs qui héritent d'une classe de la bibliothèque ou suivent une de ses interfaces.
	 *
	 * @return string[]
	 */
	private function getClasses(): array {

		$classes = array_map(fn(string $file) => 'api\\'.basename($file, '.l.php').'Lib', glob(\Package::getPath('api').'/lib/*.l.php'));

		return array_filter($classes, fn(string $class) => array_any(class_parents($class) + class_implements($class), fn(string $name) => str_starts_with($name, 'League\\')));

	}

	private function runFresh(string $code): string {
		return trim($this->runProgram([PHP_BINARY, LIME_DIRECTORY.'/framework/lime.php', '-e', LIME_ENV, '-r', $code], ['PATH' => getenv('PATH')])['output']);
	}

}
?>
