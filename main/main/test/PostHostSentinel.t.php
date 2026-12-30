<?php
namespace main;

/**
 * Un formulaire ou un lien ajax reste sur l'hôte de sa page : `SessionLib::checkOrigin()` refuse une écriture venue d'un
 * autre hôte. Un gabarit servi par www l'est aussi par le domaine des boutiques et par celui des réseaux, où une cible
 * bâtie sur `Lime::getUrl()` part vers www. La dev ne le montre pas à qui essaie la page depuis www : la déconnexion
 * depuis une boutique s'est refusée ainsi jusqu'au 2026-12-27, et le compte restait connecté.
 *
 * L'inventaire relève, hors tests, chaque cible de formulaire (`openUrl()`, `openAjax()`, `action`) et chaque `data-ajax`
 * qui commence par `Lime::getUrl()`. Aucune n'est admise : la cible s'écrit depuis la racine (`/user/log:out`).
 *
 * Ce qu'il ne voit pas : une cible passée par une variable ou par une méthode qui rend une adresse absolue.
 *
 * Lancement : dev/test package=main file=PostHostSentinel
 */
class PostHostSentinelTest extends \dev\SentinelTest {

	const TARGET = '/(?:open(?:Url|Ajax)\(|(?:action|data-ajax|data-ajax-form)="\'\s*\.)\s*\\\\?Lime::getUrl\(\)/';

	public function init(): void {

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(str_ends_with($file, '.t.php') or str_contains($file, '/test/')) {
				continue;
			}

			$code = file_get_contents($path);

			if(str_contains($code, 'Lime::getUrl()') === FALSE) {
				continue;
			}

			foreach(self::getTargets($code) as $key => $line) {
				$this->addFoundKey('target', $file, $key, $line);
			}

		}

	}

	public function testNoTargetLeavesItsHost(): void {

		$this->assertDeclared('target', [], 'formulaire ou lien ajax qui part vers le site principal : depuis une boutique ou la page d\'un réseau, l\'envoi se refuse (SessionLib::checkOrigin()), écrire la cible depuis la racine, comme « /user/log:out »');

	}

	public function testDetector(): void {

		$code = '<?php
			$h = \'<form method="post" action="\'.Lime::getUrl().\'/user/log:out">\';
			$h .= $form->openUrl(\Lime::getUrl().\'/user/log:out\', []);
			$h .= \'<a data-ajax="\'.\Lime::getUrl().\'/user/log:out">\';
			// $form->openUrl(\Lime::getUrl().\'/user/log:out\')
			$h .= $form->openUrl(\'/user/log:out\');
			$h .= \'<a href="\'.\Lime::getUrl().\'/inscription">\';';

		$this->assertEquals([
			'cible' => 2,
			'cible #2' => 3,
			'cible #3' => 4,
		], self::getTargets($code), 'les trois cibles, sans le commentaire, la cible relative ni le lien');

	}

	/**
	 * Les cibles qui commencent par `Lime::getUrl()`, numérotées dans leur fichier à partir de la deuxième, avec leur ligne.
	 *
	 * @return array<string, int>
	 */
	private static function getTargets(string $code): array {

		$source = '';

		// Un commentaire se vide en gardant ses retours à la ligne, pour que les lignes relevées restent justes
		foreach(token_get_all($code) as $token) {

			if(is_array($token) and ($token[0] === T_COMMENT or $token[0] === T_DOC_COMMENT)) {
				$source .= str_repeat("\n", substr_count($token[1], "\n"));
			} else {
				$source .= is_array($token) ? $token[1] : $token;
			}

		}

		preg_match_all(self::TARGET, $source, $matches, PREG_OFFSET_CAPTURE);

		$found = [];

		foreach($matches[0] as $position => [, $offset]) {
			$found[$position === 0 ? 'cible' : 'cible #'.($position + 1)] = substr_count($source, "\n", 0, $offset) + 1;
		}

		return $found;

	}

}
?>
