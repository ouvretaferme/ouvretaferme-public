<?php
namespace main;

Class AdminUi {

	use \Notifiable;

	// Une rangée plus large que l'écran s'ouvre sur son entrée active
	private const REVEAL = 'Lime.Tab.reveal(this.qsa(".active"))';

	/**
	 * Ce qu'accepte un critère libre de `getSearch()`. Zéro et un nombre de vingt chiffres se liraient comme absents, et
	 * rendraient toute la liste : ni l'un ni l'autre n'est un numéro, et zéro n'est pas non plus un texte. Un numéro se
	 * cherche aussi tel que les listes l'écrivent, « #7 », et le critère n'en garde que les chiffres.
	 */
	const NUMBER = '^#?([1-9]\d{0,9})$';
	const TEXT = '^(?!0$)';
	const IP = '^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)$';

	public function __construct() {
		\Asset::css('main', 'admin.css');
		\Asset::css('main', 'admin-night.css');
		\Asset::js('main', 'admin.js');
	}

	/**
	 * L'en-tête d'une page d'administration : la rangée des entrées, puis celle des pages de l'entrée ouverte, rendue par
	 * `getPages()`. La recherche et les filtres de la page vont dans son contenu, au-dessus de sa liste.
	 *
	 * `$waiting` est ce qui attend l'équipe sous l'entrée ouverte, compté à côté de son nom. Il ne compte que ce que
	 * toutes les pages de l'entrée lisent déjà, pour rester le même de l'une à l'autre, et aucune ne lit le nombre d'une
	 * autre entrée pour le bandeau.
	 */
	public function getHeader(string $selection, string $pages = '', int $waiting = 0): string {
		return '<div class="admin-navigation">'.$this->getNavigation($selection, $waiting).$pages.'</div>';
	}

	/**
	 * La seconde rangée du bandeau, les pages de l'entrée ouverte. Une page qui en a un nombre le porte en compteur.
	 *
	 * @param array<string, array{0: string, 1: string, 2?: int}> $links clé => [adresse, libellé, nombre]
	 */
	public static function getPages(array $links, string $selection): string {

		$h = '<div class="admin-navigation-row util-scroll-fade" '.attr('onrender', self::REVEAL).'>';

			foreach($links as $key => $link) {

				[$href, $label] = $link;

				$h .= '<a '.attr('href', $href).' class="base-nav-link '.($selection === $key ? 'active' : '').'">'.$label.self::getCounter($link[2] ?? 0).'</a>';

			}

		$h .= '</div>';

		return $h;

	}

	// Un compteur à zéro n'est pas posé
	private static function getCounter(int $number): string {
		return ($number > 0) ? ' '.DesignUi::getCounter($number, 'solid') : '';
	}

	/**
	 * Un `util-block` de l'administration, qui porte son titre : `$title`, compteur compris, et `$tools`, les gestes posés
	 * en face. `$content` est une liste (`admin-list`), qui va d'un bord à l'autre de l'écran au téléphone, ou tout autre
	 * contenu. Une liste vide ne prend pas de bloc quand elle est seule sur sa page ; à côté d'autres, elle garde le
	 * sien, qui porte son titre.
	 */
	public static function getBlock(string $content, string $title = '', string $tools = ''): string {

		$h = '<div class="util-block admin-block">';

			if($title !== '') {
				$h .= DesignUi::getTitle('h2', $title, $tools, 'admin-block-title');
			}

			$h .= $content;

		$h .= '</div>';

		return $h;

	}

	/**
	 * La recherche d'une liste, au-dessus d'elle : un champ pour tous ses critères, puis le nombre de lignes trouvées.
	 *
	 * @param array $fields Les critères (`OmniboxUi::getFromSearch()`), sous le nom que la page lit dans l'adresse. À Entrée, une
	 *                           date passe devant, puis le libellé entier d'un choix, puis les textes dans leur ordre.
	 * @param string $url L'adresse de la liste sans critère, avec ce qui reste quand on cherche, comme son tri.
	 */
	public static function getSearch(\Search $search, array $fields, string $url, string $placeholder, ?int $total): string {

		foreach($fields as $key => $field) {
			if(isset($field['values'])) {
				$fields[$key]['exact'] = TRUE;
			}
		}

		$h = '<div class="util-search">';

			// `toArray()` laisse tomber un critère vide ou à zéro, que la liste ne lit pas, et rend un élément par son id.
			$h .= OmniboxUi::getFromSearch(new \Search($search->toArray()), $fields, $url, placeholder: $placeholder, folded: FALSE);

			if($total !== NULL) {
				$h .= DesignUi::getCounter(\util\TextUi::number($total), 'solid');
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les deux critères d'une liste datée, `from` et `to`, jours compris.
	 */
	public static function getSearchPeriod(\Search $search): array {

		$shortcuts = [
			\Clock::date() => s("Aujourd'hui"),
			date('Y-m-d', \Clock::shift('-6 days')) => s("7 derniers jours"),
			date('Y-m-d', \Clock::shift('-29 days')) => s("30 derniers jours"),
		];

		$tokens = [];

		// Un raccourci court jusqu'à aujourd'hui : devant une date de fin, son jeton dit le jour où il commence
		if($search->get('to')) {
			foreach(array_keys($shortcuts) as $date) {
				$tokens[$date] = s("Depuis le {value}", \util\DateUi::textual($date, \util\DateUi::DATE));
			}
		}

		return [
			[
				'name' => 'from', 'group' => s("Période"), 'date' => s("Depuis le {value}", '{value}'), 'chips' => TRUE,
				'values' => $shortcuts, 'tokens' => $tokens,
			],
			['name' => 'to', 'group' => s("Période"), 'date' => s("Jusqu'au {value}", '{value}')],
		];

	}

	/**
	 * Pourquoi la fiche d'un registre n'a que son résumé : la base de la structure attend une migration, et le détail ne
	 * s'y lit pas.
	 */
	public static function getBaseOutdated(): string {
		return s("La base de la structure n'est pas à jour, et le détail n'est pas lisible. Seul ce résumé reste dans le registre.");
	}

	/**
	 * Get navigation in admin
	 */
	public function getNavigation(string $selection, int $waiting = 0): string {

		$links = [
			'user' => ['/user/admin/', \Asset::icon('people-fill').'<div class="base-nav-link-legend">'.s("Utilisateurs").'</div>'],
			'structure' => ['/structure/admin/', \Asset::icon('building-fill').'<div class="base-nav-link-legend">'.s("Structures").'</div>'],
		];

		if(
			\structure\StructureSetting::hasAdminPackage() or
			\structure\StructureSetting::hasCommercialisationApp()
		) {
			$links += array_merge(...self::notify('getAdminLinks'));
		}

		$links += [
			'communication' => ['/communication/admin/note', \Asset::icon('bell-fill').'<div class="base-nav-link-legend">'.s("Notifications").'</div>'],
			'learning' => ['/learning/admin/course', \Asset::icon('mortarboard-fill').'<div class="base-nav-link-legend">'.s("Formations").'</div>'],
		];

		$links += [
			'dev' => ['/dev/admin/', \Asset::icon('code-slash').'<div class="base-nav-link-legend">'.s("Dev").'</div>'],
		];

		if(\learning\LearningSetting::$active === FALSE) {
			unset($links['learning']);
		}

		// Le lien des statistiques est réécrit au rendu vers la dernière entrée consultée : sans quoi
		// l'écran s'ouvre toujours sur le volume d'affaires, quel que soit ce qu'on y suit
		$h = '<div class="admin-navigation-row util-scroll-fade" '.attr('onrender', 'MainAdmin.restoreStatistics(this); '.self::REVEAL).'>';

			foreach($links as $key => [$href, $name]) {
				$h .= '<a href="'.$href.'" '.attr('data-admin-link', $key).' class="base-nav-link '.($selection === $key ? 'active' : '').'">'.$name.($selection === $key ? self::getCounter($waiting) : '').'</a>';
			}

		$h .= '</div>';

		return $h;

	}

}
?>
