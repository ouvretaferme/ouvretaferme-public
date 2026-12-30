<?php
namespace sequence;

/**
 * Les itinéraires techniques s'éteignent par structure (`Structure::acceptSequence()`). Deux inventaires tiennent la
 * fermeture : chaque bloc de pages du package porte la garde, et chaque fichier d'ailleurs qui mène à une page des
 * itinéraires dit ce qui le ferme.
 *
 * Elle lit les sources et non ce qui s'affiche : une garde posée sur la mauvaise structure, ou une adresse écrite à la
 * main (la carte d'une culture jointe, fermée par `linked`), lui échappent.
 *
 * Lancement : dev/test package=sequence file=SequenceFeatureSentinel
 */
class SequenceFeatureSentinelTest extends \dev\SentinelTest {

	/**
	 * Les fichiers hors du package qui mènent à une page des itinéraires, par `<fichier>:<méthode>`, avec leur garde.
	 */
	const LINKS = [
		'base/structure/ui/Structure.u.php:urlCultivationSequences' => 'l\'adresse de l\'entrée du menu, que MenuLib::getCategories() retire itinéraires éteints',
		'community/forum/page/itinerary.p.php:url' => 'la publication et sa modification refusées itinéraires éteints ; le renvoi d\'une publication masquée se remplace par un refus sur place',
		'crop/series/page/series.p.php:url' => 'doCreateSequence, que Series::acceptCreateSequence() ferme',
		'crop/series/ui/Series.u.php:link' => 'la fiche de la série juge acceptSequence() ; le rappel de createFromSequence est servi par une route fermée',
	];

	private static array $unguarded = [];

	public function init(): void {

		foreach(\dev\SentinelLib::getFiles('.p.php') as $file => $path) {

			if(str_starts_with($file, 'crop/sequence/page/') and str_starts_with($file, 'crop/sequence/page/configure/') === FALSE) {

				foreach(self::findUnguardedPages(file_get_contents($path)) as $line) {
					self::$unguarded[] = $file.':'.$line;
				}

			}

		}

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(str_starts_with($file, 'crop/sequence/') or str_ends_with($file, '.t.php')) {
				continue;
			}

			foreach(self::findLinks(file_get_contents($path)) as [$method, $line]) {
				$this->addFoundKey('links', $file, $method, $line);
			}

		}

	}

	public function testEveryPageOfThePackageIsGuarded(): void {

		$this->assertEquals([], self::$unguarded, 'un bloc de pages des itinéraires ne juge pas acceptSequence() : '.implode(', ', self::$unguarded));

	}

	public function testEveryLinkSaysWhatClosesIt(): void {

		$this->assertDeclared('links', self::LINKS, 'ce lien mène à une page fermée itinéraires éteints : le garder par acceptSequence(), puis le déclarer avec sa garde');

	}

	public function testDetectors(): void {

		$code = <<<'PHP'
			<?php
			new \sequence\SequencePage(fn($data) => $data->validate('acceptSequence'))->read('a', fn() => NULL);
			// acceptSequence en commentaire ne garde rien
			new Page()->post('query', fn($data) => NULL);
			PHP;

		$this->assertEquals([4], self::findUnguardedPages($code));

		$code = <<<'PHP'
			<?php
			$a = \sequence\SequenceUi::url($e).\sequence\SequenceUi::link($e);
			$b = self::urlCultivationSequences($eStructure);
			public static function urlCultivationSequences(Structure $eStructure): string {}
			// SequenceUi::url() en commentaire
			PHP;

		$this->assertEquals([['url', 2], ['link', 2], ['urlCultivationSequences', 3]], self::findLinks($code));

	}

	/** Le source sans ses commentaires, chaque ligne à sa place. */
	private static function removeComments(string $code): string {

		return implode('', array_map(
			fn($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], TRUE) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1]) : $token,
			token_get_all($code)
		));

	}

	private static function getLine(string $code, int $offset): int {
		return substr_count($code, "\n", 0, $offset) + 1;
	}

	/** @return int[] La ligne de chaque bloc de pages sans la garde. */
	private static function findUnguardedPages(string $code): array {

		$code = self::removeComments($code);

		preg_match_all('/\bnew\s+\\\\?[\w\\\\]*Page\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE);

		$offsets = array_column($matches[0], 1);
		$lines = [];

		foreach($offsets as $position => $offset) {

			$block = substr($code, $offset, ($offsets[$position + 1] ?? strlen($code)) - $offset);

			if(str_contains($block, 'acceptSequence') === FALSE) {
				$lines[] = self::getLine($code, $offset);
			}

		}

		return $lines;

	}

	/** @return array<array{string, int}> La méthode et la ligne de chaque lien vers une page des itinéraires. */
	private static function findLinks(string $code): array {

		if(str_contains($code, 'SequenceUi') === FALSE and str_contains($code, 'urlCultivationSequences') === FALSE) {
			return [];
		}

		$code = self::removeComments($code);

		preg_match_all('/SequenceUi(?:::|\(\)->)(url|link)\s*\(|::(urlCultivationSequences)\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE|PREG_SET_ORDER);

		return array_map(fn($match) => [$match[2][0] ?? $match[1][0], self::getLine($code, $match[0][1])], $matches);

	}

}
?>
