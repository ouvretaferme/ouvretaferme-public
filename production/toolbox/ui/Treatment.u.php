<?php
namespace toolbox;

/**
 * Le registre phytosanitaire, sous l'onglet Ferme du menu (planche pf-l4-v3, contrat du lot L4', sorti de la Boîte à
 * outils le 18/12/2026).
 *
 * Trois états : aucun produit de traitement, et l'écran accueille (`getStart()`) ; une année sans traitement, et le
 * bloc vide (`getEmptyYear()`) ; sinon le carnet de l'année civile, mois par mois. Au-dessus du carnet, une fois, la
 * carte qui propose de faire d'un matériel noté sur des traitements le produit qu'il était.
 *
 * L'en-tête porte l'année, comme les autres pages de la production, et les onglets Traitements et Produits.
 * Sous les onglets, la ligne de gestes porte « Saisir un traitement », la recherche et les téléchargements, qui
 * valent pour l'année ouverte (`getNav()`).
 */
class TreatmentUi {

	public function __construct() {

		\Asset::css('toolbox', 'toolbox.css');
		\Asset::css('toolbox', 'treatment.css');
		\Asset::js('toolbox', 'treatment.js');

	}

	public static function url(\structure\Structure $eStructure, array $state = []): string {
		return '/ferme/'.$eStructure['id'].'/outils/traitement'.($state === [] ? '' : '?'.http_build_query($state));
	}

	/**
	 * L'état du carnet (année, recherche), celui que ses liens gardent et que le panneau « + Produit »
	 * réémet pour que le carnet revienne tel qu'il était.
	 */
	public static function getState(int $year, \Search $search): array {

		return array_filter([
			'year' => $year,
			'plant' => $search->get('plant')->empty() ? NULL : $search->get('plant')['id'],
			'tool' => $search->get('tool')->empty() ? NULL : $search->get('tool')['id'],
			'without' => $search->get('without', FALSE) ? 1 : NULL,
			'missing' => $search->get('missing', FALSE) ? 1 : NULL,
		], fn($value) => $value !== NULL);

	}

	public static function urlComplete(\structure\Structure $eStructure, array $state, \series\Task $eTask): string {
		return '/toolbox/treatment:complete?'.http_build_query(['id' => $eStructure['id']] + $state + ['ids' => [$eTask['id']]]);
	}

	/**
	 * L'en-tête du registre : l'année à côté du titre, comme la saison du plan des parcelles. La recherche passe dans la
	 * ligne de gestes sous les onglets (`getNav()`), et l'ajout d'un produit dans l'onglet « Produits » (demandes du 18/12/2026).
	 * Sans produit, l'accueil n'a pas d'année.
	 */
	public function getHeader(\structure\Structure $eStructure, array $years, int $year, \Search $search, bool $start): string {

		if($start) {
			return \main\DesignUi::getPageHeader(s("Registre phytosanitaire"));
		}

		$state = self::getState($year, $search);

		$choices = array_map(fn(int $yearListed) => [
			'url' => self::url($eStructure, ['year' => $yearListed] + $state),
			'label' => s("Année {value}", $yearListed),
			'selected' => ($yearListed === $year),
		], $years);

		return \main\DesignUi::getPageHeader(
			s("Registre phytosanitaire"),
			season: new \main\DesignUi()->getSeason(s("Année {value}", $year), $choices, title: s("Changer d'année"))
		);

	}

	/**
	 * La recherche du registre, en champ ouvert dans la ligne de gestes comme celle de l'Approvisionnement
	 * (`series\HeaderUi::getSeedlingOmnibox()`), sous les noms que la page lit : l'espèce et le produit se cherchent à la
	 * frappe par `treatment:query`, « Produit à renseigner » est une puce. L'année et le filtre « À compléter » restent
	 * dans l'adresse, hors jeton : l'une se change à côté du titre, l'autre par sa tuile.
	 */
	public function getOmnibox(\structure\Structure $eStructure, int $year, \Search $search): string {

		return \main\OmniboxUi::getFromSearch(
			self::getSearchQuery($search),
			self::getSearchFields($search),
			self::urlSearch($eStructure, $year, $search),
			placeholder: s("Espèce, produit..."),
			suggestionsUrl: '/toolbox/treatment:query',
			suggestionsBody: ['id' => $eStructure['id']] + array_intersect_key(self::getState($year, $search), ['year' => TRUE, 'missing' => TRUE]),
			folded: FALSE,
			class: 'util-omnibox-lg'
		);

	}

	// L'adresse que la recherche complète de ses jetons : l'année et le filtre « À compléter », que l'omnibox ne porte pas.
	public static function urlSearch(\structure\Structure $eStructure, int $year, \Search $search): string {
		return self::url($eStructure, ['year' => $year] + ($search->get('missing', FALSE) ? ['missing' => 1] : []));
	}

	// La page range l'espèce et le produit en éléments, que l'adresse porte par leur id.
	public static function getSearchQuery(\Search $search): \Search {

		return new \Search([
			'plant' => $search->get('plant')->empty() ? NULL : $search->get('plant')['id'],
			'tool' => $search->get('tool')->empty() ? NULL : $search->get('tool')['id'],
			'without' => $search->get('without', FALSE) ? '1' : NULL,
		]);

	}

	/**
	 * @param ?\Closure $searchPlant Les espèces de la structure qui répondent au texte tapé, `[id => nom]`, que seule la
	 *                              route fournit, comme `$searchTool` pour les produits de traitement.
	 */
	public static function getSearchFields(\Search $search, ?\Closure $searchPlant = NULL, ?\Closure $searchTool = NULL): array {

		$ePlant = $search->get('plant');
		$eTool = $search->get('tool');

		return [
			[
				'name' => 'plant',
				'group' => s("Espèce"),
				'search' => $searchPlant ?? fn(string $query) => [],
				'values' => $ePlant->empty() ? [] : [$ePlant['id'] => $ePlant['name']],
			],
			[
				'name' => 'tool',
				'group' => s("Produit"),
				'search' => $searchTool ?? fn(string $query) => [],
				'values' => $eTool->empty() ? [] : [$eTool['id'] => $eTool['name']],
			],
			[
				'name' => 'without',
				'group' => s("À renseigner"),
				'values' => ['1' => s("Produit à renseigner")],
				'chips' => TRUE,
			],
		];

	}

	/**
	 * « Saisir un traitement » ouvre le panneau « Nouvelle intervention » du planning sur un traitement
	 * fait aujourd'hui ; la série ou l'espèce s'y choisit. À son enregistrement, le registre se recharge
	 * (`treatment:doCreate`).
	 */
	protected function getCreate(\structure\Structure $eStructure, \work\Action $eAction): string {
		return \main\DesignUi::getCreateButton(self::urlCreate($eStructure, $eAction), s("Saisir un traitement"));
	}

	protected static function urlCreate(\structure\Structure $eStructure, \work\Action $eAction): string {
		return \planning\TaskCreateUi::url($eStructure, 'taskWeek', \Clock::week(), $eAction, status: \series\Task::DONE, origin: 'registre');
	}

	/**
	 * Une année sans traitement, recherche vide : le bloc vide seul, avec « Saisir un traitement » pour qui peut saisir au
	 * planning (demande du 19/12/2026). Sans rien à chercher ni à télécharger, la ligne de gestes n'est pas posée ; le
	 * sélecteur de l'année reste dans l'en-tête.
	 */
	public function getEmptyYear(\structure\Structure $eStructure, \work\Action $eAction, int $year): string {

		if($eAction->empty() or $eStructure->canPlanning() === FALSE) {
			$button = '';
		} else {
			$button = '<a href="'.self::urlCreate($eStructure, $eAction).'" class="btn btn-primary">'.\Asset::icon('plus-circle').' '.s("Saisir un traitement").'</a>';
		}

		return \main\DesignUi::getBlockEmpty(s("Vous n'avez pas encore noté de traitement phytosanitaire en {value}", $year), buttons: $button);

	}

	/**
	 * L'accueil d'une structure sans produit de traitement (planche pf-l4-v2, `accueil`). Son bouton
	 * ouvre le carnet de l'année, vide : les produits s'ajoutent depuis l'onglet Produits ou depuis un traitement.
	 *
	 * Il dit ce qu'est le registre et son cadre légal (demandes du 19/12/2026 et du 20/12/2026). Le cadre se lit dans le
	 * règlement (CE) 1107/2009, article 67, et l'arrêté du 24 décembre 2025, articles 3 et 4, qui reporte le format
	 * électronique au 1er janvier 2027 et porte la conservation à cinq ans. L'affiche ne porte pas d'outils, comme celle
	 * des semences et plants (`series\CultivationUi::getSeedlingWaiting()`).
	 */
	public function getStart(\structure\Structure $eStructure): string {

		$content = '<p>'.s("Tout utilisateur professionnel de produits phytopharmaceutiques doit tenir un registre de ses traitements, avec pour chacun le produit, la date, la dose, la zone et la culture.").'</p>';
		$content .= '<p>'.s("À partir du 1er janvier 2027, vous devez tenir le registre au format électronique, lisible par un logiciel, et le conserver cinq ans au moins.").'</p>';

		return \main\DesignUi::getStartPoster(
			title: s("Le registre phytosanitaire"),
			word: s("registre phytosanitaire"),
			content: $content,
			buttons: '<a href="'.self::url($eStructure, ['year' => \Clock::year()]).'" class="btn btn-primary btn-xl">'.s("Ouvrir le registre").'</a>',
			friend: 'coccinelle-rouge',
			friendAbove: TRUE
		);

	}

	/**
	 * La ligne de gestes au-dessus du carnet, comme celle de l'Approvisionnement de Semences et plants
	 * (`series\HeaderUi::getSeedlingGestures()`, demande du 18/12/2026) : « Saisir un traitement » en tête, en bouton de
	 * création comme « Nouvelle série » du Plan de culture (`series\HeaderUi`, `DesignUi::getCreateButton()`), la
	 * recherche, puis les téléchargements, qui valent pour l'année ouverte et sa recherche. Les onglets restent en tête de
	 * l'écran (`getTabs()`).
	 */
	public function getNav(\structure\Structure $eStructure, \work\Action $eAction, int $year, \Search $search): string {

		$create = ($eAction->empty() or $eStructure->canPlanning() === FALSE) ? '' : $this->getCreate($eStructure, $eAction);

		return \main\DesignUi::getGesturesBar(
			'',
			$this->getOmnibox($eStructure, $year, $search),
			$this->getDownload($eStructure, self::getState($year, $search), $year),
			start: $create
		);

	}

	/**
	 * Le registre en PDF et le carnet en CSV, du plus ancien au plus récent, les traitements notés à la
	 * semaine à la place de leur semaine. Les deux suivent l'année et la recherche.
	 */
	protected function getDownload(\structure\Structure $eStructure, array $state, int $year): string {

		$arguments = http_build_query(['id' => $eStructure['id']] + $state);

		$urlPdf = 'href="/toolbox/treatment:downloadPdf?'.$arguments.'" data-ajax-download="'.encode(TreatmentPdfUi::getFilename($year)).'" data-waiter="'.s("Création en cours").'" data-waiter-timeout="8"';

		// Un export de données demande de gérer la structure : sans ce droit, le PDF reste, seul.
		if($eStructure->canManage() === FALSE) {
			return '<a '.$urlPdf.' class="btn btn-outline-secondary">'.\main\DesignUi::getGestureLabel('file-pdf', s("PDF")).'</a>';
		}

		$h = '<a data-dropdown="bottom-end" class="btn btn-outline-secondary dropdown-toggle">'.\main\DesignUi::getGestureLabel('download', s("Télécharger")).'</a>';
		$h .= '<div class="dropdown-list">';

			$h .= '<a '.$urlPdf.' class="dropdown-item">';
				$h .= \Asset::icon('file-pdf').' '.s("Format PDF");
			$h .= '</a>';

			$h .= '<a href="/toolbox/treatment:exportCsv?'.$arguments.'" class="dropdown-item" data-ajax-download data-waiter>';
				$h .= \Asset::icon('filetype-csv').' '.s("Format légal");
			$h .= '</a>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les colonnes du registre phytopharmaceutique pour un traitement de surfaces, sous leurs noms standard et dans l'ordre de
	 * l'annexe de la notice du ministère (partie A). Celles que le carnet ne sait pas remplir restent présentes et vides, pour
	 * qu'un logiciel qui lit le fichier y trouve toujours le même schéma.
	 */
	public function getExportHeader(): array {

		return [
			'idTraitement',
			'idIntervention',
			'siretApplicateur',
			'siretBeneficiaire',
			'nomProduit',
			'numeroAMMProduit',
			'dateIntervention',
			'heureDebut',
			'heureFin',
			'delaiRentree',
			'doseProduitValeur',
			'doseProduitUnite',
			'volumeDeBouillie',
			'uniteBouillie',
			'usageCible',
			'modeApplication',
			'surfaceTraitee',
			'surfaceUnite',
			'numIlot',
			'numParcelle',
			'codeCommuneInsee',
			'coordonneesGps',
			'cultureOepp',
			'codeBbch',
			'modeDeConduite',
			'commentaire',
		];

	}

	/**
	 * Le registre en CSV : une ligne par traitement de l'année, avec ou sans jour, du plus ancien au plus récent, dans les
	 * formats de la notice (date JJ/MM/AAAA, décimale au point, coordonnées WGS84 en degrés décimaux).
	 *
	 * Une date qui manque laisse sa cellule vide, que le format de la notice ne permet pas de remplir d'un texte, et se signale
	 * en tête du commentaire. La conduite et le point ne manquent jamais, ni le SIRET d'une structure juridique établie en
	 * France : l'export ne sort pas sans eux (`TreatmentLib::isComplete()`). La surface d'une série pas encore placée n'est qu'un ordre de grandeur, que l'écran
	 * atténue : un tableur ne le montrerait pas, elle reste donc vide.
	 */
	public function getExport(\structure\Structure $eStructure, \Collection $cTask): array {

		$output = [];

		foreach($cTask->reverse(preserveKeys: TRUE) as $eTask) {

			$eToolPhyto = $eTask['eToolPhyto'];
			$dose = $eToolPhyto->empty() ? NULL : ($eTask['treatment']['dose'] ?? NULL);
			$water = ($eToolPhyto->empty() or $eToolPhyto['routineValue']['readyToUse']) ? NULL : ($eTask['treatment']['water'] ?? NULL);
			$amm = $eToolPhyto->empty() ? '' : ($eToolPhyto['routineValue']['amm'] ?? '');

			$comments = [];

			if($eTask['doneDate'] === NULL) {
				$comments[] = s("Date à compléter, {value}.", self::getDone($eTask));
			}

			if($eTask['crops'] === []) {
				$comments[] = s("Culture à compléter.");
			}

			if($eToolPhyto->empty()) {
				$comments[] = s("Produit à compléter.");
			} else if($amm === '') {
				$comments[] = s("AMM à compléter.");
			}

			if($eTask['description'] !== NULL) {
				$comments[] = $eTask['description'];
			}

			// Une ligne par culture traitée et par dénomination du référentiel (`TreatmentLib::getCrops()`), qui partagent
			// l'intervention : `idTraitement` les distingue par leur rang.
			$crops = ($eTask['crops'] === []) ? [['name' => '', 'area' => $eTask['areaPlanned'] ? NULL : $eTask['area']]] : $eTask['crops'];

			foreach($crops as $position => $crop) {

				$output[] = [
					(count($crops) === 1) ? (string)$eTask['id'] : $eTask['id'].'-'.($position + 1),
					(string)$eTask['id'],
					$eStructure['siret'] ?? '',
					'',
					$eToolPhyto->empty() ? '' : $eToolPhyto['name'],
					$amm,
					// Pas `\util\DateUi::numeric()`, qui suit la langue de l'utilisateur : la notice fixe JJ/MM/AAAA.
					($eTask['doneDate'] === NULL) ? '' : implode('/', array_reverse(explode('-', $eTask['doneDate']))),
					self::getTime($eTask['treatmentStart']),
					self::getTime($eTask['treatmentStop']),
					// Le délai se saisit en heures, la notice l'écrit HH:MM.
					($eTask['treatmentReentry'] === NULL) ? '' : sprintf('%02d:00', $eTask['treatmentReentry']),
					self::getNumber($dose, 4),
					($dose === NULL) ? '' : $eTask['unit'],
					self::getNumber($water, 4),
					($water === NULL) ? '' : 'L/ha',
					'',
					implode(', ', $eTask['cTool']->getColumn('name')),
					self::getNumber($crop['area'], 2),
					($crop['area'] === NULL) ? '' : 'm2',
					'',
					'',
					'',
					($eTask['point'] === NULL) ? '' : sprintf('%.5F ; %.5F', $eTask['point'][0], $eTask['point'][1]),
					// La notice demande la culture au référentiel du ministère (« Laitue pommée »), que le nom d'une série précise à sa façon (« Batavia PC »).
					$crop['name'],
					($eTask['treatmentBbch'] === NULL) ? '' : sprintf('%02d', $eTask['treatmentBbch']),
					match($eTask['organic']) {
						TRUE => 'Oui',
						FALSE => 'Non',
						NULL => '',
					},
					implode(' ', $comments),
				];

			}

		}

		return $output;

	}

	// La base rend une heure avec ses secondes, la notice l'écrit HH:MM.
	private static function getTime(?string $time): string {
		return ($time === NULL) ? '' : substr($time, 0, 5);
	}

	// La notice écrit ses nombres au point (9999.9999), là où `\util\TextUi::csvNumber()` rend la virgule d'un tableur français.
	private static function getNumber(int|float|null $number, int $precision): ?string {
		return ($number === NULL) ? NULL : (string)round($number, $precision);
	}

	/**
	 * La carte de reprise (arbitrage Q4 A de la planche pf-l4-v2, dessinée en v3 `b-reprise`) :
	 * « Oui » ouvre le matériel en produit de traitement, la recherche dans le catalogue déjà tapée à
	 * son nom ; « Non, c'est un matériel » retire la carte, qui ne revient plus pour lui.
	 */
	public function getReprise(\work\Tool $eTool): string {

		if($eTool->empty()) {
			return '';
		}

		$content = '<p>'.p("Vous l'avez noté comme matériel sur {value} traitement. Retrouvez-le dans le catalogue E-Phy, et ce traitement aura son produit et sa dose.", "Vous l'avez noté comme matériel sur {value} traitements. Retrouvez-le dans le catalogue E-Phy, et ces traitements auront leur produit et leur dose.", $eTool['tasks']).'</p>';
		$content .= '<div class="treatment-buttons">';
			$content .= '<a href="/work/tool:update?structure='.\structure\Structure::getConnected()['id'].'&id='.$eTool['id'].'&routineName=phyto&origin=treatment" class="btn btn-outline-primary">'.s("Oui, c'est un produit").'</a>';
			$content .= '<a data-ajax="/work/tool:doRefusePhyto" post-structure="'.\structure\Structure::getConnected()['id'].'" post-id="'.$eTool['id'].'" post-phyto-refused="1" class="btn btn-outline-primary">'.s("Non, c'est un matériel").'</a>';
		$content .= '</div>';

		return '<div id="treatment-reprise">'.\main\DesignUi::getAccentCard('todo', NULL, s("{value} est-il un produit de traitement ?", encode($eTool['name'])), $content).'</div>';

	}

	/**
	 * Les onglets de tête du registre, premier contenu de l'écran comme ceux du plan des parcelles (`map\PlanUi::getViews()`) :
	 * les traitements et la liste des produits de traitement (demandes du 18/12/2026). La liste des produits s'ouvre sous
	 * `canManage()`, sans ce droit le registre n'a pas d'onglet.
	 */
	public static function getTabs(\structure\Structure $eStructure, string $selected): string {

		if($eStructure->canManage() === FALSE) {
			return '';
		}

		$tabs = [
			'treatments' => [self::url($eStructure), s("Traitements")],
			'products' => [\work\ToolUi::urlManage($eStructure, 'phyto'), s("Produits phytosanitaires")],
		];

		$h = '';

		foreach($tabs as $tab => [$url, $label]) {
			$h .= '<a href="'.$url.'" class="tab-item '.($tab === $selected ? 'selected' : '').'">'.$label.'</a>';
		}

		return \main\DesignUi::getPageTabs($h);

	}

	/**
	 * L'erreur de l'export au format légal tant qu'il manque une information : ce qui manque, en une phrase. La tuile À compléter
	 * filtre le carnet sur les traitements à qui elle manque.
	 */
	public static function getMissingError(array $missing): string {

		$parts = [];

		if($missing['siret']) {
			$parts[] = s("le SIRET de la structure");
		}

		if($missing['organic'] > 0) {
			$parts[] = s("le statut bio de la structure");
		}

		if($missing['cZone']->notEmpty()) {
			$parts[] = p("le tracé d'une parcelle sur la carte", "le tracé de {value} parcelles sur la carte", $missing['cZone']->count());
		}

		if($missing['cTaskUnplaced']->notEmpty()) {
			$parts[] = p("le lieu d'un traitement", "le lieu de {value} traitements", $missing['cTaskUnplaced']->count());
		}

		$last = array_pop($parts);
		$list = ($parts === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $parts), 'last' => $last]);

		return s("Complétez {value} pour exporter au format légal.", $list);

	}

	/**
	 * Le bloc du carnet : la tuile À compléter et les traitements mois par mois, avec la barre qui agit sur les
	 * traitements cochés. C'est lui que l'enregistrement d'un produit remplace.
	 */
	public function getBook(\structure\Structure $eStructure, int $year, \Search $search, array $tasksByMonth, ?array $missing): string {

		$state = self::getState($year, $search);

		$h = '<div id="treatment-book"'.($eStructure->canPlanning() ? ' data-batch="#batch-treatment"' : '').'>';

			$h .= $this->getFigures($eStructure, $state, $missing);
			$h .= $this->getMonths($eStructure, $state, $year, $tasksByMonth);
			$h .= $this->getBatch($eStructure, $state);

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les traitements cochés se complètent ensemble, leur jour, puis le même produit et le même traitement, par le
	 * panneau de « + Produit » (`complete()`), ou se suppriment comme au planning, dont l'action recharge la page et garde donc l'onglet d'année.
	 */
	protected function getBatch(\structure\Structure $eStructure, array $state): string {

		if($eStructure->canPlanning() === FALSE) {
			return '';
		}

		$form = new \util\FormUi();

		$menu = $form->hidden('id', $eStructure);

		foreach($state as $name => $value) {
			$menu .= $form->hidden($name, $value);
		}

		$menu .= '<a data-ajax-submit="/toolbox/treatment:complete" data-ajax-method="get" class="batch-item">';
			$menu .= \Asset::icon('pencil');
			$menu .= '<span>'.s("Compléter").'</span>';
		$menu .= '</a>';

		$danger = '<a data-ajax-submit="/series/task:doDeleteCollection" post-structure="'.$eStructure['id'].'" data-confirm="'.s("Supprimer ces traitements du registre et du planning ?").'" class="batch-item batch-item-delete">';
			$danger .= \Asset::icon('trash');
			$danger .= '<span>'.s("Supprimer").'</span>';
		$danger .= '</a>';

		return \util\BatchUi::group('batch-treatment', $menu, $danger, title: s("Pour les traitements sélectionnés"));

	}

	/**
	 * La tuile À compléter, sur le modèle de celles des factures (`selling\InvoiceUi::getFigures()`) : l'intitulé en tête,
	 * la valeur qui porte son unité. Elle compte les traitements à qui il manque le jour, le lieu, le produit, la dose ou
	 * la surface, ou ce que l'export attend (`TreatmentLib::getExportMissing()`) et filtre le carnet sur eux ; ouverte,
	 * elle ramène au carnet entier. Elle n'est posée que s'il en manque, et le carnet n'a pas de tuile qui le compte
	 * (demandes du 18/12/2026).
	 *
	 * Le SIRET manque à la structure, pas au traitement : il a sa tuile à côté du compte, qu'il explique à lui seul quand
	 * aucune ligne ne montre rien à compléter.
	 */
	public function getFigures(\structure\Structure $eStructure, array $state, ?array $missing): string {

		if($missing === NULL) {
			return '';
		}

		$selected = isset($state['missing']);

		// order comme À facturer : la tuile attend un geste, et todo se perdrait dans la teinte de l'univers. Elle le garde
		// une fois le filtre posé, puisque les traitements qu'elle compte restent à compléter. Le filtre posé, elle prend en
		// plus le filet de la tuile choisie (demandes du 20/12/2026).
		$tiles = [\main\DesignUi::getFigure(
			p("{value} traitement", "{value} traitements", $missing['count']),
			s("À compléter"),
			self::url($eStructure, $selected ? array_diff_key($state, ['missing' => TRUE]) : $state + ['missing' => 1]),
			'order',
			labelTop: TRUE,
			selected: $selected
		)];

		if($missing['siret']) {
			$tiles[] = \main\DesignUi::getFigure(
				s("À renseigner"),
				s("SIRET"),
				'/structure/structure:updateLegal?id='.$eStructure['id'],
				'order',
				s("Pour tous les traitements"),
				labelTop: TRUE
			);
		}

		return \main\DesignUi::getFigures($tiles);

	}

	/**
	 * Tous les traitements de l'année, du plus récent au plus ancien, un bloc par mois comme les mois du
	 * tableau de la banque. Les cases à cocher de tous les mois restent dans le même `#treatment-book`,
	 * que la barre de sélection lit en entier. Pour qui voit les cases des lignes, le nom du mois porte celle
	 * qui les coche toutes, comme la tête d'une livraison de la boutique (`shop\DateUi::getDeckGroup()`).
	 *
	 * Un mois est un bloc au bureau (`util-deck`), et au téléphone un groupe de la liste (`util-list-cards`), où l'appui
	 * long coche une ligne sans montrer sa case (`\main\DesignUi::getListPress()`). Aucune ligne n'y glisse : son menu n'a
	 * que des pages à ouvrir.
	 */
	public function getMonths(\structure\Structure $eStructure, array $state, int $year, array $tasksByMonth): string {

		if($tasksByMonth === []) {

			if(isset($state['missing'])) {
				return \main\DesignUi::getEmpty(s("Aucun traitement à compléter en {value}.", $year));
			} else if(isset($state['without'])) {
				return \main\DesignUi::getEmpty(s("Tous les traitements de {value} ont leur produit.", $year));
			} else {
				return \main\DesignUi::getEmpty(s("Aucun traitement noté en {value}.", $year));
			}

		}

		$write = $eStructure->canPlanning();

		$h = '<div class="treatment-months">';

			foreach($tasksByMonth as $month => $cTask) {

				$title = mb_ucfirst(\util\DateUi::textual($month.'-01', \util\DateUi::MONTH_YEAR)).' '.\main\DesignUi::getCounter($cTask->count(), class: 'util-table-stack-card-only');

				if($write) {
					$title = new \util\FormUi()->checkbox(NULL, attributes: [
						'class' => 'batch-all batch-all-group',
						'onclick' => 'ToolboxTreatment.toggleMonthSelection(this)',
						'callbackLabel' => fn(string $input) => $input.' '.$title
					]);
				}

				$h .= '<div class="util-deck util-table-stack util-table-stack-compact util-list-cards treatment-month"'.($write ? ' '.\main\DesignUi::getListPress() : '').'>';
					$h .= \main\DesignUi::getDeckHeadVisual('', $title, '<span class="util-table-stack-table-only">'.p("{value} traitement", "{value} traitements", $cTask->count()).'</span>', attributes: ['class' => 'util-table-title treatment-month-title']);
					$h .= $this->getRows($eStructure, $state, $cTask);
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une ligne par traitement. La ligne porte des gestes (la case, le jour, le produit, la roue),
	 * donc elle ne mène nulle part elle-même. Le produit vient avant la surface, pour que sa colonne
	 * s'aligne d'un bloc à l'autre. Sans le droit du planning, que demandent les actions de la barre,
	 * la ligne perd sa case (`treatment-row-read`).
	 *
	 * Au téléphone, elle tient en deux rangées et ouvre le menu de sa roue : la culture et le jour, puis ce qui a été
	 * appliqué. Le lieu, la description, le matériel et la dose se lisent alors dans la fiche de l'intervention ou de la
	 * série, que ce menu ouvre. Une troisième rangée ne vient que pour ce qui reste à compléter.
	 */
	protected function getRows(\structure\Structure $eStructure, array $state, \Collection $cTask): string {

		$form = new \util\FormUi();
		$write = $eStructure->canPlanning();

		$h = '';

		foreach($cTask as $eTask) {

			// Filtré sur « À compléter », ce qui manque se dit sous la culture et se complète par son bouton (`getMissing()`) :
			// sa colonne ne porte que le tiret, et la semaine d'un traitement sans jour n'ouvre plus son choix.
			$taskMissing = isset($state['missing']) ? $eTask['exportMissing'] : [];

			$h .= '<div id="treatment-task-'.$eTask['id'].'" class="util-table-row util-deck-row util-table-stack-lead util-table-row-open treatment-row'.($write ? '' : ' treatment-row-read').'">';
				if($write) {
					$h .= \main\DesignUi::getCheckbox('label', $form->inputCheckbox('batch[]', $eTask['id'], ['oninput' => 'ToolboxTreatment.changeSelection()']), 'batch-checkbox treatment-row-select');
				}
				$h .= '<div class="util-table-stack-lead-cell treatment-row-vignette">'.($eTask['plant']->notEmpty() ? \plant\PlantUi::getVignette($eTask['plant'], '2rem') : '').'</div>';
				$h .= '<div class="treatment-row-culture">'.$this->getCulture($eTask).'</div>';
				$h .= '<div class="util-table-stack-action treatment-row-date">'.(isset($taskMissing['day']) ? self::getDone($eTask) : $this->getDate($eTask)).'</div>';
				$h .= '<div class="util-table-stack-action treatment-row-actions">'.$this->getActions($eTask).'</div>';
				$h .= $this->getApplication($eStructure, $state, $eTask, $taskMissing);
				$h .= isset($state['missing']) ? $this->getMissing($eStructure, $state, $eTask) : '';
			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * Ce qui a été appliqué, le produit, la quantité et la surface : une colonne chacun au bureau, une phrase au téléphone,
	 * où ce qui manque ne laisse pas de tiret.
	 */
	protected function getApplication(\structure\Structure $eStructure, array $state, \series\Task $eTask, array $taskMissing): string {

		$cells = [
			'product' => isset($taskMissing['product']) ? NULL : $this->getProduct($eTask),
			'quantity' => isset($taskMissing['area']) ? NULL : $this->getQuantity($eTask),
			'area' => isset($taskMissing['area']) ? NULL : $this->getArea($eTask),
		];

		// Sur une série qui n'est pas placée, le produit, la quantité et la surface ne sont qu'un ordre de grandeur.
		$muted = $eTask['areaPlanned'] ? ' color-muted' : '';

		$h = '<div class="util-table-stack-block util-table-stack-muted treatment-row-application">';

			$separator = '';

			foreach($cells as $name => $cell) {

				if($cell === NULL) {
					$h .= '<span class="treatment-row-'.$name.$muted.' util-table-stack-table-only">'.\util\TextUi::none().'</span>';
				} else if($cell !== '') {
					$h .= $separator.'<span class="treatment-row-'.$name.$muted.'">'.$cell.'</span>';
					$separator = '<span class="util-table-stack-card-only"> · </span>';
				}

			}

		$h .= '</div>';

		if($eTask['eToolPhyto']->empty() and isset($taskMissing['product']) === FALSE and $eTask->assertUpdate()) {
			$h .= '<div class="util-table-stack-block util-table-stack-answer treatment-row-product"><a href="'.self::urlComplete($eStructure, $state, $eTask).'" class="btn btn-sm btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Produit").'</a></div>';
		}

		return $h;

	}

	/**
	 * Sous la culture, dans le carnet filtré sur « À compléter », ce qui manque au registre pour la ligne
	 * (`TreatmentLib::getExportMissing()`) : le jour, le lieu, le produit, la dose et la surface nommés à l'encre d'erreur,
	 * qui les montre d'un coup d'œil (décidé le 2026-12-19), puis « Compléter », qui ouvre le panneau où chacun se pose
	 * (`complete()`). La parcelle se dessine sur la vue Carte du plan des parcelles, et non sur sa vue Plan : c'est là qu'elle
	 * se trace. Le statut bio se règle sur la structure. Le SIRET, qui manque alors à tous ses traitements, ne se redit pas
	 * à chaque ligne : il a sa tuile (`getFigures()`).
	 */
	protected function getMissing(\structure\Structure $eStructure, array $state, \series\Task $eTask): string {

		$taskMissing = array_diff_key($eTask['exportMissing'], ['siret' => TRUE]);

		if($taskMissing === []) {
			return '';
		}

		$button = fn(string $url, string $label, string $icon = 'plus-circle') => '<a href="'.$url.'" class="btn btn-sm btn-wrap btn-outline-primary">'.\Asset::icon($icon).' '.$label.'</a>';

		$names = array_intersect_key([
			'day' => s("Jour"),
			'place' => s("Lieu"),
			'product' => s("Produit"),
			'dose' => s("Dose"),
			'area' => s("Surface"),
		], $taskMissing);

		$h = '<div class="util-table-stack-block util-table-stack-answer treatment-buttons treatment-row-missing">';

			if($names !== []) {
				$h .= '<b class="util-text-state util-deck-accent-danger">'.implode(' · ', $names).'</b>';
				$h .= $button(self::urlComplete($eStructure, $state, $eTask), s("Compléter"), 'pencil');
			}

			foreach($taskMissing['cZone'] ?? [] as $eZone) {
				$h .= $button(\map\PlanUi::url($eStructure, $state['year'], \map\PlanUi::VIEW_MAP).'?zone='.$eZone['id'], s("Dessiner {value}", encode($eZone['name'])), 'pencil');
			}

			if(isset($taskMissing['organic'])) {
				$h .= $button(\structure\StructureUi::urlOrganic($eStructure), s("Statut bio"));
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La surface traitée, avec dessous la part de la série qui la donne, et « prévus » tant que la série n'est pas
	 * placée : la surface et la quantité qui en découle sont alors atténuées.
	 */
	protected function getArea(\series\Task $eTask): string {

		if($eTask['area'] === NULL) {
			return '';
		}

		$h = self::getAreaValue($eTask);

		if($eTask['areaPartial']) {
			$h .= ' <span class="util-annotation treatment-row-note util-table-stack-table-only">'.self::getAreaPart($eTask).'</span>';
		}

		if($eTask['areaPlanned']) {
			$h .= ' <span class="util-annotation treatment-row-note">'.s("prévus").'</span>';
		}

		return $h;

	}

	/**
	 * La surface traitée au m² près : une part de série tombe sur des décimales qu'aucun pulvérisateur ne mesure.
	 */
	public static function getAreaValue(\series\Task $eTask): string {
		return s("{value} m²", \util\TextUi::number((int)round($eTask['area'])));
	}

	public static function getAreaPart(\series\Task $eTask): string {
		return s("{part} % de {area} m²", ['part' => \util\TextUi::number($eTask['part'], NULL), 'area' => \util\TextUi::number($eTask['areaSeries'])]);
	}

	/**
	 * Le produit, et sous lui, au bureau, la dose et la bouillie qui donnent la quantité.
	 */
	protected function getProduct(\series\Task $eTask): string {

		if($eTask['eToolPhyto']->empty()) {
			return '';
		}

		$h = '<a href="'.\work\ToolUi::url($eTask['eToolPhyto']).'" class="util-table-row-name text-break">'.encode($eTask['eToolPhyto']['name']).'</a>';

		$dose = $this->getDose($eTask);

		if($dose !== '') {
			$h .= '<span class="util-annotation treatment-row-note util-table-stack-table-only">'.$dose.'</span>';
		}

		return $h;

	}

	protected function getQuantity(\series\Task $eTask): string {

		if($eTask['quantity'] === NULL) {
			return '';
		}

		return \series\TaskUi::getTreatmentQuantity($eTask['quantity'], $eTask['unit']);

	}

	/**
	 * « 2 kg/ha · 20 L/ha », sans bouillie pour un produit prêt à l'emploi, et rien sans dose.
	 */
	protected function getDose(\series\Task $eTask): string {

		$dose = $eTask['treatment']['dose'] ?? NULL;

		if($dose === NULL) {
			return '';
		}

		$h = \work\RoutineUi::getPhytoDose($dose, $eTask['unit']);

		$water = $eTask['treatment']['water'] ?? NULL;

		if($eTask['eToolPhyto']['routineValue']['readyToUse'] === FALSE and $water !== NULL) {
			$h .= ' · '.s("{value} L/ha", $water);
		}

		return $h;

	}

	/**
	 * L'état que le panneau réémet : celui du carnet, ou à la coche d'un traitement, d'où elle vient, la semaine où elle
	 * le fait et la série dont la fiche est ouverte, que la recoche reprend.
	 */
	public static function getCompleteState(?string $origin, ?string $week, \series\Series $eSeries, int $year, \Search $search): array {

		if($origin === NULL) {
			return self::getState($year, $search);
		}

		return array_filter([
			'origin' => $origin,
			'week' => $week,
			'series' => $eSeries->empty() ? NULL : $eSeries['id'],
		], fn($value) => $value !== NULL);

	}

	/**
	 * Le panneau « Traitement fait » de la coche d'un traitement incomplet (`$origin`), et « Compléter » du carnet, de
	 * sa barre comme de « + Produit » : une rangée de jours par traitement qui en attend un, le produit et la ligne de
	 * traitement du formulaire complet pour ceux qui le reçoivent (`$cTaskProduct`), et à la coche la surface traitée. Du
	 * carnet, un traitement seul reçoit aussi le lieu et la surface qui lui manquent.
	 * La roue garde « Modifier l'intervention » pour le reste.
	 */
	public function complete(\structure\Structure $eStructure, array $state, \Collection $cTask, \Collection $cTaskProduct, \series\Task $eTask, ?string $origin): \Panel {

		\Asset::css('toolbox', 'treatment.css');
		\Asset::js('toolbox', 'treatment.js');

		$uiTask = new \series\TaskUi();

		$form = new \util\FormUi();

		$many = ($cTask->count() > 1);

		$h = $form->openAjax('/toolbox/treatment:doComplete', ['autocomplete' => 'off', 'data-treatment-keep' => '']);

			$h .= $form->hidden('id', $eStructure);

			foreach($state as $name => $value) {
				$h .= $form->hidden($name, $value);
			}

			foreach($cTask as $eTaskSelected) {
				$h .= $form->hidden('ids[]', $eTaskSelected);
			}

			foreach($cTask as $eTaskSelected) {

				if($eTaskSelected['days'] !== NULL) {
					$h .= $this->getCompleteDays($form, $eTaskSelected, $many ? $this->getCompleteName($eTaskSelected) : s("Jour du traitement"));
				}

			}

			if($many) {
				$h .= '<div class="util-block-info">'.p("{value} traitement recevra ce produit.", "{value} traitements recevront ce produit.", $cTaskProduct->count()).'</div>';
			}

			// Du carnet, un traitement seul reçoit aussi le lieu et la surface qui lui manquent (`TreatmentLib::fillPlaced()`,
			// `missing`) ; à la coche, la surface se demande toujours, sans quoi il ne passe pas à fait.
			$place = ($origin === NULL and $many === FALSE and $eTask['placed'] === FALSE);
			$area = ($many === FALSE and ($origin !== NULL or in_array('area', $eTask['missing'], TRUE)));

			if($place) {
				$h .= $this->getCompletePlace($form, $eStructure, $eTask);
			}

			$surface = ($area and $eTask['series']->empty()) ? 'area' : NULL;

			$h .= $uiTask->getProductsGroup($form, $eTask);
			$h .= $uiTask->getTreatmentField($form, $eTask, $surface, unchanged: $many);

			// Le lieu d'une série la place, et lui donne sa surface : le panneau ne propose pas deux fois de la placer.
			if($area and $place === FALSE and $eTask['series']->notEmpty()) {
				$h .= $this->getCompleteArea($form, $eStructure, $eTask, $origin === NULL);
			}

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		if($origin !== NULL) {
			$title = s("Traitement fait");
		} else if($many) {
			$title = s("Compléter {value} traitements", $cTask->count());
		} else {
			$title = s("Compléter le traitement");
		}

		return new \Panel(
			id: 'panel-treatment-complete',
			title: $title,
			body: $h
		);

	}

	/**
	 * Les jours de la semaine du traitement, le jour proposé choisi d'avance : « Enregistrer » le confirme. Un jour à
	 * venir ne se choisit pas.
	 */
	protected function getCompleteDays(\util\FormUi $form, \series\Task $eTask, string $label): string {

		$proposed = $eTask['doneProposed']['date'] ?? NULL;

		if($proposed !== NULL and $eTask['days'][$proposed]['done'] === FALSE) {
			$proposed = NULL;
		}

		$choices = '';

		foreach($eTask['days'] as $date => $day) {

			$states = [];

			if($day['today']) {
				$states[] = 'today';
			}

			if($date === $proposed) {
				$states[] = 'selected';
			}

			if($day['done'] === FALSE) {
				$states[] = 'disabled';
			}

			$choices .= \main\DesignUi::getDay($date, NULL, $states, link: $day['done'] ? ['data-treatment-day' => $date] : []);

		}

		$h = $form->hidden('done['.$eTask['id'].']', $proposed);
		$h .= \main\DesignUi::getDays($choices, attributes: ['data-treatment-days' => '']);

		return $form->group($label, $h, ['data-wrapper' => 'done['.$eTask['id'].']']);

	}

	protected function getCompleteName(\series\Task $eTask): string {

		if($eTask['series']->notEmpty()) {
			$name = encode($eTask['series']['name']);
		} else if($eTask['plant']->notEmpty()) {
			$name = encode($eTask['plant']['name']);
		} else {
			$name = s("Hors série");
		}

		return $name.' · '.self::getDone($eTask);

	}

	/**
	 * Le lieu d'un traitement qui n'en a pas : le panneau de l'assolement place la série, ou le traitement hors série, puis
	 * recharge ce panneau, qui ne propose plus le lieu. Le carnet ne sait rien de ce lieu : le bouton fait recharger le
	 * carnet à la fermeture de ce panneau (`data-treatment-reload`, treatment.js), et « Enregistrer » le rend sans
	 * recharger (`doComplete`).
	 */
	protected function getCompletePlace(\util\FormUi $form, \structure\Structure $eStructure, \series\Task $eTask): string {

		$url = '/series/place:update?structure='.$eStructure['id'].($eTask['series']->notEmpty() ? '&series='.$eTask['series']['id'] : '&task='.$eTask['id']).'&close=reloadIgnoreCascade';

		$h = '<a href="'.$url.'" class="btn btn-outline-primary" data-treatment-reload>'.($eTask['series']->notEmpty() ? s("Placer la série") : s("Choisir le lieu")).'</a>';

		return $form->group(s("Lieu"), $h, ['data-wrapper' => 'place']);

	}

	/**
	 * La surface de la série, que l'export du registre reprend : une série qui n'a que sa surface prévue se place
	 * d'abord, et le panneau de l'assolement recharge ce panneau en se fermant, qui montre alors la surface. Ouvert du
	 * carnet (`$book`), le carnet se recharge aussi à la fermeture de ce panneau, comme après « Choisir le lieu ».
	 */
	protected function getCompleteArea(\util\FormUi $form, \structure\Structure $eStructure, \series\Task $eTask, bool $book): string {

		if($eTask['series']['area'] === NULL) {
			$h = '<a href="/series/place:update?structure='.$eStructure['id'].'&series='.$eTask['series']['id'].'&close=reloadIgnoreCascade" class="btn btn-outline-primary"'.($book ? ' data-treatment-reload' : '').'>'.s("Placer la série").'</a>';
		} else {

			$h = self::getAreaValue($eTask);

			if($eTask['areaPartial']) {
				$h .= ' <span class="util-annotation">'.self::getAreaPart($eTask).'</span>';
			}

		}

		return $form->group(s("Surface traitée"), $h, ['data-wrapper' => 'area']);

	}

	/**
	 * Un traitement noté à la semaine se précise d'un geste : la semaine elle-même ouvre le choix du
	 * jour, sans rien ajouter à la ligne. Le jour que `TaskLib::fillDoneProposed()` a déduit y est mis
	 * en avant. Au téléphone, il se précise par « Modifier l'intervention », dans le menu de la ligne.
	 */
	protected function getDate(\series\Task $eTask): string {

		if($eTask['doneDate'] !== NULL or $eTask->assertUpdate() === FALSE) {
			return self::getDone($eTask);
		}

		$eTask->expects(['doneProposed']);

		$proposed = $eTask['doneProposed']['date'] ?? NULL;
		$url = \util\FormUi::getQuickUrl($eTask);

		// Une enveloppe : enfant direct de util-table-stack-action, le lien couvrirait la ligne entière.
		$h = '<div>';
			$h .= '<a data-dropdown="bottom-start" class="util-quick util-table-row-name">'.self::getDone($eTask).'</a>';
			$h .= '<div class="dropdown-list dropdown-list-minimalist util-quick-dropdown">';
				$h .= '<div class="util-quick-form">';
					$h .= '<h4>'.s("Jour du traitement").'</h4>';
					$h .= '<div class="treatment-days">';

						for($day = 1; $day <= 7; $day++) {

							$date = week_date_day($eTask['doneWeek'], $day);

							$h .= '<a data-ajax="'.$url.'" post-structure="'.$eTask['structure']['id'].'" post-id="'.$eTask['id'].'" post-property="doneDate" post-done[date]="'.$date.'" class="btn '.($date === $proposed ? 'btn-white' : 'btn-outline-white').'">';
								$h .= '<span>'.\util\DateUi::getDayNameShort($day).'</span>';
								$h .= '<span>'.(int)substr($date, 8, 2).'</span>';
							$h .= '</a>';

						}

					$h .= '</div>';

				$h .= '</div>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le carnet se lit année par année : un traitement y est toujours de l'année de son onglet, qui n'a
	 * donc pas à s'écrire.
	 */
	public static function getDone(\series\Task $eTask): string {

		if($eTask['doneDate'] !== NULL) {
			return \util\DateUi::textual($eTask['doneDate'], \util\DateUi::DAY_MONTH);
		}

		return s("semaine {value}", week_number($eTask['doneWeek']));

	}

	protected function getCulture(\series\Task $eTask): string {

		$h = '';

		if($eTask['series']->notEmpty()) {
			$h .= '<div class="util-list-subject"><a href="'.\series\SeriesUi::url($eTask['series']).'" class="util-table-row-name">'.\series\SeriesUi::name($eTask['series']).'</a></div>';
			if($eTask['series']['cccPlace']->notEmpty()) {
				$h .= '<div class="util-annotation util-table-stack-table-only">'.new \series\CultivationUi()->displayPlaces($eTask['series']['use'], $eTask['series']['cccPlace']).'</div>';
			}
		} else if($eTask['plant']->notEmpty()) {
			$h .= '<div class="util-list-subject">'.encode($eTask['plant']['name']).'</div>';
		} else {
			$h .= '<div class="util-list-subject">'.s("Hors série").'</div>';
		}

		$h .= $this->getDescription($eTask);

		return $h;

	}

	/**
	 * Ce qui distingue deux traitements d'une même culture : la description de l'intervention, sur une
	 * ligne, puis le matériel employé. Rien quand l'intervention n'a ni l'un ni l'autre.
	 */
	protected function getDescription(\series\Task $eTask): string {

		$h = '';

		if($eTask['description'] !== NULL) {
			$h .= '<div class="util-annotation text-break util-table-stack-table-only">'.encode($eTask['description']).'</div>';
		}

		if($eTask['cTool']->notEmpty()) {
			$h .= '<div class="treatment-row-tools util-vignettes util-annotation util-table-stack-table-only">';
				foreach($eTask['cTool'] as $eTool) {
					$h .= \main\DesignUi::getVignette('span', \work\ToolUi::getVignette($eTool, '1.25rem', '1.25rem'), '<span>'.encode($eTool['name']).'</span>');
				}
			$h .= '</div>';
		}

		return $h;

	}

	protected function getActions(\series\Task $eTask): string {

		$items = '';

		if($eTask['series']->notEmpty()) {
			$items .= '<a href="'.\series\SeriesUi::url($eTask['series']).'" class="dropdown-item hide-md-up">'.s("Voir la série").'</a>'; // le CSS ne fait pas du nom du rang une entrée de sa roue
		}

		if($eTask['eToolPhyto']->notEmpty()) {
			$items .= '<a href="'.\work\ToolUi::url($eTask['eToolPhyto']).'" class="dropdown-item hide-md-up">'.s("Voir le produit").'</a>'; // ni de celui du produit
		}

		$items .= '<a href="'.\planning\TaskDetailUi::url($eTask).'" class="dropdown-item">'.s("Voir l'intervention").'</a>';
		if($eTask->assertUpdate()) {
			$items .= '<a href="/series/task:update?structure='.$eTask['structure']['id'].'&id='.$eTask['id'].'" class="dropdown-item">'.s("Modifier l'intervention").'</a>';
		}

		return \main\DesignUi::getGear($items, $this->getCompleteName($eTask), class: 'btn-sm', rowMenu: TRUE);

	}

}
?>
