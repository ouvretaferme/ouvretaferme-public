<?php
namespace structure;

/**
 * L'adresse que le navigateur a envoyée entre telle quelle dans deux attributs : le script qui ouvre l'interstitiel et
 * le lien qui déplie un graphique mois par mois. Un lien piégé ne doit sortir ni de la chaîne du script ni de
 * l'attribut.
 *
 * Lancement : dev/test package=structure file=InterstitialAddress
 */
class InterstitialAddressTest extends \Test {

	const REQUEST = '/ferme/1/ventes?'.InterstitialLib::PARAMETER.'='.InterstitialLib::SIGNUP_QUOTATION.'&x=&apos;);alert(1)//"><script>alert(2)</script>';

	public function testLoaderKeepsAddressInString(): void {

		$eStructure = new Structure(['id' => FixtureLib::F1]);

		$html = new InterstitialUi()->getLoader($eStructure, InterstitialLib::SIGNUP_QUOTATION, self::REQUEST);

		$this->assertFalse(str_contains($html, '<script>'), 'une balise de l\'adresse sort de l\'attribut : '.$html);

		$request = \util\HttpUi::removeArgument(self::REQUEST, InterstitialLib::PARAMETER);
		$expected = 'history.replaceState(history.state, "", '.json_encode($request).'); new Ajax.Navigation(this).url('.json_encode(StructureUi::urlInterstitial($eStructure, InterstitialLib::SIGNUP_QUOTATION)).').fetch()';

		$this->assertEquals($expected, $this->getAttribute($html, 'div', 'onrender'), 'le script lu par le navigateur ne garde pas l\'adresse dans sa chaîne');

	}

	public function testMonthlyLinkKeepsAddressInAttribute(): void {

		$html = new \main\ChartUi()->getMonthlyLink(NULL, 'sales', self::REQUEST);

		$this->assertFalse(str_contains($html, '<script>'), 'une balise de l\'adresse sort du lien : '.$html);
		$this->assertEquals(\util\HttpUi::setArgument(self::REQUEST, 'monthly', 'sales'), $this->getAttribute($html, 'a', 'href'), 'le lien lu par le navigateur n\'est pas l\'adresse de départ');

	}

	private function getAttribute(string $html, string $tag, string $attribute): string {

		$document = new \DOMDocument();
		$document->loadHTML('<html><body>'.$html.'</body></html>', LIBXML_NOERROR);

		return $document->getElementsByTagName($tag)->item(0)->getAttribute($attribute);

	}

}
?>
