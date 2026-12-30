<?php
namespace dev;

/**
 * Quelles pages lisent un code qui ouvre un accès sans le cacher au journal des erreurs ?
 *
 * Le retour d'une autorisation et un code reçu par e-mail ou par SMS arrivent dans le paramètre `code`, un nom que
 * `ErrorPhpLib::SECRET_NAME` ne peut pas prendre : le journal d'une écriture et la case d'une déclaration s'appellent
 * pareil. La page qui en lit un le cache donc par `ErrorPhpLib::hideParameter()`, avec le `state` qui l'accompagne.
 * Celle dont le code n'ouvre rien se déclare dans `PLAIN`, avec ce qu'il désigne.
 *
 * Ce qu'elle ne voit pas : un code que la page ne nomme pas, lu par une bibliothèque (`/api/oauth/token`, éprouvée par
 * `testTheTokenExchangeHidesItsCode()` dans `ErrorSecret.t.php`), par l'application de la caisse
 * (`commercialisation/selling/page/mobile.p.php`) ou par `build()`, et un code qui porte un autre nom.
 *
 * Lancement : dev/test package=dev file=HiddenCodeSentinel
 */
class HiddenCodeSentinelTest extends SentinelTest {

	/**
	 * Les pages dont le `code` n'ouvre aucun accès, `'<fichier>:code' => '<ce qu'il désigne>'`.
	 */
	const PLAIN = [
		'accounting/journal/page/operation.p.php:code' => 'le journal de l\'écriture à saisir',
		'accounting/journal/page/operations.p.php:code' => 'le journal sur lequel la liste des écritures est filtrée',
		'accounting/taxReturn/page/index.p.php:code' => 'le tableau ou la case de la déclaration de résultats',
	];

	const READERS = ['GET', 'POST', 'REQUEST', 'INPUT'];

	public function init() {

		foreach($this->getPhpTokens(["'code'"], '.p.php') as $file => $tokens) {

			foreach(self::findExposed($tokens) as $name => $line) {
				$this->addFoundKey('exposed', $file, $name, $line);
			}

		}

	}

	public function testCodeIsHiddenOrDeclared(): void {

		$this->assertDeclared('exposed', self::PLAIN, 'paramètre lu par une page et gardé en clair par le journal des erreurs : s\'il ouvre un accès, le cacher par \dev\ErrorPhpLib::hideParameter() en tête de la page ; s\'il n\'ouvre rien, le déclarer dans PLAIN avec ce qu\'il désigne');

	}

	/**
	 * Le détecteur sur les formes qu'il doit départager, la sentinelle étant verte quand il ne trouve rien.
	 */
	public function testTheDetector(): void {

		$cases = [
			'un code lu en clair' => ["GET('code');", ['code']],
			'un code et son state lus en clair' => ["POST('code', '?string'); GET('state');", ['code', 'state']],
			'le state oublié' => ["\\dev\\ErrorPhpLib::hideParameter('code'); GET('code'); GET('state');", ['state']],
			'les deux cachés' => ["\\dev\\ErrorPhpLib::hideParameter('code', 'state'); GET('code'); GET('state');", []],
			'les deux cachés en tête de page' => ["\\dev\\ErrorPhpLib::hideParameter('code', 'state'); new Page(); GET('code'); GET('state');", []],
			'le code caché dans sa route' => ["new Page(); \\dev\\ErrorPhpLib::hideParameter('code'); GET('code');", ['code']],
			'un autre nom caché' => ["\\dev\\ErrorPhpLib::hideParameter('url'); GET('code');", ['code']],
			'un state sans code' => ["GET('state');", []],
			'un nom voisin' => ["GET('codePostal');", []],
			'une clé de tableau' => ["\$e['code'] = 1; f('code');", []],
		];

		foreach($cases as $label => [$code, $expected]) {
			$this->assertEquals($expected, array_keys(self::findExposed(SentinelLib::getTokens('<?php '.$code))), $label);
		}

	}

	/**
	 * Le `code` et le `state` qu'une page lit sans les cacher, avec la ligne de la première lecture. Un `state` lu sans
	 * `code` est un état, celui d'une transmission ou d'une formation. Une déclaration ne compte que si elle précède le
	 * premier `new` : dans une route, elle arrive après ce que la requête a déjà pu enregistrer.
	 *
	 * @return array<string, int>
	 */
	private static function findExposed(array $tokens): array {

		$read = [];
		$hidden = [];
		$top = TRUE;

		foreach($tokens as $i => [$type, $text, $line]) {

			if($type === T_NEW) {
				$top = FALSE;
			}

			if($type !== T_STRING or ($tokens[$i + 1][0] ?? NULL) !== '(') {
				continue;
			}

			if($text === 'hideParameter' and $top) {

				for($j = $i + 2; ($tokens[$j][0] ?? ')') !== ')'; $j++) {
					$hidden[] = self::getString($tokens[$j]);
				}

			} else if(in_array($text, self::READERS, TRUE)) {

				$name = self::getString($tokens[$i + 2]);

				if($name === 'code' or $name === 'state') {
					$read[$name] ??= $line;
				}

			}

		}

		return isset($read['code']) ? array_diff_key($read, array_flip(array_filter($hidden))) : [];

	}

}
?>
