<?php
namespace toolbox;

/**
 * Les produits autorisés (planche pf-catalogue-phyto, bancs q1-b et q2-b, arbitrés le
 * 29/09). Une barre de recherche en jetons, une famille par critère, puis la liste des produits
 * rangés par substance active.
 *
 * Le même écran a deux entrées : l'onglet Produits du registre phytosanitaire d'une structure, sous la liste de ses
 * produits (demande du 19/12/2026), et la rubrique Outils de la communauté (lot L5b de communaute), qui le sert sans
 * structure. `$page` est la page qui répond aux
 * suggestions et à la fiche, `$home` l'adresse de la liste quand elle n'est pas celle d'une structure,
 * et `$add` dit si la fiche propose d'ajouter le produit à ceux de la structure : la communauté
 * n'écrit rien, même pour un compte qui gère sa ferme.
 */
class CatalogUi {

	public function __construct(
		protected string $page = '/toolbox/catalog',
		protected ?string $home = NULL,
		protected bool $add = TRUE
	) {
		\Asset::css('toolbox', 'catalog.css');
		\Asset::css('work', 'routine.css');
	}

	/**
	 * Le catalogue d'une structure s'ouvre dans l'onglet Produits du registre pour qui gère ses produits
	 * (`work\ToolUi::urlManage()`). Un autre membre garde l'ancienne adresse, qui le sert seul : l'onglet lui est fermé.
	 */
	public static function url(\structure\Structure $eStructure, array $filters = [], array $changes = []): string {

		$url = $eStructure->canManage() ? \work\ToolUi::urlManage($eStructure, 'phyto') : self::urlAlone($eStructure);

		return self::addQuery($url, self::getQuery($filters, $changes));

	}

	/**
	 * L'onglet Produits, avec les paramètres d'une adresse du catalogue tels qu'ils sont arrivés.
	 */
	public static function urlManage(\structure\Structure $eStructure, array $query): string {
		return self::addQuery(\work\ToolUi::urlManage($eStructure, 'phyto'), $query);
	}

	protected static function urlAlone(\structure\Structure $eStructure): string {
		return ToolUi::url($eStructure).'/produits';
	}

	protected static function addQuery(string $url, array $query): string {
		return ($query === []) ? $url : $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query);
	}

	/**
	 * L'adresse de la liste à l'entrée de l'écran.
	 */
	protected function urlList(\structure\Structure $eStructure, array $filters = [], array $changes = []): string {

		if($this->home === NULL) {
			return self::url($eStructure, $filters, $changes);
		}

		return self::addQuery($this->home, self::getQuery($filters, $changes));

	}

	/**
	 * Les critères tels que l'adresse les porte. Le filtre bio s'y écrit toujours, même égal au défaut
	 * de la structure : le lien copié par une structure en bio et ouvert par une autre montre la même
	 * liste.
	 */
	protected static function getQuery(array $filters, array $changes): array {

		$values = [
			'plant' => ($filters['plant'] ?? new \reference\Plant())->empty() ? NULL : $filters['plant']['fqn'],
			'target' => $filters['target'] ?? NULL,
			'function' => $filters['function'] ?? NULL,
			'product' => ($filters['product'] ?? new \reference\Phyto())->empty() ? NULL : $filters['product']['amm'],
			'organic' => isset($filters['organic']) ? ($filters['organic'] ? '1' : '0') : NULL,
		];

		return array_filter($changes + $values, fn($value) => $value !== NULL);

	}

	/**
	 * La fiche porte l'espèce et la cible cherchées : un lien copié dans un sujet de la communauté
	 * rouvre la fiche sur elles, et celle d'un produit retiré mène aux produits autorisés à sa place.
	 */
	public function urlProduct(\structure\Structure $eStructure, \reference\Phyto $ePhyto, array $filters): string {

		if($ePhyto['tool'] !== NULL) {
			return \structure\StructureUi::url($eStructure).'/outil/'.$ePhyto['tool'];
		}

		return $this->page.':product?'.http_build_query([
			'id' => $eStructure->empty() ? NULL : $eStructure['id'],
			'amm' => $ePhyto['amm'],
			'plant' => $filters['plant']->empty() ? NULL : $filters['plant']['fqn'],
			'target' => $filters['target'],
		]);

	}

	/**
	 * Le catalogue servi seul, à qui l'onglet Produits du registre est fermé : sorti de la Boite à outils, il n'a plus
	 * d'étoile à épingler.
	 */
	public function getHeader(): string {

		return \main\DesignUi::getPageHeader(s("Catalogue E-Phy"));

	}

	/**
	 * L'accueil d'un outil que la structure n'a pas encore ouvert, comme les densités. Le bouton porte
	 * `open`, qui fait de la recherche un outil de la structure.
	 */
	public function getStart(\structure\Structure $eStructure): string {

		return \main\DesignUi::getStartPoster(
			title: s("Le catalogue E-Phy"),
			word: s("catalogue E-Phy"),
			content: '<p>'.s("Cherchez dans le catalogue des produits phytosanitaires autorisés en France ceux qui conviennent à vos cultures.").'</p>',
			buttons: '<a href="'.self::urlAlone($eStructure).'?open" class="btn btn-primary btn-xl">'.s("Ouvrir la recherche").'</a>',
			friend: 'flacon-loupe',
			tools: [
				['flower1', s("Par espèce et par cible"), s("les produits autorisés contre une maladie ou un ravageur"), 'production'],
				['capsule', s("Par produit ou par substance"), s("les doses et le délai avant récolte"), 'production'],
			],
			toolsLayout: 'cards',
			friendAbove: TRUE
		);

	}

	/**
	 * `$titled` pose le catalogue sous un titre, dans l'onglet Produits du registre, à la suite des produits de la
	 * structure : le nombre de produits trouvés passe alors un niveau en dessous. La recherche et le filtre bio forment
	 * la barre de boutons de l'écran, comme la recherche et les téléchargements du carnet (`TreatmentUi::getNav()`). Le
	 * filtre, plus large qu'un geste, laisserait le champ à son plancher sous le plafond de la recherche, vide comme
	 * rempli : la barre est large (`wide`) et le filtre tient le bord droit du tableau, comme celle des Interventions du
	 * planning.
	 */
	public function get(\structure\Structure $eStructure, array $filters, array $products, int $page, bool $titled = FALSE): string {

		$h = '<div id="catalog">';

			if($titled) {
				$h .= '<h2>'.s("Catalogue E-Phy").'</h2>';
			}

			$h .= \main\DesignUi::getGesturesBar('', $this->getSearch($eStructure, $filters), $this->getOrganicFilter($eStructure, $filters), wide: TRUE);

			$h .= $this->getProducts($eStructure, $filters, $products, $page, $titled);

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une seule barre pour les quatre familles (arbitrage Q1 B). Chaque critère posé est un jeton, qui
	 * mène à la page sans lui ; le placeholder s'efface dès le premier jeton, qui dit mieux que lui ce
	 * que la barre attend.
	 */
	protected function getSearch(\structure\Structure $eStructure, array $filters): string {

		$tokens = [];

		if($filters['plant']->notEmpty()) {
			$tokens[] = [
				'group' => s("Espèces"),
				'label' => $filters['plant']['name'],
				'value' => $filters['plant']['fqn'],
				'url' => $this->urlList($eStructure, $filters, ['plant' => NULL]),
			];
		}

		if($filters['target'] !== NULL) {
			$tokens[] = [
				'group' => s("Cibles"),
				'label' => $filters['target'],
				'url' => $this->urlList($eStructure, $filters, ['target' => NULL]),
			];
		}

		if($filters['function'] !== NULL) {
			$tokens[] = [
				'group' => s("Fonctions"),
				'label' => $filters['function'],
				'url' => $this->urlList($eStructure, $filters, ['function' => NULL]),
			];
		}

		if($filters['product']->notEmpty()) {
			$tokens[] = [
				'group' => s("Produits"),
				'label' => $filters['product']->getDisplayName(),
				'value' => $filters['product']['amm'],
				'url' => $this->urlList($eStructure, $filters, ['product' => NULL]),
			];
		}

		return \main\OmniboxUi::get(
			suggestionsUrl: $this->page.':query',
			// Les critères posés voyagent avec la saisie : une espèce restreint les cibles et les
			// produits proposés, et chaque suggestion mène à la page qui garde les autres.
			suggestionsBody: ($eStructure->empty() ? [] : ['id' => $eStructure['id']]) + self::getQuery($filters, []),
			tokens: $tokens,
			placeholder: ($tokens === []) ? s("Espèce, cible, produit...") : '',
			clear: $this->urlList($eStructure, $filters, ['plant' => NULL, 'target' => NULL, 'function' => NULL, 'product' => NULL]),
			class: 'util-omnibox-lg',
			singleByGroup: TRUE
		);

	}

	/**
	 * « Utilisables en bio » est posé d'office pour une structure en bio ou en conversion. Chaque choix
	 * mène à la page qui garde les critères de la recherche.
	 */
	protected function getOrganicFilter(\structure\Structure $eStructure, array $filters): string {

		$h = \main\DesignUi::getFilterOption(s("Tous les produits"), ['href' => $this->urlList($eStructure, $filters, ['organic' => '0'])], $filters['organic'] === FALSE);
		$h .= \main\DesignUi::getFilterOption(s("Utilisables en bio"), ['href' => $this->urlList($eStructure, $filters, ['organic' => '1'])], $filters['organic']);

		return \main\DesignUi::getFilterOptions($h);

	}

	/**
	 * Un groupe par substance active, du plus fourni au moins fourni (arbitrage Q2 B). Un produit à
	 * deux substances paraît dans les deux groupes ; le titre, lui, le compte une fois. La colonne du
	 * logo AB reste là quand le filtre bio est posé, où elle est pleine : c'est avec « Tous les
	 * produits » qu'elle distingue, et un tableau qui perd une colonne selon un filtre se relit mal.
	 * Sous 768 px, chaque ligne devient une carte (`util-table-stack`) de deux rangées : le nom du produit, avec le logo AB
	 * et la zone non traitée à son bout, puis l'usage, la dose et le délai, sous leurs intitulés, que la tête garde une fois
	 * pour toute la liste.
	 */
	protected function getProducts(\structure\Structure $eStructure, array $filters, array $products, int $page, bool $titled): string {

		if($products['count'] === 0) {
			return $this->getEmpty($eStructure, $filters);
		}

		$level = $titled ? 'h3' : 'h2';

		$h = '<'.$level.' class="mt-2">'.p("{value} produit", "{value} produits", $products['count']).'</'.$level.'>';

		$h .= '<div class="util-table util-table-hover util-table-stack util-table-stack-headed util-list-cards util-list-cards-subject-md-up catalog-products">';

			$h .= '<div class="util-table-head catalog-products-head">';
				$h .= '<div class="util-table-stack-headed-subject catalog-products-name">'.s("Produit").'</div>';
				$h .= '<div class="util-table-stack-table-only"></div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Usage").'</div>';
				$h .= '<div class="text-end catalog-products-dose">'.s("Dose").'</div>';
				$h .= '<div class="text-end catalog-products-delay">'.s("Avant récolte").'</div>';
			$h .= '</div>';

			foreach($products['groups'] as $group) {

				$h .= '<div class="util-table-title">';
					$h .= ($group['name'] === '') ? s("Substance non renseignée") : encode(self::getSubstanceName($group['name']));
					$h .= ' '.\main\DesignUi::getCounter($group['count'], class: 'ms-1');
				$h .= '</div>';

				foreach($group['cPhyto'] as $ePhyto) {
					$h .= $this->getProductRows($eStructure, $filters, $ePhyto);
				}

			}

		$h .= '</div>';

		$h .= \util\TextUi::pagination($page, $products['pages']);

		return $h;

	}

	/**
	 * Une recherche sans produit dit ce qu'elle cherchait, et propose chaque critère posé seul, le
	 * filtre bio gardé : c'est la combinaison qui ne rend rien, et chaque critère seul rend une liste
	 * (planche communaute-l5b-ephy, état vide). Un seul critère posé n'a pas d'autre sortie que le
	 * filtre bio, quand il l'est.
	 */
	protected function getEmpty(\structure\Structure $eStructure, array $filters): string {

		$ePlant = $filters['plant'];
		$target = ($filters['target'] === NULL) ? NULL : self::lowerFirst($filters['target']);

		// Le titre ne nomme l'espèce et la cible que lorsqu'elles sont tout ce qui est posé, sans quoi il
		// tairait le critère qui vide la liste.
		$plant = $ePlant->empty() ? NULL : encode(self::lowerFirst($ePlant['name']));
		$named = ($filters['function'] === NULL and $filters['product']->empty());

		if($named and $plant !== NULL and $target !== NULL) {
			$title = $filters['organic'] ?
				s("Aucun produit utilisable en bio contre {target} sur {plant}", ['target' => encode($target), 'plant' => $plant]) :
				s("Aucun produit autorisé contre {target} sur {plant}", ['target' => encode($target), 'plant' => $plant]);
		} else if($named and $plant !== NULL) {
			$title = $filters['organic'] ?
				s("Aucun produit utilisable en bio sur {plant}", ['plant' => $plant]) :
				s("Aucun produit autorisé sur {plant}", ['plant' => $plant]);
		} else if($named and $target !== NULL) {
			$title = $filters['organic'] ?
				s("Aucun produit utilisable en bio contre {target}", ['target' => encode($target)]) :
				s("Aucun produit autorisé contre {target}", ['target' => encode($target)]);
		} else {
			$title = s("Aucun produit autorisé ne répond à cette recherche");
		}

		$alone = [
			'plant' => $ePlant->empty() ? NULL : s("Tous les produits sur {value}", encode(self::lowerFirst($ePlant['name']))),
			'target' => ($target === NULL) ? NULL : s("Tous les produits contre {value}", encode($target)),
			'function' => ($filters['function'] === NULL) ? NULL : s("Tous les produits de la fonction {value}", encode(self::lowerFirst($filters['function']))),
			'product' => $filters['product']->empty() ? NULL : s("Tous les usages du produit {value}", encode($filters['product']->getDisplayName())),
		];

		$alone = array_filter($alone, fn($label) => $label !== NULL);

		$buttons = '';

		if(count($alone) > 1) {
			foreach($alone as $criterion => $label) {
				$changes = array_map(fn() => NULL, array_diff_key(['plant' => NULL, 'target' => NULL, 'function' => NULL, 'product' => NULL], [$criterion => NULL]));
				$buttons .= '<a href="'.$this->urlList($eStructure, $filters, $changes).'" class="btn btn-outline-primary">'.$label.'</a>';
			}
		}

		if($filters['organic']) {
			$buttons .= '<a href="'.$this->urlList($eStructure, $filters, ['organic' => '0']).'" class="btn btn-outline-primary">'.s("Aussi les produits non utilisables en bio").'</a>';
		}

		return '<div class="mt-2">'.\main\DesignUi::getBlockEmpty($title, buttons: $buttons).'</div>';

	}

	// « Mildiou », « Tomate » au milieu d'une phrase ; un sigle tout en capitales reste tel quel.
	protected static function lowerFirst(string $value): string {
		return (mb_strtoupper($value) === $value) ? $value : mb_strtolower(mb_substr($value, 0, 1)).mb_substr($value, 1);
	}

	/**
	 * Un produit en autant de lignes que de cultures E-Phy qui couvrent une espèce de la structure,
	 * chacune avec sa dose et son délai, le nom du produit et le logo AB sur la première seulement ;
	 * puis ses autres cultures en une ligne atténuée, doses et délais en plage (piste C de
	 * pf-catalogue-usage, « Vos cultures d'abord », validée le 29/09). Un produit qui ne
	 * couvre aucune culture de la structure tient dans cette seule ligne.
	 */
	protected function getProductRows(\structure\Structure $eStructure, array $filters, \reference\Phyto $ePhyto): string {

		$rows = [];
		$other = $ePhyto['cropsOther'];

		// La zone non traitée se dit une fois, sous le nom du produit : celle que tous ses usages partagent, ou celle de son
		// seul rang, en plage quand elle varie. Elle passe sur les rangs quand il y en a plusieurs et que les usages n'ont pas
		// tous la même, un usage sans zone comptant pour différent.
		if($ePhyto['zntWaterShared'] !== NULL) {
			$zntWaters = [$ePhyto['zntWaterShared'], $ePhyto['zntWaterShared']];
		} else if($ePhyto['crops'] === []) {
			$zntWaters = $other['zntWaters'];
		} else if(count($ePhyto['crops']) === 1 and $other['names'] === []) {
			$zntWaters = $ePhyto['crops'][0]['zntWaters'];
		} else {
			$zntWaters = NULL;
		}

		$zntWater = fn(array $values) => ($zntWaters === NULL) ? self::getZntWater($values) : NULL;

		foreach($ePhyto['crops'] as $crop) {

			$targets = self::getCropTargets($filters, $crop);

			$rows[] = [
				'image' => self::getCropVignette($filters, $crop),
				// Le premier rang a le nom du produit : un suivant sans cible ne dirait plus de quelle culture est sa dose.
				'usage' => self::getCrop($filters, $crop, isNamed: ($rows !== [] and $targets === NULL)),
				'targets' => $targets,
				'muted' => FALSE,
				'secondary' => self::getCropSecondary($filters, $crop, $zntWater($crop['zntWaters'])),
				'dose' => self::getDoses($crop['doses']),
				'harvestDelay' => self::getHarvestDelays($crop['harvestDelays']),
			];

		}

		if($other['names'] !== []) {

			$names = implode(' · ', array_map(fn($name) => encode(mb_strtolower(mb_substr($name, 0, 1)).mb_substr($name, 1)), $other['names']));

			$rows[] = [
				'image' => NULL,
				'usage' => ($rows === []) ? s("Sur {crops}", ['crops' => $names]) : s("Aussi sur {crops}", ['crops' => $names]),
				'targets' => NULL,
				'muted' => TRUE,
				'secondary' => $zntWater($other['zntWaters']),
				'dose' => ($other['doses'] === []) ? '' : '<span class="util-annotation">'.self::getDoses($other['doses']).'</span>',
				'harvestDelay' => ($other['harvestDelays'] === []) ? '' : '<span class="util-annotation">'.self::getHarvestDelays($other['harvestDelays']).'</span>',
			];

		}

		$url = $this->urlProduct($eStructure, $ePhyto, $filters);

		$h = '';

		// Chaque ligne du produit est le lien de sa fiche, comme les rangs des sujets suivis (FollowUi::getList()) : dans
		// une grille, le socle ne donne survol au bureau et chevron en carte qu'à un rang qui est lui-même un lien, et non
		// à un rang couvert par util-link-cover. Seule la première se prend au clavier, pour ne pas y faire passer
		// plusieurs fois le même produit. Les lignes d'un même produit forment un groupe, tenu par sa bande.
		$count = count($rows);

		foreach($rows as $position => $row) {

			if($count === 1) {
				$group = '';
			} else if($position === 0) {
				$group = ' util-table-group';
			} else {
				$group = ' util-table-group-sub';
			}

			$organic = ($position === 0 and $ePhyto['organic']) ? \structure\StructureUi::getOrganicLogo(\structure\Structure::YES, '1.25rem') : '';

			$h .= '<a href="'.$url.'" class="util-table-row catalog-products-row'.$group.'"'.(($position === 0) ? '' : ' tabindex="-1"').'>';
				$h .= '<div class="util-list-subject catalog-products-name">';
					if($position === 0) {
						$h .= '<span>';
							$h .= encode($ePhyto->getDisplayName());
							if($ePhyto['biocontrol']) {
								$h .= ' <span class="badge badge-outline badge-success">'.s("Biocontrôle").'</span>';
							}
							if($ePhyto['tool'] !== NULL) {
								$h .= ' <span class="badge badge-neutral">'.s("Dans vos produits").'</span>';
							}
						$h .= '</span>';
						$h .= '<span class="catalog-products-mark util-table-stack-card-only">'.$organic.'</span>';
						if($zntWaters !== NULL) {
							$h .= self::getAnnotation(self::getZntWater($zntWaters), 'catalog-products-znt');
						}
					}
				$h .= '</div>';
				$h .= '<div class="util-table-stack-table-only">'.$organic.'</div>';
				$h .= '<div class="catalog-products-usage">'.($row['muted'] ? self::getAnnotation($row['usage'].(($row['secondary'] === NULL) ? '' : '<div>'.$row['secondary'].'</div>')) : self::getCropLine($filters, $row['image'], $row['usage'].(($row['targets'] === NULL) ? '' : ' <span class="util-annotation catalog-products-targets">'.$row['targets'].'</span>').self::getAnnotation($row['secondary']))).'</div>';
				$h .= '<div class="text-end catalog-products-dose">'.$row['dose'].'</div>';
				$h .= '<div class="text-end catalog-products-delay">'.$row['harvestDelay'].'</div>';
			$h .= '</a>';

		}

		return $h;

	}

	/**
	 * Le nom d'une culture de la structure ; getCropVignette() écrit sa vignette, que getCropLine() pose devant la ligne
	 * entière. getCropTargets() écrit ses cibles, que la ligne atténue à sa suite : « contre » sans cible posée,
	 * « aussi contre » avec, la cible posée ne se répétant pas. Quand une espèce est cherchée, c'est elle que la ligne
	 * nomme, et la culture E-Phy qui la couvre passe dessous (« mais du tout pourquoi on a pas le picto de l'ail ? »,
	 * le 29/09), sauf si elle la nomme déjà ; getCropSecondary() l'écrit. Au téléphone, l'espèce cherchée ne se répète pas à
	 * chaque rang : la recherche, au-dessus de la liste, la nomme. `$isNamed` la garde sur un rang dont la dose ne se
	 * lirait pas sans elle.
	 */
	protected static function getCrop(array $filters, array $crop, bool $isNamed): string {

		$ePlant = $filters['plant'];

		if($ePlant->empty()) {
			return encode($crop['name']);
		}

		return $isNamed ? encode($ePlant['name']) : '<span class="util-table-stack-table-only">'.encode($ePlant['name']).'</span>';

	}

	// NULL sans cible.
	protected static function getCropTargets(array $filters, array $crop): ?string {

		if($crop['targets'] === []) {
			return NULL;
		}

		$targets = encode(implode(', ', array_map(fn($target) => (mb_strtoupper($target) === $target) ? $target : mb_strtolower(mb_substr($target, 0, 1)).mb_substr($target, 1), $crop['targets'])));

		return ($filters['target'] === NULL) ? s("contre {targets}", ['targets' => $targets]) : s("aussi contre {targets}", ['targets' => $targets]);

	}

	/**
	 * La seule ligne secondaire sous la culture : l'intitulé d'E-Phy, quand il ne nomme pas l'espèce
	 * cherchée, puis la zone non traitée. NULL quand il n'y a ni l'un ni l'autre.
	 */
	protected static function getCropSecondary(array $filters, array $crop, ?string $znt): ?string {

		$ePlant = $filters['plant'];

		$secondary = array_filter([
			($ePlant->notEmpty() and $crop['plant'] !== $ePlant['fqn']) ? s("Usage E-Phy « {crop} »", ['crop' => encode($crop['name'])]) : NULL,
			$znt,
		]);

		return ($secondary === []) ? NULL : implode(' · ', $secondary);

	}

	/**
	 * La vignette de l'espèce que nomme la ligne. Une culture sans dessin en garde la place, pour que les noms
	 * s'alignent d'une ligne à l'autre de la colonne.
	 */
	protected static function getCropVignette(array $filters, array $crop): string {

		$ePlant = $filters['plant'];
		$plant = $ePlant->notEmpty() ? $ePlant['fqn'] : $crop['plant'];

		if(\plant\PlantUi::hasVignette($plant) === FALSE) {
			return '<span class="catalog-vignette-place"></span>';
		}

		return \plant\PlantUi::getVignette(new \plant\Plant(['fqn' => $plant]), '1.25rem');

	}

	/**
	 * Une ligne d'usage : sa vignette, quand elle en a une, et son texte dans une seule colonne à côté d'elle.
	 * Le texte seul pour la ligne des autres cultures. `catalog-products-searched` retire au téléphone la vignette de
	 * l'espèce cherchée, avec son nom (getCrop()).
	 */
	protected static function getCropLine(array $filters, ?string $image, string $content): string {

		if($image === NULL) {
			return $content;
		}

		return \main\DesignUi::getVignette('div', $image, '<div>'.$content.'</div>', class: $filters['plant']->notEmpty() ? 'catalog-products-searched' : '');

	}

	/**
	 * Le catalogue écrit les substances en minuscules (« soufre », « hydroxyde de cuivre ») : seule la
	 * première lettre du titre se relève.
	 */
	protected static function getSubstanceName(string $name): string {
		return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
	}

	/**
	 * Une plage par unité (« 0,4 à 0,56 L/ha »), une valeur seule quand tous les usages retenus
	 * donnent la même.
	 */
	protected static function getDoses(array $doses): string {

		$values = [];

		foreach($doses as $unit => [$min, $max]) {
			$values[] = self::getRange($min, $max, \work\RoutineUi::getDose($max, $unit));
		}

		return implode('<br/>', $values);

	}

	/**
	 * La zone non traitée au bord des points d'eau des usages retenus, en plage quand elle varie, rien
	 * quand aucun n'en fixe.
	 */
	protected static function getZntWater(array $values): ?string {

		if($values === []) {
			return NULL;
		}

		[$min, $max] = $values;

		return s("ZNT aquatique {value}", ['value' => self::getRange($min, $max, '<span class="util-unit">'.s("{value} m", \util\TextUi::number($max, NULL)).'</span>')]);

	}

	// Un complément en texte discret, sous la valeur qu'il complète.
	protected static function getAnnotation(?string $value, string $class = ''): string {
		return ($value === NULL) ? '' : '<div class="util-annotation '.$class.'">'.$value.'</div>';
	}

	// Un délai ne se coupe pas : « 35 à » seul au-dessus de « 56 jours » se lirait comme une valeur manquante.
	protected static function getHarvestDelays(array $delays): string {

		if($delays === []) {
			return '';
		}

		[$min, $max] = $delays;

		return '<span class="util-unit">'.self::getRange($min, $max, p("{value} jour", "{value} jours", $max)).'</span>';

	}

	/**
	 * Une plage, ou sa seule valeur quand elle n'en a qu'une. `$last` est `$max` avec son unité, d'un seul tenant : la
	 * plage ne passe à la ligne qu'après « à » (« 3,3 à », puis « 12,5 L/ha »).
	 */
	protected static function getRange(float $min, float $max, string $last): string {

		if($min === $max) {
			return $last;
		}

		return s("{min} à {max}", ['min' => \work\RoutineUi::getDoseNumber($min), 'max' => $last]);

	}

	/**
	 * Les suggestions des quatre familles, chacune menant à la page où elle remplace le critère de sa
	 * famille et garde les autres.
	 */
	public function getSuggestions(\structure\Structure $eStructure, array $filters, array $suggestions): array {

		$url = fn(array $changes) => $this->urlList($eStructure, $filters, $changes);

		$results = [];

		foreach($suggestions['cPlant'] as $ePlant) {

			$suggestion = [
				'group' => s("Espèces"),
				'label' => $ePlant['name'],
				'value' => $ePlant['fqn'],
				'url' => $url(['plant' => $ePlant['fqn']]),
			] + ($suggestions['partial']['plant'] ? ['partial' => TRUE] : []);

			if(\plant\PlantUi::hasVignette($ePlant['fqn'])) {
				$suggestion['icon'] = \plant\PlantUi::getVignetteHref($ePlant['fqn']);
			}

			$results[] = $suggestion;

		}

		foreach($suggestions['targets'] as $target) {
			$results[] = [
				'group' => s("Cibles"),
				'label' => $target,
				'url' => $url(['target' => $target]),
			] + ($suggestions['partial']['target'] ? ['partial' => TRUE] : []);
		}

		foreach($suggestions['functions'] as $function) {
			$results[] = [
				'group' => s("Fonctions"),
				'label' => $function,
				'url' => $url(['function' => $function]),
			];
		}

		foreach($suggestions['cPhyto'] as $ePhyto) {
			$results[] = [
				'group' => s("Produits"),
				'label' => $ePhyto->getDisplayName(),
				'value' => $ePhyto['amm'],
				'url' => $url(['product' => $ePhyto['amm']]),
			] + ($suggestions['partial']['product'] ? ['partial' => TRUE] : []);
		}

		return $results;

	}

	/**
	 * La fiche d'un produit du catalogue que la structure n'a pas encore : la même que celle d'un de
	 * ses produits (`work\ToolUi::display()`), avec l'ajout à ses produits en tête : une fiche n'est
	 * pas un formulaire, son geste ne se cherche pas au bas du panneau (« arrête de mettre des boutons
	 * en bas c'est relou », le 29/09). Un produit retiré ne s'ajoute pas : la fiche dit jusqu'à quand
	 * son stock reste utilisable, et sur quoi, puis mène aux produits autorisés pour la même recherche.
	 *
	 * `$topics` porte les sujets de la communauté qui parlent du produit, que seul le catalogue de la communauté passe
	 * (`\exploration\ToolUi::getTopicsProduct()`) : entre la présentation et les doses, et sous 992 px après les
	 * doses, qu'on vient lire d'abord (catalog.css).
	 */
	public function displayProduct(\structure\Structure $eStructure, \reference\Phyto $ePhyto, array $filters, string $topics = ''): \Panel {

		$h = '';

		if($ePhyto['status'] === \reference\Phyto::WITHDRAWN) {

			$h .= $this->getWithdrawn($eStructure, $ePhyto, $filters);

		} else if($this->add and $eStructure->canManage()) {

			// Un produit est un matériel, que seul `work\Tool::canWrite()` crée.
			$h .= '<div class="mb-2">';
				// Coloré comme « Nouveau produit » de l'onglet Produits, où la fiche s'ouvre (`DesignUi::getCreateButton()`).
				$h .= \main\DesignUi::getCreateButton('/work/tool:create?'.http_build_query(['structure' => $eStructure['id'], 'routineName' => 'phyto', 'amm' => $ePhyto['amm']]), s("Ajouter à mes produits"));
			$h .= '</div>';

		}

		$h .= '<dl class="util-presentation util-presentation-1">';

			$h .= '<dt>'.s("AMM").'</dt>';
			$h .= '<dd>'.encode($ePhyto['amm']).'</dd>';

			if($ePhyto['substances'] !== []) {
				$h .= '<dt>'.p("Substance", "Substances", count($ePhyto['substances'])).'</dt>';
				$h .= '<dd>'.encode(implode(', ', array_map(fn($substance) => self::getSubstanceName($substance['name']), $ePhyto['substances']))).'</dd>';
			}

			if($ePhyto['functions'] !== NULL) {
				$h .= '<dt>'.s("Fonction").'</dt>';
				$h .= '<dd>'.encode($ePhyto['functions']).'</dd>';
			}

			if($ePhyto['formulation'] !== NULL) {
				$h .= '<dt>'.s("Formulation").'</dt>';
				$h .= '<dd>'.encode($ePhyto['formulation']).'</dd>';
			}

			if($ePhyto['organic']) {
				$h .= '<dt>'.s("Agriculture biologique").'</dt>';
				$h .= '<dd>'.\structure\StructureUi::getOrganicLogo(\structure\Structure::YES, '1.5rem').'</dd>';
			}

			$mentions = array_filter([
				$ePhyto['biocontrol'] ? s("biocontrôle") : NULL,
				$ePhyto['lowRisk'] ? s("produit à faible risque") : NULL,
			]);

			if($mentions !== []) {
				$mentions = implode(', ', $mentions);
				$h .= '<dt>'.s("Mentions").'</dt>';
				$h .= '<dd>'.mb_strtoupper(mb_substr($mentions, 0, 1)).mb_substr($mentions, 1).'</dd>';
			}

			if($ePhyto['zntShared']->notEmpty()) {
				$h .= '<dt>'.s("Zones non traitées").'</dt>';
				$h .= '<dd>'.\work\RoutineUi::getZnt($ePhyto['zntShared'], prefix: FALSE).'</dd>';
			}

			if($ePhyto['applicationsShared']->notEmpty()) {
				$h .= '<dt>'.s("Applications").'</dt>';
				$h .= '<dd>'.\work\RoutineUi::getApplications($ePhyto['applicationsShared'], short: TRUE).'</dd>';
			}

			$reentry = self::getReentry($ePhyto);

			if($reentry !== NULL) {
				$h .= '<dt>'.s("Délai de rentrée").'</dt>';
				$h .= '<dd>'.$reentry.'</dd>';
			}

		$h .= '</dl>';

		if($topics !== '') {
			$h .= '<div class="catalog-product-topics">'.$topics.'</div>';
		}

		if($ePhyto['cPhytoUsage']->notEmpty() or $ePhyto['cPhytoUsageOther']->notEmpty()) {
			$h .= '<h3 class="mt-2">'.s("Doses autorisées").'</h3>';
			$h .= new \work\RoutineUi()->getPhytoUsages($ePhyto['cPhytoUsage'], plants: TRUE, cPhytoUsageOther: $ePhyto['cPhytoUsageOther'], znt: $ePhyto['zntShared']->empty(), applications: $ePhyto['applicationsShared']->empty());
		}

		if($topics !== '') {
			$h = '<div class="catalog-product">'.$h.'</div>';
		}

		return new \Panel(
			id: 'panel-catalog-product',
			title: encode($ePhyto->getDisplayName()),
			body: $h
		);

	}

	/**
	 * Le délai de rentrée dans la zone traitée, en heures quand le catalogue en donne, sinon la consigne
	 * qu'il écrit à la place ; NULL quand il n'en dit rien.
	 */
	protected static function getReentry(\reference\Phyto $ePhyto): ?string {

		if($ePhyto['reentryDelay'] === NULL) {
			// Une consigne entière, plusieurs lignes parfois, se lit au poids du texte et non d'une valeur.
			return ($ePhyto['reentryCondition'] === NULL) ? NULL : '<span class="util-presentation-detail">'.encode($ePhyto['reentryCondition']).'</span>';
		}

		$open = '<span class="util-unit">'.p("{value} heure", "{value} heures", $ePhyto['reentryDelay']).'</span>';

		if($ePhyto['reentryDelayClosed'] === NULL) {
			return $open;
		}

		return s("{open} en plein champ, {closed} sous abri", [
			'open' => $open,
			'closed' => '<span class="util-unit">'.p("{value} heure", "{value} heures", $ePhyto['reentryDelayClosed']).'</span>',
		]);

	}

	/**
	 * L'avertissement d'un produit retiré. L'espèce cherchée, quand aucun usage restant ne la couvre, est
	 * nommée à part : c'est elle que le lien copié promettait.
	 */
	protected function getWithdrawn(\structure\Structure $eStructure, \reference\Phyto $ePhyto, array $filters): string {

		$ePlant = $filters['plant'];
		$target = ($filters['target'] === NULL) ? NULL : self::lowerFirst($filters['target']);

		$text = s("Ce produit est retiré du marché.");

		if($ePhyto['usableUntil'] !== NULL and $ePhyto['usable'] === FALSE) {

			$text .= ' '.s("Son stock n'est plus utilisable depuis le {date}.", ['date' => \util\DateUi::textual($ePhyto['usableUntil'], \util\DateUi::DATE)]);

		} else if($ePhyto['usableUntil'] !== NULL and $ePhyto['crops'] !== []) {

			$values = [
				'date' => \util\DateUi::textual($ePhyto['usableUntil'], \util\DateUi::DATE),
				'crops' => encode(implode(', ', array_map(fn($crop) => self::lowerFirst($crop), $ePhyto['crops']))),
			];

			if($ePhyto['plantExcluded']) {
				$text .= ' '.s("Le stock déjà acheté reste utilisable jusqu'au {date} sur {crops}, pas sur {plant}.", $values + ['plant' => encode(self::lowerFirst($ePlant['name']))]);
			} else {
				$text .= ' '.s("Le stock déjà acheté reste utilisable jusqu'au {date} sur {crops}.", $values);
			}

		}

		$h = '<div class="util-block-warning mb-2">'.$text.'</div>';

		if($ePlant->notEmpty() and $target !== NULL) {
			$label = s("Les produits autorisés contre {target} sur {plant}", ['target' => encode($target), 'plant' => encode(self::lowerFirst($ePlant['name']))]);
		} else if($ePlant->notEmpty()) {
			$label = s("Les produits autorisés sur {plant}", ['plant' => encode(self::lowerFirst($ePlant['name']))]);
		} else if($target !== NULL) {
			$label = s("Les produits autorisés contre {target}", ['target' => encode($target)]);
		} else {
			return $h;
		}

		$h .= '<div class="mb-2">';
			$h .= '<a href="'.$this->urlList($eStructure, ['plant' => $ePlant, 'target' => $filters['target'], 'organic' => $filters['organic']]).'" class="btn btn-outline-primary">'.$label.'</a>';
		$h .= '</div>';

		return $h;

	}

}
?>
