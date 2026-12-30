<?php
namespace dev;

/**
 * `Page::includeFile()` refuse un chemin relatif, ou qui remonte un dossier.
 *
 * Un fichier de page ne se lit qu'une fois par processus et ses routes se rangent sous le chemin qui l'a chargé. Chargé
 * par un chemin relatif, il laissait le test suivant sans aucune route sous le chemin complet, et c'est ce test qui
 * échouait.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=dev file=PageInclude
 */
class PageIncludeTest extends \Test {

	/** Une page par cas : si un refus manquait, la page chargée sous le mauvais chemin ne se relirait plus dans ce processus. */
	private const RELATIVE = 'framework/dev/page/dependency.p.php';
	private const PARENT = 'framework/dev/page/motion.p.php';

	/**
	 * Le chemin relatif se lit pourtant depuis la racine du dépôt, d'où les tests se lancent.
	 */
	public function testRelativePathIsRefused(): void {

		$this->checkRefused(self::RELATIVE);
		$this->checkFullPath(self::RELATIVE);

	}

	/**
	 * Un chemin complet qui remonte un dossier désigne le même fichier sous un autre nom.
	 */
	public function testPathThroughParentIsRefused(): void {

		$this->checkRefused(LIME_DIRECTORY.'/framework/dev/lib/../page/motion.p.php');
		$this->checkFullPath(self::PARENT);

	}

	/**
	 * Le refus nomme le chemin, et aucune route ne se range sous lui.
	 */
	private function checkRefused(string $path): void {

		$message = NULL;

		try {
			\Page::includeFile($path);
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertTrue($message !== NULL and str_contains($message, '\''.$path.'\''), 'Le chemin « '.$path.' » doit être refusé par son nom, lu : '.($message ?? 'aucun refus'));
		$this->assertFalse(isset(\Page::all()[$path]), 'Des routes sont rangées sous « '.$path.' »');

	}

	/**
	 * Les routes de la page se trouvent sous son chemin complet, après le refus.
	 */
	private function checkFullPath(string $file): void {

		$path = LIME_DIRECTORY.'/'.$file;

		\Page::includeFile($path);

		$this->assertTrue(in_array('index', array_column(\Page::all()[$path] ?? [], 'name'), TRUE), 'Les routes de « '.$file.' » ne se lisent pas sous son chemin complet');

	}

}
?>
