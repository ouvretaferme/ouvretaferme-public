<?php
namespace dev;

/**
 * Un dossier d'application qui ne porte aucun fichier, même sous des sous-dossiers, n'est pas un package :
 * git ne le suit pas, et `dev/package` le réécrivait dans `package.c.php` sur le seul poste qui l'avait gardé.
 */
class ReflectionAppEmptyTest extends \Test {

	public function testAFolderWithoutAnyFileIsNotAPackage(): void {

		$root = sys_get_temp_dir().'/otf-reflection-app-'.bin2hex(random_bytes(4));

		try {

			mkdir($root.'/plein/lib', 0777, TRUE);
			file_put_contents($root.'/plein/lib/Plein.l.php', '<?php');
			mkdir($root.'/vide/page/configure', 0777, TRUE);
			mkdir($root.'/vide/static/image', 0777, TRUE);

			// L'application est lue dans un dossier jetable, pour ne rien écrire dans le dépôt que les autres sessions partagent.
			$reflection = new class('main', $root) extends \ReflectionApp {
				public function __construct(string $appName, string $path) {
					parent::__construct($appName);
					$this->path = $path;
				}
			};
			$packages = array_map(fn(\ReflectionPackage $package) => $package->getPackageName(), $reflection->getPackages());

			$this->assertEquals(['plein'], $packages, 'un dossier fait de sous-dossiers vides n\'est pas un package');

		} finally {
			remove_tree($root);
		}

	}

}
?>
