<?php
namespace dev;

/**
 * L'adresse du sprite des icônes suit son contenu, jusque dans la caisse sans réseau.
 *
 * Les navigateurs gardent quinze jours ce que sert `/static/` (`framework/dev/conf/rewrite/static.cfg`), et le service
 * worker de la caisse garde ses fichiers par adresse. Un glyphe ajouté sous une adresse qui ne bouge pas reste donc
 * invisible chez qui a déjà chargé le sprite, et rien ne le montre à celui qui l'a ajouté : son navigateur a le bon fichier.
 *
 * Deux règles :
 * - `sprite`, par cas : l'adresse du sprite ne se compose que dans `\Asset::getSpritePath()`, qui y met l'empreinte ;
 * - les dossiers qui font la version des assets sont ceux dont un changement la fait recalculer, et le sprite est dans
 *   l'un d'eux : la caisse ne renouvelle ses fichiers gardés qu'avec cette version.
 *
 * Ce qu'elle ne voit pas : une adresse dont le nom du sprite est assemblé de plusieurs morceaux, ou celle de
 * `getSpritePath()` coupée à son `?`.
 *
 * Lancement : dev/test package=dev file=AssetVersionSentinel
 */
class AssetVersionSentinelTest extends SentinelTest {

	const WORKFLOW = '.github/workflows/asset.yml';

	/**
	 * Les fichiers qui nomment le sprite, et pourquoi.
	 */
	const SPRITE = [
		'framework/core/Asset.php:bootstrap-icons-1.13.1.svg' => 'la constante dont getSpritePath() compose l\'adresse',
		'internal/security/lib/Software.l.php:framework/util/static/lib/bootstrap-icons-1.13.1.svg' => 'le chemin du fichier dans le dépôt, pour le suivi des bibliothèques servies',
		'main/main/browser/copy.js:framework/util/static/lib/bootstrap-icons-1.13.1.svg' => 'le chemin du fichier dans le dépôt, dans la notice de ce que le script ne recopie pas',
	];

	public function init() {

		foreach($this->getPhpTokens(['bootstrap-icons']) as $file => $tokens) {

			foreach(self::findPhpSprites($tokens) as $name => $line) {
				$this->addFoundKey('sprite', $file, $name, $line);
			}

		}

		foreach([...SentinelLib::getFiles('.js'), ...SentinelLib::getFiles('.css')] as $file => $path) {

			foreach(self::findSprites(file_get_contents($path)) as $name => $line) {
				$this->addFoundKey('sprite', $file, $name, $line);
			}

		}

	}

	public function testSpriteAddress(): void {
		$this->assertDeclared('sprite', self::SPRITE, 'le nom du sprite des icônes écrit hors de \Asset : son adresse porte une version et se demande à \Asset::getSpritePath(), en JS à Lime.Asset.sprite');
	}

	public function testVersionDirectories(): void {

		preg_match('#^[^/]+/[^/]+/(static/[^/]+)/#', self::getSpriteFile(), $match);

		$this->assertTrue(in_array($match[1], PackageLib::ASSET_DIRECTORIES, TRUE), 'PackageLib::ASSET_DIRECTORIES ne compte plus '.$match[1].', où est le sprite des icônes : la caisse garderait l\'ancien sous l\'ancienne adresse, et ses icônes seraient vides sans réseau');

		// Les workflows ne partent pas dans la copie publiée : celui-ci reste jugé dans le dépôt de l'équipe
		if(SentinelLib::isRemovedByExport(self::WORKFLOW)) {
			return;
		}

		$directories = self::findDirectories(file_get_contents(SentinelLib::getRoot().'/'.self::WORKFLOW));

		$missing = array_diff(PackageLib::ASSET_DIRECTORIES, $directories);

		$this->assertEquals([], $missing, 'dossiers de PackageLib::ASSET_DIRECTORIES, qui fait foi, dont un changement ne lance pas '.self::WORKFLOW.' : la version des assets resterait l\'ancienne en production. Les ajouter à ses paths : '.implode(', ', $missing));

	}

	public function testDetectors(): void {

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			// bootstrap-icons-1.13.1.svg
			$a = \Asset::directory('util').'/lib/bootstrap-icons-1.13.1.svg#'.$name;
			$b = '<use href="/static/framework/util/lib/bootstrap-icons-2.0.0.svg?1#x"/>';
			$c = "{$directory}/lib/bootstrap-icons.svg";
			$d = \Asset::getSpritePath().'#'.$name;
			$e = 'bootstrap-icons-1.13.1';
			PHP);

		$this->assertEquals([
			'/lib/bootstrap-icons-1.13.1.svg' => 3,
			'/static/framework/util/lib/bootstrap-icons-2.0.0.svg' => 4,
			'/lib/bootstrap-icons.svg' => 5,
		], self::findPhpSprites($tokens), 'le détecteur PHP');

		$this->assertEquals([
			'/lib/bootstrap-icons-1.13.1.svg' => 2,
		], self::findSprites("const symbol = icon.includes('/bootstrap-icons-');\nmask: url(/lib/bootstrap-icons-1.13.1.svg#x);\nLime.Asset.sprite +'#trash'"), 'le détecteur JS et CSS');

		$this->assertEquals(['static/js', 'static/lib'], self::findDirectories("    paths:\n      - '*/*/static/js/**'\n      - \"*/*/static/lib/**\"\n      - framework/dev/lib/Package.l.php\n"), 'le détecteur du workflow');

	}

	/** Le fichier du dépôt que nomme l'adresse du sprite, par la réécriture de `static.cfg`. */
	private static function getSpriteFile(): string {
		return preg_replace('#^/static/([^/]+/[^/]+)/([^?]+).*$#', '$1/static/$2', \Asset::getSpritePath());
	}

	/**
	 * @return array<string, int>
	 */
	private static function findPhpSprites(array $tokens): array {

		$found = [];

		foreach($tokens as [$type, $text, $line]) {

			if(in_array($type, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], TRUE)) {

				foreach(self::findSprites($text) as $name => $offset) {
					$found[$name] ??= $line + $offset - 1;
				}

			}

		}

		return $found;

	}

	/**
	 * @return array<string, int>
	 */
	private static function findSprites(string $code): array {

		preg_match_all('#[\w./-]*bootstrap-icons[\w.-]*\.svg#', $code, $matches, PREG_OFFSET_CAPTURE);

		$found = [];

		foreach($matches[0] as [$name, $offset]) {
			$found[$name] ??= substr_count($code, "\n", 0, $offset) + 1;
		}

		return $found;

	}

	/**
	 * @return string[]
	 */
	private static function findDirectories(string $workflow): array {

		preg_match_all('#^\s+- [\'"]?\*/\*/(static/\w+)/\*\*[\'"]?$#m', $workflow, $matches);

		return $matches[1];

	}

}
?>
