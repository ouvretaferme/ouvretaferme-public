<?php
namespace structure;

class MenuUi {

	private static array $moneyStepDoneByStructure = [];

	public function __construct() {
		\Asset::js('structure', 'structure.js');
	}

	/**
	 * Les onglets de la structure, et sur téléphone le panneau qui s'ouvre en feuille. Le gabarit passe
	 * toujours `$titles`, les univers de la barre du bas, avec les boutons « Saisir » du panneau, que la
	 * feuille de style ne montre que sur téléphone. Sans eux, le menu rend tous ses groupes sans les
	 * nommer, ce que lit un test qui n'éprouve que les entrées.
	 *
	 * `$home` est le contenu du groupe Bureau, que le gabarit fait rendre par le package de l'accueil
	 * (`dashboard\PilotageUi`) quand l'accueil est le point d'arrivée de la structure.
	 */
	public function getMainTabs(Structure $eStructure, ?string $nav, ?string $subNav, ?array $titles = NULL, array $creates = [], ?string $home = NULL): string {

		$h = '';

		// ⚠️ Le voile sort du `<nav>` et non dedans : `util-sheet-scrim` est en `position: absolute`,
		// donc son bloc conteneur est l'entête, le seul ancêtre positionné, et c'est l'entête qui porte
		// la feuille entière.
		$h .= '<div onclick="Structure.closePanel();" class="structure-panel-scrim util-sheet-scrim"></div>';

		$h .= '<nav id="structure-nav" class="structure-panel util-scroll-fade-column">';

			$h .= '<div id="structure-breadcrumbs">'.$this->getBreadcrumbs($eStructure, $nav, $subNav).'</div>';

			$h .= $this->getTabSections($eStructure, $nav, $subNav, $titles, $creates, $home);

		$h .= '</nav>';

		return $h;

	}

	/**
	 * Les groupes d'onglets, un par univers : le jeton `structure-section-<x>` du `<body>` choisit celui
	 * qui s'affiche, et `Structure.changeSection()` le bascule sans rien redemander au serveur. Les
	 * retirer côté serveur coûterait un aller-retour à chaque geste sur un univers.
	 *
	 * `$titles` nomme les univers de la barre du téléphone : `NULL` n'en nomme aucun et rend les cinq
	 * groupes, et une liste **vide** est un membre sans aucun univers, qui n'en rend aucun.
	 */
	protected function getTabSections(Structure $eStructure, ?string $nav, ?string $subNav, ?array $titles = NULL, array $creates = [], ?string $home = NULL): string {

		$h = '';

		$menus = $eStructure['menus?']();

		// Le panneau du téléphone ne rend que les univers dont la barre porte l'icône : un groupe sans
		// icône n'a aucun chemin pour être atteint.
		$isOnBar = fn(string $section) => ($titles === NULL or isset($titles[$section]));

		// La croix des feuilles du bas ne se montre que dans la feuille du téléphone : le déroulant de la
		// tablette a la sienne, qui ne referme que l'univers (`getCloseSection()`), quand celle-ci referme
		// la feuille. L'enveloppe porte ce masquage, que le composant n'a pas à connaître.
		$getTitle = fn(string $section) => isset($titles[$section]) ? '<div class="structure-tabs-universe">'.encode($titles[$section]).$creates[$section].'<span class="structure-tabs-close"><a onclick="Structure.closePanel();" class="util-sheet-close">'.\Asset::icon('x-lg').'</a></span></div>' : '';

		// Le groupe nomme son univers en donnée autant qu'en classe, comme l'icône de l'univers qui porte les
		// deux : la classe est pour la feuille de style, `data-section` est ce que `changeSection()` lit.
		$getGroup = fn(string $section) => '<div data-section="'.$section.'" class="structure-tabs structure-section-'.$section.'">';

		if(
			$isOnBar('home') and
			$home !== NULL
		) {

			$h .= $getGroup('home');
				$h .= $getTitle('home');
				$h .= $this->getCloseSection();
				$h .= $home;
			$h .= '</div>';

		}

		if(
			$isOnBar('production') and
			isset($menus['production'])
		) {

			$h .= $getGroup('production');
				$h .= $getTitle('production');
				$h .= $this->getCloseSection();
				$h .= $this->getProductionSection($eStructure, $menus['production'], $nav, $subNav);
			$h .= '</div>';

		}

		if(
			$isOnBar('commercialisation') and
			isset($menus['commercialisation'])
		) {

			$h .= $getGroup('commercialisation');
				$h .= $getTitle('commercialisation');
				$h .= $this->getCloseSection();
				$h .= $this->getCommercialisationSection($eStructure, $menus['commercialisation'], $nav, $subNav);
			$h .= '</div>';

		}

		if(
			$isOnBar('accounting') and
			$eStructure->assertAccounting()
		) {

			$h .= $getGroup('accounting');
				$h .= $getTitle('accounting');
				$h .= $this->getCloseSection();
				$h .= $this->getAccountingSection($eStructure, $nav, $subNav);
			$h .= '</div>';

		}

		if($isOnBar('settings')) {

			$h .= $getGroup('settings');
				$h .= $getTitle('settings');
				$h .= $this->getCloseSection();
				$h .= $this->getSettingsSection($eStructure, $menus['settings'], $nav, $subNav);
			$h .= '</div>';

		}

		return $h;

	}

	protected function getProductionSection(Structure $eStructure, array $menus, ?string $nav, ?string $subNav): string {

		$h = $this->getJoin($eStructure);

		if(in_array('planning', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-planning">';
				$h .= $this->getNav('planning', $nav, link: $this->getTabUrl($eStructure, 'planning'));
			$h .= '</div>';

		}

		if(in_array('cultivation', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-cultivation">';

				$h .= $this->getNav('cultivation', $nav);

				$h .= $this->getCultivationMenu($eStructure, nav: $nav, subNav: $subNav);

			$h .= '</div>';

		}

		if(in_array('farm', $menus)) {
			$h .= $this->getFarmTab($eStructure, $nav, $subNav);
		}

		if(in_array('analyze-production', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-analyze-production">';

				$h .= $this->getAnalyzeTab(
					$eStructure,
					$nav,
					$subNav,
					'production'
				);

			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * L'onglet Ferme : le plan des parcelles, le registre phytosanitaire, la Boite à outils et les outils épinglés. Un outil
	 * ouvert sans être épinglé allume la Boite, qui le range.
	 *
	 * Publique : #structure-nav n'est pas remplacé en navigation ajax (main/static/js/instruction.js), la Boîte à outils
	 * renvoie donc elle-même cet onglet quand un favori change.
	 */
	public function getFarmTab(Structure $eStructure, ?string $nav, ?string $subNav): string {

		if(
			in_array($subNav, \toolbox\ToolboxSetting::TOOLS, TRUE) and
			in_array($subNav, $this->getCategories($eStructure, 'farm'), TRUE) === FALSE
		) {
			$subNav = 'toolbox';
		}

		$h = '<div class="structure-tab-wrapper structure-nav-farm">';

			$h .= $this->getNav('farm', $nav);
			$h .= $this->getSubNav($eStructure, 'farm', $nav, $subNav);

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'encart par lequel un package annonce une fonctionnalité dans le menu.
	 *
	 * Une seule place, et une seule chose à la fois : deux encarts empilés dans un
	 * menu ne se lisent plus, et celui qu'on montre doit être celui du moment.
	 * Le package qui annonce apporte son encart par l'événement `getMenuJoins`
	 * et décide s'il le sert.
	 *
	 * Le conteneur garde la classe `structure-nav-join` : c'est elle que la feuille
	 * de style interroge (`:has()`) pour recalculer la hauteur des sections du menu.
	 */
	protected function getJoin(Structure $eStructure): string {

		if(StructureSetting::hasCommercialisationApp() === FALSE) {
			return '';
		}

		return implode('', StructureUi::getObserverEntries('getMenuJoins', $eStructure));

	}

	protected function getCommercialisationSection(Structure $eStructure, array $menus, ?string $nav, ?string $subNav): string {

		$h = $this->getJoin($eStructure);

		if(in_array('selling', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-selling">';

				$h .= $this->getNav('selling', $nav);
				$h .= $this->getSellingMenu($eStructure, nav: $nav, subNav: $subNav);

			$h .= '</div>';

		}

		if(in_array('communications', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-communication">';

				$h .= $this->getNav('communications', $nav);
				$h .= $this->getCommunicationsMenu($eStructure, nav: $nav, subNav: $subNav);

			$h .= '</div>';

		}

		if(in_array('analyze-commercialisation', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-analyze-commercialisation">';

				$h .= $this->getAnalyzeTab(
					$eStructure,
					$nav,
					$subNav,
					'commercialisation'
				);

			$h .= '</div>';

		}

		return $h;

	}

	protected function getAccountingSection(Structure $eStructure, ?string $nav, ?string $subNav): string {

		$h = '';

		// Avant toute entrée qui dépend du mode de tenue : une page hors de la gestion ne charge pas l'exercice
		$eStructure['eFinancialYear'] = $this->getFinancialYearViewed($eStructure, $eStructure['cFinancialYear?']());

		$tabs = $this->getAccountingTabs($eStructure);

		if(in_array('training', $tabs)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-training">';
				$h .= $this->getNav('training', $nav, link: '/training/farm:back?structure='.$eStructure['id']);
				$h .= $this->getNav('training-reset', $nav, link: '/training/farm:reset?structure='.$eStructure['id']);
			$h .= '</div>';

		}

		if(in_array('invoicing', $tabs)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-invoicing">';

			$h .= $this->getInvoicingTitle($eStructure, $nav);

			if($eStructure->conf(Feature::class)['hasPdp']) {
				$h .= $this->getInvoicingMenu($eStructure, nav: $nav, subNav: $subNav);
			}

			$h .= '</div>';

		}

		if(in_array('proof', $tabs)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-proof">';

				$h .= $this->getNav('proof', $nav, link: $this->getTabUrl($eStructure, 'proof'));

			$h .= '</div>';

		}

		if(in_array('bank', $tabs)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-bank">';

				if($eStructure['hasEnableBankingAccessToRenew?']()) {
					$renew = '<span class="structure-tab-todo">'.\Asset::icon('arrow-repeat').'</span>';
				} else {
					$renew = NULL;
				}

				$h .= $this->getNav('bank', $nav, link: $this->getTabUrl($eStructure, 'bank'), complement: $renew);

			$h .= '</div>';

		}

		if(in_array('cash', $tabs)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-cash">';

				$h .= $this->getNav('cash', $nav, link: $this->getTabUrl($eStructure, 'cash'));

			$h .= '</div>';

		}

		if(in_array('preaccounting', $tabs)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-preaccounting">';

				$h .= $this->getNav('preaccounting', $nav, link: $this->getTabUrl($eStructure, 'preaccounting'));

			$h .= '</div>';

		}


		$h .= '<div class="structure-tab-wrapper structure-tab-subnav structure-nav-accounting">';

			$h .= '<div class="structure-nav-accounting-title">';

				$h .= $this->getNav('accounting', $nav, label: $this->getAccountingLabel($eStructure));

				$cFinancialYear = $eStructure['cFinancialYear?']();

				if($cFinancialYear->notEmpty()) {
					$h .= $this->getFinancialYearsTitle($eStructure, $cFinancialYear, $eStructure['eFinancialYear']);
				}

			$h .= '</div>';

			$h .= $this->getAccountingMenu($eStructure, nav: $nav, subNav: $subNav);

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les onglets de la Gestion ouverts au membre, dans l'ordre du menu : le rendu et l'énumération de
	 * `getOpenEntries()` les lisent ici tous deux. La précomptabilité se décide sur l'exercice que le menu affiche,
	 * que tous deux posent sur la structure avant de l'appeler (`getFinancialYearViewed()`).
	 */
	protected function getAccountingTabs(Structure $eStructure): array {

		$tabs = [];

		// Sur le bac à sable, une structure de formation est une copie reçue : ni catalogue où revenir, ni semis à rejouer.
		// Une structure de webinaire n'a ni inscription où revenir ni semis à rejouer, et les deux liens y finissent sur un refus.
		if($eStructure->producerType() === Structure::TRAINING and StructureSetting::$createOpen and $eStructure['webinar?']() === FALSE) {
			$tabs[] = 'training';
		}

		$canAccounting = $eStructure->canAccounting();

		// Sans plateforme agréée, l'entrée n'aurait pas d'adresse (`StructureUi::urlInvoicingOnboarding()`)
		if($canAccounting and $eStructure->acceptInvoicing() and \invoicing\PlatformUi::url($eStructure) !== NULL) {
			$tabs[] = 'invoicing';
		}

		// Sans module de gestion, l'entrée mène à la présentation des justificatifs (décidé le 2026-12-12).
		if($eStructure->canProof() or $eStructure['proofPresentation?']()) {
			$tabs[] = 'proof';
		}

		if($canAccounting) {
			$tabs[] = 'bank';
			$tabs[] = 'cash';
		}

		// Au livre des recettes, les ventes s'importent depuis le livre, sans précomptabilité
		if($eStructure->canObserveAccounting() and $this->isCashReceipts($eStructure) === FALSE) {
			$tabs[] = 'preaccounting';
		}

		$tabs[] = 'accounting';

		return $tabs;

	}

	/** L'exercice que le menu affiche : celui que le membre regarde, sinon le premier. */
	protected function getFinancialYearViewed(Structure $eStructure, \Collection $cFinancialYear): \financialYear\FinancialYear {

		if($cFinancialYear->empty()) {
			return new \financialYear\FinancialYear();
		}

		$financialYearViewed = $eStructure->getViewCached('viewAccountingYear');
		$cFinancialYearSelected = $cFinancialYear->find(fn($e) => $e['id'] === $financialYearViewed);

		return $cFinancialYearSelected->empty() ? $cFinancialYear->first() : $cFinancialYearSelected->first();

	}

	/**
	 * L'adresse d'un onglet qui mène lui-même à un écran, sans sous-entrée : celle du lien du menu, que
	 * l'énumération reprend telle quelle.
	 */
	protected function getTabUrl(Structure $eStructure, string $tab): string {

		return match($tab) {
			'planning' => \planning\TabUi::url($eStructure),
			'proof' => StructureUi::urlProofs($eStructure),
			'bank' => StructureUi::urlBankOperations($eStructure),
			'cash' => StructureUi::urlCash(eStructure: $eStructure),
			'preaccounting' => StructureUi::urlConnected('/preaccounting/', $eStructure),
			'invoicing' => StructureUi::urlInvoicingOnboarding($eStructure),
			'ai' => $this->getCategoryUrl($eStructure, 'ai', ''),
		};

	}

	private function getInvoicingTitle(Structure $eStructure, ?string $nav): string {

		// Le libellé court sert la feuille du téléphone étroit, comme celui d'un rang (`getCategoryShortName()`).
		$label = '<span class="structure-subnav-long">'.s("Facturation électronique").'</span><span class="structure-subnav-short">'.s("Facturation").'</span>';

		if($eStructure->acceptInvoicing() and $eStructure->conf(Feature::class)['hasPdp'] === FALSE) {

			$content = '<a data-nav="invoicing" class="structure-tab-invoicing structure-tab '.($nav === 'invoicing' ? 'selected' : '').'" href="'.$this->getTabUrl($eStructure, 'invoicing').'">';
				$content .= '<span class="structure-tab-icon">'.\Asset::image('main', 'facturation-electronique-logo.png', ['style' => 'height: 1.5rem']).'</span>';
				$content .= ' <span class="structure-tab-label">'.$label.'</span>';
			$content .= '</a>';

			return $content;

		}

		$h = '<div data-nav="invoicing" class="structure-tab structure-tab-subnav '.($nav === 'invoicing' ? 'selected' : '').'">';
			$h .= '<span class="structure-tab-icon">'.\Asset::image('main', 'facturation-electronique-logo.png', ['style' => 'height: 1.4rem']).'</span>';
			$h .= '<span class="structure-tab-label structure-tab-invoicing">'.$label.'</span>';
		$h .= '</div>';

		return $h;

	}

	protected function getSettingsSection(Structure $eStructure, array $menus, ?string $nav, ?string $subNav): string {

		$h = $this->getJoin($eStructure);

		if(in_array('structure', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-structure">';

				$h .= $this->getNav('structure', $nav);
				$h .= $this->getStructureMenu($eStructure, nav: $nav, subNav: $subNav);

			$h .= '</div>';

		}

		if(in_array('feature', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-feature">';

				$h .= $this->getNav('feature', $nav);
				$h .= $this->getFeatureMenu($eStructure, nav: $nav, subNav: $subNav);

			$h .= '</div>';

		}

		if(in_array('data', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-data">';

				$h .= $this->getNav('data', $nav);
				$h .= $this->getDataMenu($eStructure, nav: $nav, subNav: $subNav);

			$h .= '</div>';

		}

		// Une section sans entrée, que son titre ouvre
		if(in_array('ai', $menus)) {

			$h .= '<div class="structure-tab-wrapper structure-nav-ai">';
				$h .= $this->getNav('ai', $nav, link: $this->getCategoryUrl($eStructure, 'ai', ''));
			$h .= '</div>';

		}

		return $h;

	}

	private function getFinancialYearsTitle(Structure $eStructure, \Collection $cFinancialYear, \financialYear\FinancialYear $eFinancialYearSelected): string {

		$cFinancialYearOpen = $cFinancialYear->find(fn($e) => $e->isClosed() === FALSE and $e->is($eFinancialYearSelected) === FALSE);
		$cFinancialYearClosed = $cFinancialYear->find(fn($e) => $e->isClosed() and $e->is($eFinancialYearSelected) === FALSE);

		$canAdd = (
			$eStructure->canManage() and
			$cFinancialYear->find(fn($e) => $e['status'] === \financialYear\FinancialYear::OPEN)->count() < \financialYear\FinancialYearSetting::MAX_FINANCIAL_YEAR_OPEN
		);

		$h = '<div id="structure-financial-years">';

			$h .= '<a data-dropdown="bottom-start" class="structure-tab structure-tab-subtitle">';
				$h .= '<span>';
					if($eFinancialYearSelected->isClosed()) {
						$h .= \Asset::icon('lock-fill').'  ';
					}
					$h .= self::getFinancialYearLabel($eFinancialYearSelected->getLabel(), $eFinancialYearSelected->isCashReceipts()).'  '.\Asset::icon('chevron-expand');
				$h .= '</span>';
			$h .= '</a>';

			$h .= '<div class="dropdown-list">';

				if($cFinancialYearOpen->notEmpty() or $cFinancialYearClosed->notEmpty()) {

					$h .= '<div class="dropdown-title">'.($eFinancialYearSelected->isCashReceipts() ? s("Les années") : s("Les exercices comptables")).'</div>';

					foreach($cFinancialYearOpen as $eFinancialYear) {
						$url = self::replaceFinancialYear($eFinancialYear);
						$h .= '<a class="dropdown-item" '.attr('href', $url).' data-ajax-navigation="never">'.self::getFinancialYearLabel($eFinancialYear->getLabel(), $eFinancialYear->isCashReceipts()).'</a>';
					}

					if($cFinancialYearClosed->notEmpty()) {
						$h .= '<div class="dropdown-subtitle">'.($eFinancialYearSelected->isCashReceipts() ? s("Années clôturées") : s("Exercices clôturés")).'</div>';
					}
					foreach($cFinancialYearClosed as $eFinancialYear) {
						$url = self::replaceFinancialYear($eFinancialYear);
						$h .= '<a class="dropdown-item" '.attr('href', $url).' data-ajax-navigation="never">'.self::getFinancialYearLabel($eFinancialYear->getLabel(), $eFinancialYear->isCashReceipts()).'</a>';
					}

					if($canAdd) {
						$h .= '<div class="dropdown-divider"></div>';
					}

				}

				if($canAdd) {
					$h .= '<a href="'.StructureUi::urlConnected('/financialYear/:create').'" class="dropdown-item">'.\Asset::icon('plus-circle').' '.($eFinancialYearSelected->isCashReceipts() ? s("Ajouter une année") : s("Créer un exercice comptable")).'</a> ';
				}
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	// Le nom d'un exercice, « Année 2026 » au livre des recettes. Sa signature ne nomme pas l'exercice,
	// classe de la comptabilité, qui n'est pas publiée.
	public static function getFinancialYearLabel(string $label, bool $isCashReceipts): string {

		return $isCashReceipts ?
			s("Année {value}", $label) :
			s("Exercice {value}", $label);

	}

	private function replaceFinancialYear(\financialYear\FinancialYear $eFinancialYear): string {

		$eStructure = Structure::getConnected();

		$isAccountingUrl = str_starts_with(LIME_REQUEST_PATH, '/'.$eStructure['id'].'/');

		if($isAccountingUrl) {
			$url = preg_replace('/\/exercice\/[0-9]+\//si', '/exercice/'.$eFinancialYear['id'].'/', LIME_REQUEST);
		} else {
			$url = StructureUi::urlJournal($eStructure, $eFinancialYear).'/livre-journal';
		}

		$url = \util\HttpUi::setArgument($url, 'financialYear', $eFinancialYear['id']);
		$url = \util\HttpUi::removeArgument($url, 'from');
		$url = \util\HttpUi::removeArgument($url, 'to');
		// Une page d'un exercice ne désigne pas les mêmes comptes dans un autre.
		$url = \util\HttpUi::removeArgument($url, 'page');

		return $url;

	}

	protected function getCloseSection(): string {

		$h = '<a onclick="Structure.closeSection();" class="structure-tab-close">';
			$h .= '<span>'.\Asset::icon('x-lg').'</span>';
		$h .= '</a>';

		return $h;

	}

	public function getBreadcrumbs(Structure $eStructure, ?string $nav, ?string $subNav): string {

		if($nav === NULL) {
			return '';
		}

		$entries = StructureSetting::hasAccountingApp() ? $this->getAccountingBreadcrumbs($eStructure) : [];

		if(array_key_exists($nav, $entries)) {
			return '<div id="structure-breadcrumbs-section">'.$entries[$nav]['icon'].'<a href="'.$entries[$nav]['link'].'" class="structure-breadcrumbs-link structure-breadcrumbs-section-link">'.$entries[$nav]['label'].'</a></div>';
		}

		$section = $this->getMenu($nav);

		$h = '<div id="structure-breadcrumbs-section">';
			if($subNav !== NULL) {
				$h .= $section['icon'];
				$h .= '  '.\Asset::icon('chevron-right').'  ';
			} else {
				$url = $this->getCategoryUrl($eStructure, $nav, '');
				$label = match($nav) {
					'accounting' => $this->getAccountingLabel($eStructure),
					default => $section['label'],
				};
				$h .= $section['icon'].'<a href="'.$url.'" class="structure-breadcrumbs-link structure-breadcrumbs-section-link">'.$label.'</a>';
			}
		$h .= '</div>';

		if($subNav !== NULL) {
			$h .= '<div class="structure-breadcrumbs-categories util-scroll-fade-md-down" '.Attr('onrender', 'Structure.scrollBreadCrumbs(this)').'>';
				foreach($this->getCategories($eStructure, $nav) as $category) {
					$h .= '<a '.$this->getCategoryLink($eStructure, $nav, $category).' class="structure-breadcrumbs-link '.($subNav === $category ? 'selected' : '').'" data-sub-nav-menu="'.$nav.'" data-sub-nav="'.$category.'">'.$this->getCategoryName($eStructure, $nav, $category).'</a>';
				}
			$h .= '</div>';
		}

		return $h;

	}

	/**
	 * Les écrans de la comptabilité qui n'ont pas d'entrée dans son menu, avec l'icône, le libellé et l'adresse de leur
	 * fil d'Ariane. `StructureNavSentinel` lit les clés de ce tableau.
	 */
	protected function getAccountingBreadcrumbs(Structure $eStructure): array {

		return [
			'loan' => [
				'link' => \loan\LoanUi::urlList($eStructure),
				'icon' => \Asset::icon('bank'),
				'label' => s("Emprunts"),
			],
			'projection' => [
				'link' => \projection\ProjectionUi::url($eStructure),
				'icon' => \Asset::icon('graph-up-arrow'),
				'label' => s("Prévisionnel financier"),
			],
		];

	}

	protected function getNav(string $section, ?string $nav, bool $disabled = FALSE, ?string $link = NULL, ?string $complement = NULL, ?string $label = NULL): string {

		$h = ($link ? '<a href="'.$link.'"' : '<div').' data-nav="'.$section.'" class="structure-tab '.($link === NULL ? 'structure-tab-subnav' : '').' '.($disabled ? 'disabled' : '').' '.($nav === $section ? 'selected' : '').'">';
		$h .= '<span class="structure-tab-icon">'.$this->getMenu($section)['icon'].'</span>';
		$h .= '<span class="structure-tab-label">'.($label ?? $this->getMenu($section)['label']).'</span>';
		if($complement !== NULL) {
			$h .= $complement;
		}
		$h .= '</'.($link ? 'a' : 'div').'>';

		return $h;

	}

	protected function getSubNav(Structure $eStructure, string $menu, ?string $nav, ?string $subNav): string {

		$h = '<div class="structure-subnav-wrapper">';

			foreach($this->getCategories($eStructure, $menu) as $name) {

				$h .= $this->getSubNavItem(
					$menu,
					$name,
					$this->getCategoryLink($eStructure, $menu, $name),
					$this->getCategoryName($eStructure, $menu, $name),
					($menu === $nav and $name === $subNav),
					$this->getCategoryIcon($eStructure, $menu, $name),
					labelShort: $this->getCategoryShortName($menu, $name)
				);

			}

		$h .= '</div>';

		return $h;

	}

	protected function getSubNavItem(string $menu, string $name, string $link, string $label, bool $selected, string $icon = '', string $classes = '', ?string $labelShort = NULL): string {

		$h = '<a '.$link.' class="structure-subnav-item '.$classes.' '.($selected ? 'selected' : '').'" data-sub-nav-menu="'.$menu.'" data-sub-nav="'.$name.'">';
			$h .= '<span class="structure-subnav-prefix">'.$icon.'</span> ';

			// Les deux libellés se rendent ensemble et la feuille du téléphone choisit selon la largeur
			// (template-structure.css) : le serveur ne connaît pas la largeur de l'écran.
			if($labelShort === NULL) {
				$h .= '<span>'.$label.'</span>';
			} else {
				$h .= '<span><span class="structure-subnav-long">'.$label.'</span><span class="structure-subnav-short">'.$labelShort.'</span></span>';
			}

		$h .= '</a>';

		return $h;

	}

	protected function getAnalyzeTab(Structure $eStructure, ?string $nav, ?string $subNav, string $section): string {

		$h = '';

		if($this->getCategories($eStructure, 'analyze-'.$section)) {

			$h .= $this->getNav('analyze-'.$section, $nav);

			$h .= $this->getSubNav(
				$eStructure,
				'analyze-'.$section,
				$nav,
				$subNav
			);

		} else {

			$h .= $this->getNav('analyze-'.$section, $nav, disabled: TRUE);

		}

		return $h;

	}

	public function getCultivationMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'cultivation',
			$nav,
			$subNav
		);

	}


	public function getInvoicingMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'invoicing',
			$nav,
			$subNav
		);

	}

	public function getAccountingMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'accounting',
			$nav,
			$subNav
		);

	}

	public function getSellingMenu(Structure $eStructure, ?int $season = NULL, string $prefix = '', ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'selling',
			$nav,
			$subNav
		);

	}

	public function getCommunicationsMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'communications',
			$nav,
			$subNav
		);

	}

	public function getStructureMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'structure',
			$nav,
			$subNav
		);

	}

	public function getFeatureMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'feature',
			$nav,
			$subNav
		);

	}

	public function getDataMenu(Structure $eStructure, ?string $nav = NULL, ?string $subNav = NULL): string {

		return $this->getSubNav(
			$eStructure,
			'data',
			$nav,
			$subNav
		);

	}

	/**
	 * L'icône de l'onglet Ferme, une maison et un arbre, que Bootstrap Icons n'a pas. Elle vit dans un sprite du
	 * package plutôt que dans celui que sert `\Asset::icon()` : ce dernier est servi sans version d'adresse, et
	 * un navigateur qui le garde en cache montrerait une icône vide dans le menu.
	 */
	protected function getFarmIcon(): string {

		return '<svg class="asset-icon asset-icon-farm" fill="currentColor"><use xlink:href="'.\Asset::getPath('structure', 'farm.svg', 'image').'#farm"/></svg>';

	}

	protected function getMenu($name): array {

		return match($name) {
			'training' => [
				'icon' => \Asset::icon('arrow-left'),
				'label' => s("Revenir à la formation")
			],
			'training-reset' => [
				'icon' => \Asset::icon('arrow-repeat'),
				'label' => s("Recommencer à zéro")
			],
			'planning' => [
				'icon' => \Asset::icon('calendar3'),
				'label' => s("Planning")
			],
			'cultivation' => [
				'icon' => \Asset::icon('journals'),
				'label' => s("Cultures")
			],
			'farm' => [
				'icon' => $this->getFarmIcon(),
				'label' => s("Ferme")
			],
			'analyze-production' => [
				'icon' => \Asset::icon('bar-chart'),
				'label' => s("Analyse")
			],
			'selling' => [
				'icon' => \Asset::icon('wallet'),
				'label' => s("Commercialisation")
			],
			'communications' => [
				'icon' => \Asset::icon('megaphone'),
				'label' => s("Communication")
			],
			'analyze-commercialisation' => [
				'icon' => \Asset::icon('bar-chart'),
				'label' => s("Analyse")
			],
			'proof' => [
				'icon' => \Asset::icon('paperclip'),
				'label' => s("Justificatifs")
			],
			'bank' => [
				'icon' => \Asset::icon('bank'),
				'label' => s("Banque")
			],
			'preaccounting' => [
				'icon' => \Asset::icon('file-spreadsheet'),
				'label' => s("Précomptabilité")
			],
			'cash' => [
				'icon' => \Asset::icon('journal-text'),
				'label' => s("Cahiers de caisse")
			],
			'invoicing' => [
				'icon' => \Asset::image('main', 'facturation-electronique-logo.png', ['style' => 'height: 1.5rem']),
				'label' => s("Facturation électronique"),
			],
			'accounting' => [
				'icon' => \Asset::icon('journal-bookmark'),
				'label' => s("Comptabilité")
			],
			'structure' => [
				'icon' => \Asset::icon('house-fill'),
				'label' => s("Général")
			],
			'data' => [
				'icon' => \Asset::icon('database'),
				'label' => s("Données")
			],
			'ai' => [
				'icon' => \Asset::icon('robot'),
				'label' => s("IA")
			],
			'feature' => [
				'icon' => \Asset::icon('feather'),
				'label' => s("Modules")
			],
		};

	}

	/**
	 * Les sous-entrées d'un onglet que le membre peut ouvrir. Celles de la comptabilité et de la
	 * facturation électronique se décident ici, `MenuLib`, du code ouvert, ne lisant pas la comptabilité.
	 */
	public function getCategories(Structure $eStructure, string $menu): array {

		switch($menu) {

			case 'accounting':

				// Le droit d'analyse ne donne que la synthèse : ni le livre journal, ni le grand
				// livre, ni la balance, ni les immobilisations, ni le démarrage
				if($eStructure->canAccounting() === FALSE) {
					return ['analyze'];
				}

				$categories = [];

				$eFinancialYear = $eStructure['eFinancialYear'] ?? new \financialYear\FinancialYear();

				if(
					$eStructure->hasAccounting() === FALSE
					or $eFinancialYear->empty()
					or (self::$moneyStepDoneByStructure[$eStructure['id']] ??= $eStructure['moneyStepDone?']()) === FALSE
				) {
					array_unshift($categories, 'start');
				}

				$categories[] = 'operations';

				if(
					$eStructure->canObserveAccounting() and
					$eFinancialYear->notEmpty() and
					$eFinancialYear->isClosed() === FALSE
				) {

					// Une seule entrée pour les ventes et les factures reçues : une source sans rien à importer ne
					// s'affiche pas sur la page, donc ni une structure sans vente ni une structure sans plateforme
					// agréée n'y trouve de ligne vide
					$categories[] = 'import';

				}

				if($eFinancialYear->isCashReceipts() === FALSE) {
					$categories[] = 'book';
					$categories[] = 'balance';
				}

				$categories[] = 'assets';
				$categories[] = 'analyze';

				return $categories;

			case 'invoicing':
				return ['sell', 'buy', 'e-reporting'];

			default :
				return $eStructure['menuCategories?']($menu);

		};

	}


	public function findCategory(Structure $eStructure, string $path): array {

		$request = $this->getComparablePath($path, TRUE);
		$requestPage = $this->getComparablePath($path, FALSE);

		$categoryFound = ['accounting', 'analyze', $this->getAccountingLabel($eStructure)];
		$lengthFound = 0;

		foreach($this->getClosableCategories($eStructure) as [$section, $name]) {

			foreach($this->getCategoryPages($eStructure, $section, $name) as $position => ['url' => $url, 'title' => $title]) {

				$title ??= $this->getEntryName($eStructure, $section, $name);

				if($this->getComparablePath($url, TRUE) === $request) {
					return [$section, $name, $title];
				}

				$page = $this->getComparablePath($url, FALSE);

				// Une page rattachée à l'entrée qui nomme une action ne couvre que cette action : les autres actions de la même page peuvent relever d'une autre entrée.
				if($position > 0 and $page !== $this->getComparablePath($url, TRUE)) {
					continue;
				}

				if($section === 'bank') {
					$page = substr($page, 0, strrpos($page, '/'));
				}

				if(
					($requestPage === $page or str_starts_with($requestPage, $page.'/')) and
					strlen($page) > $lengthFound
				) {
					$categoryFound = [$section, $name, $title];
					$lengthFound = strlen($page);
				}

			}

		}

		return $categoryFound;

	}

	protected function getEntryName(Structure $eStructure, string $section, ?string $name): string {

		if($name === NULL) {
			return $this->getMenu($section)['label'];
		}

		return $this->getCategoryName($eStructure, $section, $name);

	}

	protected function getClosableCategories(Structure $eStructure): array {

		$sections = [];

		if($eStructure->canAccounting()) {

			if($eStructure->acceptInvoicing() and \invoicing\PlatformUi::url($eStructure) !== NULL) {
				$sections['invoicing'] = $eStructure->conf(Feature::class)['hasPdp'] ? $this->getCategories($eStructure, 'invoicing') : [NULL];
			}

			$sections['bank'] = [NULL];
			$sections['cash'] = [NULL];

		}

		if($eStructure->canProof()) {
			$sections['proof'] = [NULL];
		}

		// Au livre des recettes, les ventes s'importent depuis le livre, sans précomptabilité
		if($eStructure->canObserveAccounting() and $this->isCashReceipts($eStructure) === FALSE) {
			$sections['preaccounting'] = [NULL];
		}

		$sections['accounting'] = $this->getCategories($eStructure, 'accounting');
		$sections['feature'] = $this->getCategories($eStructure, 'feature');
		if(in_array('data', $eStructure['menus?']()['settings'])) {
			$sections['data'] = $this->getCategories($eStructure, 'data');
		}

		$categories = [];

		foreach($sections as $section => $names) {
			foreach($names as $name) {
				$categories[] = [$section, $name];
			}
		}

		return $categories;

	}

	protected function getCategoryPages(Structure $eStructure, string $section, ?string $name): array {

		$urls = [$this->getCategoryUrl($eStructure, $section, $name ?? '')];

		if($section === 'accounting') {
			$urls = array_merge($urls, match($name) {
				'operations' => [
					StructureUi::urlConnected('/journal/operation/', $eStructure),
					StructureUi::urlConnected('/journal/pattern:createFromOperations', $eStructure)
				],
				'balance' => [\journal\ThirdPartyBalanceUi::url($eStructure)],
				'import' => [StructureUi::urlBase($eStructure).'/import/achats'],
				'assets' => [StructureUi::urlConnected('/immobilisation/', $eStructure)],
				default => []
			});
		}

		$pages = array_map(fn(string $url) => ['url' => $url, 'title' => NULL], $urls);

		if($section === 'feature' and $name === 'settings-accounting') {

			$pagesSettings = \company\CompanyUi::getSettingsPages($eStructure);

			$pages = array_merge($pages, array_values($pagesSettings));
			$pages[] = ['url' => StructureUi::urlConnected('/journal/pattern:update', $eStructure), 'title' => $pagesSettings['pattern']['title']];

		}

		return $pages;

	}

	protected function getComparablePath(string $url, bool $withAction): string {

		// /<structure>/x est réécrit par nginx en /@/x?structure=<structure>, et sert donc la même page que /x?structure=<structure>.
		$path = preg_replace(['#/exercice/[0-9]+#', '#^/[0-9]+(?=/|$)#'], '', parse_url($url, PHP_URL_PATH));

		if($withAction === FALSE) {
			$path = preg_replace('#:[^/]*$#', '', $path);
		}

		return rtrim($path, '/');

	}

	protected function getCategoryUrl(Structure $eStructure, string $section, string $name): string {

		return match($section) {

			'planning' => \planning\TabUi::url($eStructure),

			'cultivation' => StructureUi::urlCultivation($eStructure, $name),
			'analyze-production' => StructureUi::urlAnalyzeProduction($eStructure, $name),
			'farm' => match($name) {
				'map' => \map\PlanUi::urlView($eStructure),
				'toolbox' => \toolbox\ToolUi::url($eStructure),
				default => \toolbox\ToolUi::urlTool($eStructure, $name)
			},

			'selling' => StructureUi::urlSelling($eStructure, $name),
			'communications' => match($name) {
				'website', 'mailing' => StructureUi::urlCommunications($eStructure, $name),
				default => $this->getObserverCategoryUrl($eStructure, $section, $name)
			},
			'analyze-commercialisation' => StructureUi::urlAnalyzeCommercialisation($eStructure, $name),

			'proof' => StructureUi::urlProofs($eStructure),
			'bank' => StructureUi::urlBankOperations($eStructure),
			'preaccounting' => StructureUi::urlConnected('/preaccounting'),
			'cash' => StructureUi::urlCash(eStructure:  $eStructure),
			'accounting' => match($name) {
				'import' => StructureUi::urlBase($eStructure).'/import/ventes:synthese',
				'start' => ($eStructure->hasAccounting() ? '/comptabilite/parametrer' : '/comptabilite/decouvrir').'?structure='.$eStructure['id'],
				// Au livre des recettes, le menu ouvre sur les recettes. Le code de l'onglet s'écrit ici en clair, le
				// menu ne lisant pas la comptabilité (`CashReceiptsBookLib::RECEIPTS`)
				'operations' => StructureUi::urlJournal($eStructure).'/livre-journal'.($this->isCashReceipts($eStructure) ? '?journalCode=receipts' : ''),
				'book' => StructureUi::urlJournal($eStructure).'/grand-livre',
				'balance' => StructureUi::urlJournal($eStructure).'/balance',
				'assets' => StructureUi::urlAssets($eStructure),
				'analyze' => StructureUi::urlOverview($eStructure),
			},
			'invoicing' => match($name) {
				'buy' => StructureUi::urlInvoicingBuy($eStructure),
				'sell' => StructureUi::urlInvoicingSell($eStructure),
				'e-reporting' => StructureUi::urlInvoicingReporting($eStructure),
				default => StructureUi::urlInvoicingOnboarding($eStructure)
			},

			'structure' => match($name) {
				'general' => StructureUi::urlStructureGeneral($eStructure),
				'profile' => StructureUi::urlStructureProfile($eStructure),
				'team' => StructureUi::urlStructureTeam($eStructure),
				'vat' => StructureUi::urlStructureVat($eStructure),
				'features' => StructureUi::urlSettingsFeatures($eStructure),
			},

			'feature' => match($name) {
				'settings-production' => StructureUi::urlSettingsProduction($eStructure),
				'settings-commercialisation' => StructureUi::urlSettingsCommercialisation($eStructure),
				'settings-amap' => \amap\ConfigurationUi::urlFeatures($eStructure),
				'settings-duty' => \amap\ConfigurationUi::urlDuty($eStructure),
				'settings-membership' => \amap\ConfigurationUi::urlMembership($eStructure),
				'settings-form' => \amap\ConfigurationUi::urlForm($eStructure),
				'settings-remind' => \amap\ConfigurationUi::urlRemind($eStructure),
				'settings-accounting' => StructureUi::urlSettingsAccounting($eStructure),
				'settings-invoicing' => StructureUi::urlSettingsInvoicing($eStructure),
			},

			'data' => match($name) {
				'export' => StructureUi::urlDataExport($eStructure),
				'import' => StructureUi::urlDataImport($eStructure),
				'customers' => StructureUi::urlDataCustomers($eStructure),
				'api' => StructureUi::urlStructureApi($eStructure),
				default => $this->getObserverCategoryUrl($eStructure, $section, $name)
			},

			'ai' => $this->getObserverCategoryUrl($eStructure, $section, $name),

		};

	}

	/**
	 * Les attributs qui font d'une entrée de sous-menu un lien. La copie d'hier mène à sa page, qui propose Pilotage à
	 * la structure qui ne le tient pas (décidé le 2026-12-02).
	 */
	protected function getCategoryLink(Structure $eStructure, string $section, string $name): string {
		return 'href="'.$this->getCategoryUrl($eStructure, $section, $name).'"';
	}

	// Les pages d'un package fermé à la publication (`local`, `yesterday`), que son observateur ajoute au menu
	// (`MenuLib::getCategories()`) : seul l'observateur en connaît l'adresse.
	protected function getObserverCategoryUrl(Structure $eStructure, string $section, string $name): string {
		return StructureUi::getObserverEntries('getCategoryUrls', $eStructure)[$section][$name];
	}

	protected function getCategoryIcon(Structure $eStructure, string $section, string $name): string {

		return match($section) {
			'accounting' => match($name) {
				'import' => \Asset::icon('magic'),
				default => '',
			},
			default => '',
		};

	}

	protected function hasThirdPartyBalance(Structure $eStructure): bool {

		$eFinancialYear = $eStructure['eFinancialYear'] ?? new \financialYear\FinancialYear();

		return ($eFinancialYear->notEmpty() and $eFinancialYear->isAccrualEnabled());

	}

	// L'exercice n'est posé sur la structure que par l'observateur de la comptabilité, qui n'est pas
	// publié : la version publique rend le menu sans lui.
	private function isCashReceipts(Structure $eStructure): bool {

		return ($eStructure['eFinancialYear'] ?? NULL)?->isCashReceipts() === TRUE;

	}

	// Le menu général garde « Comptabilité » : il nomme l'espace, pas la tenue de l'année affichée.
	private function getAccountingLabel(Structure $eStructure): string {

		return $this->isCashReceipts($eStructure) ? s("Livre des recettes") : $this->getMenu('accounting')['label'];

	}

	/**
	 * Le libellé d'un rang dans la feuille du téléphone étroit, où le libellé entier passerait sur deux
	 * lignes dans sa colonne. NULL quand le libellé entier tient.
	 */
	protected function getCategoryShortName(string $section, string $name): ?string {

		return match($section) {

			'cultivation' => match($name) {
				'library' => s("Bibliothèque"),
				default => NULL
			},

			'farm' => match($name) {
				'treatment' => s("Registre"),
				default => NULL
			},

			'accounting' => match($name) {
				'start' => s("Démarrer"),
				'import' => s("Import"),
				default => NULL
			},

			'feature' => match($name) {
				'settings-invoicing' => s("Facturation"),
				default => NULL
			},

			default => NULL

		};

	}

	protected function getCategoryName(Structure $eStructure, string $section, string $name): string {

		return match($section) {

			'cultivation' => match($name) {
				'series' => s("Plan de culture"),
				'soil' => s("Plan d'assolement"),
				'seedling' => s("Semences et plants"),
				'forecast' => s("Prévisionnel financier"),
				'sequence' => s("Itinéraires techniques"),
				'library' => s("Bibliothèque de cultures"),
			},

			'farm' => match($name) {
				'map' => s("Plan des parcelles"),
				'toolbox' => s("Boite à outils"),
				default => \toolbox\ToolUi::getName($name)
			},

			'analyze-production' => match($name) {
				'working-time' => s("Temps de travail"),
				'cultivation' => s("Cultures")
			},

			'selling' => match($name) {
				'sale' => s("Ventes"),
				'invoice' => s("Factures"),
				'customer' => s("Clients"),
				'wallet' => s("Cagnottes"),
				'pass' => s("Abonnements"),
				'product' => s("Produits"),
				'basket' => s("Paniers"),
				'catalog' => s("Catalogues"),
				'stock' => s("Stocks"),
				'shop' => s("Boutiques en ligne"),
				'amap' => s("AMAP"),
				'market' => s("Caisse enregistreuse"),
			},

			'communications' => match($name) {
				'website' => s("Site internet"),
				'mailing' => s("E-mailing"),
				'local' => s("Circuits courts")
			},

			'analyze-commercialisation' => match($name) {
				'sales' => s("Ventes"),
				'report' => s("Rapports"),
				'quotation' => s("Relevés de prix")
			},

			'accounting' => match($name) {
				'start' => s("Démarrer la comptabilité"),
				'operations' => $this->isCashReceipts($eStructure) ? s("Recettes et dépenses") : s("Livre-journal"),
				'import' => s("Import automatique"),
				'book' => s("Grand livre"),
				'balance' => $this->hasThirdPartyBalance($eStructure) ? s("Balances") : s("Balance"),
				'assets' => $this->isCashReceipts($eStructure) ? s("Investissements") : s("Immobilisations"),
				'analyze' => s("Synthèse"),
			},


			'invoicing' => match($name) {
				'sell' => s("Factures de vente"),
				'buy' => s("Factures d'achat"),
				'e-reporting' => s("E-reporting"),
			},

			'structure' => match($name) {
				'general' => StructureUi::getText($eStructure, 'settingsGeneral'),
				'team' => HeaderUi::getTeamCategories($eStructure)[Member::TEAM],
				'profile' => s("Profil"),
				'vat' => s("TVA"),
				'features' => s("Fonctionnalités"),
			},

			'feature' => match($name) {
				'settings-production' => s("Production"),
				'settings-amap' => s("Fonctionnalités de l'AMAP"),
				'settings-commercialisation' => s("Commercialisation"),
				'settings-duty' => s("Permanences"),
				'settings-membership' => s("Cotisation"),
				'settings-form' => s("Formulaire d'adhésion"),
				'settings-remind' => s("Rappels aux adhérents"),
				'settings-accounting' => s("Comptabilité"),
				'settings-invoicing' => s("Facturation électronique"),
			},

			'data' => match($name) {
				'export' => s("Exporter les données"),
				'import' => s("Importer des données"),
				'customers' => s("Adhérents"),
				'api' => s("Intégrations"),
				'yesterday' => s("Copie d'hier"),
			},

		};

	}

	/**
	 * Les univers ouverts à cette structure pour ce membre, avec leur icône et leur nom, dans l'ordre du rail. Le
	 * gabarit en fait ses jetons et la barre du téléphone (`StructureTemplate::getSections()`), la recherche le
	 * chemin de ses résultats : deux listes construites séparément divergeraient.
	 *
	 * @return array [univers => [icône, nom]]
	 */
	public function getUniverses(Structure $eStructure): array {

		$universes = [];

		if($eStructure->assertProduction()) {
			$universes['production'] = [\Asset::icon('leaf'), s("Production")];
		}

		if($eStructure->assertCommercialisation()) {
			$universes['commercialisation'] = [\Asset::icon('basket3'), s("Vente")];
		}

		if($eStructure->assertAccounting()) {
			$universes['accounting'] = [\Asset::icon('piggy-bank'), s("Gestion")];
		}

		if($eStructure->canManage() or $eStructure->canManageAccounting()) {
			$universes['settings'] = [\Asset::icon('sliders'), s("Paramètres")];
		}

		return $universes;

	}

	/**
	 * Les univers que la structure tient et que le membre n'ouvre pas, pour lui dire à qui les demander. Seule la part
	 * d'état de chaque garde de `getUniverses()` se lit ici, celle que le type de la structure, son identité légale et
	 * ses applications décident, et qu'un membre de l'équipe connaît déjà. Rien de ce que le menu lit dans la base de la
	 * structure (`menus?`, `getAccountingTabs()`, l'exercice) n'y entre : un univers fermé ne dit pas ce que la
	 * structure a activé dedans.
	 *
	 * Ce qui le fait trouver, ce sont les noms des onglets qu'il peut porter, écrits ici une fois pour toutes, et les mots
	 * de tous leurs écrans (`MenuSearchUi::getWords()`, `toolbox\ToolUi::getSearchTerms()`) : lus dans le menu ouvert de
	 * la structure, ils feraient sortir ou non l'univers selon ce qu'elle a activé. Les mots servent à le trouver, jamais
	 * à le rendre, et la phrase d'un écran n'y entre pas.
	 *
	 * @return array [univers => [icône, nom, [nom d'onglet ou mot, …], \Closure(Structure): bool l'état]]
	 */
	public function getClosedUniverses(Structure $eStructure): array {

		$accepts = [
			'production' => fn(Structure $e): bool => ($e->conf(Feature::class)['production'] and $e->acceptProduction()),
			'commercialisation' => fn(Structure $e): bool => $e->acceptCommercialisation(),
			'accounting' => fn(Structure $e): bool => $e->acceptAccounting(),
			'settings' => fn(Structure $e): bool => TRUE,
		];

		$tabs = [
			'production' => ['planning', 'cultivation', 'farm', 'analyze-production'],
			'commercialisation' => ['selling', 'communications', 'analyze-commercialisation'],
			'accounting' => ['invoicing', 'proof', 'bank', 'cash', 'preaccounting', 'accounting'],
			'settings' => ['structure', 'feature', 'data'],
		];

		// Le nom et l'icône d'un univers absent de `getUniverses()` sont ceux de l'accueil, que `DashboardBlockSentinel`
		// tient égaux à ceux du menu
		$dashboardUi = new \dashboard\DashboardUi();

		$open = $this->getUniverses($eStructure);
		$closed = [];

		foreach($accepts as $universe => $accept) {

			if(array_key_exists($universe, $open) or $accept($eStructure) === FALSE) {
				continue;
			}

			$terms = array_map(fn(string $tab) => $this->getMenu($tab)['label'], $tabs[$universe]);

			foreach(MenuSearchUi::getWords() as $entry => ['terms' => $entryTerms]) {
				if(in_array(explode('/', $entry)[0], $tabs[$universe], TRUE)) {
					array_push($terms, ...$entryTerms);
				}
			}

			if(in_array('farm', $tabs[$universe], TRUE)) {
				foreach(\toolbox\ToolUi::getSearchTerms() as $toolTerms) {
					array_push($terms, ...$toolTerms);
				}
			}

			$closed[$universe] = [$dashboardUi->getSectionIcon($universe), $dashboardUi->getSectionName($universe), $terms, $accept];

		}

		return $closed;

	}

	/**
	 * Chaque écran que le menu ouvre au membre : l'onglet qui mène lui-même quelque part, et chaque sous-entrée,
	 * sous les mêmes gardes que le rendu (`getUniverses()`, `menus?`, `getAccountingTabs()`, `getCategories()`),
	 * sauf la boîte à outils : le menu n'en porte que les favoris, la recherche tous les outils que la Boite propose
	 * (`toolbox\ToolboxSetting::isOpen()`), que chacun ouvre de toute façon depuis elle. Le groupe Bureau n'y est
	 * pas : `dashboard\PilotageUi::getOpenEntries()` le tient. Les liens de la formation sont des gestes (revenir au
	 * catalogue, tout recommencer), pas des écrans.
	 *
	 * La structure est copiée : le menu y pose l'exercice qu'il affiche, et l'écran qui rend le menu après
	 * cette lecture doit le trouver tel qu'il est arrivé.
	 *
	 * @return array [['universe' => …, 'tab' => …, 'tabLabel' => …, 'name' => ?string, 'label' => …, 'url' => …, 'icon' => …, 'terms' => [mot, …], 'text' => phrase ou ''], …]
	 */
	public function getOpenEntries(Structure $eStructure): array {

		$eStructure = clone $eStructure;

		$menus = $eStructure['menus?']();

		$entries = [];

		foreach(array_keys($this->getUniverses($eStructure)) as $universe) {

			// Comme au rendu, l'exercice affiché décide de la précomptabilité
			if($universe === 'accounting') {
				$eStructure['eFinancialYear'] = $this->getFinancialYearViewed($eStructure, $eStructure['cFinancialYear?']());
			}

			// `MenuLib::getMenus()` ne pose pas la clé d'un univers que le lecteur n'ouvre pas : il n'a aucun onglet
			$tabs = match($universe) {
				'production', 'commercialisation', 'settings' => $menus[$universe] ?? [],
				'accounting' => $this->getAccountingTabs($eStructure),
			};

			foreach($tabs as $tab) {
				array_push($entries, ...$this->getTabEntries($eStructure, $universe, $tab));
			}

		}

		return $entries;

	}

	private function getTabEntries(Structure $eStructure, string $universe, string $tab): array {

		if($tab === 'training') {
			return [];
		}

		$tabLabel = ($tab === 'accounting') ? $this->getAccountingLabel($eStructure) : $this->getMenu($tab)['label'];
		$icon = $this->getMenu($tab)['icon'];

		// Les mots qui font trouver l'entrée et la phrase sous son nom (`MenuSearchUi`), lus sans défaut : une entrée
		// neuve du menu sans sa ligne échoue ici, au lieu de sortir sans mot sans que personne l'ait décidé
		$words = MenuSearchUi::getWords();

		$getEntry = fn(?string $name, string $label, string $url) => [
			'universe' => $universe,
			'tab' => $tab,
			'tabLabel' => $tabLabel,
			'name' => $name,
			'label' => $label,
			'url' => $url,
			'icon' => $icon,
		] + (($tab === 'farm' and in_array($name, \toolbox\ToolboxSetting::TOOLS, TRUE)) ? [
			'terms' => \toolbox\ToolUi::getSearchTerms()[$name],
			'text' => \toolbox\ToolUi::getDescription($name),
		] : $words[($name === NULL) ? $tab : $tab.'/'.$name]);

		// Ce que l'onglet porte dans le menu, un lien, des sous-entrées ou les deux : la facturation électronique
		// n'a un lien qu'avant la plateforme agréée, ses sous-entrées le remplacent ensuite (`getInvoicingTitle()`).
		[$hasLink, $hasCategories] = match($tab) {
			'planning', 'proof', 'bank', 'cash', 'preaccounting', 'ai' => [TRUE, FALSE],
			'invoicing' => $eStructure->conf(Feature::class)['hasPdp'] ? [FALSE, TRUE] : [TRUE, FALSE],
			default => [FALSE, TRUE],
		};

		$entries = [];

		if($hasLink) {
			$entries[] = $getEntry(NULL, $tabLabel, $this->getTabUrl($eStructure, $tab));
		}

		if($hasCategories) {
			$names = $this->getCategories($eStructure, $tab);

			// Les outils suivent la Boite, quand le membre l'ouvre
			if($tab === 'farm') {

				$names = array_values(array_diff($names, \toolbox\ToolboxSetting::TOOLS));

				if(in_array('toolbox', $names, TRUE)) {
					array_push($names, ...array_filter(\toolbox\ToolboxSetting::TOOLS, fn(string $tool) => \toolbox\ToolboxSetting::isOpen($eStructure, $tool)));
				}

			}

			foreach($names as $name) {
				$entries[] = $getEntry($name, $this->getCategoryName($eStructure, $tab, $name), $this->getCategoryUrl($eStructure, $tab, $name));
			}
		}

		return $entries;

	}

	/**
	 * Le nom et l'adresse d'une entrée de menu, nommée `<menu>` pour un onglet sans sous-entrée et
	 * `<menu>/<catégorie>` sinon.
	 *
	 * @return array ['label' => string, 'url' => string]
	 */
	public function getEntry(Structure $eStructure, string $entry): array {

		[$menu, $category] = array_pad(explode('/', $entry, 2), 2, NULL);

		return [
			'label' => $this->getEntryName($eStructure, $menu, $category),
			'url' => $this->getCategoryUrl($eStructure, $menu, $category ?? '')
		];

	}

}
?>
