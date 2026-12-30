<?php
namespace website;

class WidgetLib {

	use \Notifiable;

	public static function fill(Website $eWebsite, Webpage $eWebpage): void {

		if($eWebpage->empty()) {
			return;
		}

		$eWebpage['widgets'] = [];

		if($eWebpage['content'] === NULL) {
			return;
		}

		$widgets = self::getWidgets($eWebsite);

		$found = preg_match_all('/\@('.implode('|', array_keys($widgets)).')(=([0-9]+))?/s', $eWebpage['content'], $matches);

		$values = [];

		for($i = 0; $i < $found; $i++) {

			$original = mb_strtolower($matches[0][$i]);
			$app = $matches[1][$i];

			$values[$app][$original] = ($matches[3][$i] !== '') ? (int)$matches[3][$i] : NULL;

		}

		foreach($values as $app => $valuesByCode) {

			$closures = $widgets[$app]($valuesByCode);

			foreach(array_keys($valuesByCode) as $original) {
				$eWebpage['widgets'][$original] = $closures[$original];
			}

		}

	}

	/**
	 * Les widgets qu'un site peut poser, chacun par la fabrique qui le rend à partir de la valeur écrite après
	 * son nom (`@shop=12`). Une fabrique reçoit en une fois les valeurs de tous les codes de la page qui la nomment,
	 * par code écrit, et rend un widget pour chacun de ces codes : l'auteur d'une page écrit autant de codes qu'il
	 * veut, et ce qu'ils désignent se lit en un nombre de requêtes qui ne dépend pas de celui des codes. Ceux des
	 * boutiques et des AMAP viennent du code fermé, sur un événement. Celui d'un abonnement s'appelle en direct, comme
	 * `hasMembership()`.
	 */
	public static function getWidgets(Website $eWebsite): array {

		return array_replace(
			[
				'contactForm' => fn(array $values) => array_fill_keys(array_keys($values), self::getContactForm($eWebsite)),
				'newsletterForm' => fn(array $values) => array_fill_keys(array_keys($values), self::getNewsletterForm($eWebsite)),
			],
			\structure\StructureSetting::hasCommercialisationApp() ? ['abonnement' => fn(array $values) => \pass\WidgetLib::getOffers($eWebsite, $values)] : [],
			...self::notify('getWidgets', $eWebsite)
		);

	}

	/**
	 * Le script qu'un autre site internet charge pour poser le bloc `$h` dans son élément `$target`, avec la feuille des
	 * widgets. Le bloc y entre par json_encode(), qui n'écrit que de l'ASCII : un retour chariot dans un nom saisi
	 * arrêterait le script, et un accent se lirait de travers sur un site qui n'est pas en UTF-8. `$target` vient de
	 * l'adresse du script, et la page refuse d'abord ce que toFqn() changerait.
	 */
	public static function getScriptAction(string $target, string $h): \DataAction {

		$css = \Lime::getUrl().\Asset::getCssPath('website', 'widget.css');
		$key = random_int(0, 1000000);
		$content = json_encode($h, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

		$script = <<<END

		let otfCss$key  = document.createElement('link');
		otfCss$key.rel  = 'stylesheet';
		otfCss$key.type = 'text/css';
		otfCss$key.href = '$css';

		document.getElementsByTagName("head")[0].appendChild(otfCss$key);

		document.getElementById("$target").innerHTML = $content;
END;

		return new \DataAction($script, 'application/javascript');

	}

	/**
	 * Un modèle de site qui pose le bouton d'adhésion ne se met pas en ligne seul tant que le bouton ne mène nulle part.
	 */
	public static function hasMembership(Website $eWebsite): bool {
		return (
			\structure\StructureSetting::hasCommercialisationApp() and
			\amap\WidgetLib::hasMembership($eWebsite)
		);
	}

	public static function getContactForm(Website $eWebsite): ?\Closure {

		return fn() => new ContactUi()->getForm($eWebsite);

	}

	public static function getNewsletterForm(Website $eWebsite): ?\Closure {

		if(\structure\StructureSetting::hasMailPackage() === FALSE) {
			return fn() => '';
		}

		return fn() => new NewsletterUi()->getForm($eWebsite);

	}

}
?>
