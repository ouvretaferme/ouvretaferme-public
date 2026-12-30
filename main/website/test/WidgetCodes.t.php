<?php
namespace website;

/**
 * « Copier » sous chacun des deux codes d'un widget (`WidgetUi::getCodes()`) copie le code qu'il suit : les deux codes
 * se collent sur deux sites différents, et le bouton qui viserait l'autre donnerait un code sans effet là où il est collé.
 *
 * Lancement : dev/test package=website file=WidgetCodes
 */
class WidgetCodesTest extends \Test {

	const CODE = '@widget';
	const SCRIPT = '<script>"zz"</script><div id="zz"></div>';

	private function getCodes(Website $eWebsite, bool $copy): \Dom\HTMLDocument {

		$h = WidgetUi::getCodes(new \structure\Structure(['id' => 12]), $eWebsite, self::CODE, self::SCRIPT, copy: $copy);

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$h.'</body>', LIBXML_NOERROR);

	}

	/** Le texte que copie chaque bouton, dans l'ordre de l'écran. */
	private function getCopied(\Dom\HTMLDocument $html): array {

		$copied = [];

		foreach($html->querySelectorAll('.website-code') as $position => $block) {

			foreach($block->querySelectorAll('[data-copy-selector]') as $button) {

				$code = $html->querySelector($button->getAttribute('data-copy-selector'));
				$copied[$position][] = $block->contains($code) ? $code->textContent : NULL;

			}

		}

		return $copied;

	}

	private function getWebsite(): Website {

		// En mémoire : l'écran ne lit du site que son adresse
		return new Website([
			'eWebsiteDomain' => new \reference\WebsiteDomain([
				'id' => 1,
				'internalDomain' => 'zzcodes',
				'domain' => NULL,
				'domainStatus' => NULL
			])
		]);

	}

	public function testEachButtonCopiesItsCode(): void {

		$this->assertEquals([[self::CODE], [self::SCRIPT]], $this->getCopied($this->getCodes($this->getWebsite(), TRUE)), 'avec un site, chaque bouton copie le code qu\'il suit');
		$this->assertEquals([1 => [self::SCRIPT]], $this->getCopied($this->getCodes(new Website(), TRUE)), 'sans site, seul le code d\'un autre site se copie');
		$this->assertEquals([], $this->getCopied($this->getCodes($this->getWebsite(), FALSE)), 'sans $copy, aucun bouton');

	}

}
?>
