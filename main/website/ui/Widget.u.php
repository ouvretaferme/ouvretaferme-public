<?php
namespace website;

class WidgetUi {

	/**
	 * Les deux codes qui posent un widget : `$code` dans une page d'un site créé avec Ouvretaferme, `$script` sur un autre
	 * site. `$empty` précède le bouton de création quand la structure n'a pas de site. `$copy` pose « Copier » sous chaque
	 * code, pour un seul bloc par écran : le bouton trouve son code par un identifiant de la page.
	 */
	public static function getCodes(\structure\Structure $eStructure, Website $eWebsite, string $code, string $script, string $empty = '', bool $copy = FALSE): string {

		\Asset::css('website', 'manage.css');

		$h = '<h4>'.s("Code à copier sur un site internet créé avec {siteName}").'</h4>';

		$h .= '<div class="website-code">';

			if($eWebsite->empty()) {

				$h .= $empty;
				$h .= '<a href="/website/manage?id='.$eStructure['id'].'" class="btn btn-primary">'.s("Créer mon site internet").'</a>';

			} else {

				$h .= '<dl class="util-presentation util-presentation-1">';
					$h .= '<dt>'.s("Site internet").'</dt>';
					$h .= '<dd>'.WebsiteUi::link($eWebsite).'</dd>';
				$h .= '</dl>';

				$h .= '<br/>';

				$h .= self::getCode('website-code-page', $code, $copy);

			}

		$h .= '</div>';

		$h .= '<h4>'.s("Code à copier sur un autre site internet").'</h4>';

		$h .= '<div class="website-code">';
			$h .= self::getCode('website-code-script', $script, $copy);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le code à coller sur un autre site pour qu'il charge le script `$src`, qui pose son bloc dans l'élément `$target`
	 * (`WidgetLib::getScriptAction()`). Les sites qui le portent ne se corrigent pas d'ici.
	 */
	public static function getEmbedScript(string $src, string $target): string {
		return '<script type="text/javascript">(function() { const element = document.createElement("script"); element.src = "'.$src.'"; document.getElementsByTagName("head")[0].appendChild(element); })()</script><div id="'.$target.'"></div>';
	}

	private static function getCode(string $id, string $code, bool $copy): string {

		if($copy === FALSE) {
			return '<code>'.encode($code).'</code>';
		}

		$h = '<code id="'.$id.'">'.encode($code).'</code>';

		$h .= '<div class="mt-1">';
			$h .= \util\TextUi::copy('#'.$id, s("Code copié"), s("Copier"));
		$h .= '</div>';

		return $h;

	}

}
?>
