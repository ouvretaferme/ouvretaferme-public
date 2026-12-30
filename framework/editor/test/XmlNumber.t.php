<?php
namespace editor;

/**
 * Un nombre ne se coupe pas en fin de ligne : à la lecture, l'espace entre ses milliers et celle qui précède € ou %
 * deviennent insécables (`FormatterUi::bindNumbers()`). Le texte rendu est ici le contrat, comme dans `XmlQuote` : l'œil
 * ne voit le défaut qu'au hasard d'une fin de ligne.
 *
 * Lancement : dev/test package=editor file=XmlNumber
 */
class XmlNumberTest extends \Test {

	const NBSP = "\u{a0}";

	private function decode(string $html): string {
		return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/** Le texte lu, avec `_` à la place de chaque espace insécable. */
	private function read(string $paragraph, array $options = []): string {
		return str_replace(self::NBSP, '_', $this->decode(new ReadorFormatterUi()->getFromXml('<main><p>'.$paragraph.'</p></main>', $options)));
	}

	public function testANumberIsNotCut(): void {

		foreach([
			'Un revenu de 2 000 € par mois' => 'Un revenu de 2_000_€ par mois',
			'de 1 234 567,50 € à 12 000 €' => 'de 1_234_567,50_€ à 12_000_€',
			'2 000' => '2_000',
			'soit 5 % ou 5,5 % du total' => 'soit 5_% ou 5,5_% du total',
			'(120 000 graines)' => '(120_000 graines)',
			'15 €/kg' => '15_€/kg',
		] as $text => $expected) {
			$this->assertEquals('<p>'.$expected.'</p>', $this->read($text), $text);
		}

	}

	public function testOtherSpacesAreLeftAlone(): void {

		foreach([
			'en 2026 150 personnes' => 'une année suivie d\'un nombre',
			'06 12 34 56 78' => 'un numéro de téléphone écrit par paires',
			'3,5 200' => 'un nombre à virgule suivi d\'un autre',
			'2.500 000' => 'un nombre dont les milliers se séparent par un point, suivi d\'un autre',
			'2 0000' => 'quatre chiffres ne sont pas des milliers',
			'le prix en € et la part en %' => 'un signe sans nombre',
			'10 kg' => 'une autre unité',
		] as $text => $message) {
			$this->assertEquals('<p>'.$text.'</p>', $this->read($text), $message);
		}

	}

	/** Une longue suite de nombres liée en entier déborderait d'un téléphone. */
	public function testALongSeriesStillBreaks(): void {
		$this->assertEquals('<p>100_200_300_400 500_600_700</p>', $this->read('100 200 300 400 500 600 700'), 'trois groupes au plus se lient');
	}

	public function testFormattedText(): void {

		$this->assertEquals('<p>Gagner <b>2_000_€</b> et «_3_000_€_»</p>', $this->read('Gagner <b>2 000 €</b> et « 3 000 € »'), 'dans une mise en forme et entre des guillemets');
		$this->assertEquals('<p><b>2_000</b> €</p>', $this->read('<b>2 000</b> €'), 'une espace de l\'autre côté d\'une mise en forme reste sécable, comme le dit bindNumbers()');

		$html = $this->read('Voir <a url="https://exemple.org/?q=2 000 €">2 000 €</a>', ['domain' => 'exemple.org']);

		$this->assertEquals('<p>Voir <a href="https://exemple.org/?q=2 000 €">2_000_€</a></p>', rawurldecode($html), 'le texte du lien est traité, son adresse garde ses espaces');

	}

	public function testEveryReadingPath(): void {

		$html = $this->decode(new ReadorFormatterUi()->getFromXml('<main><header size="0">2 000 €</header><ul><li>3 000 €</li></ul></main>'));

		$this->assertEquals('<h2>2_000_€</h2><ul><li>3_000_€</li></ul>', str_replace(self::NBSP, '_', $html), 'un titre et une liste');
		$this->assertEquals('<p>2_000_€</p>', $this->read('2 000 €', ['isEmail' => TRUE]), 'un courriel');

	}

	/**
	 * L'espace insécable U+00A0 envoyée est ramenée à une espace ordinaire à l'enregistrement : la lecture la rend.
	 */
	public function testAStoredTextComesBackBound(): void {

		$xml = (string)new XmlLib()->fromHtml('<p>2'.self::NBSP.'000'.self::NBSP.'€</p>');

		$this->assertEquals('<main><p>2 000 €</p></main>', $xml, 'le contenu enregistré porte des espaces ordinaires');
		$this->assertEquals('<p>2_000_€</p>', str_replace(self::NBSP, '_', $this->decode(new ReadorFormatterUi()->getFromXml($xml))), 'la lecture les lie');
		$this->assertEquals('<p>2 000 €</p>', $this->decode(new EditorFormatterUi()->getFromXml($xml)), 'l\'éditeur montre les espaces enregistrées');

	}

}
?>
