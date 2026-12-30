<?php
namespace amap;

/**
 * Les pastilles d'aide des écrans d'une AMAP : chaque écran, et chaque geste qui écrit sans retour,
 * mène à sa leçon de l'aide, et à sa partie quand la leçon en a une. Seule cette classe nomme les
 * leçons de l'AMAP : un écran pose `getButton()` avec sa clé, et la page dit si l'aide paraît
 * (`StartLib::hasHelp()`).
 *
 * Une leçon se lit par sa clé dans `\learning\HelpUi::LESSONS`. Tant que sa clé n'y est pas, sa
 * pastille ne rend rien, sans place vide ni lien vers l'accueil de l'aide : elle s'allume le jour où la
 * clé y entre, sans autre code.
 */
class HelpUi {

	/**
	 * L'écran ou le geste, puis la clé de sa leçon et l'ancre de sa partie, `NULL` pour la tête de la
	 * leçon. Les ancres sont celles que l'auteur a enregistrées sur chaque partie, que rien ne recalcule.
	 */
	const SCREENS = [
		'close' => ['amap-fermer', NULL],
		'contract' => ['amap-contrat-modifier', NULL],
		'contract-publish' => ['amap-contrats', 'publier-le-contrat'],
		'contract-tunnel' => ['amap-contrats', NULL],
		'customers' => ['amap-adherents', NULL],
		'distribution-cancel' => ['amap-distributions', 'annuler-une-distribution'],
		'distribution-postpone' => ['amap-distributions', 'reporter-une-livraison'],
		'distributions' => ['amap-distributions', NULL],
		'duties' => ['amap-permanences', NULL],
		'enroll' => ['amap-souscriptions', 'souscrire-a-un-contrat'],
		'holder-cancel' => ['amap-producteur-distribution', 'je-ne-peux-pas-livrer-une-date-que-faire'],
		'holder-postpone' => ['amap-producteur-distribution', 'je-ne-peux-pas-livrer-une-date-que-faire'],
		'producer-contracts' => ['amap-contrats', NULL],
		'producer-delivery' => ['amap-producteur', 'vos-regles-de-retrait'],
		'producer-distributions' => ['amap-producteur-distribution', NULL],
		'producer-payments' => ['amap-reglements', NULL],
		'producers' => ['amap-producteurs', NULL],
		'producers-contracts' => ['amap-contrats', NULL],
		'producers-wallets' => ['amap-reglements-bureau', NULL],
		'referent-space' => ['amap-referents', 'a-quoi-sert-un-referent-et-comment-le-choisir'],
		'referents' => ['amap-referents', 'a-quoi-sert-un-referent-et-comment-le-choisir'],
		'requests' => ['amap-demandes', NULL],
		'settings' => ['amap-options', NULL],
		'settings-charter' => ['amap-options', 'a-quoi-sert-la-charte'],
		'settings-remind' => ['amap-options', 'prevenir-les-adherents-avant-une-distribution'],
		'sheet' => ['amap-jour-distribution', NULL],
		'sheet-producer' => ['amap-producteur-distribution', 'que-faire-le-jour-de-la-distribution'],
	];

	/**
	 * L'écran dont la pastille ouvre toute l'aide des AMAP (`urlSection()`), et non une leçon.
	 */
	const DASHBOARD = 'dashboard';

	/**
	 * Les leçons en ligne dont la clé n'est pas encore dans `LESSONS` : leurs pastilles restent
	 * éteintes. Une clé en sort le jour où elle y entre.
	 */
	const AWAITED = [];

	/**
	 * Le lien de la pastille d'un écran, ou `NULL` quand sa leçon n'est pas dans `$lessons`. Les leçons
	 * se passent en argument pour qu'un test éprouve l'allumage d'une leçon sans toucher à la constante.
	 *
	 * L'aide vit sur le site principal, quand l'AMAP s'ouvre aussi sur circuitscourts.fr : de là, le lien emporte le
	 * compte (`PassageUi`). Une installation sans aide mène déjà à l'adresse entière de celle de la production.
	 */
	public static function getUrl(string $screen, array $lessons = \learning\HelpUi::LESSONS): ?string {

		[$lesson, $anchor] = self::SCREENS[$screen];

		if(array_key_exists($lesson, $lessons) === FALSE) {
			return NULL;
		}

		return self::getPassage(\learning\HelpUi::url($lesson).($anchor === NULL ? '' : '#section-'.$anchor));

	}

	/**
	 * Toute l'aide des AMAP sur une page, où mène le tableau de bord, qui n'a pas de leçon à lui.
	 */
	public static function urlSection(): string {
		return self::getPassage(\learning\HelpUi::urlSection('amap'));
	}

	private static function getPassage(string $url): string {
		return str_starts_with($url, '/') ? \user\PassageUi::urlRelative($url) : $url;
	}

	/**
	 * La pastille d'un écran, ou rien quand l'aide ne paraît pas sur l'AMAP ou que sa leçon manque.
	 * Dans un panneau, `$blank` l'ouvre dans un autre onglet, pour ne pas fermer un formulaire rempli.
	 */
	public static function getButton(string $screen, bool $help, string $size = '', bool $blank = FALSE): string {

		if($help === FALSE) {
			return '';
		}

		$url = ($screen === self::DASHBOARD) ? self::urlSection() : self::getUrl($screen);

		if($url === NULL) {
			return '';
		}

		return \learning\HelpUi::getButton($url, blank: $blank, size: $size);

	}

	/**
	 * Un titre suivi de la pastille de son geste, en petit, ou le titre seul : un panneau ou une section
	 * de l'écran qui la pose ne garde ni espace ni place vide quand elle ne paraît pas. Elle s'ouvre dans
	 * un autre onglet, pour ne pas fermer un formulaire rempli.
	 */
	public static function getTitle(string $title, string $screen, bool $help): string {

		$button = self::getButton($screen, $help, 'btn-xs', blank: TRUE);

		return ($button === '') ? $title : $title.' '.$button;

	}

}
?>
