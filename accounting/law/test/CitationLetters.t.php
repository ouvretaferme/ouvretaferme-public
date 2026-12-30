<?php
namespace law;

/**
 * Les numéros d'article à lettres que lit `CitationLib` : une lettre, un suffixe, puis une seconde lettre
 * (« 302 septies A ter A ») se rangent sous une seule clé, sans changer celle des formes plus courtes.
 *
 * Lancement : dev/test package=law file=CitationLetters
 */
class CitationLettersTest extends \Test {

	public function testLetterAfterSuffix(): void {

		$this->assertEquals(['CGI 302 septies A ter A'], CitationLib::extract('(CGI art. 302 septies A ter A)'), 'lettre, suffixe, puis seconde lettre');
		$this->assertEquals(['CGI 302 septies A ter A'], CitationLib::extract('l\'article 302 septies A ter A du CGI'), 'article, puis code');

	}

	public function testShorterFormsKeepTheirKey(): void {

		$this->assertEquals(['CGI 302 septies A bis'], CitationLib::extract('(CGI art. 302 septies A bis)'), 'lettre puis suffixe');
		$this->assertEquals(['CGI 302 bis ZO'], CitationLib::extract('(CGI art. 302 bis ZO)'), 'suffixe puis lettres');
		$this->assertEquals(['CGI 1693 bis'], CitationLib::extract('(CGI art. 1693 bis)'), 'suffixe seul');

	}

	/** Un article réglementaire à étoile (« R*196-1 ») se range sous la même clé que sa forme sans étoile. */
	public function testStarredArticle(): void {

		foreach(['LPF, art. R*196-1', 'LPF, art. R* 196-1', 'LPF, art. R.* 196-1', 'LPF, art. R. *196-1', 'LPF, art. R196-1', 'l\'article R*196-1 du LPF'] as $citation) {
			$this->assertEquals(['LPF R196-1'], CitationLib::extract($citation), $citation);
		}

	}

	/** Une citation que le commentaire coupe après le nom du code se lit entière, et la veille la montre à sa première ligne. */
	public function testCitationOverTwoLines(): void {

		foreach(["\t * repris par CIBS,\n\t * art. L222-2).\n", "\t\t// repris par CIBS,\n\t\t// art. L222-2)\n"] as $content) {

			$this->assertEquals(['CIBS L222-2'], CitationLib::extract($content), $content);

			$path = tempnam(sys_get_temp_dir(), 'citation');
			file_put_contents($path, "<?php\n".$content);

			$this->assertEquals([2], array_keys(CitationLib::getLines($path, 'CIBS L222-2')), 'ligne de '.$content);

			unlink($path);

		}

		$this->assertEquals(['CCOM L123-28', 'CGI 50-0'], CitationLib::extract("\t * (article 50-0, 5 du CGI,\n\t * article L123-28 du code de commerce)"), 'un code ne prend pas l\'article de la ligne suivante, qui a le sien');

	}

}
?>
