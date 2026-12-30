<?php
namespace structure;

class StructureCommunityUi implements StructureCommonUi {

	public function __construct() {
		\Asset::css('structure', 'community.css');
	}

	public function getCreateForm(\util\FormUi $form, Structure $eStructure): string {

		$h = $form->asteriskInfo();
		$h .= $this->getStart($eStructure);

		$h .= $form->hidden('type', \structure\Structure::COMMUNITY);
		$h .= $form->hidden('communityType', $eStructure['communityType']);
		$h .= $form->dynamicGroups($eStructure, ['name*', 'legalEmail*']);

		$h .= $form->group(
			content: $form->submit(static::getText($eStructure, 'createButton'), ['data-waiter' => s("Création en cours")])
		);

		return $h;

	}

	/** L'affiche qui ouvre le formulaire de création, que seul le groupe de formation pose (`StructureEducationUi`). */
	protected function getStart(Structure $eStructure): string {
		return '';
	}

	/**
	 * Les rubriques du groupe, que la colonne du gabarit range (`CommunityTemplate::getStructureNav()`), sur un
	 * tableau `[clé => ['href', 'icon', 'label']]`. Les adresses portent le sous-groupe regardé, que la
	 * rubrique garde d'un écran à l'autre. `$tabsEmpty` nomme celles dont la page n'a rien à montrer à la personne
	 * (`CommunityAction::getTabsEmpty()`) : l'entrée ne parait pas, l'adresse reste ouverte.
	 */
	public function getNavItems(Structure $eStructure, bool $hasLearningShared, Section $eSection = new Section(), array $tabsEmpty = []): array {

		$items = [];

		// La maison est une rubrique à part entière et non un remplacement : sur l'accueil elle fait
		// doublon avec « Fermes », mais c'est le seul écran où elle en fait un. Sur les pages
		// filles — membres, paramétrage, administratif — elle est le repère de retour, et c'est
		// là qu'elle sert.
		$items['home'] = [
			'href' => StructureUi::urlCommunity($eStructure, $eStructure->isNetwork() ? new Section() : $eSection),
			'label' => s("Tableau de bord"),
		];

		$items['members'] = [
			'href' => StructureUi::urlCommunityMembers($eStructure, $eSection),
			'label' => s("Membres"),
		];

		$items += $this->getFarmsItem($eStructure, $eSection);

		// ⚠️ Les fermes école gardent la leur : copies anonymisées communes à tout le site, elles
		// n'appartiennent à aucun membre et n'ont pas leur place sur la carte des membres.
		if($eStructure->acceptSchool()) {

			$items['schools'] = [
				'href' => StructureUi::urlCommunitySchools($eStructure),
				'label' => s("Fermes école"),
			];

		}

		// ⚠️ Comparer suppose des fermes à mettre en regard, et une fonctionnalité allumée. Les
		// fermes sont structurantes, puisque tout groupe en héberge, le maraîchage ne l'est pas.
		// Un producteur de réseau ne lit que sa ferme : la rubrique ne lui mène nulle part.
		if(
			$eStructure->acceptCommunityFeature('hasCommunityVegetable') and
			$eStructure->canCompare()
		) {

			// ⚠️ La rubrique ne prend pas de route à elle : elle n'a rien à montrer par elle-même et
			// pointe la route de son premier écran, dont les autres sont des onglets de la tête
			// (`getProductionTabs()`). La clé nomme la rubrique et non l'écran, c'est elle qui reste
			// ouverte sur toutes ses routes.
			$items['production'] = [
				'href' => $eStructure->getMember()->isStaff() ? StructureUi::urlCommunityVegetable($eStructure, $eSection) : StructureUi::urlCommunityCompare($eStructure, $eSection),
				'label' => s("Maraichage"),
			];

		}

		if(
			(
				$eStructure->acceptLearning() and
				($eStructure->isEducation() or $eStructure->isNetwork()) and
				$eStructure->getMember()->isRole('learning', Role::FULL)
			) or
			(
				$eStructure->acceptLearning() and
				$eStructure->isNetwork() and
				$eStructure->getMember()->isRole('learning', Role::LIMITED)
			) or
			$hasLearningShared
		) {
			$items['learning'] = ['href' => StructureUi::urlCommunityLearning($eStructure), 'label' => s("Formations")];
		}

		if($eStructure->acceptGroupQuotation()) {
			$items['quotation'] = ['href' => \quotation\CommunityUi::url($eStructure), 'label' => s("Relevés de prix"), 'short' => s("Relevés")];
		}

		if($eStructure->acceptCommunityAid()) {
			$items['aid'] = ['href' => StructureUi::urlCommunityAid($eStructure), 'label' => s("Aides agricoles"), 'short' => s("Aides")];
		}

		if($eStructure->acceptCommunityFeature('hasCommunityTrial')) {
			$items['trial'] = ['href' => StructureUi::urlCommunityTrial($eStructure), 'label' => s("Essais variétaux"), 'short' => s("Essais")];
		}

		// Le profil et l'administration viennent en dernier, après les écrans qu'on ouvre tous les
		// jours : on règle sa participation et le groupe une fois, on lit ses membres tout le temps.
		$items += $this->getSettingsItems($eStructure);

		$items = array_diff_key($items, array_flip($tabsEmpty));

		foreach($items as $key => $item) {
			$items[$key]['icon'] = \Asset::icon(StructureUi::getCommunityTabIcon($key));
		}

		return $items;

	}

	/**
	 * Le profil puis l'administration. Le profil est celui de la personne dans le groupe, et non celui
	 * du groupe, qui se règle dans l'administration. Un groupe de formation les réunit
	 * (`StructureEducationUi::getSettingsItems()`).
	 */
	protected function getSettingsItems(Structure $eStructure): array {

		$items = [];

		if($eStructure->canParticipate()) {
			$items['profile'] = [
				'href' => StructureUi::urlCommunityProfile($eStructure),
				'label' => s("Profil"),
			];
		}

		if($eStructure->canManage()) {
			$items['settings'] = [
				'href' => StructureUi::urlStructureGeneral($eStructure),
				'label' => StructureUi::getSettingsGeneralName($eStructure),
			];
		}

		return $items;

	}

	/**
	 * La rubrique des fermes des membres, que seul un groupe de formation garde
	 * (`StructureEducationUi::getFarmsItem()`). Ailleurs, elles sont la carte de Membres
	 * (`getMembersTabs()`), puisqu'une ferme entre dans le groupe par un membre.
	 */
	protected function getFarmsItem(Structure $eStructure, Section $eSection): array {
		return [];
	}

	/**
	 * La rangée d'onglets du bandeau d'une AMAP, sur un tableau `[clé => ['href', 'label', 'end', 'class' et
	 * 'navigation' facultatives, 'pages' et 'dropdown' facultatifs]]`, que ses menus
	 * remplissent (`StructureAmapUi::getGroupTabs()`). Un onglet qui porte `dropdown` ouvre la liste de ses
	 * `pages`, `$page` y étant la page ouverte. `navigation` est l'attribut d'un lien qui quitte circuitscourts.fr
	 * pour www (`PassageUi::getNavigation()`).
	 */
	public static function getTabsRow(array $tabs, string $selected, string $page = ''): string {

		$h = '<div class="community-tabs-row">';

			// Une rangée qui ne tient pas défile au lieu de se replier en menu : sous 768 px, la barre du
			// bas porte les rubriques (`getBarTabs()`), et un menu replié cacherait au bureau celles qu'il range.
			$h .= '<div class="tabs tabs-h tabs-lg">';

				// tabs-item-sticked est la classe du produit (component.css, employée par quatre
				// écrans) : elle annule la marge basse qui sépare la rangée du contenu quand celle-ci
				// vit dans le corps de page. Une règle maison perdrait au-dessus de 992 px, la règle
				// du cadriciel y pesant (0,2,2).
				$h .= '<div class="tabs-item tabs-item-sticked">';
					$h .= self::getTabsItems($tabs, $selected, $page);
				$h .= '</div>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les seuls onglets de la rangée et les listes de leurs pages, sans leur conteneur : la bande claire d'un
	 * hôte qui garde le nom du collectif dans sa tête les pose dans son propre `.tabs-item`. Une page qui mène
	 * hors de l'hôte porte `navigation`, ce que son lien ajoute à son adresse.
	 */
	public static function getTabsItems(array $tabs, string $selected, string $page = ''): string {

		$h = '';

		$end = ' tab-item-end';

		foreach($tabs as $name => $tab) {

			$classes = ($name === $selected) ? ' selected' : '';
			$classes .= isset($tab['class']) ? ' '.$tab['class'] : '';

			if($tab['end']) {
				$classes .= $end;
				$end = '';
			}

			if(isset($tab['dropdown'])) {

				// Un onglet et non un bouton : `dropdown-toggle` porterait la flèche, mais son
				// `::after` effacerait le soulignement de l'onglet choisi (`component.css`).
				// La liste s'ouvre au survol comme le menu du planning d'une ferme, et à
				// l'appui sur un écran tactile, où le cadriciel ignore le survol.
				$h .= '<a data-dropdown="bottom-start" data-dropdown-hover="true" class="tab-item'.$classes.'">'.$tab['label'].' <span class="tab-item-caret">'.\Asset::icon('caret-down-fill').'</span></a>';
				$h .= '<div class="dropdown-list">';
					foreach($tab['pages'] as $namePage => $tabPage) {
						$h .= '<a href="'.$tabPage['href'].'"'.($tabPage['navigation'] ?? '').' class="dropdown-item'.(($name === $selected and $namePage === $page) ? ' selected' : '').'">'.$tabPage['label'].'</a>';
					}
				$h .= '</div>';

			} else {
				$h .= '<a href="'.$tab['href'].'"'.($tab['navigation'] ?? '').' class="tab-item'.$classes.'">'.$tab['label'].'</a>';
			}

		}

		return $h;

	}

	/**
	 * Les jetons de la barre du bas d'un réseau ou d'une AMAP au téléphone, sur les rubriques du collectif
	 * `[clé => ['href', 'navigation', 'label', 'short', 'icon', 'pages' => [page => ['href', 'navigation', 'label']]]]`,
	 * `navigation`, `short` et `pages` facultatives, puisque les rubriques d'un réseau (`getNavItems()`) ne sont que des
	 * liens d'une page, `$selected` étant la rubrique de l'écran et `$page` sa page. Rend
	 * `[clé => ['href', 'navigation', 'label', 'short', 'icon', 'selected', 'rows', 'row']]` : un jeton sans `rows` mène à
	 * sa rubrique, un jeton qui en a ouvre la feuille de ses rangs, `row` étant le rang de l'écran.
	 *
	 * Cinq jetons au plus, la largeur d'un téléphone n'en porte pas davantage sans couper leur nom : au-delà,
	 * les quatre premiers restent et les suivants passent dans la feuille de « Plus », où chacun garde son
	 * icône. Une rubrique d'une seule page n'a pas de feuille, qui n'aurait qu'un rang. Un groupe de formation
	 * réunit les fermes de ses étudiants et les fermes école sous « Fermes » : deux jetons voisins à la même
	 * icône se liraient comme un seul.
	 */
	public static function getBarTabs(array $tabs, string $selected, string $page = ''): array {

		if(
			array_key_exists('structures', $tabs) and
			array_key_exists('schools', $tabs)
		) {

			$farms = [
				'structures' => ['icon' => $tabs['structures']['icon']] + self::getBarRubric($tabs['structures']),
				'schools' => ['icon' => $tabs['schools']['icon']] + self::getBarRubric($tabs['schools']),
			];

			$merged = [];

			foreach($tabs as $key => $tab) {

				if($key === 'structures') {
					$merged['farms'] = ['href' => $tab['href'], 'navigation' => '', 'label' => s("Fermes"), 'icon' => $tab['icon'], 'pages' => $farms];
				} else if($key !== 'schools') {
					$merged[$key] = $tab;
				}

			}

			$tabs = $merged;

			if(in_array($selected, ['structures', 'schools'], TRUE)) {
				$page = $selected;
				$selected = 'farms';
			}

		}

		$tokens = [];

		$keys = array_keys($tabs);
		$kept = (count($keys) > 5) ? array_slice($keys, 0, 4) : $keys;

		foreach($kept as $key) {

			$tab = $tabs[$key];
			$rows = (count($tab['pages'] ?? []) > 1) ? $tab['pages'] : [];

			$tokens[$key] = self::getBarRubric($tab) + [
				'icon' => $tab['icon'],
				'selected' => ($key === $selected),
				'rows' => $rows,
				'row' => ($key === $selected and array_key_exists($page, $rows)) ? $page : '',
			];

		}

		$more = array_slice($keys, count($kept));

		if($more !== []) {

			$rows = [];

			foreach($more as $key) {
				$rows[$key] = ['icon' => $tabs[$key]['icon']] + self::getBarRubric($tabs[$key]);
			}

			$tokens['more'] = [
				'href' => '',
				'navigation' => '',
				'label' => s("Plus"),
				'short' => s("Plus"),
				'icon' => \Asset::icon('three-dots'),
				'selected' => in_array($selected, $more, TRUE),
				'rows' => $rows,
				'row' => in_array($selected, $more, TRUE) ? $selected : '',
			];

		}

		return $tokens;

	}

	/**
	 * L'adresse d'une rubrique, celle de sa première page quand elle en a, et son nom. `short` est celui de son jeton,
	 * qu'une rubrique déclare quand le sien ne tient pas dans un cinquième de la barre à 360 px.
	 */
	private static function getBarRubric(array $tab): array {

		return [
			'href' => $tab['href'],
			'navigation' => $tab['navigation'] ?? '',
			'label' => $tab['label'],
			'short' => $tab['short'] ?? $tab['label'],
		];

	}

	/**
	 * La barre du bas d'un réseau ou d'une AMAP, sur les jetons de `getBarTabs()`, ou la chaîne vide sans jeton.
	 * Un jeton sans rangs mène à sa rubrique, les autres ouvrent leur feuille (`getBarSheets()`) par les gestes
	 * des univers d'une ferme, sous une clé préfixée : `production` et `settings` sont aussi des univers. Le
	 * jeton de l'écran porte `data-screen`, où `Structure.closePanel()` rend la marque qu'un toucher a déplacée.
	 */
	public static function getBar(array $tokens): string {

		if($tokens === []) {
			return '';
		}

		$h = '<div class="structure-bar">';

			foreach($tokens as $key => $token) {

				$class = 'structure-nav-section structure-nav-section-community'.($token['selected'] ? ' selected' : '');
				$screen = $token['selected'] ? ' data-screen' : '';

				if($token['rows'] === []) {
					$h .= '<a href="'.$token['href'].'"'.$token['navigation'].$screen.' class="'.$class.'">';
				} else {
					$h .= '<a '.StructureUi::getSectionGestures().' data-section="community-'.$key.'"'.$screen.' class="'.$class.'">';
				}

					$h .= '<span class="structure-nav-section-icon">'.$token['icon'].'</span>';
					$h .= '<span class="structure-nav-section-label">'.$token['short'].'</span>';

				$h .= '</a>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les feuilles des jetons de la barre du bas qui en ont une, dans leur panneau : seule celle du jeton touché
	 * paraît (`Structure.setSection()`).
	 *
	 * ⚠️ Le panneau se rend même sans feuille : une fonctionnalité de l'AMAP qui donne une deuxième page à une
	 * rubrique lui donne une feuille, que la réponse du geste pose dans le panneau (`amap/configuration.v.php`).
	 */
	public static function getBarSheets(array $tokens): string {

		$h = '<nav id="structure-nav" class="structure-panel util-scroll-fade-column">';

			foreach($tokens as $key => $token) {

				if($token['rows'] === []) {
					continue;
				}

				$h .= '<div data-section="community-'.$key.'" class="structure-tabs">';
					$h .= '<div class="structure-tabs-universe">'.$token['label'].'<span class="structure-tabs-close"><a onclick="Structure.closePanel();" class="util-sheet-close">'.\Asset::icon('x-lg').'</a></span></div>';
					$h .= self::getPanelTabs($token['rows'], $token['row']);
				$h .= '</div>';

			}

		$h .= '</nav>';

		return $h;

	}

	/**
	 * Les rangs d'une feuille du téléphone, sur `[clé => ['href', 'label', 'icon' facultative, 'navigation'
	 * facultative]]`, `$selected` étant le rang de l'écran : la colonne d'un groupe
	 * (`CommunityTemplate::getStructureNav()`) et les feuilles de la barre d'un réseau ou d'une AMAP
	 * (`GroupTemplate::getHeader()`). Une rubrique porte son icône, une page de rubrique n'en a pas.
	 */
	public static function getPanelTabs(array $rows, string $selected): string {

		$h = '';

		foreach($rows as $key => $row) {

			$h .= '<div class="structure-tab-wrapper structure-nav-'.$key.'">';
				$h .= '<a href="'.$row['href'].'"'.($row['navigation'] ?? '').' data-nav="'.$key.'" class="structure-tab'.(($key === $selected) ? ' selected' : '').'">';
					if(isset($row['icon'])) {
						$h .= '<span class="structure-tab-icon">'.$row['icon'].'</span>';
					}
					$h .= '<span class="structure-tab-label">'.$row['label'].'</span>';
				$h .= '</a>';
			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * Les écrans de production du groupe, sous le chapeau qui les réunit, en onglets de la bande de
	 * l'écran (`CommunityTemplate::$mainTabs`). Seule l'équipe du groupe a deux écrans ; un membre
	 * n'en a qu'un, qui ne fait pas une rangée.
	 *
	 * ⚠️ Des liens et non des panneaux : chaque écran porte ses propres paramètres et son propre
	 * coût, et `Lime.Tab.restore` les chargerait tous d'avance.
	 */
	public function getProductionTabs(Structure $eStructure, string $selected, Section $eSection = new Section()): string {

		if($eStructure->getMember()->isStaff() === FALSE) {
			return '';
		}

		$tabs = [
			'compare' => [StructureUi::urlCommunityCompare($eStructure, $eSection), s("Cultures")],
			'vegetable' => [StructureUi::urlCommunityVegetable($eStructure, $eSection), s("Statistiques")]
		];

		// La bibliothèque de cultures, au réseau seul (décidé le 2026-12-16). Sa portée voyage en paramètre et non en
		// segment : `/bibliotheque/{plant}` prend déjà le segment qui suit.
		if($eStructure->isNetwork()) {
			$tabs['library'] = [\plant\CommunityUi::urlLibrary($eStructure).($eSection->notEmpty() ? '?section='.$eSection['id'] : ''), s("Bibliothèque")];
		}

		$h = '';

		foreach($tabs as $name => [$href, $label]) {
			$h .= '<a href="'.$href.'" class="tab-item'.(($name === $selected) ? ' selected' : '').'">'.$label.'</a>';
		}

		return $h;

	}

	/**
	 * Les membres en liste et sur la carte de leurs fermes, en onglets de la bande de l'écran, comme
	 * `getProductionTabs()` : des liens, chaque écran gardant son adresse et ses lectures. L'équipe d'un réseau y a
	 * aussi la liste des fermes qu'il suit (`network\ProducerUi`), que son adresse garde seule.
	 */
	public function getMembersTabs(Structure $eStructure, string $selected, Section $eSection = new Section()): string {

		$tabs = [
			'list' => [StructureUi::urlCommunityMembers($eStructure, $eSection), s("Liste")]
		];

		if(
			$eStructure->isNetwork() and
			$eStructure->getMember()->isStaff()
		) {
			$tabs['farms'] = [\network\ProducerUi::urlList($eStructure), s("Fermes")];
		}

		if($this->hasMembersMap($eStructure)) {
			$tabs['map'] = [StructureUi::urlCommunityFarms($eStructure, $eSection), s("Carte")];
		}

		if(count($tabs) === 1) {
			return '';
		}

		$h = '';

		foreach($tabs as $name => [$href, $label]) {
			$h .= '<a href="'.$href.'" class="tab-item'.(($name === $selected) ? ' selected' : '').'">'.$label.'</a>';
		}

		return $h;

	}

	/** Les fermes des membres ont-elles leur onglet ? Un groupe de formation en décide autrement. */
	protected function hasMembersMap(Structure $eStructure): bool {
		return TRUE;
	}

	public function getMap(\Collection $cStructureLocated, int $total): string {

		\map\MapboxUi::load();
		\Asset::js('structure', 'communityMap.js');

		$points = [];

		foreach($cStructureLocated as $eStructure) {

			$points[] = [
				'lngLat' => $eStructure['eSystem']['placeLngLat'],
				'popup' => $this->getMapPopup($eStructure)
			];

		}

		$located = $cStructureLocated->count();

		$h = '<div class="util-card mb-2">';
			$h .= '<div class="util-card-bleed">';

				$locale = [
					'ScrollZoomBlocker.CtrlMessage' => s("Utilisez Ctrl + molette pour zoomer sur la carte"),
					'ScrollZoomBlocker.CmdMessage' => s("Utilisez ⌘ + molette pour zoomer sur la carte"),
					'TouchPanBlocker.Message' => s("Utilisez deux doigts pour déplacer la carte"),
					'NavigationControl.ZoomIn' => s("Zoomer"),
					'NavigationControl.ZoomOut' => s("Dézoomer")
				];

				$h .= '<div id="community-map" class="community-map" data-points="'.encode(json_encode($points)).'" data-locale="'.encode(json_encode($locale)).'" onrender="StructureCommunityMap.start(this)"></div>';

				if($located < $total) {
					$h .= '<div class="util-card-count font-sm">'.p("{value} ferme sur {total} située", "{value} fermes sur {total} situées", $located, ['total' => $total]).'</div>';
				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	protected function getMapPopup(Structure $eStructure): string {

		$h = '<div><b>'.encode($eStructure['name']).'</b></div>';
		$h .= '<div class="util-annotation">'.encode($eStructure['eSystem']['place']).'</div>';

		if($eStructure['url'] !== '') {
			$h .= '<div class="mt-1"><a href="'.encode($eStructure['url']).'" class="btn btn-sm btn-outline-primary">'.s("Ouvrir la ferme").'</a></div>';
		}

		return $h;

	}

	/**
	 * La barre de portée, qui prolonge le bandeau du groupe.
	 *
	 * `$apply` dit si **cet écran-là** est filtré : là où il ne l'est pas — « mes fermes », les
	 * relevés —, la barre ne se rend pas, une commande sans effet mentant sur ce qu'elle fait.
	 *
	 * Ici se décide ce qu'on montre : le nom en surtitre, et les entrées de la liste, « tout le
	 * groupe » d'abord, puis les sous-groupes ouverts, puis les clos, qui restent sélectionnables.
	 * Le rendu est celui de `getScopeLine()`, que partagent les écrans filtrés sur autre chose
	 * qu'un sous-groupe.
	 */
	public function getSectionLine(Structure $eStructure, \Collection $cSection, \Collection $cSectionClosed, Section $eSection, bool $choice = TRUE, bool $apply = TRUE): string {

		// ⚠️ Deux sous-groupes pour proposer un choix, **mais un seul suffit quand il borne**. Un
		// rôle borné à une promotion close ne voit plus qu'elle depuis qu'un clos ne se propose plus
		// à un membre : sans cette seconde porte, l'étudiant regardait un écran filtré sans
		// étiquette, sans rien qui dise à quoi. Clore ne retire aucun accès — le `.yml` le dit —,
		// donc le filtre agit toujours et doit toujours se nommer. Un sous-groupe choisi se nomme de
		// même, fût-il le seul : rien d'autre sur l'écran ne dit lequel on regarde.
		$isBounding = ($choice === FALSE and $cSection->count() === 1);

		if(
			$apply === FALSE or
			(
				$isBounding === FALSE and
				$eSection->empty() and
				($cSection->count() + $cSectionClosed->count()) < 2
			)
		) {
			return '';
		}

		// Borné à un seul sous-groupe, c'est lui qu'on regarde quoi que dise l'adresse : la portée
		// filtre l'écran avant tout choix, et il n'y a pas de choix à faire. Un libellé nu posé là
		// où les autres ont un bouton donnait deux formes à la même information : le jeton disparaît
		// avec le choix.
		if($choice === FALSE) {
			return $this->getScopeLine($eStructure, encode($cSection->first()['name']), []);
		}

		$overtitle = $eSection->notEmpty()
			? encode($eSection['name'])
			: static::getText($eStructure, 'sectionAll');

		// ⚠️ Les entrées se construisent sur l'adresse **sans sa portée**, et non par ajout
		// d'un paramètre : la portée est un segment, et l'ajouter à la fin d'une adresse
		// qui en porte déjà un en poserait deux. On la retire d'abord, on repose ensuite.
		$base = self::getSectionBase($eStructure, $eSection);

		$entries = [[
			'url' => $base,
			'label' => static::getText($eStructure, 'sectionAll'),
			'count' => NULL,
			'selected' => $eSection->empty(),
			'closed' => FALSE
		]];

		foreach($cSection as $eSectionItem) {
			$entries[] = [
				'url' => self::getSectionUrl($eStructure, $base, $eSectionItem),
				'label' => encode($eSectionItem['name']),
				'count' => $eSectionItem['countMember'],
				'selected' => ($eSection->notEmpty() and $eSection->is($eSectionItem)),
				'closed' => FALSE
			];
		}

		foreach($cSectionClosed as $eSectionItem) {
			$entries[] = [
				'url' => self::getSectionUrl($eStructure, $base, $eSectionItem),
				'label' => encode($eSectionItem['name']),
				'count' => $eSectionItem['countMember'],
				'selected' => ($eSection->notEmpty() and $eSection->is($eSectionItem)),
				'closed' => TRUE
			];
		}

		return $this->getScopeLine($eStructure, $overtitle, $entries);

	}

	/**
	 * La ligne de la barre de portée : le surtitre, qui dit ce qu'on regarde, et le jeton « Changer »
	 * avec la liste qu'il ouvre, quand `$entries` en porte. Elle est neutre : elle rend ce qu'on lui
	 * donne, et ne rien rendre se décide chez l'appelant (`getSectionLine()` sous deux sous-groupes,
	 * le suivi d'une formation de réseau sous deux fermes). Une entrée porte `url`, `label` (déjà
	 * encodé), `count` (`NULL` pour n'en montrer aucun), `selected` et `closed` ; un filet suit la
	 * première entrée, qui est le tout, un second précède la première close.
	 *
	 * ⚠️ Le surtitre porte toujours un nom, y compris pour « tout le groupe » : sans lui la ligne ne
	 * portait que le jeton, qui se lisait alors comme un fil d'Ariane et non comme une commande de
	 * portée. Le jeton, lui, ne porte pas le nom, passé en surtitre à sa gauche, et se nomme toujours
	 * du même mot : une commande qui affiche l'état qu'elle change se lit comme une information et
	 * se clique par erreur, une commande qui change de nom selon l'état se cherche deux fois.
	 */
	public function getScopeLine(Structure $eStructure, string $overtitle, array $entries): string {

		$h = '<div class="util-scope-line">';

			$h .= '<div class="util-scope-line-title">'.$overtitle.'</div>';

			if($entries !== []) {

				$h .= '<div class="util-scope-line-change">';

					$h .= '<div>';

						$options = [];
						$closedStarted = FALSE;

						foreach($entries as $position => $entry) {

							// Deux filets seulement, et chacun sépare deux natures : le tout n'est pas une
							// entrée comme les autres, les closes sont une autre catégorie. Un filet entre
							// chaque entrée dirait qu'il n'y a aucun groupement, et les closes ne se
							// distingueraient plus que par leur opacité.
							if($position === 1) {
								$options[] = NULL;
							}

							if($entry['closed'] and $closedStarted === FALSE) {
								$options[] = NULL;
								$closedStarted = TRUE;
							}

							$label = '<span>'.$entry['label'].'</span>';

							if($entry['count'] !== NULL) {
								$label .= \main\DesignUi::getCounter($entry['count']);
							}

							$options[] = [$entry['url'], $label, $entry['selected'], NULL, ['class' => 'util-scope-line-item'.($entry['closed'] ? ' util-scope-line-item-closed' : '')]];

						}

						// ⚠️ `is-inverted` seulement sur une photo : sans image, la barre est blanche et le
						// jeton y reprend sa forme ordinaire. C'est le seul cas où le jeton a un fond
						// sombre sous lui.
						//
						// ⚠️ Et **jamais `is-active`**, quelle que soit l'entrée choisie : le composant
						// dit ce que cette classe signifie — la bordure « est le seul signe qui dit ce
						// jeton porte une valeur ». Celui-ci n'en porte aucune, il dit « Changer », et
						// c'est le surtitre à sa gauche qui porte la valeur. La marquer ici serait faux,
						// et pas seulement redondant.
						$h .= \main\DesignUi::getChipDropdown(s("Changer"), $options, state: ($eStructure['banner'] !== NULL ? 'is-inverted' : ''), placement: 'bottom-end');

					$h .= '</div>';

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'adresse de l'écran courant débarrassée de sa portée.
	 *
	 * ⚠️ On ne peut pas se contenter de couper le dernier segment numérique : `/groupe/5984` en
	 * est un, et le tableau de bord d'un groupe se serait retrouvé sans son identifiant. C'est le
	 * sous-groupe **qu'on regarde** qui dit quel suffixe retirer, et il est déjà connu.
	 */
	protected static function getSectionBase(Structure $eStructure, Section $eSection): string {

		$base = LIME_REQUEST_PATH;

		if($eSection->empty()) {
			return $base;
		}

		// Le tableau de bord n'a pas de suffixe à lui : sa portée s'écrit `/section/{id}`.
		foreach(['/section/'.$eSection['id'], '/'.$eSection['id']] as $suffix) {
			if(str_ends_with($base, $suffix)) {
				return substr($base, 0, -strlen($suffix));
			}
		}

		return $base;

	}

	/** La même adresse, portant cette fois le sous-groupe choisi. */
	protected static function getSectionUrl(Structure $eStructure, string $base, Section $eSection): string {

		return ($base === StructureUi::urlCommunity($eStructure)) ?
			self::getSectionHome($eStructure, $eSection) :
			$base.'/'.$eSection['id'];

	}

	/** La page d'un sous-groupe : ses membres dans un réseau, le tableau de bord qu'il borne ailleurs. */
	protected static function getSectionHome(Structure $eStructure, Section $eSection): string {

		return $eStructure->isNetwork() ?
			StructureUi::urlCommunityMembers($eStructure, $eSection) :
			StructureUi::urlCommunity($eStructure, $eSection);

	}

	/**
	 * L'administration d'un groupe en trois morceaux : les attributs de son `.tabs`, les onglets et les
	 * panneaux. Les onglets sont dans la bande de l'écran et le gabarit pose le `.tabs` autour de la bande
	 * et du corps (`MastheadTemplate::$mainTabsAttributes`). Sans partage, il ne reste que le profil, les
	 * règles et les rôles, et pas de rangée : un seul onglet n'est pas un onglet.
	 *
	 * ⚠️ Des panneaux et non des liens, contrairement au chapeau Maraîchage : tous les contenus sont
	 * rendus par cette même méthode, et quatre routes auraient fait payer quatre fois une page qu'on
	 * construit une fois. `Lime.Tab.restore` garde l'onglet ouvert d'une visite à l'autre, ce qui est
	 * ici nécessaire : les formulaires postent en ajax et rechargent l'écran, et revenir au premier
	 * onglet après une sauvegarde faite sur un autre ferait douter qu'elle ait eu lieu.
	 *
	 * @return array{attributes: array, items: string, panels: string}
	 */
	public function getUpdateTabs(Structure $eStructure): array {

		// La suppression ferme la page ou l'onglet du profil, hors de son bloc : elle ne règle pas le
		// groupe, elle y met fin.
		$administrative = '<div class="util-block">'.new StructureUi()->getUpdateAdministrative($eStructure).'</div>';
		$close = new StructureUi()->getClose($eStructure);

		// ⚠️ Les règles ne dépendent pas du partage : un groupe qui ne demande aucune donnée peut avoir
		// des règles. Elles disent ce que le groupe attend de qui entre, et un producteur les lit à
		// l'entrée, avant d'avoir vu une seule case à cocher.
		$rules = $eStructure->acceptRules() ? '<div class="util-block">'.$this->getRulesForm($eStructure, $eStructure->community()).'</div>' : '';

		$roles = $eStructure->acceptRoles() ? $this->getRoles($eStructure) : '';

		if($eStructure->acceptCommunitySharing() === FALSE) {

			// Sans onglets, le profil et les règles portent leur titre, qu'un onglet leur donnerait sinon.
			$panels = '<h3>'.static::getText($eStructure, 'profile').'</h3>'.$administrative;

			if($rules !== '') {
				$panels .= '<h3>'.static::getText($eStructure, 'rules').'</h3>'.$rules;
			}

			$panels .= $roles;

			$panels .= $close;

			return [
				'attributes' => [],
				'items' => '',
				'panels' => $panels
			];

		}

		// ⚠️ Un lien qui mène ici pour un réglage précis porte `&tab=` : sans lui, `restore()` lit le
		// `localStorage` avant le défaut, et la destination dépend du dernier onglet que ce lecteur-là
		// avait ouvert. Le cadriciel retire ensuite le paramètre de l'URL, donc un favori ne fige aucun
		// onglet. Modèle : `website/ui/Manage.u.php`.
		$tabsAllowed = ($rules === '') ?
			['structure-administrative', 'structure-sharing', 'structure-features'] :
			['structure-administrative', 'structure-sharing', 'structure-rules', 'structure-features'];

		if($roles !== '') {
			$tabsAllowed[] = 'structure-roles';
		}

		$tab = get_exists('tab') ? '"'.GET('tab', $tabsAllowed, 'structure-administrative').'"' : 'null';

		$tabs = \main\DesignUi::getTabItem('structure-administrative', static::getText($eStructure, 'profile'), TRUE);
		$tabs .= \main\DesignUi::getTabItem('structure-sharing', s("Partage des données"));
		if($rules !== '') {
			$tabs .= \main\DesignUi::getTabItem('structure-rules', static::getText($eStructure, 'rules'));
		}
		$tabs .= \main\DesignUi::getTabItem('structure-features', s("Fonctionnalités"));
		// Un lien et non un panneau : les intégrations sont une page à elles, avec ses propres onglets, dont
		// `urlStructureApi()` donne l'adresse, qu'un autre package de l'application peut fournir.
		if($eStructure->acceptApi() and $eStructure->canManageApi()) {
			$tabs .= '<a href="'.StructureUi::urlStructureApi($eStructure).'" class="tab-item">'.s("Intégrations").'</a>';
		}
		if($roles !== '') {
			$tabs .= \main\DesignUi::getTabItem('structure-roles', s("Rôles"));
		}

		$panels = '<div class="tab-panel selected" data-tab="structure-administrative">'.$administrative.$close.'</div>';
		$panels .= '<div class="tab-panel" data-tab="structure-sharing">'.$this->getShareForm($eStructure, $eStructure->community()).'</div>';
		if($rules !== '') {
			$panels .= '<div class="tab-panel" data-tab="structure-rules">'.$rules.'</div>';
		}
		$panels .= '<div class="tab-panel" data-tab="structure-features">'.$this->getFeatures($eStructure).'</div>';
		if($roles !== '') {
			$panels .= '<div class="tab-panel" data-tab="structure-roles">'.$roles.'</div>';
		}

		return [
			'attributes' => [
				'id' => 'structure-settings',
				'onrender' => 'Lime.Tab.restore(this, "structure-administrative", '.$tab.')'
			],
			'items' => $tabs,
			'panels' => $panels
		];

	}

	/**
	 * Les rôles d'un réseau, que la page des rôles d'une ferme montre de même (`RoleUi::getManage()`), avec
	 * l'ajout à droite du titre de la section, un onglet n'ayant pas d'en-tête d'écran à lui.
	 */
	protected function getRoles(Structure $eStructure): string {

		$h = \main\DesignUi::getTitle('h3', s("Rôles"), new RoleUi()->getCreateButton($eStructure));

		$h .= new RoleUi()->getManage($eStructure, $eStructure['cRole'], $eStructure['roleRights']);

		return $h;

	}

	/**
	 * La page Profil d'un groupe, ce que la personne y fait : son rôle et son départ sur une rangée, puis
	 * ses fermes et ses sous-groupes. Sans titre à elle, celui de la page le porte.
	 */
	public function getParticipation(Structure $eStructure, Member $eMember, \Collection $cStructureMine, \Collection $cSection): string {

		$h = '<div class="util-block">';

			$gestures = '<div>';

				// La même porte que la route, qui valide `acceptGroupStructure()` : un groupe sans
				// type n'héberge pas de ferme, et le lien y menait à un refus.
				if($cStructureMine->empty() and $eStructure->acceptGroupStructure()) {
					$gestures .= '<a href="'.StructureUi::urlCommunityFarmsMine($eStructure).'" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Partager une ferme").'</a> ';
				}

				// ⚠️ Un panneau et non un `data-confirm` : celui-ci passe par le `confirm()` du
				// navigateur, qui ne rend que du texte brut. Une rupture a trois natures à dire,
				// ce qui reste, ce qui part, ce qui ne se défait pas.
				$gestures .= '<a href="/structure/community:breakLeave?id='.$eStructure['id'].'" class="btn btn-outline-primary">'.static::getText($eStructure, 'leave').'</a>';

			$gestures .= '</div>';

			$h .= \main\DesignUi::getActionBar(
				'<h4>'.s("Vous êtes {role} de {this}", ['role' => encode(mb_strtolower($eMember['role']['name'])), 'this' => static::getText($eStructure, 'this')]).'</h4>',
				$gestures
			);

			$h .= self::getParticipationStructures($eStructure, $cStructureMine);

			if($cSection->notEmpty()) {
				$h .= self::getParticipationSections($eStructure, $cSection);
			}

		$h .= '</div>';

		return $h;

	}

	protected static function getParticipationStructures(Structure $eStructure, \Collection $cStructureMine): string {

		if($cStructureMine->empty()) {
			return '';
		}

		$h = '<h4 class="mt-1">'.s("Mes fermes").'</h4>';

		// Au-delà de quatre, les trois premières et le reste en un rang : une liste longue
		// repousserait les sous-groupes hors de l'écran.
		$shown = ($cStructureMine->count() > 4) ? 3 : $cStructureMine->count();
		$position = 0;
		$rows = '';

		foreach($cStructureMine as $eStructureProducer) {

			if($position >= $shown) {
				break;
			}

			$position++;

			$rows .= self::getParticipationRow(StructureUi::urlCommunityFarmsMine($eStructure), encode($eStructureProducer['name']));

		}

		if($cStructureMine->count() > $shown) {
			$rows .= self::getParticipationRow(StructureUi::urlCommunityFarmsMine($eStructure), s("Les {value} autres", $cStructureMine->count() - $shown));
		}

		$h .= \main\DesignUi::getRows($rows, 'nav');

		return $h;

	}

	protected static function getParticipationSections(Structure $eStructure, \Collection $cSection): string {

		$h = '<h4 class="mt-1">'.s("Mes {sections}", ['sections' => mb_strtolower(static::getText($eStructure, 'section', 2))]).'</h4>';

		$rows = '';

		foreach($cSection as $eSection) {
			$rows .= self::getParticipationRow(self::getSectionHome($eStructure, $eSection), encode($eSection['name']).($eSection->isClosed() ? ' '.self::getSectionClosed() : ''));
		}

		$h .= \main\DesignUi::getRows($rows, 'nav');

		return $h;

	}

	private static function getParticipationRow(string $href, string $label): string {
		return \main\DesignUi::getRow('a', '<div>'.$label.'</div>'.\Asset::icon('chevron-right'), attributes: ['href' => $href]);
	}

	/**
	 * Les membres du groupe, rangés par rôle.
	 *
	 * Le groupement existait déjà dans la donnée — `ccMember` est indexée par rôle — mais la grille
	 * unique ne le montrait pas, et le rôle se répétait donc sur chaque carte : seize fois le même
	 * mot là où il ne varie pas. Rendu visible en titre de section, il libère la carte, où la ferme
	 * prend sa place.
	 */
	public function getMembers(Structure $eStructure, \Collection $ccMember, \Collection $cRole): string {

		$h = '';

		foreach(static::getMembersOrder($eStructure, $ccMember, $cRole) as [$label, $cMember, $isStaff, $roleExpected]) {

			$title = $label.' '.\main\DesignUi::getCounter($cMember->count());
			$contact = $isStaff ? static::getStaffContact($eStructure) : '';

			$h .= '<div class="community-members-section">';

				$h .= ($contact === '') ? '<h3>'.$title.'</h3>' : \main\DesignUi::getTitle('h3', $title, $contact);

				$h .= '<div class="util-cards util-cards-3">';

					foreach($cMember as $eMember) {
						$h .= $this->getMemberCard($eMember, $roleExpected);
					}

				$h .= '</div>';

			$h .= '</div>';

		}

		return $h;

	}

	/** Le geste d'un membre qui veut joindre l'encadrement, sur le titre de sa section. */
	protected static function getStaffContact(Structure $eStructure): string {
		return '';
	}

	/**
	 * Les sections de l'écran des membres et du rail, dans l'ordre, chacune avec deux drapeaux : la
	 * section est celle de l'encadrement, et la carte y porte le rôle sous le nom.
	 *
	 * ⚠️ **L'encadrement tient dans une seule section**, nommée d'après le type de groupe, et non
	 * une section par rôle. Un organisme de formation lisait « Administrateur 1 · Enseignant 1 ·
	 * Étudiant 10 » : trois en-têtes pour deux personnes et une promotion. Que le producteur et la
	 * comptabilité ne bougent pas est le contrôle que la règle est juste — chez eux la section
	 * n'avait déjà qu'un rôle dedans.
	 *
	 * ⚠️ Le rôle revient alors sur la carte, en atténué, **dans cette section seulement, et quand
	 * elle en réunit plusieurs** : fondre l'administrateur et le conseiller d'un réseau perdrait qui
	 * fait quoi. Sous un seul rôle, comme les formateurs d'un organisme de formation, il se
	 * répéterait sur chaque carte sans rien distinguer, ce qui est la raison pour laquelle il avait
	 * quitté la carte.
	 *
	 * ⚠️ Une seule règle pour deux écrans : le rail du gabarit lit cette liste, au lieu de refaire
	 * son propre nommage par rôle. Les deux se contredisaient dès qu'on touchait à l'un.
	 */
	public static function getMembersOrder(Structure $eStructure, \Collection $ccMember, \Collection $cRole): array {

		$cMemberStaff = new \Collection();
		$staffRoles = 0;

		$all = [];
		$own = [];

		foreach($ccMember as $role => $cMember) {

			// La clé vide est celle du rôle d'administration, que la sélection ne rend pas dans
			// `cRole` : c'est déjà ainsi que le rail la reconnaissait.
			if($role === '' or $cRole[$role]->isStaff()) {

				$staffRoles++;

				foreach($cMember as $eMember) {
					$cMemberStaff[] = $eMember;
				}

				continue;

			}

			// L'en-tête porte le nombre de ses membres, comme celui de l'encadrement : il
			// s'accorde donc au nombre, ce que le nom stocké du rôle ne sait pas faire. Un rôle
			// qu'un réseau s'est donné n'a pas de `fqn` et ne se nomme que par ce qu'il a saisi.
			$label = ($cRole[$role]['fqn'] === NULL)
				? encode($cRole[$role]['name'])
				: RoleUi::getFqn($cRole[$role]['fqn'], $cMember->count());

			$entry = [$label, $cMember, FALSE, FALSE];

			if($cRole[$role]['sections'] === Role::ALL) {
				$all[] = $entry;
			} else {
				$own[] = $entry;
			}

		}

		$staff = [];

		if($cMemberStaff->notEmpty()) {
			$staff[] = [
				static::getText($eStructure, 'staffTitle', $cMemberStaff->count()),
				$cMemberStaff,
				TRUE,
				$staffRoles > 1
			];
		}

		return array_merge($staff, $all, $own);

	}

	protected function getMemberCard(Member $eMember, bool $roleExpected): string {

		$eUser = $eMember['user'];

		$name = '<div class="community-member-name">';

			$name .= '<b>'.$eUser->getName().'</b>';

			// Le nom du rôle tel qu'il est en base, et non le libellé de son `fqn` : un
			// organisme de formation nomme son administrateur « Formateur ». Même règle que
			// le badge du bandeau.
			//
			// ⚠️ Sa propre classe et non celle des fermes : l'encadrement en porte, mesuré
			// sur un réseau de dev où l'administrateur en partage quatre, et deux lignes
			// atténuées de même graisse se seraient lues comme une liste de cinq. Deux
			// natures, deux formes — la règle du bandeau du groupe, un cran plus bas.
			if($roleExpected) {
				$name .= '<div class="community-member-role util-annotation">'.encode($eMember['role']['name']).'</div>';
			}

			if($eMember['cStructure']->notEmpty()) {

				$name .= '<div class="community-member-structures util-annotation">';

					foreach($eMember['cStructure'] as $eStructureProducer) {
						$name .= '<div>'.encode($eStructureProducer['name']).'</div>';
					}

				$name .= '</div>';

			}

		$name .= '</div>';

		// La carte enveloppe la vignette parce que la grille util-cards étire ses enfants à la hauteur de la rangée :
		// étirée, la vignette descendrait son texte loin de l'avatar, qui reste en haut.
		return '<div class="util-card">'.\main\DesignUi::getVignette('div', \user\UserUi::getVignette($eUser, '2.5rem'), $name).'</div>';

	}

	public function getStructures(Structure $eStructure, \structure\Community $eCommunity, \Collection $cStructureMine, \Collection $cStructureProject, \Collection $cStructureMember, bool $canManage, bool $hasShareable, bool $hasProducer, Section $eSection = new Section(), bool $onboarding = FALSE, string $membersHead = ''): string {

		// La grille des cartes vit dans la feuille du package, que seul le constructeur
		// de StructureUi déclarait : sans elle, la carte perd sa mise en page.
		\Asset::css('structure', 'structure.css');

		$shares = $eStructure->getCommunityAudienceRights();

		$h = '';

		// ⚠️ **Aucune phrase globale sur ce qui est partagé.** Un bloc disait ici que le groupe ne
		// demande rien et renvoyait le régler ailleurs : c'était le diagnostic d'un trou du
		// parcours, pas une information. Le groupe n'avait jamais eu l'occasion de le dire, alors
		// un écran qui n'est pas celui du réglage le lui rappelait, au-dessus d'une liste de
		// fermes, pour une décision qui appartient au groupe. L'étape « Partage » pose la question
		// au bon moment, et le bandeau d'arrivée propose le geste à qui l'a passée — une alerte
		// dit qu'un état est anormal, or ne rien demander n'a rien d'anormal. Chaque carte porte
		// par ailleurs ce que le groupe lit de cette ferme-là.

		$filtered = $eSection->notEmpty();

		// ⚠️ Sous filtre, un écran sans ferme ne dit pas la même chose : le groupe en a, c'est le
		// sous-groupe choisi qui n'en a pas. Les trois états ci-dessous parlent du groupe et
		// mèneraient à créer ou partager une ferme, ce qui ne répare rien.
		if($filtered === FALSE and $cStructureMine->empty() and $cStructureProject->empty() and $cStructureMember->empty()) {

			// Un compte de l'équipe qui visite le groupe n'y partage rien : il ne lui reste que l'invitation.
			if($eStructure->canParticipate() === FALSE) {

				return $onboarding ? $h : $h.self::getEmpty(
					s("Aucune ferme"),
					s("Invitez les membres qui partageront les leurs."),
					$this->getEmptyActions($eStructure, $canManage, FALSE)
				);

			}

			// ⚠️ Deux gestes identiques ne se posent pas à deux cents pixels l'un de l'autre.
			// L'appel à l'action du groupe, rendu au-dessus par le gabarit, propose déjà de
			// partager, d'inviter ou de créer une ferme, et il sait à quelle étape on en est : les
			// deux états qui reposaient ces boutons lui laissent la main.
			//
			// Celui du milieu reste : il ne propose rien et dit ce que l'appel à l'action ne dit
			// jamais — que le partage passe par l'administrateur de la ferme, pas par le lecteur.
			if($hasShareable) {

				return $onboarding ? $h : $h.self::getEmpty(
					// Le geste d'abord, le texte qui l'explique ensuite : l'écran n'a rien d'autre à
					// porter, et le partage a lieu d'être depuis que tous les types de groupes
					// hébergent des fermes.
					s("Aucune ferme"),
					s("Partagez la vôtre, ou invitez les personnes qui apporteront les leurs."),
					$this->getEmptyActions($eStructure, $canManage, TRUE)
				);

			}

			if($hasProducer) {
				return $h.self::getEmpty(
					s("Aucune ferme"),
					s("Seul un administrateur peut partager une ferme avec {the}. Demandez à un administrateur de la vôtre de vous nommer administrateur, ou de la partager lui-même.", ['the' => static::getText($eStructure, 'the')])
				);
			}

			// Ici, l'appel à l'action se tait. Cette route ne masque aucun de ses états : pour un membre,
			// c'est donc que `StructureCommunityLib::getState()` ne lui demande pas de ferme, et le bloc
			// ne la lui demande pas davantage. Créer sa ferme reste le geste de l'administrateur.
			return $onboarding ? $h : $h.self::getEmpty(
				s("Aucune ferme"),
				self::readsProductionStaffOnly($eStructure)
					? s("Quand vous partagerez une ferme, l'équipe {of} ne verra son plan de culture que si vous lui en donnez l'accès.", ['of' => static::getText($eStructure, 'of')])
					: s("Les membres verront vos données de production le jour où vous aurez une ferme et où vous la partagerez."),
				$canManage ? '<div class="util-buttons"><a href="/demarrer/ferme" class="btn btn-primary">'.s("Créer une ferme").'</a></div>' : ''
			);

		}

		// ⚠️ Le retrait quitte la carte pour la page de gestion. Il y était le seul geste
		// destructeur d'un écran de consultation, répété sur chaque carte et bordé de rouge : la
		// grille se lisait comme une liste de choses à retirer. Une carte mène à une ferme, elle
		// ne la défait pas.
		//
		// Le titre de l'onglet n'est plus ici : il monte dans le bandeau avec sa roue crantée,
		// comme celui des relevés de prix (`quotation/view/community.v.php:10`). Deux onglets d'un
		// même groupe ne se présentent pas différemment, l'un par un titre de page et l'autre par
		// un intertitre.
		$getAffiliated = fn(Structure $eStructureAffiliated) => self::getGroupPanel(
			$eStructureAffiliated,
			self::getStructureMembers($eStructureAffiliated),
			url: $eStructureAffiliated['url'],
			badges: self::getShareBadges($eStructureAffiliated, $shares),
			place: static::getPlace($eStructureAffiliated),
			aside: $eStructure->canCompare() ? self::getBatchCheckbox($eStructureAffiliated) : ''
		);

		$members = '';

		foreach($cStructureMine as $eStructureMine) {
			$members .= $getAffiliated($eStructureMine);
		}

		foreach($cStructureMember as $eStructureMember) {
			$members .= $getAffiliated($eStructureMember);
		}

		// ⚠️ Trois natures, trois onglets, et le mélange les confondait : une ferme projet
		// appartient au groupe et ne lui partage rien, une ferme école n'est la ferme de personne,
		// une ferme de membre lui ouvre un périmètre. Rangées dans la même grille, seul le
		// sous-titre les distinguait — un mot au milieu de vingt cartes.
		// ⚠️ Les fermes école ne sont plus ici : elles ont leur propre entrée dans la rangée
		// principale, et un groupe de formation n'a donc plus qu'un panneau — donc plus de
		// sous-onglets du tout. C'est ce que le repli à un seul panneau produit tout seul.
		$panels = [
			'members' => [static::getText($eStructure, 'farms'), $members],
			'group' => [s("Fermes projet"), self::getProjectPanels($cStructureProject)]
		];

		// ⚠️ Un filtre change ce qu'une vue contient, jamais la navigation entre les vues. Le
		// panneau des fermes de membres reste donc dans la rangée même vidé par un sous-groupe :
		// sans cette exception, l'écran perdait le chemin vers les fermes projet en même temps que
		// son contenu, et une carte restée seule sous le titre se lisait « ce groupe a une ferme ».
		$panels = array_filter(
			$panels,
			fn(array $panel, string $name) => ($panel[1] !== '' or ($name === 'members' and $filtered)),
			ARRAY_FILTER_USE_BOTH
		);

		$getPanel = function(string $name, string $content) use($eStructure, $eSection, $membersHead): string {

			$h = ($name === 'members') ? $membersHead : '';

			if($content === '') {
				$h .= $this->getSectionEmpty($eStructure, $eSection);
			} else {
				$h .= '<div class="member-structures util-cards util-cards-2" data-batch="#batch-farm">'.$content.'</div>';
			}

			return $h;

		};

		// Un seul onglet ne s'annonce pas : la rangée dirait qu'il y a un choix là où il n'y en a
		// pas. C'est le cas de la plupart des groupes, qui n'ont ni ferme projet ni ferme école.
		if(count($panels) === 1) {

			$name = array_key_first($panels);
			$content = $panels[$name][1];

			return $h.$getPanel($name, $content).($content === '' ? '' : self::getBatch($eStructure, $cStructureMine, $cStructureMember, $eSection));

		}

		$h .= '<div class="tabs tabs-h" id="community-structures" onrender="'.encode('Lime.Tab.restore(this, "members")').'">';

			$h .= '<div class="tabs-item">';

				$first = TRUE;

				foreach($panels as $name => [$label, $content]) {
					$h .= \main\DesignUi::getTabItem($name, $label, $first);
					$first = FALSE;
				}

			$h .= '</div>';

			$first = TRUE;

			foreach($panels as $name => [$label, $content]) {

				$h .= '<div class="tab-panel'.($first ? ' selected' : '').'" data-tab="'.$name.'">';
					$h .= $getPanel($name, $content);
				$h .= '</div>';

				$first = FALSE;

			}

		$h .= '</div>';

		$h .= self::getBatch($eStructure, $cStructureMine, $cStructureMember, $eSection);

		return $h;

	}

	protected static function getBatchCheckbox(Structure $eStructure): string {

		$batch = [];

		if($eStructure['sharing']['shareProduction']) {
			$batch[] = 'accept-cultures';
		}

		return self::getFarmCheckbox($eStructure, $batch);

	}

	/** La case d'une ferme à comparer, sur les cartes d'un groupe et dans la liste d'un réseau (`network\ProducerUi::getList()`). */
	public static function getFarmCheckbox(Structure $eStructure, array $batch): string {

		return \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox('batch[]', $eStructure, [
			'oninput' => 'StructureCommunityFarms.changeSelection()',
			'data-batch' => implode(' ', ['accept-system', ...$batch]),
			'data-name' => $eStructure['name']
		]));

	}

	protected static function getBatch(Structure $eStructure, \Collection $cStructureMine, \Collection $cStructureMember, Section $eSection): string {

		if(
			($cStructureMine->empty() and $cStructureMember->empty()) or
			$eStructure->canCompare() === FALSE
		) {
			return '';
		}

		return self::getFarmsBatch($eStructure, $eSection);

	}

	public static function getFarmsBatch(Structure $eStructure, Section $eSection = new Section()): string {

		\Asset::js('structure', 'communityFarms.js');

		$menu = '';

		if($eStructure->canCompare()) {
			$menu .= self::getBatchCompare($eStructure, $eSection);
		}

		return \util\BatchUi::group('batch-farm', $menu, title: s("Pour les fermes sélectionnées"), hide: 'StructureCommunityFarms.hideSelection()');

	}

	protected static function getBatchCompare(Structure $eStructure, Section $eSection): string {

		$url = StructureUi::urlCommunityCompare($eStructure, $eSection);

		$menu = '<a data-dropdown="top-start" class="batch-item" data-compare>'.\Asset::icon('arrow-left-right').'<span>'.s("Comparer").'</span></a>';
		$menu .= '<div class="dropdown-list">';

			$menu .= '<div class="dropdown-title" data-compare-names data-and="'.s("et").'"></div>';

			$targets = [
				1 => [s("Face aux autres fermes"), s("Cette ferme ne partage pas ses données de production avec vous")],
				2 => [s("Ferme à ferme"), s("Une des deux fermes ne partage pas ses données de production avec vous")]
			];

			foreach($targets as $count => [$label, $refused]) {

				$menu .= '<div class="dropdown-subtitle" data-compare-target="'.$count.'">'.$label.'</div>';
				$menu .= '<a data-url="'.$url.'" data-compare-target="'.$count.'" data-batch-test="accept-cultures" data-batch-not-only="hide" class="dropdown-item">'.s("Cultures").'</a>';
				$menu .= '<a data-compare-target="'.$count.'" data-batch-test="accept-cultures" data-batch-only="hide" class="dropdown-item disabled">';
					$menu .= '<div class="util-item-label">'.s("Cultures").'</div>';
					$menu .= '<div class="util-item-more">'.$refused.'</div>';
				$menu .= '</a>';

			}

		$menu .= '</div>';

		return $menu;

	}

	/**
	 * Ce qu'un filtre qui n'a rien laissé doit dire.
	 *
	 * Il nomme le sous-groupe, et c'est tout ce qui sépare « le filtre a tout écarté » de « il n'y
	 * a rien » : sans le nom, le lecteur retourne lire le jeton pour comprendre ce qu'il regarde.
	 * Le chemin de retour va avec, un écran vide ne se quitte pas par la mémoire de l'URL.
	 */
	protected function getSectionEmpty(Structure $eStructure, Section $eSection): string {

		$text = s("Aucun membre {sectionOf} {value} n'a partagé de ferme avec {this}.", ['sectionOf' => StructureUi::getText($eStructure, 'sectionOf'), 'value' => '<b>'.encode($eSection['name']).'</b>', 'this' => StructureUi::getText($eStructure, 'this')]);

		return self::getEmpty(
			s("Aucune ferme"),
			$text,
			'<div class="util-buttons"><a href="'.StructureUi::urlCommunityFarms($eStructure).'" class="btn btn-primary">'.s("Voir toutes les fermes").'</a></div>'
		);

	}

	/** Le lieu qu'une ferme rattachée montre sur sa carte. */
	protected static function getPlace(Structure $eStructure): ?string {
		return $eStructure['legalCity'];
	}

	/** Qui, dans ce groupe, répond de cette ferme. */
	protected static function getStructureMembers(Structure $eStructure): string {

		$names = [];

		foreach($eStructure['cUser'] as $eUser) {
			$names[] = $eUser->getName();
		}

		return implode(', ', $names);

	}

	/**
	 * Une ferme du groupe, en `util-deck`.
	 *
	 * ⚠️ **Le bloc n'est pas le lien, et c'est le cas « aucune nature » du composant.** Le jeton du
	 * plan de culture est lui-même une porte vers l'espace de production (`getShareBadges()`), et
	 * deux éléments cliquables imbriqués n'ont pas de comportement défini : le clic sur le jeton
	 * suivrait le lien du bloc. C'est donc le nom qui porte le lien, et le deck ne prend ni chevron
	 * ni bloc cliquable, comme la liste des autorisations.
	 */
	protected static function getGroupPanel(Structure $eStructure, string $owner, string $url = '', string $badges = '', ?string $aside = NULL, ?string $place = NULL): string {

		$h = '<div class="util-deck">';

			$visual = StructureUi::getLogo($eStructure, '2.5rem', 'util-icon-round');

			$name = encode($eStructure['name']);

			$infos = [];

			$place ??= $eStructure['legalCity'];

			if($place) {
				$infos[] = \Asset::icon('geo-fill').' '.encode($place);
			}

			if($owner !== '') {
				$infos[] = \Asset::icon('producer-fill').' '.$owner;
			}

			$h .= \main\DesignUi::getDeckHeadVisual($visual, ($url !== '') ? '<a href="'.encode($url).'">'.$name.'</a>' : $name, implode(' · ', $infos), aside: $aside);

			if($badges !== '') {
				$h .= '<div class="util-deck-band">'.$badges.'</div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La gestion des fermes du groupe : toutes en un tableau, le geste dans la roue crantée.
	 *
	 * Même forme que la page Équipe, et pour la même raison : une liste dense se parcourt, une
	 * grille de cartes se regarde. On vient ici pour agir sur une ferme précise, pas pour voir
	 * lesquelles il y a — c'est l'onglet qui montre.
	 *
	 * ⚠️ Les fermes projet et les fermes école n'y figurent pas : il n'y a rien à en retirer.
	 * Une ferme projet appartient au groupe par `Structure.parent` et s'en séparer serait la
	 * supprimer ; une ferme école n'a aucun rattachement à défaire.
	 */
	public function getManageStructures(Structure $eStructureCommunity, \Collection $cStructure, array $shares): string {

		if($cStructure->empty()) {
			return self::getEmpty(
				s("Aucune ferme"),
				s("Invitez des membres, ils pourront partager leur ferme avec {the}.", ['the' => StructureUi::getText($eStructureCommunity, 'the')])
			);
		}

		$broughtLabel = s("Apportée par");
		$sharesLabel = s("Ce que {the} lit", ['the' => StructureUi::getText($eStructureCommunity, 'the')]);

		// Sous 768 px, chaque ferme se lit en rang, sa roue au bout : une ferme n'a pas de fiche dans le groupe.
		$h = '<table class="tr-bordered util-table-stack util-list-cards community-stack-table">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th colspan="2">'.s("Ferme").'</th>';
					$h .= '<th>'.$broughtLabel.'</th>';
					$h .= '<th>'.$sharesLabel.'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cStructure as $eStructure) {

					$h .= '<tr class="util-table-stack-lead">';

						$h .= '<td class="td-min-content">'.StructureUi::getLogo($eStructure, '2rem').'</td>';

						// Un nom saisi sans espace fixerait la largeur de la colonne et pousserait la roue hors de l'écran.
						$h .= '<td class="util-list-subject text-break">';
							$h .= '<b>'.encode($eStructure['name']).'</b>';

							if($eStructure['legalCity'] !== NULL) {
								$h .= '<div class="util-annotation">'.encode($eStructure['legalCity']).'</div>';
							}

						$h .= '</td>';

						$h .= '<td data-label="'.$broughtLabel.'">'.self::getStructureMembers($eStructure).'</td>';

						$h .= '<td class="community-stack-full" data-label="'.$sharesLabel.'">';

							$badges = self::getShareBadges($eStructure, $shares);

							$h .= ($badges === '') ? '<span class="color-muted">'.s("Rien").'</span>' : $badges;

						$h .= '</td>';

						$h .= '<td class="text-end util-table-stack-action">';
							$h .= \main\DesignUi::getGear(self::getExcludeStructureItem($eStructureCommunity, $eStructure, $shares), encode($eStructure['name']));
						$h .= '</td>';

					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	/** Le retrait, en entrée de menu plutôt qu'en bouton bordé de rouge. */
	protected static function getExcludeStructureItem(Structure $eStructureCommunity, Structure $eStructure, array $shares): string {

		$confirm = self::getExcludeConfirm($eStructureCommunity, $eStructure, $shares);

		return '<a data-ajax="/structure/community:doExcludeStructure" post-id="'.$eStructureCommunity['id'].'" post-structure-producer="'.$eStructure['id'].'" data-confirm="'.encode($confirm).'" class="dropdown-item">'.s("Retirer {of}", ['of' => StructureUi::getText($eStructureCommunity, 'of')]).'</a>';

	}

	/**
	 * Les fermes que le groupe possède par `Structure.parent`.
	 *
	 * Ni périmètre ni retrait : elle ne lui ouvre rien puisqu'elle est à lui, et s'en séparer
	 * serait la supprimer.
	 */
	protected static function getProjectPanels(\Collection $cStructureProject): string {

		$h = '';

		foreach($cStructureProject as $eStructureProject) {
			$h .= self::getGroupPanel($eStructureProject, s("Ferme projet"), url: $eStructureProject['url']);
		}

		return $h;

	}

	protected static function isShared(Structure $eStructure, string $property): bool {

		return $eStructure['sharing'][$property];

	}

	/**
	 * Ce que le retrait annonce, et il annonce ce que l'écran montre.
	 *
	 * ⚠️ Le périmètre est filtré par `$shares`, comme `getShareBadges()` : sans ce filtre, la
	 * confirmation nomme des modules que la ligne n'affiche pas. Une ligne portant une valeur
	 * qu'aucun écran ne montre plus annonçait « Production » et « les données production,
	 * gestion » à deux centimètres l'une de l'autre — deux réponses à la même question.
	 */
	protected static function getExcludeConfirm(Structure $eStructureCommunity, Structure $eStructure, array $shares): string {

		$labels = [];

		foreach(self::getShareLabels(CommunityUi::POINT_COMMUNITY) as $property => [$color, $label]) {

			if(
				in_array($property, $shares) and
				self::isShared($eStructure, $property)
			) {
				$labels[] = mb_strtolower($label);
			}

		}

		$community = StructureUi::getText($eStructureCommunity, 'this');

		if($labels === []) {
			$confirm = s("{name} ne fera plus partie de {community}.", ['name' => $eStructure['name'], 'community' => $community]);
		} else {

			$count = count($labels);
			$last = array_pop($labels);

			$confirm = p("{Community} perdra cet accès à {name} : {modules}.", "{Community} perdra ces accès à {name} : {modules}.", $count, [
				'Community' => mb_ucfirst($community),
				'name' => $eStructure['name'],
				'modules' => ($labels === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $labels), 'last' => $last])
			]);

		}

		return $confirm.' '.s("Ce retrait ne change rien pour les données déjà consultées.");

	}

	/**
	 * Retirer un membre du groupe : ce que le groupe cesse de lire, ce qui lui reste.
	 */
	public function breakMember(Structure $eStructure, \structure\Member $eMember, \Collection $cStructureShared, \Collection $cSection): \Panel {

		$name = $eMember['user']->getName();

		// ⚠️ Une perte à zéro n'est pas une perte : une ligne rouge qui annonce « 0 structure » occupe
		// la place d'un avertissement pour dire qu'il ne se passe rien. Chaque ligne se tait quand
		// son compte est nul, comme le compteur des périmètres se tait sur un groupe vide.
		$consequences = [];

		if($cStructureShared->count() === 1) {
			$consequences[] = ['icon' => 'house-dash', 'text' => s("<b>{structure}</b> quittera également {the}.", ['structure' => encode($cStructureShared->first()['name']), 'the' => static::getText($eStructure, 'the')])];
		} else if($cStructureShared->count() > 1) {
			$consequences[] = ['icon' => 'house-dash', 'text' => s("<b>Les {value} fermes</b> apportées par {name} quitteront également {the}.", ['value' => $cStructureShared->count(), 'name' => $name, 'the' => static::getText($eStructure, 'the')])];
		}

		$consequences[] = ['icon' => 'eye-slash', 'text' => s("<b>{name}</b> ne verra plus ce que {the} partage.", ['name' => $name, 'the' => static::getText($eStructure, 'the')])];

		if($cSection->notEmpty()) {
			$consequences[] = ['icon' => 'diagram-3', 'text' => p("<b>{name}</b> quittera {sectionThe} {names}.", "<b>{name}</b> quittera les {sections} {names}.", $cSection->count(), [
				'name' => $name,
				'sectionThe' => static::getText($eStructure, 'sectionThe'),
				'sections' => mb_lcfirst(static::getText($eStructure, 'section', $cSection->count())),
				'names' => $this->getSectionNames($cSection)
			])];
		}

		$remove = s("Retirer {of}", ['of' => static::getText($eStructure, 'of')]);

		return new \Panel(
			id: 'panel-break-member',
			title: $remove,
			subTitle: $name,
			body: \main\DesignUi::getWeigh(
				'danger',
				'person-dash',
				s("Retirer {name} {of}", ['name' => $name, 'of' => static::getText($eStructure, 'of')]),
				s("Il faudra une nouvelle invitation pour que cette personne revienne."),
				$consequences,
				[
					s("{name} garde ses fermes et leurs données.", ['name' => $name]),
				],
				FALSE
			),
			footer: '<a data-ajax="/structure/member:doDelete" post-id="'.$eMember['id'].'" class="btn btn-danger">'.$remove.'</a>'
		);

	}

	protected function getSectionNames(\Collection $cSection): string {

		$names = $cSection->makeArray(fn(Section $eSection) => encode($eSection['name']));

		if(count($names) === 1) {
			return $names[0];
		}

		$last = array_pop($names);

		return s("{list} et {last}", ['list' => implode(', ', $names), 'last' => $last]);

	}

	/**
	 * Quitter le groupe soi-même.
	 */
	public function breakLeave(Structure $eStructure, \structure\Member $eMember, int $farms, int $mine, bool $lastAdmin): \Panel {

		// ⚠️ Dit avant le geste : `MemberLib::leave()` refuse le dernier administrateur, et
		// découvrir la règle sur un échec après avoir cliqué la fait porter à l'utilisateur.
		if($lastAdmin) {
			$body = '<div class="util-block-info"><p>'.static::getText($eStructure, 'leaveLastAdmin').'</p></div>';
			$footer = NULL;
		} else {

			$consequences = [];

			// ⚠️ `$farms` est ce que **ce lecteur** voit et non ce que le groupe partage : borné à ses
			// sous-groupes, il perd sa promotion et non l'établissement. Et une perte à zéro ne se dit
			// pas : un membre qui n'a apporté aucune structure n'en perd aucune.
			if($farms > 0) {
				$consequences[] = ['icon' => 'eye-slash', 'text' => static::getText($eStructure, 'leaveFarms', $farms)];
			}

			if($mine > 0) {
				$consequences[] = ['icon' => 'house-dash', 'text' => static::getText($eStructure, 'leaveMine', $mine)];
			}

			if($consequences === []) {
				$consequences[] = ['icon' => 'door-open', 'text' => static::getText($eStructure, 'leaveAccess')];
			}

			$body = \main\DesignUi::getWeigh(
				'danger',
				'box-arrow-right',
				s("{leave} {name}", ['leave' => static::getText($eStructure, 'leave'), 'name' => encode($eStructure['name'])]),
				s("Il faudra une nouvelle invitation pour revenir."),
				$consequences,
				[
					s("Vos structures et vos données restent les vôtres."),
					s("Les plans de culture déjà copiés restent là où ils sont.")
				],
				FALSE
			);

			$footer = '<a data-ajax="/structure/member:doLeave" post-id="'.$eMember['id'].'" class="btn btn-danger">'.static::getText($eStructure, 'leave').'</a>';

		}

		return new \Panel(
			id: 'panel-break-leave',
			title: static::getText($eStructure, 'leave'),
			subTitle: encode($eStructure['name']),
			body: $body,
			footer: $footer
		);

	}

	/**
	 * Supprimer le groupe.
	 */
	public function breakClose(Structure $eStructure, int $farms, int $members): \Panel {

		$consequences = [];

		if($farms > 0) {
			$consequences[] = ['icon' => 'house-x', 'text' => p("<b>La ferme</b> sera détachée {of}.", "<b>Les {value} fermes</b> seront détachées {of}.", $farms, ['of' => static::getText($eStructure, 'of')])];
		}

		if($members > 0) {
			$consequences[] = ['icon' => 'person-x', 'text' => p("<b>Le membre</b> perdra l'accès à ce que {the} partageait.", "<b>Les {value} membres</b> perdront l'accès à ce que {the} partageait.", $members, ['the' => static::getText($eStructure, 'the')])];
		}

		$consequences[] = ['icon' => 'graph-down', 'text' => s("<b>Les relevés de prix et les comparaisons</b> {of} seront supprimés.", ['of' => static::getText($eStructure, 'of')])];

		return new \Panel(
			id: 'panel-break-close',
			title: static::getText($eStructure, 'delete'),
			subTitle: encode($eStructure['name']),
			body: implode('', StructureUi::getObserverEntries('getCloseWarningEntries', $eStructure)).\main\DesignUi::getWeigh(
				'danger',
				'trash',
				s("{delete} {name}", ['delete' => static::getText($eStructure, 'delete'), 'name' => encode($eStructure['name'])]),
				s("La suppression est définitive."),
				$consequences,
				[
					s("Les données des fermes ne sont pas supprimées."),
					s("Les plans de culture déjà copiés restent là où ils sont.")
				],
				FALSE
			),
			footer: '<a data-ajax="/structure/structure:doClose" post-id="'.$eStructure['id'].'" class="btn btn-danger">'.static::getText($eStructure, 'delete').'</a>'
		);

	}

	/**
	 * L'assistant de partage, et lui seul : la liste des fermes est un écran.
	 *
	 * Le panneau ne s'ouvre donc que sur une ferme choisie. Sans elle, la page qui porte la liste
	 * répond à sa place (`/groupe/{id}/mes-fermes`), et c'est la route qui redirige.
	 */
	public function shareStructure(Structure $eStructure, \structure\Community $eCommunity, int $members, Structure $eStructureProducer, System $eSystem): \Panel {

		return new \Panel(
			id: 'panel-community-share',
			title: s("Partager une ferme avec {name}", ['name' => encode($eStructure['name'])]),
			body: self::getShareSteps($eStructure, $eCommunity, $members, $eStructureProducer, $eSystem)
		);

	}

	/**
	 * Les deux ensembles : ce que cette personne partage déjà avec ce groupe, et ce qu'elle peut y
	 * ajouter. Le choix d'une ferme ouvre l'assistant, qui est un panneau.
	 */
	public function getShareChoice(Structure $eStructure, \Collection $cStructure, \Collection $cStructureShared, bool $hasProducer): string {

		// La branche des étapes déclare ses quatre feuilles, celle-ci n'en déclarait aucune :
		// ouverte en ajax depuis un écran de groupe elle trouvait share.css déjà chargée, et
		// rendait sa liste en texte brut dès qu'on ouvrait son adresse. Une vue qui dépend d'un
		// écran pour être lisible n'est pas une vue.
		\Asset::css('structure', 'share.css');

		$h = '';

		if($cStructureShared->notEmpty()) {

			$h .= '<h3>'.s("Partagées avec {this}", ['this' => static::getText($eStructure, 'this')]).'</h3>';

			$h .= '<div class="util-cards util-cards-1 mb-2">';

				foreach($cStructureShared as $eStructureShared) {

					// Une div et non un lien : cette ferme est déjà partagée, le deck ne mène nulle
					// part. Pas de chevron non plus, qui promettrait un ailleurs.
					$h .= '<div class="util-deck">';

						$h .= self::getShareChoiceHead($eStructureShared);

						$h .= '<div class="util-deck-content">'.self::getRightsTable($eStructure, $eStructureShared).'</div>';

						// ⚠️ Un seul geste, et c'est le retrait : le périmètre se règle droit par droit,
						// et « Modifier » n'avait plus qu'à ouvrir une seconde liste disant la même chose.
						$h .= '<div class="util-deck-band util-deck-band-doors">';
							$h .= static::getShareRemove($eStructure, $eStructureShared);
						$h .= '</div>';

					$h .= '</div>';

				}

			$h .= '</div>';

		}

		if($cStructure->empty()) {

			// Le menu ouvre ce panneau à tout membre du groupe, y compris à qui n'a aucune ferme :
			// l'ancien bouton, lui, était gardé par les partageables et ne pouvait pas rendre vide.
			if($cStructureShared->empty()) {
				$h .= $this->getShareEmpty($eStructure, $hasProducer);
			}

			return $h;

		}

		$h .= '<h3>'.($cStructureShared->empty() ? s("Quelle ferme partagez-vous avec {this}&nbsp;?", ['this' => static::getText($eStructure, 'this')]) : s("Autres fermes à partager")).'</h3>';

		$h .= '<div class="util-cards util-cards-1">';

			foreach($cStructure as $eStructureShareable) {

				$h .= '<a href="/structure/community:shareStructure?id='.$eStructure['id'].'&structureProducer='.$eStructureShareable['id'].'" class="util-deck">';
					$h .= self::getShareChoiceHead($eStructureShareable, 'chevron-right');
				$h .= '</a>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que cette ferme accorde à ce groupe, droit par droit et public par public.
	 *
	 * ⚠️ **La position dit ce que la couleur disait mal.** La carte portait un jeton vert pour un
	 * droit accordé et le même jeton gris bordé pour un droit refusé : c'était la seule différence,
	 * et elle ne se voyait pas. Une grille met chaque public à une place fixe, et la place se lit
	 * sans comparer deux gris.
	 *
	 * ⚠️ **Un interrupteur et non une coche à relire ailleurs.** La carte rendait l'état et
	 * renvoyait le modifier dans un panneau : le lecteur voyait sa décision ici et la prenait
	 * là-bas, sur un second tableau qui disait la même chose. Chaque cellule écrit maintenant son
	 * réglage à l'instant où on la bascule — la forme du tableau que le groupe emploie pour
	 * demander. Toutes les fermes de cette liste sont administrées par le lecteur, `getSharedByUser()`
	 * ne rend que celles-là, donc aucune cellule n'est un interrupteur qu'il n'a pas le droit
	 * d'actionner.
	 */
	protected static function getRightsTable(Structure $eStructure, Structure $eStructureShared): string {

		$rights = self::getAskedRights($eStructure);

		if($rights === []) {
			return '<p class="util-annotation mb-0">'.s("Aucune donnée de production de votre ferme n'est demandée par {the}.", ['the' => static::getText($eStructure, 'the')]).'</p>';
		}

		// Les publics que le groupe demande, et eux seuls : la ferme n'a rien à accorder à un
		// public à qui le groupe ne demande rien, et l'action le refuserait.
		$audiences = fn(string $right) => $eStructure->askedCommunityAudiences($right);

		$control = function(string $right, int $audience, string $label) use ($eStructure, $eStructureShared) {

			$on = in_array($audience, self::getGrantedAudiences($eStructure, $eStructureShared, $right), TRUE);

			// ⚠️ L'analyseur HTML abaisse les noms d'attributs : la route reçoit `right`, `audience`
			// et `value`, jamais un nom de colonne en camel-case, qui ne serait pas posté du tout.
			$switch = \util\TextUi::switch([
				'data-ajax' => '/structure/community:doUpdateStructureRight',
				'post-id' => $eStructure['id'],
				'post-structure-producer' => $eStructureShared['id'],
				'post-right' => $right,
				'post-audience' => $audience,
				'post-value' => $on ? 0 : 1,
			], on: $on);

			return '<div class="community-rights-choice">'.$switch.'<span>'.$label.'</span></div>';

		};

		return self::getRightsList($eStructure, $rights, CommunityUi::POINT_PRODUCER, $audiences, $control, $eStructureShared['audiencesBringing']);

	}

	/**
	 * Les droits que ce groupe demande vraiment, pour les écrans de la ferme.
	 *
	 * ⚠️ `getCommunityAudienceRights()` rend ce que le **type** permet de demander, ce qui est la
	 * bonne liste pour le groupe qui règle sa demande, et la mauvaise pour la ferme : un droit
	 * qu'aucun public ne demande y paraissait avec son nom, sa description et aucun geste dessous.
	 */
	protected static function getAskedRights(Structure $eStructure): array {

		return array_values(array_filter(
			$eStructure->getCommunityAudienceRights(),
			fn(string $right) => \structure\CommunityRightLib::isAsked($eStructure, $right)
		));

	}

	/**
	 * Les autorisations en liste : un droit, sa description, puis ce qui se décide.
	 *
	 * ⚠️ **Une grille ne vaut que pour une matrice, et il n'y en a pas.** Mesuré le 13/09/2026 sur
	 * les 14 groupes du parc : 6 ne demandent rien, 4 imposent leur seul droit, 3 en laissent un au
	 * choix, 1 en laisse deux. Pour une ligne et deux colonnes, l'en-tête coûtait deux phrases de
	 * quarante caractères sur trois rangs.
	 *
	 * ⚠️ **Un droit imposé n'est pas une case grisée.** Une case qui ne se coche pas demande une
	 * décision qu'on refuse ensuite, ce qui est le pire des deux états ; la phrase dit la même chose
	 * sans promettre un geste. C'est ce que l'écran faisait avec ses deux « toujours ».
	 *
	 * ⚠️ **Chaque case porte son libellé en entier**, et c'est ce qui retire l'en-tête de colonne :
	 * plus de capitales, plus de rangs, plus de tableau. Ce que la liste perd est assumé — on ne lit
	 * plus une colonne pour voir d'un coup tout ce qu'un public obtient ; à deux droits cette lecture
	 * ne sert à personne.
	 *
	 * `$audiences` dit les publics à proposer pour un droit : ceux que le groupe demande côté ferme,
	 * tous ceux que le type permet côté paramétrage, où le groupe décide justement lesquels demander.
	 *
	 * `$aside`, quand l'appelant le donne, rend le geste d'un droit au choix à droite de sa tête, à
	 * la place de la bande : la forme d'une ligne de réglage, celle des fonctionnalités.
	 *
	 * `$heads` remplace, pour un droit, le nom et la phrase de `CommunityUi::getRightLabels()` sur
	 * cet écran seulement : le libellé commun nomme le droit partout ailleurs.
	 */
	protected static function getRightsList(Structure $eStructure, array $rights, string $point, \Closure $audiences, \Closure $control, array $audiencesBringing, ?\Closure $aside = NULL, array $heads = []): string {

		// ⚠️ La feuille se charge ici bien que cette méthode n'y pose plus aucune classe : les
		// closures des appelants rendent `community-rights-choice`, et ni `getRightsTable()` ni la
		// page d'invitation ne chargent `share.css` par ailleurs.
		\Asset::css('structure', 'share.css');

		$labels = CommunityUi::getAudienceLabels($eStructure, allow: TRUE, point: $point);
		$texts = CommunityUi::getRightLabels($point);

		$h = '<div class="util-cards util-cards-1">';

			foreach($rights as $right) {

				[$name, $text, $contents] = $texts[$right];

				if(isset($heads[$right])) {
					[$name, $text] = $heads[$right];
				}

				$imposed = $eStructure->imposesCommunityRight($right);

				$inAside = ($imposed === FALSE and $aside !== NULL);

				$h .= '<div class="util-deck'.($imposed ? ' util-deck-accent-success' : '').($inAside ? ' util-deck-aside-top' : '').'">';

					$h .= \main\DesignUi::getDeckHeadVisual('', $name, $text, aside: $inAside ? $aside($right) : NULL, more: \main\DesignUi::getCheckList($contents, class: 'util-check-list-text util-deck-more mb-0'));

					if($imposed and $eStructure->restrictsCommunityReach($right)) {

						if($audiencesBringing === []) {
							$text = 'shareImposedRule';
						} else if($eStructure->reachesCommunityAudience($right, \structure\Community::MEMBER, $audiencesBringing)) {
							$text = 'shareImposedAll';
						} else {
							$text = 'shareImposedStaff';
						}

						$h .= '<div class="util-deck-band util-deck-band-state">'.StructureUi::getClass($eStructure)::getText($eStructure, $text).'</div>';

					} else if($imposed) {

						if($audiencesBringing === []) {
							$text = 'shareStaffImposedRule';
						} else {
							$text = 'shareStaffImposed';
						}

						$h .= '<div class="util-deck-band util-deck-band-state">'.StructureUi::getClass($eStructure)::getText($eStructure, $text).'</div>';

					} else if($inAside === FALSE) {

						$h .= '<div class="util-deck-band">';

							foreach($audiences($right) as $audience) {
								$h .= $control($right, $audience, $labels[$audience]);
							}

						$h .= '</div>';

					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Seule l'équipe de ce groupe lit-elle la production de ses fermes ? Les phrases qui promettent
	 * un lecteur le nomment alors, pour ne jamais promettre plus large que ce que le droit ouvre.
	 *
	 * ⚠️ Lu sur les publics du droit et non sur le type du groupe : la règle vit dans
	 * `CommunityRightLib::RIGHTS`, et l'écran la suit sans la répéter.
	 */
	protected static function readsProductionStaffOnly(Structure $eStructure): bool {

		return $eStructure->getCommunityRightAudiences('shareProduction') === [Community::STAFF];

	}

	/**
	 * Les publics auxquels cette ferme a accordé ce droit dans ce groupe.
	 */
	protected static function getGrantedAudiences(Structure $eStructure, Structure $eStructureShared, string $right): array {

		return $eStructure->getGrantedCommunityAudiences($right, $eStructureShared[$right]);

	}

	/** Aucune ferme partagée ni à partager : à qui la demander, ou comment en créer une. */
	protected function getShareEmpty(Structure $eStructure, bool $hasProducer): string {

		return self::getEmpty(
			s("Aucune ferme à partager"),
			$hasProducer
				? s("Seul un administrateur peut partager une ferme avec {this}. Demandez à un administrateur de la vôtre de vous nommer administrateur, ou de la partager lui-même.", ['this' => static::getText($eStructure, 'this')])
				: s("<link>Créez une ferme</link> pour pouvoir la partager avec {this}.", ['this' => static::getText($eStructure, 'this'), 'link' => '<a href="'.$this->getOnboardingFarmUrl($eStructure).'">'])
		);

	}

	protected static function getShareRemove(Structure $eStructure, Structure $eStructureShared): string {
		return '<a data-ajax="/structure/community:doRemoveStructure" post-id="'.$eStructure['id'].'" post-structure-producer="'.$eStructureShared['id'].'" data-confirm="'.s("Retirer la ferme {of} ? Ses données ne seront plus lues par {the}. Ce retrait ne change rien pour les données déjà consultées.", ['of' => static::getText($eStructure, 'of'), 'the' => static::getText($eStructure, 'the')]).'" class="btn btn-sm btn-danger-light">'.s("Retirer la ferme {of}", ['of' => static::getText($eStructure, 'of')]).'</a>';
	}

	/**
	 * La tête d'un deck de ferme, commune aux deux listes.
	 *
	 * ⚠️ Le chevron vient de l'appelant, par `$arrow` : il dit que le deck mène quelque part, et
	 * seules les fermes qu'il reste à partager mènent à un écran.
	 */
	protected static function getShareChoiceHead(Structure $eStructure, string $arrow = ''): string {
		return \main\DesignUi::getDeckHeadVisual(StructureUi::getLogo($eStructure, '2.5rem', 'util-icon-round'), encode($eStructure['name']), $eStructure['legalCity'] ? encode($eStructure['legalCity']) : '', $arrow);
	}

	/**
	 * Ce que le groupe lira de la ferme une fois partagée, selon le réglage de son profil.
	 *
	 * Le profil fermé ne retire pas la ferme de la carte. Un réseau et une formation disent en plus ce que leur équipe lit
	 * (`StructureNetworkUi`, `StructureEducationUi`), une structure comptable ne lit aucune production.
	 */
	public static function getShareText(Structure $eStructure, Structure $eStructureProducer): string {

		$of = static::getText($eStructure, 'of');

		if($eStructureProducer['profileVisibility'] !== Structure::NONE) {
			return s("Les membres {of} verront le lieu, les ateliers, les surfaces et le système de culture de votre ferme.", ['of' => $of]);
		}

		return s("Les membres {of} verront le nom et le lieu de votre ferme sur la carte.", ['of' => $of]);

	}

	protected static function getShareSteps(Structure $eStructure, \structure\Community $eCommunity, int $members, Structure $eStructureProducer, System $eSystem): string {

		// Déclarés ici et non dans un constructeur : les six écrans de groupe passent par cette
		// classe, et une feuille posée une fois reste chargée toute la navigation ajax.
		\Asset::css('main', 'onboarding.css');
		\Asset::js('main', 'onboarding.js');
		\Asset::css('structure', 'share.css');
		\Asset::js('structure', 'share.js');

		$h = '<div class="onboarding community-share" data-step="1" onrender="StructureShareOnboarding.start(this)">';

			$h .= '<section class="onboarding-step" data-step="1" data-label="'.s("Votre système").'">';

				// ⚠️ `util-welcome` porte 2 rem de marque de fin et `onboarding-step` une gouttière
				// de 1,25 rem, qui s'ajoutent : c'est la gouttière qui cède, dans `onboarding.css`.
				$h .= \main\DesignUi::getWelcome(
					s("{name} rejoint {the}", ['name' => encode($eStructureProducer['name']), 'the' => static::getText($eStructure, 'the')]),
					'<p>'.static::getShareText($eStructure, $eStructureProducer).' '.s("Relisez ce que vous avez déjà saisi et complétez ce qui manque.").'</p>',
					// L'abeille et non la poule : celle-ci accueille déjà les groupes de formation,
					// et deux accueils du même produit ne partagent pas leur image. Ce sont les
					// deux seules qui tiennent sur un fond coloré.
					\Asset::svg('main', 'friends/abeille.svg')
				);

				$h .= new SystemUi()->updateShare(
					$eSystem,
					'<a data-action="community-share-skip" class="btn btn-outline-primary">'.s("Passer cette étape").'</a>'
				);

			$h .= '</section>';

			$h .= '<section class="onboarding-step" data-step="2" data-label="'.s("Le partage").'">';
				$h .= self::getShareCharter($eStructure, $eCommunity, $members, $eStructureProducer);
			$h .= '</section>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'entrée dans un groupe : ce qu'on donne, puis ce qu'on accepte.
	 *
	 * Deux blocs de même rang, l'un décidé et l'autre lu. Le second ne se rend que si le groupe a
	 * écrit des règles : une case « J'accepte ces règles » sans règles demande d'accepter le vide,
	 * et le consentement est alors porté par les cases — cocher ce qu'on donne **est** l'accord.
	 */
	protected static function getShareCharter(Structure $eStructure, \structure\Community $eCommunity, int $members, Structure $eStructureProducer): string {

		// ⚠️ Une colonne : hors de la question de catégorie que pose le seul groupe de formation,
		// ce formulaire n'a aucun champ à libellé — deux `hidden`, la liste des autorisations, la
		// case des règles et le bouton. À deux colonnes, un groupe sans libellé pose son contenu
		// dans celle de droite, qui commence au milieu : le bouton flottait donc au centre d'un
		// écran aligné à gauche. Rien ne le montrait tant que l'étape portait d'autres champs, qui
		// donnaient le repère.
		$form = new \util\FormUi(['columns' => 1]);

		$rules = self::getCharterRules($eStructure, $eCommunity);

		$h = $form->openAjax('/structure/community:doShareStructure', ['id' => 'community-share']);

			$h .= $form->hidden('id', $eStructure);
			$h .= $form->hidden('structureProducer', $eStructureProducer);

			$h .= static::getProducerTypeChoice($form, new \Collection([$eStructureProducer['id'] => $eStructureProducer]));

			$h .= '<h3 class="mt-2">'.s("Les autorisations d'accès aux données de votre ferme").'</h3>';

			$h .= self::getRightsChoice($form, $eStructure, $eStructure->getCommunityAudience());

			if($rules !== '') {

				$h .= $rules;

				$h .= $form->group(
					content: $form->checkbox('charter', 1, ['callbackLabel' => fn($input) => $input.' <b>'.s("J'accepte ces règles").'</b>'])
				);

			}

			// Le pied de l'étape des ateliers, pour que le bouton principal reste à droite d'une étape à l'autre.
			$h .= '<div class="onboarding-footer mt-2">';
				$h .= '<div class="onboarding-footer-main">'.$form->submit(s("Partager cette ferme"), ['class' => 'btn btn-primary']).'</div>';
			$h .= '</div>';

		$h .= $form->close();

		return $h;

	}

	/**
	 * Le tableau des autorisations dans un formulaire, interrupteurs compris.
	 *
	 * ⚠️ Partagé par le panneau de la ferme et par l'écran d'entrée, et c'est le sujet : les deux
	 * posent la même question au même objet, à deux moments. Deux rendus divergeraient au premier
	 * changement de libellé — précisément ce qui vient d'arriver aux deux phrases corrigées
	 * en recette, qui ne se sont corrigées qu'une fois parce qu'elles vivent au même endroit.
	 *
	 * ⚠️ **Ce que le groupe ne demande pas ne se propose pas** : une case pour un public hors de la
	 * demande laisserait accorder un droit qu'aucun écran ne montrerait ensuite, donc que personne
	 * ne pourrait retirer. La borne est la même dans `setRights()`, parce qu'un POST se forge.
	 *
	 * ⚠️ Un mot et non une case verrouillée sur un droit imposé : une case cochée qu'on ne peut pas
	 * décocher invite à cliquer, et le refus qui suit ne s'explique pas.
	 *
	 * ⚠️ Une valeur vide postée d'office, sinon on ne peut pas tout refuser : un droit sans aucune
	 * valeur ne poste rien, et `build()` lit « champ non posté » là où la ferme a voulu dire
	 * « plus rien ».
	 *
	 * `$checked` est ce que l'écran propose : ce que la ferme a déjà accordé sur le panneau, ce qui
	 * est allumé d'avance à l'entrée.
	 */
	protected static function getRightsFields(\util\FormUi $form, Structure $eStructure, array $rights, \Closure $checked, array $audiencesBringing): string {

		$h = '';

		foreach($rights as $right) {
			$h .= $form->hidden($right.'[]', '');
		}

		$audiences = fn(string $right) => $eStructure->askedCommunityAudiences($right);

		// L'interrupteur de Mes fermes, posté avec le formulaire au lieu d'écrire à la bascule : la ferme
		// n'appartient au groupe qu'une fois le formulaire envoyé.
		$control = fn(string $right, int $audience, string $label) => '<div class="community-rights-choice">'.$form->switch($right.'[]', in_array($audience, $checked($right), TRUE) ? (string)$audience : '', [
			'valueOn' => (string)$audience,
			'valueOff' => ''
		]).'<span>'.$label.'</span></div>';

		return $h.self::getRightsList($eStructure, $rights, CommunityUi::POINT_PRODUCER, $audiences, $control, $audiencesBringing);

	}

	/**
	 * Ce que la ferme donne en entrant, décidé et non plus lu.
	 *
	 * ⚠️ **Le tableau remplace la prose.** `getCharter()` énumérait ce que le groupe lirait sans
	 * qu'on puisse y toucher : la ferme lisait son propre consentement au lieu de le donner. Le
	 * tableau dit la même chose et la rend décidable, avec ce que `CommunityRightLib::getPrechecked()`
	 * allume d'avance. La ferme entre quel que soit son choix : refuser un accès n'est pas refuser le
	 * groupe.
	 *
	 * ⚠️ Les relevés de prix n'y sont pas, et ce n'est pas un oubli : contribuer demande de saisir
	 * ses prix, un geste qu'on fait ou qu'on ne fait pas. Une case cochée d'avance promettrait une
	 * contribution que personne n'a décidée. Le droit se règle sur l'écran des relevés et sur la
	 * carte de la ferme.
	 *
	 * ⚠️ Un droit imposé n'a pas de case et se dit en une phrase : une case cochée qu'on ne peut
	 * pas décocher invite à cliquer.
	 */
	public static function getRightsChoice(\util\FormUi $form, Structure $eStructure, int $audienceBringing): string {

		$rights = self::getAskedRights($eStructure);

		if($rights === []) {
			return '<div class="util-block-info"><p class="mb-0">'.s("{This} ne demande accès à aucune donnée de production de votre ferme. Rien n'en sera visible tant que son administrateur n'aura pas choisi ce qu'il demande.", ['This' => mb_ucfirst(StructureUi::getText($eStructure, 'this'))]).'</p></div>';
		}

		return self::getRightsFields($form, $eStructure, $rights, fn(string $right) => $eStructure->precheckedCommunityAudiences($right), [$audienceBringing]);

	}

	/**
	 * La catégorie des fermes qui entrent dans le groupe, confirmée au moment où elles entrent.
	 *
	 * Vide pour tous les types de groupe sauf la formation, qui la surcharge. Une couture et non
	 * un `isEducation()` posé sur chacun des deux écrans qui entrent : une conjonction répétée est
	 * exactement ce que le troisième écran oubliera.
	 *
	 * `$cStructureProducer` porte ce que l'écran propose, et non ce qui est coché : à plusieurs
	 * fermes, c'est le JS qui suit la sélection.
	 */
	public static function getProducerTypeChoice(\util\FormUi $form, \Collection $cStructureProducer): string {
		return '';
	}

	/**
	 * Les règles que le groupe a écrites, **sous** l'encadré factuel et jamais dedans.
	 *
	 * ⚠️ Deux blocs et non un, et c'est le fond du sujet : l'encadré bleu est engendré par le
	 * produit et dit un fait vérifiable — ce que le groupe lit, qui peut le consulter. Les règles
	 * sont un texte dont le groupe répond. Les mettre dans le même cadre ferait passer une promesse
	 * pour un fait, et le lecteur ne saurait plus laquelle des deux le produit garantit.
	 *
	 * La case « J'accepte ces règles » couvre les deux, et son libellé devient enfin exact —
	 * jusqu'ici elle demandait d'accepter des règles que personne n'avait écrites.
	 *
	 * Rien si le groupe n'a rien écrit : aucun écran ne se remplit d'un titre sans contenu.
	 */
	public static function getCharterRules(Structure $eStructure, \structure\Community $eCommunity): string {

		// L'élément vide est un vrai cas et non une sélection incomplète : `prepareShare()` le pose
		// tel quel pour une invitation qui n'est pas d'un membre, ou pour un lecteur anonyme.
		if(
			$eStructure->acceptRules() === FALSE or
			$eCommunity->empty() or
			$eCommunity['rules'] === NULL
		) {
			return '';
		}

		// `mt-2` : les titres du dépôt n'ont pas de marge haute, et celui-ci suit le bloc des
		// autorisations dont il doit se détacher — l'idiome de 24 des 40 `h3` classés.
		$h = '<h3 class="mt-2">'.s("Les règles de {name}", ['name' => encode($eStructure['name'])]).'</h3>';
		$h .= '<div class="community-share-rules">'.new \editor\EditorUi()->value($eCommunity['rules']).'</div>';

		return $h;

	}

	/**
	 * L'e-mail envoyé quand un réseau se met à demander les données de production de ses fermes.
	 *
	 * ⚠️ C'est une **demande d'autoriser**, pas une notification de changement : le réglage du réseau ne change rien aux
	 * fermes déjà rattachées, et chacune garde sa réponse. Il ne part donc qu'à celles qui ne l'ont pas accordé, les
	 * autres n'ayant rien à faire (`AffiliationLib::getStructuresToAsk()`).
	 *
	 * Sous `$invited`, l'équipe du réseau invite une seule ferme à accorder ce qu'il demande déjà
	 * (`getProductionInvitedMail()`) : la demande n'est pas neuve, seule la première phrase change.
	 */
	public static function getProductionAskedMail(Structure $eStructureCommunity, array $names, bool $invited = FALSE): array {

		$arguments = [
			'community' => encode($eStructureCommunity['name']),
			'names' => encode(implode(', ', $names))
		];

		$content = '<p>'.s("Bonjour,").'</p>';

		$content .= '<p>'.($invited ?
			s("<b>{community}</b> vous invite à partager les données de production de votre ferme <b>{names}</b>.", $arguments) :
			p(
				"<b>{community}</b> demande maintenant l'accès aux données de production de votre ferme <b>{names}</b>.",
				"<b>{community}</b> demande maintenant l'accès aux données de production de vos fermes <b>{names}</b>.",
				count($names),
				$arguments
			)
		).'</p>';

		$content .= '<p>'.s("Avec cet accès, l'équipe {of} verra :", ['of' => StructureUi::getText($eStructureCommunity, 'of')]).'</p>';

		$content .= '<ul>';

			foreach(CommunityUi::getRightLabels()['shareProduction'][2] as $shared) {
				$content .= '<li>'.$shared.'</li>';
			}

		$content .= '</ul>';

		$content .= '<p>'.p(
			"Ces données ne sont partagées que si un administrateur de la ferme accepte.",
			"Les données de production d'une ferme ne sont partagées que si un de ses administrateurs accepte.",
			count($names)
		).'</p>';

		return \main\MailSoftwareUi::format(
			s("{community} vous demande l'accès à vos données de production", ['community' => $eStructureCommunity['name']]),
			$content,
			buttonLabel: s("Voir ce que {the} demande", ['the' => StructureUi::getText($eStructureCommunity, 'the')]),
			buttonUrl: \Lime::getUrl().StructureUi::urlCommunityFarmsMine($eStructureCommunity),
			footer: FALSE
		);

	}

	/**
	 * L'invitation d'un réseau à une ferme qui ne lui partage pas ses données de production : l'e-mail de la demande de
	 * partage, pour cette ferme seule.
	 */
	public static function getProductionInvitedMail(Structure $eStructureCommunity, Structure $eStructureProducer): array {
		return self::getProductionAskedMail($eStructureCommunity, [$eStructureProducer['name']], invited: TRUE);
	}

	/**
	 * Les deux périmètres qu'un jeton peut porter : leur couleur, et leur nom.
	 *
	 * ⚠️ **Le nom ne s'écrit pas ici**, il vient de `CommunityUi::getRightLabels()` comme sur les
	 * quatre tableaux et dans le courriel. C'était une troisième table qui répétait les mêmes deux
	 * noms, et elle a divergé au premier renommage : le 10/09, « Copie du plan » est devenu
	 * « Copie du plan de culture » aux deux endroits et « Plan de culture et plan d'assolement »
	 * n'a été corrigé qu'à un seul, l'autre gardant « Plant ». Cette méthode ne décide donc plus
	 * que de la couleur.
	 *
	 * ⚠️ Publique parce que le courriel les nomme aussi : un message qui appellerait un périmètre
	 * autrement que l'écran ferait douter qu'il s'agit de la même chose.
	 */
	public static function getShareLabels(string $point): array {

		$labels = CommunityUi::getRightLabels($point);

		return [
			'shareProduction' => ['color-production', $labels['shareProduction'][0]],
			'shareProductionExport' => ['color-production', $labels['shareProductionExport'][0]],
		];

	}

	/**
	 * Ce que le groupe partage effectivement, pour l'écrire à l'écran.
	 *
	 * Passe par `hasCommunityShare()` et non par la colonne : le type peut rendre un partage
	 * inhérent sans qu'il soit enregistré.
	 */
	protected static function getShares(Structure $eStructure): array {

		$shares = [];

		foreach(self::getShareLabels(CommunityUi::POINT_COMMUNITY) as $property => $share) {
			if($eStructure->hasCommunityShare($property)) {
				$shares[] = $share;
			}
		}

		return $shares;

	}

	/**
	 * Ce que ce groupe lit de cette ferme, tel qu'elle l'a accepté en le rejoignant.
	 *
	 * Se lit sur la ferme et non sur le groupe : les deux se ressemblent tant que personne n'a
	 * élargi le périmètre du groupe depuis, et divergent ensuite.
	 */
	protected static function getShareBadges(Structure $eStructure, array $shares): string {

		// Un type qui ne permet aucun partage n'a pas de périmètre à montrer : sur les fermes des
		// étudiants d'un groupe de formation, « ce groupe ne lit rien » se répéterait sur
		// chaque carte pour dire ce qui vaut pour toutes. La section le dit une fois.
		if($shares === []) {
			return '';
		}

		$badges = [];

		// ⚠️ « Données de production » nomme le droit, pas ce qu'il ouvre : le jeton mène au plan de
		// culture, et un lien garde le nom de ce qu'il ouvre.
		$names = [
			'shareProduction' => s("Plan de culture"),
		];

		$namesRefused = [
			'shareProduction' => s("Plan de culture non partagé"),
		];

		foreach(self::getShareLabels(CommunityUi::POINT_COMMUNITY) as $property => [$color, $label]) {

			if(in_array($property, $shares) === FALSE) {
				continue;
			}

			$label = $names[$property] ?? $label;

			// ⚠️ Une copie ne se dit pas sur une carte : elle y annoncerait un geste à un endroit où
			// l'on n'en fait aucun.
			if($property === 'shareProductionExport') {
				continue;
			}

			// ⚠️ Demandé et non accordé : le partage se dit quand même. Le sauter faisait disparaître de
			// l'écran un droit que le groupe demande, et la ferme ne pouvait pas savoir qu'elle avait
			// quelque chose à décider. En texte et non en jeton : à côté du bouton d'une autre ferme, le
			// même nom encadré se lisait comme un bouton éteint.
			//
			// Il ne parle qu'à la ferme qui décide. Sur la ferme d'un autre producteur, il ressemble à une
			// porte fermée sans dire pourquoi.
			if(self::isShared($eStructure, $property) === FALSE) {

				if($eStructure['isMine']) {
					$badges[] = '<span class="color-muted">'.$namesRefused[$property].'</span>';
				}

				continue;

			}

			// La production se lit : le partage ouvre l'espace de production de cette ferme en
			// lecture seule (`Structure::canObserveProduction()`), donc le jeton mène là plutôt
			// que d'énoncer un périmètre sans porte. Même bouton que la carte « Mes fermes »,
			// parce qu'il fait la même chose — `Structure.u.php:1804`.
			//
			// ⚠️ Les autres partages restent des jetons : la gestion n'a pas d'espace en lecture
			// seule, et un bouton qui ne mène nulle part est le défaut qu'on corrige ici.
			if($property === 'shareProduction') {
				$badges[] = '<a href="'.StructureUi::urlCultivationSeries($eStructure, season: $eStructure['seasonSeries']).'" class="btn btn-production-light">'.\Asset::icon('leaf').' '.$label.'</a>';
			} else {
				$badges[] = '<span class="badge badge-outline '.$color.'">'.$label.'</span>';
			}

		}

		// Au plus un élément : getShareLabels() n'a que deux partages et la boucle saute shareProductionExport. Il se pose
		// seul, sans conteneur, et un partage de plus en poserait deux côte à côte.
		return implode('', $badges);

	}

	/**
	 * L'écran des membres tel que le voit qui administre : les invitations, la table, les gestes.
	 *
	 * ⚠️ **Une duplication assumée de `MemberUi::getManage()`, et non une méthode partagée.** Ce
	 * qu'un groupe retire à cette table — le bloc des utilisateurs fantômes, réservé aux fermes
	 * par `acceptGhost()`, les colonnes de présence, que `assertProduction()` interdit, les modes
	 * d'affichage du bandeau — en fait une autre table, et la partager forcerait une garde dans
	 * chaque cellule. Ce qu'un groupe y ajoute, ses sous-groupes, n'existe que chez lui.
	 *
	 * ⚠️ Le rangement est celui de l'annuaire, `getMembersOrder()` : c'est la même page vue par
	 * deux lecteurs, et deux ordres différents pour les mêmes personnes se contrediraient dès
	 * qu'un administrateur décrirait une ligne à un membre.
	 */
	public function getMembersManage(Structure $eStructure, \Collection $ccMember, \Collection $cRole, \Collection $cInvite, \Collection $cInviteFinished, \Collection $cSection): string {

		// Sous 768 px, les membres passent avant les invitations en cours (`community.css`) : on vient
		// sur cet onglet d'abord pour une personne, et la liste des invitations ne se replie pas.
		$h = '<div class="community-members-manage">';

		// ⚠️ La colonne des sous-groupes ne se rend que là où il y en a : vide sur toutes les
		// lignes, elle annoncerait un rangement qui n'existe pas dans ce groupe.
		$hasSection = $cSection->notEmpty();

		if($cInvite->notEmpty()) {
			$h .= '<div class="community-members-manage-invites">';
				$h .= '<h3>'.s("Les invitations en cours").'</h3>';
				$h .= new InviteUi()->getManage($cInvite, $hasSection ? static::getText($eStructure, 'section') : NULL);
			$h .= '</div>';
		}

		$h .= '<div class="community-members-manage-members">';

		// Les membres se titrent dès qu'une liste d'invitations partage l'écran avec eux, en cours
		// au-dessus ou terminées en dessous : sans titre, leur table se lirait comme une suite de la
		// liste voisine.
		if($cInvite->notEmpty() or $cInviteFinished->notEmpty()) {
			$h .= '<h3>'.s("Les membres {ofStructure}", ['ofStructure' => StructureUi::getText($eStructure, 'of')]).'</h3>';
		}

		// ⚠️ Même règle pour les fermes, mais la condition est le **type** et non le contenu : un
		// groupe qui héberge des fermes garde la colonne même vide, parce que c'est sa raison
		// d'être et qu'un membre sans ferme est une information. Un groupe qui n'en héberge pas
		// n'a rien à réserver — et c'est ce même drapeau qui décide de charger la donnée, donc la
		// colonne et son contenu ne peuvent pas diverger.
		$hasStructure = $eStructure->acceptGroupStructure();

		// Sous 768 px, le rang ouvre la fiche, qui porte les gestes de la roue, comme l'équipe d'une
		// ferme (`hr\TeammateUi`) : une seule forme de liste de personnes.
		$h .= '<table class="tr-even util-table-stack util-list-cards community-stack-table">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th colspan="2">'.s("Membre").'</th>';
					if($hasStructure) {
						$h .= '<th>'.s("Ferme").'</th>';
					}
					if($hasSection) {
						$h .= '<th>'.static::getText($eStructure, 'section').'</th>';
					}
					$h .= '<th>'.s("Ajouté").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			foreach(static::getMembersOrder($eStructure, $ccMember, $cRole) as [$label, $cMember]) {

				$h .= '<tbody class="tbody-group-head">';
					$h .= '<tr class="tr-title">';
						$h .= '<td colspan="10">'.$label.'</td>';
					$h .= '</tr>';
				$h .= '</tbody>';

				$h .= '<tbody>';

					foreach($cMember as $eMember) {

						$h .= '<tr class="util-table-stack-lead">';

							$h .= '<td class="td-min-content">';
								$h .= \user\UserUi::getVignette($eMember['user'], '2rem');
							$h .= '</td>';

							$h .= '<td class="util-list-subject">';
								$h .= '<a href="/structure/member:show?id='.$eMember['id'].'" class="util-button">'.$eMember['user']->getName().'</a>';
							$h .= '</td>';

							// Au téléphone, une valeur absente ne prend pas de rangée dans la carte : le tiret
							// n'y dit rien que le bureau ne dise déjà par sa colonne.
							if($hasStructure) {

								$cStructureMember = $eMember['cStructure'];

								// Au téléphone, la ferme prend sa rangée, sauf à côté des sections, qui se lisent sur la même.
								$classes = [];

								if($hasSection === FALSE) {
									$classes[] = 'community-stack-full';
								}

								if($cStructureMember->empty()) {
									$classes[] = 'hide-sm-down';
								}

								$h .= '<td class="'.implode(' ', $classes).'">';

									if($cStructureMember->empty()) {

										// Le tiret de la valeur absente, comme la colonne
										// voisine : une cellule vide se lit comme une colonne
										// qui n'a pas chargé, un tiret dit que ce membre n'a
										// rattaché aucune ferme.
										$h .= \util\TextUi::none();

									} else {

										// ⚠️ Une ferme par ligne et non une liste en ligne : un
										// producteur peut en rattacher plusieurs, et des noms
										// séparés par des virgules se lisent comme un seul nom
										// composé.
										foreach($cStructureMember as $eStructureMember) {

											$name = encode($eStructureMember['name']);
											$url = $eStructureMember['url'];

											$h .= '<div>'.($url !== '' ? '<a href="'.encode($url).'" class="community-stack-farm-link">'.$name.'</a>' : $name).'</div>';

										}

									}

								$h .= '</td>';

							}

							if($hasSection) {

								$cSectionMember = $eMember['cSection'];

								$h .= '<td'.($cSectionMember->empty() ? ' class="hide-sm-down"' : '').'>';

									if($cSectionMember->empty()) {

										// Le tiret de la valeur absente, forme du dépôt : une
										// cellule vide se lit comme une colonne qui n'a pas
										// chargé, un tiret dit que la personne n'est rangée
										// nulle part.
										$h .= \util\TextUi::none();

									} else {

										// `badge badge-outline` et non `util-chip` : le jeton porte
										// un chevron en fond, qui annonce un menu. C'est déjà la
										// forme que la table des invitations, juste au-dessus,
										// donne à la même information.
										foreach($cSectionMember as $eSection) {
											$h .= '<span class="badge badge-outline">'.encode($eSection['name']).'</span> ';
										}

									}

								$h .= '</td>';

							}

							// La date d'entrée se lit sur la fiche au téléphone (« Depuis le »).
							$h .= '<td class="hide-sm-down">';
								$h .= '<span class="util-annotation">'.\util\DateUi::numeric($eMember['createdAt'], \util\DateUi::DATE).'</span>';
							$h .= '</td>';

							// Le chevron n'a pas de jumeau au bureau : la roue y porte les gestes dans un menu, et aucun
							// lien n'ouvre le rang entier, que le CSS ne peut pas tirer de la roue. Il précède la roue pour
							// lui laisser `:last-child`, sur lequel `reboot.css` pose le bord du tableau au bureau.
							$h .= '<td class="td-min-content hide-md-up util-table-stack-action">';
								$h .= '<a href="/structure/member:show?id='.$eMember['id'].'" class="util-link-cover">'.\Asset::icon('chevron-right').'</a>';
							$h .= '</td>';

							$h .= '<td class="text-end hide-sm-down">';
								$h .= self::getMembersManageActions($eStructure, $eMember, $cSection);
							$h .= '</td>';

						$h .= '</tr>';

					}

				$h .= '</tbody>';

			}

		$h .= '</table>';

		$h .= '</div>';

		if($cInviteFinished->notEmpty()) {
			$h .= '<h3 class="mt-2">'.s("Les invitations terminées").'</h3>';
			$h .= new InviteUi()->getManage($cInviteFinished, $hasSection ? static::getText($eStructure, 'section') : NULL);
		}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le geste qui change le rôle d'un membre, dans la roue de la liste et sur sa fiche : dans un groupe à
	 * sous-groupes, il range aussi la personne, et c'est la seule entrée vers ses sous-groupes au téléphone, où
	 * le rang ouvre la fiche.
	 */
	public static function getUpdateRoleLabel(Structure $eStructure, bool $hasSections): string {

		return $hasSections
			? s("Rôle et {sections}", ['sections' => mb_strtolower(StructureUi::getText($eStructure, 'section', 2))])
			: s("Changer le rôle");

	}

	/**
	 * Ce qu'une ligne de membre propose dans un groupe.
	 *
	 * ⚠️ Sur sa **propre** ligne, un seul geste et c'est le sien : partir. Le retrait y est refusé
	 * par `MemberLib::delete()` (`Member::deleteItself`), et un menu qui n'aurait alors qu'une
	 * entrée se lirait comme une panne — le lecteur ouvre les autres lignes pour comprendre ce qui
	 * manque. Le départ passe par le panneau `community:breakLeave`, déjà employé par le menu du
	 * bandeau : une rupture a trois choses à dire, ce qui reste, ce qui part, ce qui ne se défait
	 * pas, et le `confirm()` du navigateur les aplatirait en une phrase.
	 */
	public static function getMembersManageActions(Structure $eStructure, Member $eMember, \Collection $cSection): string {

		$disabled = fn(string $label, string $reason) => '<a class="dropdown-item disabled"><div class="util-item-label">'.$label.'</div><div class="util-item-more">'.$reason.'</div></a>';

		$isSelf = $eMember->canSelf();

		// ⚠️ L'entrée garde sa place même refusée : un menu amputé se lit comme une panne. Le
		// retrait fait exception — sur sa propre ligne, il dirait « pas vous » là où « quitter
		// le groupe » existe vraiment.
		$label = self::getUpdateRoleLabel($eStructure, $cSection->notEmpty());

		// ⚠️ Sur sa propre ligne, la raison dit **qui peut le faire à sa place**, et non ce qui
		// débloquerait le geste : personne ne change jamais son propre rôle ici, quel que soit
		// le nombre d'administrateurs — `Member::canUpdateRole()` refuse sur le seul fait que
		// c'est soi. Un second administrateur ne rend donc pas le geste possible, il rend
		// possible que quelqu'un d'autre le fasse. Même formulation que l'écran des fermes,
		// `MemberUi::getManageActions()` : deux exemplaires de cette phrase existent, et ils
		// divergent en silence dès que l'un des deux est réécrit seul.
		if($eMember->canUpdateRole()) {
			$items = '<a href="/structure/member:update?id='.$eMember['id'].'" class="dropdown-item">'.$label.'</a>';
		} else if($isSelf === FALSE) {
			$items = $disabled($label, s("Ce rôle ne peut pas être changé ici"));
		} else if($eStructure['admins'] <= 1) {
			$items = $disabled($label, s("Vous êtes le seul administrateur, invitez-en un autre qui pourra changer votre rôle"));
		} else {
			$items = $disabled($label, s("Un autre administrateur peut le changer"));
		}

		$items .= '<div class="dropdown-divider"></div>';

		if($isSelf) {

			$items .= '<a href="/structure/community:breakLeave?id='.$eStructure['id'].'" class="dropdown-item">'.static::getText($eStructure, 'leave').'</a>';

		} else {

			// Sortir d'un groupe détache des fermes et vide des sous-groupes : le panneau les
			// chiffre avant de faire le geste.
			$items .= '<a href="/structure/community:breakMember?id='.$eStructure['id'].'&member='.$eMember['id'].'" class="dropdown-item">'.s("Retirer {of}", ['of' => static::getText($eStructure, 'of')]).'</a>';

		}

		return \main\DesignUi::getGear($items, $eMember['user']->getName());

	}

	/**
	 * Le cadenas d'un sous-groupe clos.
	 */
	public static function getSectionClosed(): string {

		return '<span class="color-muted">'.\Asset::icon('lock-fill').'</span>';

	}

	/**
	 * L'accueil d'un onglet dont rien n'est encore allumé.
	 *
	 * ⚠️ **Sans bouton** : le geste est juste dessous, une carte par fonctionnalité avec son
	 * interrupteur. Un bouton en tête renverrait à ce qu'on a déjà sous les yeux.
	 *
	 * ⚠️ **Aucun état stocké, la condition est l'état lui-même** : rien d'allumé parmi ce que le
	 * type permet. Il revient donc si l'administrateur éteint tout, et c'est juste — « votre groupe
	 * attend ce qu'il doit faire » redevient vrai. Mémoriser qu'il a déjà été vu demanderait une
	 * colonne et une migration pour ne pas réafficher une phrase exacte.
	 *
	 * ⚠️ Le compte se fait sur ce que le **type** permet, jamais sur la table entière : un groupe
	 * de comptabilité n'a que deux cartes, et mesurer sur les quatre le laisserait accueilli à vie.
	 */
	protected static function getFeaturesWelcome(Structure $eStructure): string {

		foreach(array_keys(self::getFeatureLabels($eStructure)) as $feature) {

			if($eStructure->acceptCommunityFeatureSetting($feature) and $eStructure->conf(Feature::class)[$feature]) {
				return '';
			}

		}

		// ⚠️ Un autre titre que celui du tableau de bord, qui porte le même sujet et le même
		// bouton vers ici : cliquer pour retomber sur le même titre donne l'impression de
		// n'avoir pas bougé. Les deux blocs ne font pas le même travail. Celui du tableau de
		// bord **appelle** vers un ailleurs et a le droit d'être engageant, celui-ci **accueille**
		// quelqu'un qui est arrivé et n'a qu'à dire où l'on est et ce qui manque, la suite
		// étant sous ses yeux.
		return \main\DesignUi::getWelcome(
			s("{This} n'a encore aucune fonctionnalité", ['This' => mb_ucfirst(static::getText($eStructure, 'this'))]),
			'<p>'.s("Activez les fonctionnalités dont {the} a besoin, et désactivez-les quand elles ne servent plus.", ['the' => static::getText($eStructure, 'the')]).'</p>',
			// Pas l'abeille, qui accueille déjà l'entrée d'une ferme : deux accueils du même produit
			// ne partagent pas leur image.
			//
			// ⚠️ Et surtout pas l'oiseau, qui était ici : son corps vaut `#eef0ff` et le fond de
			// `util-welcome` va de `#E1F7E8` à `#E6FBF7` (trois quasi-blancs, dont il ne restait à
			// l'écran que l'œil noir et le bec rouge). La règle « seules l'abeille et l'oiseau
			// tiennent » a été mesurée sur le fond **de marque**, sombre, et elle s'inverse sur un
			// fond clair : là, c'est l'oiseau qui disparaît et les silhouettes à contour `#1D4B53`
			// qui tiennent. Vu dans Chrome par la session AMAP sur ce même composant.
			\Asset::svg('main', 'friends/coccinelle-rouge.svg'),
			class: 'mb-2'
		);

	}

	/**
	 * Les fonctionnalités du groupe, une carte par interrupteur.
	 *
	 * ⚠️ **Une fonctionnalité que le type ne permet pas n'apparaît pas du tout.** Ce n'est pas une
	 * entrée désactivée portant sa raison : cette forme-là vaut pour ce qu'on n'a pas le droit de
	 * faire, pas pour ce qui n'existe pas. Montrer « Relevés de prix » barré à un groupe de
	 * comptabilité reviendrait à lui proposer de changer de nature.
	 *
	 * ⚠️ Les membres, les fermes et le partage des données n'y sont pas : ils sont structurants.
	 * Un groupe existe pour rassembler des fermes, et éteindre les fermes le viderait de son objet.
	 */
	public function getFeatures(Structure $eStructure): string {

		$h = self::getFeaturesWelcome($eStructure);

		$h .= '<div class="util-cards">';

			foreach(self::getFeatureLabels($eStructure) as $feature => [$icon, $title, $text]) {

				if($eStructure->acceptCommunityFeatureSetting($feature) === FALSE) {
					continue;
				}

				$active = $eStructure->conf(Feature::class)[$feature];

				// ⚠️ **Un interrupteur et non deux boutons.** Le réglage est binaire et s'applique
				// aussitôt, sans bouton d'enregistrement : c'est ce que `TextUi::switch()` rend,
				// et c'est déjà la forme du même geste ailleurs dans le produit. Deux libellés
				// qui alternent obligent à lire le bouton pour connaître l'état, quand la
				// position du curseur le dit sans le lire.
				//
				// ⚠️ Éteindre n'efface rien, et la carte le dit au moment où l'on éteint plutôt
				// qu'en légende permanente : un groupe qui referme ses relevés garde ses
				// cotations et les retrouve entières en rallumant.
				$attributes = [
					'data-ajax' => '/structure/community:doUpdateFeature',
					'post-id' => $eStructure['id'],
					'post-feature' => $feature,
					'post-value' => $active ? 0 : 1,
				];

				// L'outil des aides ne garde rien du groupe : l'éteindre ne perd aucune donnée.
				if($active and $feature !== 'hasCommunityAid') {
					$attributes['data-confirm'] = s("Éteindre cette fonctionnalité ? Les données déjà saisies sont conservées et reviendront si vous la rallumez.");
				}

				$switch = \util\TextUi::switch($attributes, $active, textOn: s("Oui"), textOff: s("Non"));

				$h .= '<div class="util-deck">';
					// ⚠️ Jamais `util-icon-muted` : le gris dit « indisponible », or ce qui est éteint
					// reste disponible, et ce qui ne l'est pas ne s'affiche pas du tout.
					$h .= \main\DesignUi::getDeckHead($icon, $active ? 'active' : 'inactive', $title, $text, aside: $switch);
				$h .= '</div>';

				// Un réseau relie Stripe pour encaisser les places de ses formations et rien d'autre
				// (décidé le 2026-11-05) : l'accès à sa connexion suit les formations allumées.
				if(
					$feature === 'hasCommunityLearning' and
					$active and
					$eStructure->isNetwork() and
					$eStructure->canManage() and
					StructureSetting::hasCommercialisationApp()
				) {
					$h .= \main\DesignUi::getDeckEntry(StructureUi::urlPaymentStripe($eStructure), 'stripe', 'commercialisation', s("Paiement en ligne des formations"), s("Le compte Stripe sur lequel les stagiaires paient leur place."));
				}

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'icône, le nom et ce que chaque fonctionnalité ouvre.
	 *
	 * Les libellés vivent ici et non dans la déclaration : `CommunityFeatureLib` dit qui a droit
	 * à quoi et se lit depuis un Lib comme depuis une page, où `s()` n'a pas cours.
	 *
	 * ⚠️ Publique parce que la mise en route les reprend : l'étape des fonctionnalités montre les
	 * mêmes cartes que l'onglet, et deux tables de libellés divergeraient au premier mot changé.
	 */
	public static function getFeatureLabels(Structure $eStructure): array {

		return [
			'hasCommunityVegetable' => ['flower3', s("Maraichage"), s("Comparer les plans de culture des fermes {of}, accéder aux données régionalisées des itinéraires techniques et des variétés.", ['of' => StructureUi::getText($eStructure, 'of')])],
			'hasQuotation' => ['tag', s("Relevés de prix"), s("Tenir des relevés de prix entre les fermes {of} et lire leurs prix moyens.", ['of' => StructureUi::getText($eStructure, 'of')])],
			'hasCommunitySections' => ['diagram-3', StructureUi::getText($eStructure, 'section', 2), StructureUi::getText($eStructure, 'sectionsFeature')],
			'hasCommunitySchools' => ['mortarboard', s("Fermes école"), s("Donner accès aux copies anonymisées de fermes réelles, pour apprendre sur des données vraies.")],
			'hasCommunityLearning' => ['book', s("Formations"), $eStructure->isNetwork() ?
				s("Écrire des formations, programmer leurs dates et recevoir les inscriptions.") :
				s("Écrire des formations et les ouvrir aux promotions du groupe.")],
			'hasCommunityAid' => ['piggy-bank', s("Aides agricoles"), s("Trouver les subventions, prêts et exonérations des départements {of}.", ['of' => StructureUi::getText($eStructure, 'of')])],
			'hasCommunityTrial' => ['ui-checks-grid', s("Essais variétaux"), s("Faire noter des variétés par les fermes {of} sur une saison et comparer leurs résultats.", ['of' => StructureUi::getText($eStructure, 'of')])],
		];

	}

	/**
	 * Ce que le groupe demande, droit par droit et public par public.
	 *
	 * ⚠️ **Une ligne imposée se rend en lecture, avec sa raison.** Un groupe de formation partage
	 * la production parce qu'il est un groupe de formation : la case n'existe pas, mais la taire
	 * ferait croire qu'il ne partage rien. C'est le régime `IMPOSED`, et c'est ce qui a fait sortir
	 * la déclaration de `CommunityFeatureLib`.
	 *
	 * ⚠️ **Le nombre de colonnes vient de l'appelant.** Le paramétrage est à deux comme tous ses
	 * formulaires ; le parcours est à une, comme ses autres étapes. À deux dans un panneau de
	 * 38 rem, le libellé prenait la colonne de gauche et il ne restait qu'une quinzaine de rem à
	 * un tableau qui réclame `1fr + 2 × 11rem` : chaque mot d'un nom de droit tombait sur sa
	 * propre ligne.
	 *
	 * `$rights` borne le tableau aux droits que la mise en route pose (`CommunityStartUi`) ; le
	 * paramétrage n'en passe pas et montre tous les droits à public du groupe.
	 *
	 * ⚠️ `$title` à FAUX quand l'appelant a déjà titré le tableau : l'étape du partage pose sa
	 * question en `h2` et dit dans son aide que la ferme reste libre de refuser, et le titre d'ici
	 * le redisait juste dessous. Le paramétrage n'a pas d'autre titre et garde celui-ci.
	 */
	public function getShareForm(Structure $eStructure, Community $eCommunity, int $columns = 2, ?string $skip = NULL, ?array $rights = NULL, bool $title = TRUE): string {

		$rights ??= $eStructure->getCommunityAudienceRights();

		$optional = array_values(array_filter(
			$rights,
			fn(string $right) => $eStructure->imposesCommunityRight($right) === FALSE
		));

		if($rights === []) {
			return '';
		}

		// La ligne d'un périmètre se dimensionne par cette feuille, et l'écran du paramétrage ne
		// la chargeait pas : elle n'était posée que par l'assistant de partage.
		\Asset::css('structure', 'share.css');

		// ⚠️ **Plus de `<form>` ici.** Chaque interrupteur porte sa propre action et poste seul :
		// une balise de formulaire sans champ ni bouton n'aurait plus rien à soumettre, et son
		// `data-ajax-form` désignerait une route que plus personne n'appelle.
		$intro = '';

		// ⚠️ Le titre est le libellé du groupe de champs et non un `h3` au-dessus : ce tableau
		// n'ayant pas de libellé à gauche, `form-columns` laisserait sa colonne vide et le
		// titre s'alignerait seul à 320 px de ce qu'il nomme.
		if(
			$title and
			$optional === []
		) {
			$intro .= '<h4>'.s("Les données partagées dans {the}", ['the' => StructureUi::getText($eStructure, 'the')]).'</h4>';
		}

		$table = self::getShareTable($eStructure, $rights, $title);

		// Les droits forment un seul bloc, comme les autres onglets du paramétrage, et chacun dit
		// lui-même ce qui se règle : une présentation au-dessus répétait ses titres. `util-flat`
		// retire leur cadre aux cartes des droits, qui feraient sinon une boîte dans la boîte. Le
		// parcours titre l'étape lui-même et garde ses cartes sur le fond du panneau.
		if($title) {
			$h = '<div class="util-block">'.$intro.'<div class="util-flat'.($intro !== '' ? ' mt-1' : '').'">'.$table.'</div></div>';
		} else {
			$h = $table;
		}

		// ⚠️ **Plus de bouton.** Chaque interrupteur écrit son réglage à l'instant où on le
		// bascule : un « Enregistrer » n'aurait plus rien à enregistrer, et un bouton qui
		// n'écrit rien ment sur ce qu'il fait. Le parcours pose alors son propre pied, dont le
		// « Continuer » ne fait qu'avancer — la forme de l'étape des fonctionnalités.
		$h .= $skip ?? '';

		return $h;

	}

	/**
	 * Ce que le groupe demande, droit par droit et public par public.
	 *
	 * ⚠️ Un mot et non une case verrouillée sur un droit imposé : une case cochée qu'on ne peut pas
	 * décocher invite à cliquer, et le refus qui suit ne s'explique pas.
	 *
	 * ⚠️ Une valeur vide postée d'office, sinon on ne peut pas tout décocher : un groupe de cases
	 * toutes décochées ne poste rien, et `build()` lit « champ non posté » là où l'administrateur a
	 * voulu dire « plus rien ».
	 *
	 * `$title` à FAUX quand l'appelant dit déjà que la ferme garde la décision (`getShareForm()`) : la carte ne le
	 * redit pas.
	 */
	protected static function getShareTable(Structure $eStructure, array $rights, bool $title): string {

		// ⚠️ **Tous les publics que le type donne au droit, et non ceux que le groupe demande déjà** : c'est ici qu'il
		// décide lesquels demander. Côté ferme, la liste s'arrête à ce qui est demandé — une ferme
		// n'a rien à accorder à un public dont le groupe n'a pas voulu.
		$audiences = fn(string $right) => $eStructure->getCommunityRightAudiences($right);

		// ⚠️ **Un interrupteur qui s'applique tout de suite, et non une case à enregistrer.** Chaque
		// public est un réglage indépendant : demander l'accès au plan de culture n'a rien à voir
		// avec l'accès à sa copie, et un bouton unique en bas faisait dépendre quatre décisions du
		// même geste. C'est déjà la forme des fonctionnalités du groupe, et `util\TextUi::switch()`
		// est ce que le dépôt appelle « un réglage binaire appliqué tout de suite ».
		//
		// ⚠️ L'analyseur HTML abaisse les noms d'attributs : la route reçoit `right`, `audience` et
		// `value`, jamais un nom de colonne en camel-case, qui ne serait pas posté du tout.
		$switch = function(string $right, int $audience, ?string $textOn = NULL, ?string $textOff = NULL) use ($eStructure) {

			$on = in_array($audience, $eStructure->askedCommunityAudiences($right), TRUE);

			$attributes = [
				'data-ajax' => '/structure/community:doUpdateShare',
				'post-id' => $eStructure['id'],
				'post-right' => $right,
				'post-audience' => $audience,
				'post-value' => $on ? 0 : 1,
			];

			// Allumer la demande prévient les fermes qui ne partagent pas encore : leur nombre se confirme, et part
			// avec l'envoi, qui refuse d'en prévenir davantage (`AffiliationLib::askProduction()`).
			if(
				$right === 'shareProduction' and
				$on === FALSE
			) {

				$attributes['post-structures'] = $eStructure['structuresToAsk'];

				if($eStructure['structuresToAsk'] > 0) {
					$attributes['data-confirm'] = p(
						"Demander l'accès aux données de production ? {value} ferme sera prévenue par e-mail.",
						"Demander l'accès aux données de production ? {value} fermes seront prévenues par e-mail.",
						$eStructure['structuresToAsk']
					);
				}

			}

			return \util\TextUi::switch($attributes, on: $on, textOn: $textOn, textOff: $textOff);

		};

		$control = fn(string $right, int $audience, string $label) => '<div class="community-rights-choice">'.$switch($right, $audience).'<span>'.$label.'</span></div>';

		// ⚠️ **Un seul public pour chaque droit, et l'interrupteur passe à droite du titre**, comme
		// une ligne de réglage des fonctionnalités (`FeatureUi::getDeck()`) : nommer le public sous
		// chaque carte ne distinguerait rien, et la bande détachée se lisait comme une pièce
		// rapportée. Un groupe qui offre deux publics sur un droit garde la bande partout, pour que
		// les cartes d'un même écran restent de la même forme. Un droit imposé n'a pas de geste et
		// n'entre pas dans le compte : les publics qu'il couvre ne se choisissent pas.
		$single = array_all(
			array_filter($rights, fn(string $right) => $eStructure->imposesCommunityRight($right) === FALSE),
			fn(string $right) => count($audiences($right)) === 1
		);

		$aside = $single
			? fn(string $right) => $switch($right, $audiences($right)[0], textOn: s("Oui"), textOff: s("Non"))
			: NULL;

		// Le partage de la production se règle par un interrupteur : son titre nomme le geste, et la
		// phrase dessous dit que la ferme garde la décision. Un droit imposé n'a pas de geste à nommer.
		$heads = [];

		if(
			in_array('shareProduction', $rights, TRUE) and
			$eStructure->imposesCommunityRight('shareProduction') === FALSE
		) {
			$heads['shareProduction'] = [s("Activer le partage de données de production"), $title ? s("Chaque ferme accepte ou refuse.") : ''];
		}

		return self::getRightsList($eStructure, $rights, CommunityUi::POINT_COMMUNITY, $audiences, $control, [], $aside, $heads);

	}

	/**
	 * Les règles que le groupe écrit et dont il répond.
	 *
	 * ⚠️ Un second bloc et non un champ de plus dans le premier : les deux forment un engagement,
	 * mais l'un est un périmètre technique et l'autre une promesse. Deux formulaires indépendants,
	 * qui postent sur deux routes, donc deux blocs et deux boutons — mis bout à bout, l'onglet se
	 * lirait comme un seul formulaire avec un « Enregistrer » tombé au milieu.
	 */
	public function getRulesForm(Structure $eStructure, Community $eCommunity): string {

		$form = new \util\FormUi();

		$h = $form->openAjax('/structure/community:doUpdateRules');

			$h .= $form->hidden('id', $eStructure['id']);

			$h .= $form->dynamicGroup($eCommunity, 'rules');

			$h .= $form->group(content: $form->submit(s("Enregistrer")));

		$h .= $form->close();

		return $h;

	}

	/**
	 * Ce que porte l'accueil d'un groupe qui n'a rien à montrer.
	 *
	 * L'invitation vient en premier : c'est le seul geste qui fasse venir des fermes qu'on n'a
	 * pas soi-même. Le partage vient ensuite, pour celui qui en a une — et seulement là où le
	 * groupe accepte d'en héberger.
	 */
	public function getEmptyActions(Structure $eStructure, bool $canManage, bool $hasShareable): string {

		$boutons = [];

		// Partager passe devant quand c'est possible : le geste est immédiat et son effet visible,
		// là où une invitation attend une réponse. L'invitation reste le seul recours pour faire
		// venir les fermes qu'on n'a pas.
		if($hasShareable) {
			$boutons[] = '<a href="'.StructureUi::urlCommunityFarmsMine($eStructure).'" class="btn btn-primary">'.s("Partager une ferme").'</a>';
		}

		if($canManage) {
			$boutons[] = '<a href="/structure/invite:createMember?structure='.$eStructure['id'].'" class="btn '.($hasShareable ? 'btn-outline-primary' : 'btn-primary').'">'.\Asset::icon('person-plus-fill').' '.s("Inviter des membres").'</a>';
		}

		return ($boutons === []) ? '' : '<div class="util-buttons">'.implode('', $boutons).'</div>';

	}

	/**
	 * L'appel à l'action du groupe, un geste par état.
	 *
	 * ⚠️ Aucune condition de produit ici : l'état arrive calculé par `StructureCommunityLib` ou
	 * par le Lib du type, et cette méthode ne fait que le traduire. C'est ce qui permet à un
	 * groupe qui enchaîne autrement de ne rien réécrire de ce rendu.
	 *
	 * `$poster` rend l'affiche qui ouvre une page, l'accueil ou une page sans autre contenu ; sans elle, le bloc court
	 * laisse en haut de l'écran la liste qu'il précède (décidé le 2026-12-27).
	 */
	public function getOnboarding(Structure $eStructure, array $onboarding, bool $poster): string {

		return match($onboarding['state']) {

			StructureCommunityLib::SECTION => $this->getOnboardingAction(
				$poster,
				'tableau-formation',
				'diagram-3',
				static::getText($eStructure, 'sectionStartTitle'),
				static::getText($eStructure, 'sectionStartText'),
				'<a href="'.StructureUi::urlCommunitySections($eStructure).'" class="btn btn-primary">'.static::getText($eStructure, 'sectionStartButton').'</a>'
			),

			StructureCommunityLib::INVITE => $this->getOnboardingAction(
				$poster,
				'enveloppe',
				'person-plus',
				static::getText($eStructure, 'membersInvite'),
				static::getText($eStructure, 'membersInviteText'),
				$this->getOnboardingInvite($eStructure, $onboarding)
			),

			StructureCommunityLib::SECTION_CREATED => $this->getOnboardingCreated($eStructure, $onboarding),

			StructureCommunityLib::SHARE => $this->getOnboardingAction(
				$poster,
				'personnes',
				'share',
				s("Partagez votre ferme avec {value}", static::getText($eStructure, 'the')),
				$this->getOnboardingShareText($eStructure),
				'<a href="'.StructureUi::urlCommunityFarmsMine($eStructure).'" class="btn btn-primary">'.s("Partager ma ferme").'</a> <a href="'.$this->getOnboardingFarmUrl($eStructure).'" class="btn btn-outline-primary">'.s("Créer une ferme").'</a>'
			),

			StructureCommunityLib::FARM => $this->getOnboardingAction(
				$poster,
				'ferme-ateliers',
				'house-add',
				s("Créez votre ferme"),
				$this->getOnboardingFarmText($eStructure),
				'<a href="'.$this->getOnboardingFarmUrl($eStructure).'" class="btn btn-primary">'.s("Créer ma ferme").'</a>'
			),

			default => ''

		};

	}

	private function getOnboardingAction(bool $poster, string $friend, string $icon, string $title, string $text, string $buttons): string {

		if($poster) {
			return \main\DesignUi::getStartPoster(
				title: $title,
				content: '<p>'.$text.'</p>',
				buttons: $buttons,
				friend: $friend
			);
		}

		$h = '<div class="util-block-info">';
			$h .= \Asset::icon($icon, ['class' => 'util-block-icon']);
			$h .= '<div class="util-block-info-text">';
				$h .= '<div class="util-block-info-title">'.$title.'</div>';
				$h .= '<div class="util-block-info-help">'.$text.'</div>';
			$h .= '</div>';
			$h .= '<div class="util-block-info-actions">'.$buttons.'</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le bandeau d'arrivée : ce qui vient d'être créé, la suite, une croix.
	 *
	 * Il ne revient pas — non parce qu'on le mémorise, mais parce que le premier membre invité
	 * éteint l'état qui le fait paraître. Sa croix rend le raccourci qu'il cachait sur l'accueil d'un réseau
	 * (`\learning\NetworkHomeUi::getShortcuts()`).
	 */
	protected function getOnboardingCreated(Structure $eStructure, array $onboarding): string {

		$h = '<div class="util-block-info">';
			$h .= \Asset::icon('check-lg', ['class' => 'util-block-icon']);
			$h .= '<div class="util-block-info-text">';
				$h .= '<div class="util-block-info-title">'.static::getText($eStructure, 'sectionCreated', '<b>'.encode($onboarding['eSection']['name']).'</b>').'</div>';
				$h .= '<div class="util-block-info-help">'.static::getText($eStructure, 'membersInviteText').'</div>';
			$h .= '</div>';
			$h .= '<div class="util-block-info-actions">';
				$h .= $this->getOnboardingInvite($eStructure, $onboarding);
				$h .= '<a href="'.StructureUi::urlCommunitySections($eStructure).'" class="btn btn-outline-primary">'.static::getText($eStructure, 'sectionOther').'</a>';
				$h .= '<a onclick="this.closest(\'.util-block-info\').remove(); document.ref(\'onboarding-invite\', node => node.removeHide())" class="util-block-info-close">'.\Asset::icon('x-lg').'</a>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le rôle et le sous-groupe voyagent jusqu'au formulaire, qui les pose : le bandeau nomme la
	 * promotion qu'on vient de créer, et c'est celle-là qu'on veut peupler.
	 */
	protected function getOnboardingInvite(Structure $eStructure, array $onboarding): string {

		$role = $onboarding['eRole']->notEmpty() ? '&memberRole='.$onboarding['eRole']['id'] : '';

		return '<a href="/structure/invite:createMember?structure='.$eStructure['id'].$role.$onboarding['eSection']->getInviteArgument().'" class="btn btn-primary">'.static::getText($eStructure, 'membersInvite').'</a>';

	}

	protected function getOnboardingFarmText(Structure $eStructure): string {
		return s("Vous y saisirez vos cultures, vos ventes et vos observations, et pourrez la partager avec {value} quand vous le voudrez.", static::getText($eStructure, 'the'));
	}

	protected function getOnboardingFarmUrl(Structure $eStructure): string {
		return '/demarrer/ferme';
	}

	/**
	 * ⚠️ Le texte suit la portée du lecteur : borné, ce ne sont pas « les autres membres » qui
	 * verront sa ferme mais son sous-groupe et les non bornés. Promettre plus large que la réalité
	 * est le mauvais sens de l'erreur sur un écran de consentement.
	 */
	protected function getOnboardingShareText(Structure $eStructure): string {

		if(self::getAskedRights($eStructure) === []) {
			return s("Pour l'instant, {value} ne demande pas l'accès à votre plan de culture.", static::getText($eStructure, 'the'));
		}

		if(self::readsProductionStaffOnly($eStructure)) {
			return s("L'équipe {of} demande l'accès à vos données de production. Vous choisissez de l'accorder ou non, et vous pouvez changer d'avis à tout moment.", ['of' => static::getText($eStructure, 'of')]);
		}

		return (SectionLib::getScope($eStructure) === NULL)
			? s("Les autres membres verront vos données de production. Vous choisissez ce que vous ouvrez, et vous pouvez le refermer à tout moment.")
			: static::getText($eStructure, 'sectionShareText');

	}

	/**
	 * Le tableau de bord d'un groupe : ce que chaque fonctionnalité a d'ouvert. Ses deux comptes
	 * sont dans sa bande (`getDashboardFigures()`).
	 *
	 * ⚠️ **Plus de bloc d'accueil des fonctionnalités ici.** Il disait « Votre groupe est prêt, il
	 * attend ce qu'il doit faire » et renvoyait les choisir : c'était juste tant que rien ne posait
	 * la question, et le parcours la pose désormais à son étape 2. Un rappel qui double une étape
	 * la répète avec d'autres mots, sur un écran qui n'est pas celui du réglage ; le bandeau
	 * d'arrivée propose déjà les fonctionnalités restées éteintes, à l'endroit d'où l'on agit.
	 *
	 * C'est le troisième de la même famille retiré le 12/09/2026, après l'alerte du partage et les
	 * boutons « Allumer » du bandeau. Le contrôle à faire en livrant une étape de parcours : **ce
	 * qu'elle rend caduc ailleurs.**
	 */
	public function getDashboard(array $tiles): string {

		// Une tuile par onglet, dans l'ordre du menu, rendue par le package de son onglet. Une tuile
		// vide n'est pas écrite : l'écran reste alors les deux chiffres de sa bande
		// (`getDashboardFigures()`).
		$tiles = array_filter($tiles, fn(string $tile) => $tile !== '');

		if($tiles === []) {
			return '';
		}

		return \main\DesignUi::getTiles(implode('', $tiles), ['3']);

	}

	/**
	 * Une tuile du tableau de bord, titrée derrière la pastille de l'onglet qu'elle résume, celle du
	 * menu (`StructureUi::getCommunityTabIcon()`) : elle dit d'où vient la tuile sans autre mot.
	 */
	public static function getDashboardTile(string $tab, string $title, string $content, bool $wide = FALSE): string {

		$h = '<div class="util-tile'.($wide ? ' util-tile-wide' : '').'">';
			$h .= '<h3 class="util-tile-title"><span class="util-icon util-icon-sm util-icon-round util-icon-muted">'.\Asset::icon(StructureUi::getCommunityTabIcon($tab)).'</span>'.$title.'</h3>';
			$h .= $content;
		$h .= '</div>';

		return $h;

	}

	public static function getDashboardFigure(int $value, string $label): string {

		$h = '<div class="util-tile-figure">';
			$h .= '<div class="util-figure-value">'.$value.'</div>';
			$h .= '<div class="util-figure-label">'.$label.'</div>';
		$h .= '</div>';

		return $h;

	}

	public static function getDashboardMore(string $url, string $label): string {
		return '<div class="util-mores"><a href="'.$url.'" class="util-more">'.$label.'</a></div>';
	}

	/**
	 * Les invitations de membres envoyées à une adresse qui attendent leur réponse
	 * (`InviteLib::getWaitingAddressedByStructure()`), que seul celui qui administre le groupe lit
	 * (`/groupe/{id}/membres`).
	 */
	public function getDashboardInvites(Structure $eStructure, \Collection $cInvite, int $invites): string {

		if($cInvite->empty()) {
			return '';
		}

		$h = self::getDashboardFigure($invites, p("invitation sans réponse", "invitations sans réponse", $invites));

		$rows = '';

		foreach($cInvite as $eInvite) {

			$cells = '<div>';
				// Le panneau de l'invitation porte les gestes de sa roue dans l'onglet Membres.
				$cells .= '<a href="/structure/invite:show?id='.$eInvite['id'].'"><b>'.encode($eInvite['email']).'</b></a>';
				$cells .= '<div class="util-annotation">'.s("Invitation envoyée le {value}", \util\DateUi::numeric($eInvite['createdAt'], \util\DateUi::DAY_MONTH)).'</div>';
			$cells .= '</div>';

			$rows .= \main\DesignUi::getRow('div', $cells);

		}

		$h .= \main\DesignUi::getRows($rows);

		$h .= self::getDashboardMore(StructureUi::urlCommunityMembers($eStructure), s("Tous les membres"));

		return self::getDashboardTile('members', s("Membres"), $h);

	}

	/**
	 * Les deux comptes du tableau de bord, que sa bande porte à droite du titre.
	 *
	 * Ils résument les deux écrans voisins et se lisent avec les mêmes lectures qu'eux : un
	 * chiffre calculé autrement finirait par diverger de la liste qu'il annonce.
	 */
	public function getDashboardFigures(Structure $eStructure, int $members, int $farms): string {

		// Chaque chiffre mène à la liste qu'il compte : il la résume, il ne la remplace pas, et
		// le tableau de bord n'a rien d'autre à offrir que ces deux chemins.
		return \main\DesignUi::getFiguresLine([
			\main\DesignUi::getFiguresLineItem((string)$members, p("membre", "membres", $members), StructureUi::urlCommunityMembers($eStructure)),
			\main\DesignUi::getFiguresLineItem((string)$farms, p("ferme", "fermes", $farms), StructureUi::urlCommunityFarms($eStructure))
		], layout: 'card');

	}

	/** L'accueil d'un groupe qui n'héberge pas de fermes et n'a pas encore de relevés. */
	public function getEmptyStart(Structure $eStructure, bool $canManage, bool $onboarding = FALSE): string {

		// Même raison que les états vides de la grille : l'appel à l'action du groupe porte déjà le
		// geste. Sans droit d'administration ce bloc n'a pas de bouton à répéter, et son texte est
		// alors la seule chose que l'écran dise.
		if($onboarding and $canManage) {
			return '';
		}

		// L'écran est celui des fermes, l'absence à nommer est celle des fermes. « Pas encore de
		// membres » se lisait comme « personne » à trois centimètres d'un rail qui en affiche un.
		return self::getEmpty(
			s("{This} n'a pas encore de fermes", ['This' => mb_ucfirst(static::getText($eStructure, 'this'))]),
			$canManage ?
				s("Invitez des membres, ils pourront partager leur ferme avec {the}.", ['the' => static::getText($eStructure, 'the')]) :
				s("Aucun membre n'a encore partagé de ferme avec {this}.", ['this' => static::getText($eStructure, 'this')]),
			$this->getEmptyActions($eStructure, $canManage, FALSE)
		);

	}

	protected static function getEmpty(string $title, string $text, string $actions = ''): string {

		$h = '<div class="util-block util-block-empty mb-3">';
			$h .= '<h3>'.$title.'</h3>';
			$h .= '<p>'.$text.'</p>';
			$h .= $actions;
		$h .= '</div>';

		return $h;

	}

	public function getCreateTitle(Structure $eStructure): string {

		return static::getText($eStructure, 'create');

	}

	public static function getWelcomeMascot(): string {
		return 'poule';
	}

	/**
	 * Les mots d'un groupe.
	 *
	 * Chaque type les définit dans sa propre sous-classe, `StructureEducationUi`,
	 * `StructureNetworkUi` et `StructureAccountingUi`, et `StructureUi::getClass()` choisit
	 * laquelle répond. Cette classe porte ceux d'un groupe dont le type n'est pas lu, « le
	 * groupe », mot que le produit emploie depuis toujours : l'intertitre du sélecteur, qui
	 * range sous « Mes groupes » des groupes de plusieurs types (`SelectorUi::getGroups()`).
	 *
	 * ⚠️ Le type ne se teste donc **nulle part** : il se résout une fois, à l'instanciation. Un
	 * type de plus est une classe de plus et pas une branche de plus.
	 *
	 * Les noms s'accordent sur le describer de `communityType` (`Structure.u.php`) plutôt que
	 * d'inventer un autre vocabulaire : « Groupe de formation », « Réseau d'accompagnement »,
	 * « Structure comptable ».
	 *
	 * Chaque forme est un littéral, jamais une concaténation : `s()` extrait les chaînes du code,
	 * un mot assemblé à l'exécution n'est jamais traduit.
	 *
	 * ⚠️ `sectionInvite` porte la phrase entière et non le seul substantif : l'article s'accorde
	 * au genre du mot du type (une promotion, un groupe, une antenne), et aucun accord ne se
	 * calcule à l'exécution.
	 *
	 * ⚠️ `farms` nomme les fermes des membres, `farmsTitle` l'ensemble que le groupe héberge, et ce
	 * ne sont pas le même mot : le groupe héberge aussi les fermes projet, qui ne sont à aucun
	 * membre.
	 */
	public static function getText(Structure $eStructure, string $text, mixed $value = 1): string {

		return match($text) {
			'of' => s("du groupe"),
			'one' => s("un groupe"),
			'the' => s("le groupe"),
			'this' => s("ce groupe"),
			'your' => s("votre groupe"),
			'propertyLogo' => s("Image du groupe"),
			'propertyBanner' => s("Bandeau du groupe"),
			'propertyName' => s("Nom du groupe"),
			'propertyIsLegal' => throw new \UnsupportedException(),
			'propertyLegalEmail' => s("Adresse e-mail du groupe"),
			'propertyPresentation' => s("Présentation du groupe"),
			'farms' => s("Fermes des membres"),
			'farmsTitle' => s("Les fermes du groupe"),
			'section' => p("Sous-groupe", "Sous-groupes", $value),
			'sectionsTitle' => s("Les sous-groupes"),
			'sectionsFeature' => s("Ranger les membres de votre groupe en sous-groupes."),
			'sectionClosed' => p("{value} sous-groupe clos", "{value} sous-groupes clos", $value),
			// Sans type, l'encadrement ne se nomme que par ce que tout groupe a : ses
			// administrateurs.
			'staffTitle' => p("Administrateur", "Administrateurs", $value),
			// Les deux publics d'un droit de partage. Nommés par ce qu'ils sont dans le groupe et
			// jamais par le rôle qui les définit : personne ne se sait « non-staff ».
			'audienceStaff' => s("l'équipe du groupe"),
			'audienceMember' => s("les autres producteurs"),
			// ⚠️ Le geste en entier, préposition comprise, et non « Permettre l'accès à » suivi du
			// nom du public : « à » devant l'équipe, « aux » devant les producteurs. Assembler les
			// deux moitiés rendrait « à les producteurs » au premier type où l'article change.
			'audienceStaffAllow' => s("Permettre l'accès à l'équipe du groupe"),
			'audienceMemberAllow' => s("Permettre l'accès aux producteurs du groupe"),
			// ⚠️ Le même geste dit par celui qui l'accorde, et non par celui qui le demande : sur
			// l'écran de la ferme, « Permettre l'accès » ferait dire au groupe qu'il s'autorise
			// lui-même. Deux jeux et non un, parce que demander et accorder sont deux actes.
			'audienceStaffGrant' => s("J'autorise l'accès à l'équipe du groupe"),
			'audienceMemberGrant' => s("J'autorise l'accès aux producteurs du groupe"),
			// ⚠️ Deux titres et non un : chacun a son tableau de bord, et celui qui le lit doit
			// voir de qui il parle. Le partage se fait sur `Role::isStaff()` et non sur la portée
			// — c'est déjà le critère de `getMembersOrder()` et de `filterMembers()`, et
			// `advisor` comme `member` portent tous deux `sections = ALL`.
			'dashboardStaff' => s("Tableau de bord des administrateurs"),
			'dashboardMember' => s("Tableau de bord des producteurs"),
			'sectionAll' => s("Tout le groupe"),
			'sectionManage' => s("Gérer les sous-groupes"),
			'sectionNew' => s("Nom du sous-groupe"),
			'sectionCreate' => s("Nouveau sous-groupe"),
			'sectionThe' => s("le sous-groupe"),
			'sectionThis' => s("ce sous-groupe"),
			'sectionOf' => s("du sous-groupe"),
			'sectionInvite' => s("Sous-groupe de la personne invitée"),
			'sectionStaff' => s("Les personnes de ce rôle encadrent tout le groupe. Ne choisissez pas de sous-groupe."),
			'inviteAdminEmail' => s("Pour inviter un administrateur, indiquez son adresse e-mail, le lien ne vaudra que pour elle."),
			'inviteAdminEmailRequired' => s("Indiquez l'adresse e-mail du nouvel administrateur."),
			'inviteAdmin' => '<p>'.s("Un administrateur administre le groupe comme vous : il invite et retire des membres, change leur rôle, gère les sous-groupes, retire des fermes du groupe, modifie son profil et son paramétrage, et peut supprimer le groupe. Il peut aussi vous retirer l'administration ou vous retirer du groupe, et il faudra une nouvelle invitation pour y revenir.").'</p>'.'<p>'.s("Il n'a en revanche aucun droit sur les fermes. Il voit seulement ce que chaque ferme partage avec le groupe, et seul un administrateur de la ferme décide de ce qu'elle partage.").'</p>'.'<p><b>'.s("N'invitez comme administrateurs que les personnes qui animent réellement le groupe.").'</b></p>',
			'sectionStartTitle' => s("Créez votre premier sous-groupe"),
			'sectionEmpty' => s("Vous n'avez pas encore créé de sous-groupe."),
			'sectionStartText' => s("Un sous-groupe rassemble des membres du groupe. Un membre dont le rôle est limité à son sous-groupe ne voit que son sous-groupe."),
			'sectionStartButton' => s("Créer un sous-groupe"),
			'sectionCreated' => s("{value} créé", $value),
			'sectionOther' => s("Créer un autre sous-groupe"),
			'membersInvite' => s("Inviter des membres"),
			'membersInviteAll' => s("Inviter des membres"),
			'membersInviteText' => s("Invitez vos collègues à rejoindre votre groupe."),
			'sectionDeleteWarning' => p("{value} personne ne sera plus rangée dans aucun sous-groupe.", "{value} personnes ne seront plus rangées dans aucun sous-groupe.", $value),
			'create' => s("Créer un groupe"),
			'createButton' => s("Créer le groupe"),
			'created' => s("Votre groupe est créé."),
			'ready' => s("Votre groupe est prêt"),
			'delete' => s("Supprimer le groupe"),
			'leave' => s("Quitter le groupe"),
			'leaveLastAdmin' => s("Vous êtes le dernier administrateur de ce groupe. Nommez-en un autre avant de partir, sans quoi personne ne pourrait plus l'administrer."),
			'leaveFarms' => p("Vous ne verrez plus <b>la structure</b> partagée par le groupe.", "Vous ne verrez plus <b>les {value} structures</b> partagées par le groupe.", $value),
			'leaveMine' => p("<b>{value} de vos structures</b> quittera également le groupe.", "<b>{value} de vos structures</b> quitteront également le groupe.", $value),
			'leaveAccess' => s("Vous perdrez l'accès au groupe."),
			'profile' => s("Profil du groupe"),
			'rules' => s("Règles du groupe")
		};

	}

}
?>
