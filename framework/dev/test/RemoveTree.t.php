<?php
namespace dev;

/**
 * remove_tree() : ce qu'efface `rm -rf`, sans suivre un lien, et is_root_path(), la garde qui refuse un chemin vide ou la racine.
 *
 * Lancement : dev/test package=dev file=RemoveTree
 */
class RemoveTreeTest extends \Test {

	/**
	 * La garde que partagent remove_tree() et FileCache::flush(), éprouvée seule : rien ici n'efface,
	 * même sur une branche où elle manquerait.
	 */
	public function testRootPath(): void {

		foreach(['', '/', '//'] as $path) {
			$this->assertTrue(is_root_path($path), '\''.$path.'\' est la racine');
		}

		$this->assertFalse(is_root_path(sys_get_temp_dir().'/otf-cache'));

	}

	public function testTree(): void {

		$directory = sys_get_temp_dir().'/otf-remove-tree-'.bin2hex(random_bytes(6));
		$outside = $directory.'-dehors';

		mkdir($directory.'/a/b', 0777, TRUE);
		mkdir($outside);

		try {

			file_put_contents($directory.'/a/b/fichier', 'x');
			file_put_contents($directory.'/.cache', 'x');
			file_put_contents($outside.'/garde', 'x');
			symlink($outside, $directory.'/a/lien');

			remove_tree($directory);

			$this->assertFalse(file_exists($directory), 'l\'arborescence s\'efface');
			$this->assertTrue(is_file($outside.'/garde'), 'le dossier visé par un lien reste');

		} finally {
			unlink($outside.'/garde');
			rmdir($outside);
		}

	}

	/** Un chemin absent ne lève rien, comme `rm -f`, pas même un avertissement tu par `@`, que `devError` garderait. */
	public function testAbsentPath(): void {

		$raised = [];

		set_error_handler(function(int $code, string $message) use(&$raised): bool {
			$raised[] = $message;
			return TRUE;
		});

		try {
			remove_tree(sys_get_temp_dir().'/otf-remove-tree-'.bin2hex(random_bytes(6)));
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $raised);

	}

	/** Un lien dont la cible n'existe plus s'efface, bien que `file_exists()` le dise absent. */
	public function testBrokenLink(): void {

		$link = sys_get_temp_dir().'/otf-remove-tree-'.bin2hex(random_bytes(6));

		symlink($link.'-absent', $link);
		$this->assertTrue(is_link($link) and file_exists($link) === FALSE, 'témoin : le lien ne mène nulle part');

		remove_tree($link);

		$this->assertFalse(is_link($link));

	}

}
?>
