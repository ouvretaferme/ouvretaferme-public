<?php
namespace main;

/**
 * Les polices proposées aux sites et aux boutiques (`CustomizeUi`) sont servies par nous. Chargée chez un tiers, une police lui
 * donne l'adresse IP de chaque visiteur du site d'une structure, sans que personne l'ait accepté.
 *
 * Trois listes disent la même chose et se comparent dans les deux sens : les polices proposées, les feuilles de
 * `static/css/font/`, une par police, et les fichiers de `static/fonts/custom/`. Une police proposée sans feuille s'afficherait
 * dans la police de repli, sans que rien le signale.
 *
 * Ne voit pas une adresse composée par morceaux, ni la police qu'une structure appelle dans un contenu qu'elle a collé.
 *
 * Lancement : dev/test package=main file=FontSentinel
 */
class FontSentinelTest extends \Test {

	const STYLES = 'main/main/static/css/font';
	const FILES = 'main/main/static/fonts/custom';

	/** Les hôtes qui servent des polices, écrits en deux morceaux pour que ce fichier ne se trouve pas lui-même. */
	const HOSTS = ['fonts.google'.'apis.com', 'fonts.g'.'static.com', 'fonts.bunny'.'.net', 'use.type'.'kit.net'];

	public function testOfferedFontsHaveTheirStyle(): void {

		$offered = [];
		$wrong = [];

		foreach([...CustomizeUi::CUSTOM_FONTS, ...CustomizeUi::CUSTOM_TITLE_FONTS] as $font) {

			$file = basename(parse_url(CustomizeUi::getFontPath($font), PHP_URL_PATH));
			$path = \dev\SentinelLib::getRoot().'/'.self::STYLES.'/'.$file;
			$offered[$file] = TRUE;

			// La feuille déclare la police que la valeur enregistrée demande, et elle seule. Le navigateur ne lit pas la casse
			// des noms, et « Open sans » est la valeur enregistrée.
			preg_match_all('/font-family: (\'[^\']+\');/', is_file($path) ? file_get_contents($path) : '', $matches);

			if(array_map(mb_strtolower(...), array_values(array_unique($matches[1]))) !== [mb_strtolower(explode(',', $font['value'])[0])]) {
				$wrong[] = $font['label'].' ('.$file.')';
			}

		}

		$this->assertTrue(count($offered) > 40, 'relevé : '.count($offered).' polices proposées');
		$this->assertEquals([], $wrong, 'police proposée par CustomizeUi sans feuille qui la déclare dans '.self::STYLES.', à y ajouter avec ses fichiers dans '.self::FILES.' : '.implode(', ', $wrong));

		$unused = array_values(array_diff($this->getNames(self::STYLES, 'css'), array_keys($offered)));
		$this->assertEquals([], $unused, 'feuille de '.self::STYLES.' dont CustomizeUi ne propose plus la police, à retirer avec ses fichiers : '.implode(', ', $unused));

	}

	public function testDeclaredFilesExist(): void {

		$declared = [];

		foreach($this->getNames(self::STYLES, 'css') as $file) {
			preg_match_all('#url\(/static/main/main/fonts/custom/([^)]+)\)#', file_get_contents(\dev\SentinelLib::getRoot().'/'.self::STYLES.'/'.$file), $matches);
			array_push($declared, ...$matches[1]);
		}

		$declared = array_unique($declared);
		$present = $this->getNames(self::FILES, 'woff2');

		$this->assertTrue(count($declared) > 40, 'relevé : '.count($declared).' fichiers déclarés');

		$missing = array_values(array_diff($declared, $present));
		$this->assertEquals([], $missing, 'fichier de police déclaré dans '.self::STYLES.' et absent de '.self::FILES.', à y poser : '.implode(', ', $missing));

		$unused = array_values(array_diff($present, $declared));
		$this->assertEquals([], $unused, 'fichier de '.self::FILES.' qu\'aucune feuille ne déclare, à déclarer ou à retirer : '.implode(', ', $unused));

	}

	public function testNoFontFromAThirdParty(): void {

		$read = 0;
		$found = [];

		foreach(['.php', '.js', '.css'] as $suffix) {

			foreach(\dev\SentinelLib::getFiles($suffix) as $file => $path) {

				$read++;
				$content = file_get_contents($path);

				foreach(self::HOSTS as $host) {

					if(str_contains($content, $host)) {
						$found[] = $file.' ('.$host.')';
					}

				}

			}

		}

		$this->assertTrue($read > 1000, 'relevé : '.$read.' fichiers lus');
		$this->assertEquals([], $found, 'police chargée chez un tiers, à qui le navigateur donne l\'adresse IP du visiteur, à héberger dans '.self::FILES.' : '.implode(', ', $found));

	}

	private function getNames(string $directory, string $extension): array {
		return array_map(basename(...), glob(\dev\SentinelLib::getRoot().'/'.$directory.'/*.'.$extension));
	}

}
?>
